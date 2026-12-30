<?php

namespace ABSmartly\SDK\Context;

use ABSmartly\SDK\Client\Client;
use ABSmartly\SDK\Exception\HttpClientError;
use ABSmartly\SDK\Exception\PublishTooLarge;
use ABSmartly\SDK\PublishEvent;
use React\Http\Message\ResponseException;

final class BatchPublisher extends ContextPublisher {
	private const TARGET_MESSAGES = 9000;
	private const OVERSIZED_GOAL = false;

	private Client $client;

	public function __construct(Client $client) {
		parent::__construct($client);
		$this->client = $client;
	}

	private function ordered(array $events, array $deferred, bool &$retryFirst): iterable {
		if (!$deferred) {
			yield from $events;
			return;
		}

		$oldest = min($deferred);
		$groups = [];
		foreach ($events as $index => $event) {
			foreach (['exposures', 'goals'] as $key) {
				$byRound = [];
				foreach ($event->$key as $item) {
					$byRound[$deferred[spl_object_id($item)] ?? 0][] = $item;
				}
				ksort($byRound);
				foreach ($byRound as $age => $items) {
					$round = min($oldest + 1, $age);
					if (!isset($groups[$round][$index])) {
						$group = clone $event;
						$group->exposures = $group->goals = [];
						$groups[$round][$index] = $group;
					}
					array_push($groups[$round][$index]->$key, ...$items);
				}
			}
		}
		ksort($groups);
		$rounds = array_keys($groups);
		$mixed = isset($groups[0], $rounds[1]);
		if ($mixed && $retryFirst) {
			[$rounds[0], $rounds[1]] = [$rounds[1], $rounds[0]];
		}
		$retryFirst = $mixed && !$retryFirst;
		foreach ($rounds as $round) {
			yield from $groups[$round];
		}
	}

	public function send(array $events, array &$deferred, ?int &$attempts, callable $accepted, bool &$retryFirst,
		callable $currentUnits, array $pinned, array &$preparedGoals, bool &$goalTurn): void {
		$sent = 0;
		$remoteFailure = null;
		$failure = null;
		$rejected = 0;
		$round = $deferred ? max($deferred) + 1 : 1;
		foreach ($this->ordered($events, $deferred, $retryFirst) as $event) {
			$batches = $this->batches($event, $currentUnits, $pinned, $preparedGoals);
			$remaining = count($event->exposures) + count($event->goals);
			$action = null;
			while ($remaining > 0) {
				if ($attempts !== null) {
					if ($attempts >= 32) {
						$goalTurn = true;
						throw new HttpClientError('Publish retry limit reached after HTTP 413', 413, $remoteFailure);
					}
					++$attempts;
				}
				[$batch, $wire] = $action === null ? $batches->current() : $batches->send($action);
				$size = count($batch->goals) + count($batch->exposures);
				try {
					if ($wire === null) {
						throw new PublishTooLarge('Publish event exceeds the collector size limit');
					}
					$this->client->publishBatch($wire);
				} catch (HttpClientError | ResponseException $error) {
					if (!$error instanceof PublishTooLarge) {
						$status = $error instanceof ResponseException ? $error->getResponse()->getStatusCode() : $error->getCode();
						if ($status !== 413) {
							throw $error;
						}
						$remoteFailure = $error;
						$attempts ??= $goalTurn ? $sent : 0;
					}
					if ($size > 1) {
						$action = 'split';
						continue;
					}
					$failure = $error;
					$deferred[spl_object_id($batch->exposures[0] ?? $batch->goals[0])] = $round;
					if (!$error instanceof PublishTooLarge && ++$rejected >= 2) {
						throw $error;
					}
					--$remaining;
					$action = 'skip';
					continue;
				}
				$reset = $rejected > 0;
				$rejected = 0;
				foreach (array_merge($batch->exposures, $batch->goals) as $item) {
					unset($deferred[spl_object_id($item)]);
				}
				if (!$deferred) {
					$retryFirst = false;
				}
				$accepted($batch);
				++$sent;
				$remaining -= $size;
				$action = $reset ? 'reset' : 'grow';
			}
		}
		$goalTurn = false;
		if ($failure !== null) {
			throw $failure;
		}
	}

	private function batches(PublishEvent $event, callable $currentUnits, array $pinned, array &$preparedGoals): \Generator {
		$snapshot = clone $event;
		$snapshot->goals = $snapshot->exposures = [];
		$envelope = $snapshot->jsonSerialize();
		$originalUnits = $envelope->units ?? [];
		$originalCount = count($originalUnits);
		unset($envelope->publishedAt, $envelope->units);
		$header = substr(json_encode($envelope, JSON_THROW_ON_ERROR), 0, -1);
		$lastCount = null;
		$batchLimit = self::TARGET_MESSAGES;
		$exposures = count($event->exposures);
		$total = $exposures + count($event->goals);
		$isPinned = static fn($i) => $i < $exposures && isset($pinned[spl_object_id($event->exposures[$i])]);
		$encoded = [];
		for ($start = 0; $start < $total; $start = $end) {
			$units = $currentUnits();
			$changed = count($units) > $originalCount;
			$useSnapshot = $changed && $isPinned($start);
			$count = $changed && !$useSnapshot ? count($units) : $originalCount;
			if ($count !== $lastCount) {
				$metadata = clone $snapshot;
				$wireUnits = $originalUnits;
				if ($count > $originalCount) {
					$metadata->setUnits(array_slice($units, $originalCount, null, true));
					$wireUnits = $metadata->jsonSerialize()->units;
				}
				$prefix = $header;
				if ($count) {
					$prefix .= ',"units":' . json_encode($wireUnits, JSON_THROW_ON_ERROR);
				}
				$prefix .= ',"publishedAt":';
				$limit = max(1, intdiv(self::TARGET_MESSAGES, max(1, $count)));
				$lastCount = $count;
			}
			$metadata->publishedAt = Context::getTime();
			$json = $prefix . $metadata->publishedAt;
			$bytes = strlen($json) + 1;
			if ($bytes >= PublishTooLarge::MAX_BYTES) {
				throw new HttpClientError('Publish metadata exceeds the collector size limit');
			}
			$end = $start;
			$stop = min($total, $start + min($limit, $batchLimit));
			while ($end < $stop) {
				if ($changed && $isPinned($end) !== $useSnapshot) {
					break;
				}
				$isExposure = $end < $exposures;
				$item = $isExposure ? $event->exposures[$end] : $event->goals[$end - $exposures];
				$separator = $end === $start || $end === $exposures ? ($isExposure ? ',"exposures":[]' : ',"goals":[]') : ',';
				$encoded[$end] ??= $preparedGoals[spl_object_id($item)] ?? json_encode((object) (array) $item, JSON_THROW_ON_ERROR, 510);
				if (!$isExposure && ($encoded[$end] === self::OVERSIZED_GOAL || strlen($encoded[$end]) > PublishTooLarge::MAX_BYTES)) {
					$encoded[$end] = self::OVERSIZED_GOAL;
					$next = PublishTooLarge::MAX_BYTES + 1;
				} else {
					$next = $bytes + strlen($separator) + strlen($encoded[$end]);
				}
				if ($end > $start && $next > PublishTooLarge::TARGET_BYTES) {
					break;
				}
				$bytes = $next;
				++$end;
			}
			if (count($currentUnits()) !== count($units)) {
				$end = $start;
				continue;
			}
			$batch = clone $metadata;
			$batch->exposures = array_slice($event->exposures, $start, $end - $start);
			$batch->goals = array_slice($event->goals, max(0, $start - $exposures), max(0, $end - max($start, $exposures)));
			$wire = null;
			if ($bytes <= PublishTooLarge::MAX_BYTES) {
				$wire = $json;
				if ($batch->goals) {
					$wire .= ',"goals":[' . implode(',', array_slice($encoded, count($batch->exposures), count($batch->goals))) . ']';
				}
				if ($batch->exposures) {
					$wire .= ',"exposures":[' . implode(',', array_slice($encoded, 0, count($batch->exposures))) . ']';
				}
				$wire .= '}';
			}
			foreach ($batch->goals as $goal) {
				if ($wire === null) {
					$preparedGoals[spl_object_id($goal)] = self::OVERSIZED_GOAL;
				} else {
					unset($preparedGoals[spl_object_id($goal)]);
				}
			}
			for ($i = max($end, $exposures); isset($encoded[$i]); ++$i) {
				$preparedGoals[spl_object_id($event->goals[$i - $exposures])] = $encoded[$i];
			}
			$action = yield [$batch, $wire];
			if ($action === 'split') {
				$batchLimit = intdiv($end - $start + 1, 2);
				$end = $start;
				continue;
			}
			for ($i = $start; $i < $end; ++$i) {
				unset($encoded[$i]);
			}
			if ($action === 'reset') {
				$batchLimit = $limit;
			} elseif ($action === 'grow') {
				$batchLimit = min($limit, $batchLimit * 2);
			}
		}
	}
}
