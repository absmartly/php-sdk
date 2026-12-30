<?php

namespace ABSmartly\SDK\Context;

use ABSmartly\SDK\Exception\HttpClientError;
use ABSmartly\SDK\Exception\PublishTooLarge;
use ABSmartly\SDK\PublishEvent;
use React\Http\Message\ResponseException;

final class BatchPublisher extends ContextPublisher {
	public function send(PublishEvent $event, callable $accepted): void {
		$metadata = clone $event;
		$metadata->goals = $metadata->exposures = [];
		$envelope = $metadata->jsonSerialize();
		$base = strlen(json_encode($envelope, JSON_THROW_ON_ERROR));
		if ($base >= PublishTooLarge::MAX_BYTES) {
			throw new HttpClientError('Publish metadata exceeds the collector size limit');
		}
		$limit = max(1, intdiv(9000, max(1, count($envelope->units ?? []))));
		$batchLimit = $limit;
		$rejected = 0;
		$failure = null;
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
			if ($bytes > PublishTooLarge::MAX_BYTES) {
				$failure = new HttpClientError('Publish event exceeds the collector size limit');
				continue;
			}

			$batch = clone $metadata;
			$batch->exposures = array_slice($event->exposures, $start, $end - $start);
			$batch->goals = array_slice($event->goals, max(0, $start - $exposures), max(0, $end - max($start, $exposures)));
			try {
				$this->publish($batch);
			} catch (HttpClientError | ResponseException $error) {
				$status = $error instanceof ResponseException ? $error->getResponse()->getStatusCode() : $error->getCode();
				if ($status !== 413 && !$error instanceof PublishTooLarge) {
					throw $error;
				}
				if ($end - $start > 1) {
					$batchLimit = intdiv($end - $start + 1, 2);
					$end = $start;
					continue;
				}
				if (!$error instanceof PublishTooLarge && ++$rejected >= 2) {
					throw $error;
				}
				$failure = $error;
				continue;
			}
			if ($rejected > 0) {
				$rejected = 0;
				$batchLimit = $limit;
			}
			$accepted($batch);
		}
		if ($failure !== null) {
			throw $failure;
		}
	}
}
