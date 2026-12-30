<?php

namespace ABSmartly\SDK\Context;

use ABSmartly\SDK\Client\Client;
use ABSmartly\SDK\Exception\HttpClientError;
use ABSmartly\SDK\Exception\PublishTooLarge;
use ABSmartly\SDK\PublishEvent;
use React\Http\Message\ResponseException;

final class BatchPublisher extends ContextPublisher {
	private Client $client;

	public function __construct(Client $client) {
		parent::__construct($client);
		$this->client = $client;
	}

	private function ordered(array $events, array $deferred): iterable {
		if (!$deferred) {
			yield from $events;
			return;
		}

		$later = [];
		foreach ($events as $event) {
			$fresh = clone $event;
			$retry = clone $event;
			foreach (['exposures', 'goals'] as $key) {
				$fresh->$key = $retry->$key = [];
				foreach ($event->$key as $item) {
					if (isset($deferred[spl_object_id($item)])) {
						$retry->{$key}[] = $item;
					} else {
						$fresh->{$key}[] = $item;
					}
				}
			}
			if ($fresh->exposures || $fresh->goals) {
				yield $fresh;
			}
			if ($retry->exposures || $retry->goals) {
				$later[] = $retry;
			}
		}
		yield from $later;
	}

	public function send(array $events, array &$deferred, ?int &$attempts, callable $accepted): void {
		$remoteFailure = null;
		$failure = null;
		$rejected = 0;
		foreach ($this->ordered($events, $deferred) as $event) {
			$batches = $this->batches($event);
			while ($batch = $batches->current()) {
				if ($attempts !== null && $attempts++ >= 32) {
					throw $remoteFailure ?? new HttpClientError('Publish retry limit reached after HTTP 413', 413);
				}
				try {
					$this->client->publishBatch($batch);
				} catch (HttpClientError | ResponseException $error) {
					if (!$error instanceof PublishTooLarge) {
						$status = $error instanceof ResponseException ? $error->getResponse()->getStatusCode() : $error->getCode();
						if ($status !== 413) {
							throw $error;
						}
						$remoteFailure = $error;
						$attempts ??= 0;
					}
					if (count($batch->goals) + count($batch->exposures) > 1) {
						$batches->send('split');
						continue;
					}
					$failure = $error;
					$deferred[spl_object_id($batch->exposures[0] ?? $batch->goals[0])] = true;
					if (!$error instanceof PublishTooLarge && ++$rejected >= 2) {
						throw $error;
					}
					$batches->send('skip');
					continue;
				}
				$reset = $rejected > 0;
				$rejected = 0;
				foreach (array_merge($batch->exposures, $batch->goals) as $item) {
					unset($deferred[spl_object_id($item)]);
				}
				$accepted($batch);
				$batches->send($reset ? 'reset' : 'grow');
			}
		}
		if ($failure !== null) {
			throw $failure;
		}
	}

	private function batches(PublishEvent $event): \Generator {
		$metadata = clone $event;
		$metadata->goals = $metadata->exposures = [];
		$envelope = $metadata->jsonSerialize();
		$base = strlen(json_encode($envelope, JSON_THROW_ON_ERROR));
		if ($base >= PublishTooLarge::MAX_BYTES) {
			throw new HttpClientError('Publish metadata exceeds the collector size limit');
		}
		$limit = max(1, intdiv(9000, max(1, count($envelope->units ?? []))));
		$batchLimit = $limit;
		$exposures = count($event->exposures);
		$total = $exposures + count($event->goals);
		for ($start = 0; $start < $total; $start = $end) {
			$bytes = $base;
			$end = $start;
			while ($end < $total && $end - $start < $batchLimit) {
				$isExposure = $end < $exposures;
				$item = $isExposure ? $event->exposures[$end] : $event->goals[$end - $exposures];
				$prefix = $end === $start || $end === $exposures ? ($isExposure ? ',"exposures":[]' : ',"goals":[]') : ',';
				$next = $bytes + strlen($prefix) + strlen(json_encode((object) (array) $item, JSON_THROW_ON_ERROR, 510));
				if ($end > $start && $next > PublishTooLarge::TARGET_BYTES) {
					break;
				}
				$bytes = $next;
				++$end;
			}
			$batch = clone $metadata;
			$batch->exposures = array_slice($event->exposures, $start, $end - $start);
			$batch->goals = array_slice($event->goals, max(0, $start - $exposures), max(0, $end - max($start, $exposures)));
			$action = yield $batch;
			if ($action === 'split') {
				$batchLimit = intdiv($end - $start + 1, 2);
				$end = $start;
			} elseif ($action === 'reset') {
				$batchLimit = $limit;
			} elseif ($action === 'grow') {
				$batchLimit = min($limit, $batchLimit * 2);
			}
		}
	}
}
