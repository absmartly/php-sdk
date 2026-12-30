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
	private const MAX_SNAPSHOT_FIELDS = 16;
	private const MAX_PLAIN_VALUES = 10000;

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

	private function withPostponedGoals(iterable $ordered, array &$postponed, int &$preparedBytes): iterable {
		yield from $ordered;
		if ($postponed && $preparedBytes < PublishTooLarge::MAX_BYTES) {
			$retry = $postponed;
			$postponed = [];
			yield from $retry;
		}
	}

	public function send(array $events, array &$deferred, ?int &$attempts, callable $accepted, bool &$retryFirst,
		callable $currentUnits, array $pinned, array &$preparedGoals, bool &$goalTurn): void {
		$sent = 0;
		$remoteFailure = null;
		$failure = null;
		$rejected = 0;
		$preparedBytes = 0;
		foreach ($preparedGoals as $saved) {
			$preparedBytes += self::snapshotBytes($saved);
		}
		unset($saved);
		$round = $deferred ? max($deferred) + 1 : 1;
		$postponed = [];
		$ordered = $this->ordered($events, $deferred, $retryFirst);
		foreach ($this->withPostponedGoals($ordered, $postponed, $preparedBytes) as $event) {
			$waiting = null;
			$batches = $this->batches($event, $currentUnits, $pinned, $preparedGoals, $preparedBytes);
			$remaining = count($event->exposures) + count($event->goals);
			$action = null;
			while ($remaining > 0) {
				if ($attempts >= 32) {
					$goalTurn = true;
					throw new HttpClientError('Publish retry limit reached after HTTP 413', 413, $remoteFailure);
				}
				[$batch, $wire] = $action === null ? $batches->current() : $batches->send($action);
				$size = count($batch->goals) + count($batch->exposures);
				if ($wire === false) {
					if ($waiting === null) {
						$waiting = clone $event;
						$waiting->exposures = $waiting->goals = [];
						$postponed[] = $waiting;
					}
					$waiting->goals[] = $batch->goals[0];
					--$remaining;
					$action = 'skip';
					continue;
				}
				if ($attempts !== null && $wire !== null) {
					++$attempts;
				}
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
					$id = spl_object_id($item);
					$preparedBytes -= self::snapshotBytes($preparedGoals[$id] ?? null);
					unset($deferred[$id], $preparedGoals[$id]);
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
		if ($postponed) {
			throw new PublishTooLarge('Goal deferred until retry space or the original property values are available');
		}
	}

	private static function scalarSnapshot(object $goal): ?object {
		if (!isset($goal->properties) || count((array) $goal) > self::MAX_SNAPSHOT_FIELDS) {
			return null;
		}
		$copy = [];
		foreach ($goal as $key => $value) {
			if ($key === 'properties') {
				if (!is_object($value) || get_class($value) !== \stdClass::class || count((array) $value) > self::MAX_SNAPSHOT_FIELDS) {
					return null;
				}
				$properties = [];
				foreach ($value as $name => $property) {
					if ($property !== null && (!is_scalar($property) || is_float($property))) {
						return null;
					}
					$properties[$name] = $property;
				}
				$value = (object) $properties;
			} elseif ($value !== null && (!is_scalar($value) || is_float($value))) {
				return null;
			}
			$copy[$key] = $value;
		}
		return (object) $copy;
	}

	private static function snapshotBytes($saved): int {
		return is_string($saved) ? strlen($saved) : ($saved['bytes'] ?? 0);
	}

	private static function isPlain($value, int &$remaining, int $depth = 0): bool {
		if (--$remaining < 0 || $depth > 64) {
			return false;
		}
		if (is_object($value)) {
			if ($value instanceof \JsonSerializable) {
				return false;
			}
			if (get_class($value) !== \stdClass::class) {
				$type = new \ReflectionClass($value);
				if ($type->isInternal() || PHP_VERSION_ID >= 80400 && $type->isUninitializedLazyObject($value)) {
					return false;
				}
				if (PHP_VERSION_ID >= 80400) {
					foreach ($type->getProperties() as $property) {
						if ($property->getHooks()) {
							return false;
						}
					}
				}
			}
			$value = (array) $value;
		}
		if (is_array($value)) {
			foreach ($value as $child) {
				if (!self::isPlain($child, $remaining, $depth + 1)) {
					return false;
				}
			}
		}
		return true;
	}

	private static function encodeGoal(object $goal, array &$preparedGoals, int &$preparedBytes, ?int $available, ?object &$previous) {
		$id = spl_object_id($goal);
		$saved = $preparedGoals[$id] ?? null;
		if (is_string($saved) || $saved === self::OVERSIZED_GOAL) {
			return $saved;
		}
		if (isset($saved['copy'])) {
			return json_encode($saved['copy'], JSON_THROW_ON_ERROR, 510);
		}

		$atBudget = $preparedBytes >= PublishTooLarge::MAX_BYTES;
		$remaining = self::MAX_PLAIN_VALUES;
		if (($atBudget || $saved !== null) && !self::isPlain((array) $goal, $remaining)) {
			return null;
		}
		$copy = $available !== null ? self::scalarSnapshot($goal) : null;
		$json = json_encode($copy ?? (object) (array) $goal, JSON_THROW_ON_ERROR, 510);
		if ($saved !== null && $saved['digest'] !== hash('sha256', $json, true)) {
			return null;
		}
		if (strlen($json) + strlen('{"goals":[]}') > PublishTooLarge::MAX_BYTES) {
			return $preparedGoals[$id] = self::OVERSIZED_GOAL;
		}
		if ($copy !== null && strlen($json) > $available &&
			(!$atBudget || ($previous && (array) $previous === (array) $copy->properties))) {
			if ($atBudget) {
				$copy->properties = $previous;
			}
			$previous = $copy->properties;
			$preparedGoals[$id] = ['copy' => $copy, 'bytes' => strlen($json)];
			$preparedBytes += strlen($json);
			return $json;
		}
		if ($atBudget && $saved === null) {
			$preparedGoals[$id] = ['digest' => hash('sha256', $json, true)];
		}
		return $json;
	}

	private function batches(PublishEvent $event, callable $currentUnits, array $pinned, array &$preparedGoals, int &$preparedBytes): \Generator {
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
		$previous = null;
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
			$paused = false;
			while ($end < $stop) {
				if ($changed && $isPinned($end) !== $useSnapshot) {
					break;
				}
				$isExposure = $end < $exposures;
				$item = $isExposure ? $event->exposures[$end] : $event->goals[$end - $exposures];
				$separator = $end === $start || $end === $exposures ? ($isExposure ? ',"exposures":[]' : ',"goals":[]') : ',';
				$encoded[$end] ??= $isExposure ? json_encode((object) (array) $item, JSON_THROW_ON_ERROR, 510)
					: self::encodeGoal($item, $preparedGoals, $preparedBytes,
						$end === $start ? PublishTooLarge::MAX_BYTES - $bytes - strlen($separator) : null, $previous);
				if ($encoded[$end] === null) {
					unset($encoded[$end]);
					if ($end === $start) {
						$paused = true;
						++$end;
					}
					break;
				}
				if ($encoded[$end] === self::OVERSIZED_GOAL) {
					$next = PublishTooLarge::MAX_BYTES + 1;
				} else {
					$next = $bytes + strlen($separator) + strlen($encoded[$end]);
				}
				if ($end > $start && $next > PublishTooLarge::TARGET_BYTES) {
					break;
				}
				$bytes = $next;
				++$end;
				if ($bytes > PublishTooLarge::MAX_BYTES) {
					break;
				}
			}
			if (count($currentUnits()) !== count($units)) {
				$end = $start;
				continue;
			}
			$batch = clone $metadata;
			$batch->exposures = array_slice($event->exposures, $start, $end - $start);
			$batch->goals = array_slice($event->goals, max(0, $start - $exposures), max(0, $end - max($start, $exposures)));
			$wire = $paused ? false : null;
			if (!$paused && $bytes <= PublishTooLarge::MAX_BYTES) {
				$wire = $json;
				if ($batch->goals) {
					$wire .= ',"goals":[' . implode(',', array_slice($encoded, count($batch->exposures), count($batch->goals))) . ']';
				}
				if ($batch->exposures) {
					$wire .= ',"exposures":[' . implode(',', array_slice($encoded, 0, count($batch->exposures))) . ']';
				}
				$wire .= '}';
			}
			$unsent = $wire === null ? $start : $end;
			for ($i = max($unsent, $exposures); isset($encoded[$i]); ++$i) {
				$id = spl_object_id($event->goals[$i - $exposures]);
				if (!isset($preparedGoals[$id])) {
					$preparedGoals[$id] = $encoded[$i];
					$preparedBytes += strlen($encoded[$i]);
				}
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
