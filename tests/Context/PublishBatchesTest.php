<?php

namespace ABSmartly\SDK\Tests\Context;

use ABSmartly\SDK\Client\Client;
use ABSmartly\SDK\Client\ClientConfig;
use ABSmartly\SDK\Config;
use ABSmartly\SDK\Context\Context;
use ABSmartly\SDK\Context\ContextConfig;
use ABSmartly\SDK\Context\ContextData;
use ABSmartly\SDK\Context\ContextEventLogger;
use ABSmartly\SDK\Context\ContextEventLoggerEvent;
use ABSmartly\SDK\Exception\HttpClientError;
use ABSmartly\SDK\Exception\PublishTooLarge;
use ABSmartly\SDK\Http\HTTPClient;
use ABSmartly\SDK\Http\HttpClientInterface;
use ABSmartly\SDK\Http\Response;
use ABSmartly\SDK\SDK;
use ABSmartly\SDK\Utils;
use ABSmartly\SDK\Context\ContextEventLoggerCallback;
use ABSmartly\SDK\Context\ContextPublisher;
use ABSmartly\SDK\PublishEvent;
use PHPUnit\Framework\TestCase;

class PublishBatchesTest extends TestCase {
	use SwitchbackTestSupport;

	private array $requests = [];
	private array $unitTypes = [];
	private array $sizes = [];
	private array $statuses = [];
	private $onSend;

	private function context(?callable $logger = null, ?callable $publisher = null, ?ContextData $data = null): Context {
		$http = new class extends HTTPClient {
			public $send;
			public function put(string $url, array $query = [], array $headers = [], string $body = ''): Response {
				return ($this->send)($body);
			}
		};
		$http->send = function ($body) {
			$this->sizes[] = strlen($body);
			$data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
			$this->unitTypes[] = array_column($data['units'], 'type');
			$this->requests[] = array_column(array_merge($data['exposures'] ?? [], $data['goals'] ?? []), 'name');
			if ($this->onSend) {
				($this->onSend)($data);
			}
			$response = new Response();
			$response->status = array_shift($this->statuses) ?? 200;
			$response->content = 'response mentioning 413';
			return $response;
		};
		$client = new Client(new ClientConfig('https://example.com', 'key', 'website', 'production'), $http);
		$config = (new ContextConfig())->setUnits($data ? [self::$UNIT_TYPE => self::$UID] : ['user' => '1', 'session' => '2']);
		if ($logger) {
			$config->setEventLogger(new ContextEventLoggerCallback($logger));
		}
		$sdk = new Config($client);
		if ($publisher) {
			$sdk->setContextPublisher($publisher($client));
		}
		return (new SDK($sdk))->createContextWithData($config, $data ?? new ContextData());
	}

	public function testDrainsRetainedGoalsUsingEscapedJsonBytes(): void {
		$context = $this->context();
		$this->statuses = [401, 401];
		$properties = (object) ['payload' => str_repeat('界', 610000)];
		foreach (['a', 'b', 'c'] as $name) {
			$context->track($name, $properties);
			$context->publish();
		}
		self::assertSame([['a'], ['a', 'b'], ['a', 'b'], ['c']], $this->requests);
		self::assertLessThanOrEqual(9 * 1024 * 1024, max($this->sizes));
		self::assertSame(0, $context->pending());
	}

	public function testAccountsForUnitFanoutAndSendsOneGoalBetweenNineAndTenMiB(): void {
		$context = $this->context();
		for ($i = 0; $i < 4501; ++$i) {
			$context->track((string) $i);
		}
		$context->track('large', (object) ['payload' => str_repeat('x', 9 * 1024 * 1024)]);
		$context->publish();
		self::assertSame([4500, 1, 1], array_map('count', $this->requests));
		self::assertSame(array_merge(array_map('strval', range(0, 4500)), ['large']), array_merge(...$this->requests));
		self::assertGreaterThan(9 * 1024 * 1024, $this->sizes[2]);
		self::assertLessThanOrEqual(10 * 1024 * 1024, $this->sizes[2]);
	}

	public function testKeepsAllUnitsOfASingleGoalAcrossTheFanoutTargetAndCollectorRejection(): void {
		$context = $this->context();
		$sent = [];
		$this->onSend = static function ($data) use (&$sent) {
			$sent[] = array_column($data['units'], 'uid', 'type');
		};
		$this->statuses = [200, 200, 413, 200];
		foreach ([9000, 9001, 10001] as $count) {
			for ($i = count($context->getUnits()); $i < $count; ++$i) {
				$context->setUnit("unit$i", "id$i");
			}
			$context->track("goal$count");
			$context->publish();
			self::assertSame(array_keys($context->getUnits()), end($this->unitTypes));
			self::assertSame(array_map([Utils::class, 'hashUnit'], $context->getUnits()), end($sent));
			self::assertSame($count > 10000 ? 1 : 0, $context->pending());
		}
		$context->publish();
		self::assertSame([['goal9000'], ['goal9001'], ['goal10001'], ['goal10001']], $this->requests);
		self::assertSame($this->unitTypes[2], $this->unitTypes[3]);
		self::assertSame($sent[2], $sent[3]);
		self::assertSame(0, $context->pending());
	}

	public function testAcceptsExactByteLimits(): void {
		$context = $this->context();
		foreach ([2 => 9, 1 => 10] as $count => $mib) {
			$limit = $mib * 1024 * 1024;
			for ($i = 0; $i < $count; ++$i) {
				$context->track('same', (object) ['payload' => '']);
			}
			$context->publish();
			$context->track('same', (object) ['payload' => str_repeat('x', $limit - end($this->sizes))]);
			if ($count === 2) {
				$context->track('same', (object) ['payload' => '']);
			}
			$context->publish();
			self::assertSame($limit, end($this->sizes));
			self::assertSame(0, $context->pending());
		}
	}

	public function testRetainsOnlyTheRejectedExposure(): void {
		$context = $this->context();
		$this->statuses = [413, 413, 200];
		$context->getTreatment('missing');
		$context->track('goal');
		$context->publish();
		self::assertSame(1, $context->pending());
		$context->publish();
		self::assertSame([['missing', 'goal'], ['missing'], ['goal'], ['missing']], $this->requests);
	}

	public function testOversizedGoalStaysPendingAndDoesNotBlockLaterGoals(): void {
		$context = $this->context();
		$context->track('huge', (object) ['payload' => str_repeat('x', 10 * 1024 * 1024)]);
		$context->track('next');
		try {
			$context->close();
			self::fail('Expected a size rejection');
		} catch (HttpClientError $error) {
			self::assertInstanceOf(PublishTooLarge::class, $error);
			self::assertFalse($context->isClosed());
		}
		self::assertSame(1, $context->pending());
		self::assertSame([['next']], $this->requests);
	}

	public function testLocallyRejectedGoalCannotChangeItsPropertiesOnRetry(): void {
		$context = $this->context();
		$payload = new class implements \JsonSerializable {
			public int $calls = 0;
			public function jsonSerialize(): array {
				return ++$this->calls === 1 ? ['value' => str_repeat('x', 10 * 1024 * 1024)] : [];
			}
		};
		$context->track('oversized', $payload);
		for ($attempt = 0; $attempt < 2; ++$attempt) {
			try {
				$context->close();
				self::fail('Expected the original goal to remain oversized');
			} catch (PublishTooLarge $error) {
				self::assertFalse($context->isClosed());
				self::assertSame(1, $context->pending());
				self::assertSame(1, $payload->calls);
				self::assertSame([], $this->requests);
			}
		}
		$context->track('later');
		$context->publish();
		self::assertSame([['later']], $this->requests);
		self::assertSame(1, $context->pending());
		self::assertSame(1, $payload->calls);
	}

	public function testOriginalGoalCanBeSentAfterItsMetadataShrinks(): void {
		$context = $this->context();
		$attribute = (object) ['value' => str_repeat('a', 2 * 1024 * 1024)];
		$context->setAttributeValue('metadata', $attribute);
		$payload = new class implements \JsonSerializable {
			public int $calls = 0;
			public function jsonSerialize(): array {
				return ++$this->calls === 1 ? ['value' => str_repeat('g', 9 * 1024 * 1024)] : [];
			}
		};
		$context->track('large', $payload);
		$context->track('small');
		$context->publish();
		self::assertSame([['small']], $this->requests);
		self::assertSame(1, $context->pending());
		$attribute->value = 'short';
		$original = [];
		$this->onSend = static function ($data) use (&$original) {
			$original[] = ($data['goals'][0]['properties']['value'] ?? null) === str_repeat('g', 9 * 1024 * 1024);
		};
		$this->statuses = [401, 200];
		$context->publish();
		self::assertSame(1, $context->pending());
		$context->close();
		self::assertSame([['small'], ['large'], ['large']], $this->requests);
		self::assertSame(1, $payload->calls);
		self::assertSame([true, true], $original);
		self::assertSame(0, $context->pending());
		self::assertTrue($context->isClosed());
	}

	public function testSharedGoalsDoNotRetainOneEncodedCopyPerRejection(): void {
		$context = $this->context();
		$metadata = (object) ['value' => str_repeat('m', 2 * 1024 * 1024)];
		$context->setAttributeValue('metadata', $metadata);
		$value = str_repeat('v', 9 * 1024 * 1024);
		$payload = (object) ['value' => &$value];
		for ($i = 0; $i < 14; ++$i) {
			$context->track("goal$i", $payload);
		}
		$before = memory_get_usage();
		try {
			$context->close();
			self::fail('Expected metadata to put the goals over the limit');
		} catch (PublishTooLarge $error) {
			self::assertFalse($context->isClosed());
		}
		unset($error);
		self::assertSame([], $this->requests);
		self::assertSame(14, $context->pending());
		self::assertLessThan(30 * 1024 * 1024, memory_get_usage() - $before);
		$value = 'changed';
		$metadata->value = 'short';
		$received = [];
		$this->onSend = static function ($data) use (&$received) {
			$goal = $data['goals'][0];
			$received[$goal['name']] = strlen($goal['properties']['value']);
		};
		$context->close();
		self::assertSame(array_map(fn($i) => "goal$i", range(0, 13)), array_keys($received));
		self::assertSame(array_fill(0, 14, 9 * 1024 * 1024), array_values($received));
		self::assertCount(14, $this->requests);
		self::assertSame(0, $context->pending());
	}

	public function testEscapedSnapshotsStayBoundedBeforeRetentionEvictsOlderGoals(): void {
		$atFailure = 0;
		$context = $this->context(static function ($type) use (&$atFailure) {
			if ($type === 'Error' && !$atFailure) {
				$atFailure = memory_get_usage();
			}
		});
		$context->maxRetainedEvents = 1;
		$metadata = (object) ['value' => str_repeat('m', 2 * 1024 * 1024)];
		$context->setAttributeValue('metadata', $metadata);
		for ($i = 0; $i < 14; ++$i) {
			$context->track("goal$i", (object) ['value' => str_repeat(chr(1), 1572864) . $i]);
		}
		$before = memory_get_usage();
		$context->publish();
		self::assertGreaterThan(0, $atFailure);
		self::assertLessThan(40 * 1024 * 1024, $atFailure - $before);
		self::assertSame([], $this->requests);
		self::assertSame(1, $context->pending());
		$metadata->value = 'short';
		$received = null;
		$this->onSend = static function ($data) use (&$received) {
			$received = $data['goals'][0]['properties']['value'];
		};
		$context->close();
		self::assertSame([['goal13']], $this->requests);
		self::assertSame(str_repeat(chr(1), 1572864) . '13', $received);
		self::assertSame(0, $context->pending());
	}

	public function testRetryBudgetPausesNewSerializersAndStillSendsSmallGoals(): void {
		$context = $this->context();
		$metadata = (object) ['value' => str_repeat('m', 2 * 1024 * 1024)];
		$context->setAttributeValue('metadata', $metadata);
		$payloads = [];
		for ($i = 0; $i < 4; ++$i) {
			$payloads[] = new class implements \JsonSerializable {
				public int $calls = 0;
				public function jsonSerialize(): array {
					return ['value' => ++$this->calls === 1 ? str_repeat('g', 9 * 1024 * 1024) : 'changed'];
				}
			};
			$context->track("large$i", $payloads[$i]);
		}
		$context->track('small');
		$context->publish();
		self::assertSame([['small']], $this->requests);
		for ($attempt = 0; $attempt < 4; ++$attempt) {
			$context->publish();
			self::assertSame([1, 1, 0, 0], array_column($payloads, 'calls'));
			self::assertSame(4, $context->pending());
		}
		$fresh = new class implements \JsonSerializable {
			public int $calls = 0;
			public function jsonSerialize(): array {
				++$this->calls;
				return ['value' => 'new'];
			}
		};
		$context->track('fresh', $fresh);
		$metadata->value = 'short';
		$received = [];
		$this->onSend = static function ($data) use (&$received) {
			foreach ($data['goals'] as $goal) {
				$received[$goal['name']] = strlen($goal['properties']['value']);
			}
		};
		$context->close();
		self::assertSame([['small'], ['large0'], ['large1'], ['large2'], ['large3'], ['fresh']], $this->requests);
		self::assertSame(array_merge(array_fill(0, 4, 9 * 1024 * 1024), [3]), array_values($received));
		self::assertSame([1, 1, 1, 1], array_column($payloads, 'calls'));
		self::assertSame(1, $fresh->calls);
		self::assertSame(0, $context->pending());
	}

	public function testPlainGoalsStillProgressWhenTheRetryBudgetIsFull(): void {
		$context = $this->context();
		$context->setAttributeValue('metadata', str_repeat('m', 2 * 1024 * 1024));
		foreach (['first', 'second'] as $name) {
			$context->trackWithProperties($name, ['items' => [str_repeat('g', 8912896)]]);
		}
		$context->trackWithProperties('decimal', ['amount' => 19.99]);
		$context->trackWithProperties('nested', ['items' => [(object) ['sku' => 'red']]]);
		$context->trackWithProperties('wide', array_fill_keys(range('a', 'z'), 'x'));
		$context->track('dto', new class {
			public float $amount = 9.99;
		});
		$context->publish();
		self::assertSame([['decimal', 'nested', 'wide', 'dto']], $this->requests);
		self::assertSame(2, $context->pending());
		$context->trackWithProperties('fresh', ['amount' => 10.5]);
		$context->publish();
		self::assertSame(['fresh'], $this->requests[1]);
		self::assertSame(2, $context->pending());
	}

	public function testReusingMutablePropertiesDoesNotRetainEveryPreviousString(): void {
		$context = $this->context();
		$metadata = (object) ['value' => str_repeat('m', 2 * 1024 * 1024)];
		$context->setAttributeValue('metadata', $metadata);
		$properties = new \stdClass();
		$before = memory_get_usage();
		for ($i = 0; $i < 6; ++$i) {
			$properties->value = str_repeat(chr(97 + $i), 9 * 1024 * 1024);
			$context->track("goal$i", $properties);
			$context->publish();
			self::assertSame($i + 1, $context->pending());
			self::assertLessThan(35 * 1024 * 1024, memory_get_usage() - $before);
		}
		self::assertSame([], $this->requests);
		$metadata->value = 'short';
		$received = [];
		$this->onSend = static function ($data) use (&$received) {
			$goal = $data['goals'][0];
			$received[$goal['name']] = $goal['properties']['value'][0];
		};
		try {
			$context->close();
			self::fail('A changed property must not replace a measured value');
		} catch (PublishTooLarge $error) {
			self::assertStringContainsString('original property values', $error->getMessage());
		}
		ksort($received);
		self::assertSame(['goal0' => 'a', 'goal1' => 'b', 'goal5' => 'f'], $received);
		self::assertSame(3, $context->pending());
		foreach (['c', 'd', 'e'] as $letter) {
			$properties->value = str_repeat($letter, 9 * 1024 * 1024);
			$context->publish();
		}
		ksort($received);
		self::assertSame(range('a', 'f'), array_values($received));
		self::assertSame(0, $context->pending());
	}

	public function testPausedSerializersDoNotConsumeHttpRetries(): void {
		$context = $this->context();
		$context->setAttributeValue('metadata', str_repeat('m', 2 * 1024 * 1024));
		foreach (['first', 'second'] as $name) {
			$context->trackWithProperties($name, ['items' => [str_repeat('g', 8912896)]]);
		}
		$waiting = new class implements \JsonSerializable {
			public int $calls = 0;
			public function jsonSerialize(): array {
				++$this->calls;
				return [];
			}
		};
		$context->track('bad');
		for ($i = 0; $i < 40; ++$i) {
			$context->track("waiting$i", (object) ['items' => [$waiting]]);
		}
		$context->track('good');
		$this->statuses = [413, 200];
		$context->publish();
		self::assertSame([['bad'], ['good']], $this->requests);
		self::assertSame(43, $context->pending());
		self::assertSame(0, $waiting->calls);
	}

	public function testGoalThatCannotFitEvenAnEmptyEnvelopeDoesNotBlockAnotherSerializer(): void {
		$context = $this->context();
		$goal = new class implements \JsonSerializable {
			public int $bytes = 0;
			public function jsonSerialize(): array {
				return ['value' => str_repeat('x', $this->bytes)];
			}
		};
		$waiting = clone $goal;
		$empty = ['name' => 'exact', 'achievedAt' => self::$ANCHOR, 'properties' => ['value' => '']];
		$goal->bytes = 10 * 1024 * 1024 - strlen(json_encode($empty));
		$context->track('exact', $goal);
		$context->track('waiting', $waiting);
		$context->publish();
		self::assertSame([['waiting']], $this->requests);
		self::assertSame(1, $context->pending());
	}

	public function testFullRetryBudgetDoesNotRebuildMetadataForPostponedGoals(): void {
		$context = $this->context();
		$payload = new class implements \JsonSerializable {
			public int $calls = 0;
			public int $bytes = 0;
			public function jsonSerialize(): array {
				++$this->calls;
				return ['value' => str_repeat('x', $this->bytes)];
			}
		};
		$metadata = clone $payload;
		$waiting = clone $payload;
		$metadata->bytes = 6 * 1024 * 1024;
		$context->setAttributeValue('metadata', $metadata);
		$metadata->calls = 0;
		$empty = ['name' => 'exact', 'achievedAt' => self::$ANCHOR, 'properties' => ['value' => '']];
		$payload->bytes = 5 * 1024 * 1024 - strlen(json_encode($empty));
		$context->track('exact', $payload);
		$context->track('exact', $payload);
		$context->track('waiting', $waiting);
		$context->publish();
		self::assertSame(1, $metadata->calls);
		self::assertSame(2, $payload->calls);
		self::assertSame(0, $waiting->calls);
		self::assertSame(3, $context->pending());
		self::assertSame([], $this->requests);
		$metadata->bytes = 0;
		$context->close();
		self::assertSame([['exact'], ['exact'], ['waiting']], $this->requests);
		self::assertSame(2, $payload->calls);
		self::assertSame(1, $waiting->calls);
		self::assertSame(0, $context->pending());
	}

	public function testOversizedLookaheadRetainsNoPayloadAndIsClearedOnEviction(): void {
		$context = $this->context();
		$context->maxRetainedEvents = 1;
		$context->track('first');
		$context->track('huge', (object) ['value' => str_repeat('x', 10 * 1024 * 1024)]);
		$this->statuses = [401, 401];
		$context->publish();
		$prepared = new \ReflectionProperty(Context::class, 'preparedGoals');
		if (PHP_VERSION_ID < 80100) {
			$prepared->setAccessible(true);
		}
		self::assertSame(1, $context->pending());
		self::assertSame([false], array_values($prepared->getValue($context)));
		$context->track('last');
		$context->publish();
		self::assertSame([], $prepared->getValue($context));
		$context->close();
		self::assertSame([['first'], ['last'], ['last']], $this->requests);
		self::assertSame(0, $context->pending());
	}

	public function testStampsEachRequestAndPublishedBatchAtSendTime(): void {
		$published = [];
		$context = $this->context(function ($type, $event) use (&$published) {
			if ($type === 'Publish') {
				$published[] = $event->publishedAt;
			}
		});
		$sent = [];
		$this->onSend = function ($data) use (&$sent) {
			$sent[] = $data['publishedAt'];
			$this->now += 1000;
		};
		$this->statuses = [413, 200, 200];
		$context->track('a');
		$context->track('b');
		$context->publish();
		self::assertSame([self::$ANCHOR, self::$ANCHOR + 1000, self::$ANCHOR + 2000], $sent);
		self::assertSame(array_slice($sent, 1), $published);
	}

	public function testCombinesRejectedRoundsWhenTheCollectorRecovers(): void {
		$context = $this->context();
		$this->onSend = function () {
			$this->statuses[] = 413;
		};
		for ($i = 0; $i < 100; ++$i) {
			$context->track((string) $i);
			$context->publish();
		}
		self::assertSame(100, $context->pending());
		$this->requests = [];
		$this->onSend = null;
		$context->publish();
		self::assertLessThanOrEqual(3, count($this->requests));
		$delivered = array_merge(...$this->requests);
		sort($delivered, SORT_NUMERIC);
		self::assertSame(array_map('strval', range(0, 99)), $delivered);
		self::assertSame(0, $context->pending());
	}

	public function testMergedRetriesKeepNewRejectionsBehindOlderEvents(): void {
		$context = $this->context();
		$down = true;
		$this->onSend = function () use (&$down) {
			$this->statuses[] = $down || preg_grep('/^bad/', end($this->requests)) ? 413 : 200;
		};
		$context->track('bad1');
		$context->track('bad2');
		$context->track('initial');
		$context->publish();
		for ($i = 0; $i < 100; ++$i) {
			$context->track((string) $i);
			$context->publish();
		}
		self::assertSame(103, $context->pending());
		$down = false;
		for ($i = 0; $i < 3; ++$i) {
			$context->publish();
		}
		self::assertSame(2, $context->pending());
	}

	public function testCloseSendsNewGoalsBeforeRetryingPermanentRejections(): void {
		$context = $this->context();
		$this->onSend = function () {
			$this->statuses[] = preg_grep('/^bad/', end($this->requests)) ? 413 : 200;
		};
		$context->track('bad1');
		$context->track('bad2');
		$context->track('first');
		$context->publish();
		$context->publish();
		$context->track('last');
		try {
			$context->close();
			self::fail('Expected the rejected goals to remain pending');
		} catch (HttpClientError $error) {
			self::assertSame(413, $error->getCode());
		}
		self::assertContains(['last'], $this->requests);
		self::assertSame(2, $context->pending());
	}

	public function testOnlyAcknowledgesResponsesInTheSuccessRange(): void {
		$context = $this->context();
		$this->statuses = [300, 199, 299];
		$context->track('goal');
		foreach ([1, 1, 0] as $pending) {
			$context->publish();
			self::assertSame($pending, $context->pending());
		}
		self::assertSame([['goal'], ['goal'], ['goal']], $this->requests);
	}

	public function testOnlyUnconfirmedAndConcurrentGoalsRemainAfterPartialSuccess(): void {
		$context = $this->context();
		$this->statuses = [413, 200, 401];
		$this->onSend = function () use ($context) {
			if (count($this->requests) === 2) {
				$context->track('late');
			}
		};
		foreach (['a', 'b', 'c', 'd'] as $goal) {
			$context->track($goal);
		}
		$context->publish();
		self::assertSame(3, $context->pending());
		$context->publish();
		self::assertSame([['a', 'b', 'c', 'd'], ['a', 'b'], ['c', 'd'], ['c', 'd', 'late']], $this->requests);
		self::assertSame(0, $context->pending());
	}

	public function testKeepsConcurrentGoalsAfterSuccessfulSend(): void {
		$context = $this->context();
		$this->onSend = function () use ($context) {
			$this->onSend = null;
			$context->track('late');
		};
		$context->track('first');
		$context->publish();
		self::assertSame(1, $context->pending());
		$context->publish();
		self::assertSame([['first'], ['late']], $this->requests);
	}

	public function testAdvancesPastOneRejectionAndStopsAfterTwoConsecutiveRejections(): void {
		$context = $this->context();
		$this->statuses = [413, 413, 200];
		$context->track('a');
		$context->track('b');
		$context->publish();
		self::assertSame(1, $context->pending());
		self::assertSame([['a', 'b'], ['a'], ['b']], $this->requests);
		$this->statuses = array_fill(0, 10, 413);
		foreach (['c', 'd', 'e'] as $goal) {
			$context->track($goal);
		}
		$context->publish();
		self::assertSame([['c', 'd', 'e'], ['c', 'd'], ['c'], ['d']], array_slice($this->requests, 3));
		self::assertSame(4, $context->pending());
	}

	public function testEarlyPublishLoggerAddsTheMissingUnitWithoutChangingServedSwitchbacks(): void {
		$device = self::switchback(2, null, 2, 'device');
		$device->switchbackClusters = self::clusters('device_id', 'device_key');
		$served = self::switchback(2, null, 3, 'served');
		$served->switchbackClusters = self::clusters('device_id', 'device_key', self::$UNIT_TYPE, self::$CLUSTER_PATH);
		$logged = [];
		$context = $this->context(function ($type, $event) use (&$context, &$logged) {
			if ($type === 'Publish') {
				$logged[] = array_column($event->jsonSerialize()->units, 'type');
				if (count($logged) === 1) {
					$context->setUnit('device_id', 'd1');
				}
			}
		}, null, self::dataOf(self::switchback(), $device, $served, self::unitExperiment(2, 4, 'unit')));
		$context->setAttributeValues([self::$CLUSTER_PATH => self::$CLUSTER_KEY, 'device_key' => 'Porto']);
		$context->getTreatment('exp_sb');
		$context->setUnit('user_id', 'u1');
		$context->getTreatment('unit');
		$context->getTreatment('served');
		$context->setOverride('device', 1);
		$context->getTreatment('device');
		$context->track('goal');
		$context->publish();
		$current = ['store_id', 'user_id', 'device_id'];
		self::assertSame([['exp_sb'], ['unit'], ['served'], ['device', 'goal']], $this->requests);
		self::assertSame([['store_id'], $current, ['store_id', 'user_id'], $current], $this->unitTypes);
		self::assertSame($this->unitTypes, $logged);
		self::assertSame(0, $context->pending());
	}

	public function testRefreshesUnitsAndFanoutBetweenBatchesAndRetainsOnlyUnconfirmedGoals(): void {
		$context = $this->context(function ($type) use (&$context) {
			if ($type === 'Publish' && count($this->requests) === 1) {
				$context->setUnit('device_id', 'd1');
			}
		});
		for ($i = 0; $i < 7501; ++$i) {
			$context->track((string) $i);
		}
		$this->statuses = [200, 401];
		$context->publish();
		self::assertSame(3001, $context->pending());
		$context->publish();
		self::assertSame([4500, 3000, 3000, 1], array_map('count', $this->requests));
		self::assertSame([2, 3, 3, 3], array_map('count', $this->unitTypes));
		self::assertSame($this->requests[1], $this->requests[2]);
		self::assertSame(['7500'], $this->requests[3]);
		self::assertSame(0, $context->pending());
	}

	public function testRemeasuresTheWireWhenSerializingAGoalAddsAUnit(): void {
		$context = $this->context();
		$context->track('first', (object) ['value' => '']);
		$context->track('next');
		$context->publish();
		$payload = new class implements \JsonSerializable {
			public Context $context;
			public int $size;
			public int $calls = 0;
			public function jsonSerialize(): array {
				++$this->calls;
				$this->context->setUnit('device_id', 'd1');
				return ['value' => str_repeat('x', $this->size)];
			}
		};
		$payload->context = $context;
		$payload->size = 9 * 1024 * 1024 - $this->sizes[0];
		$context->track('first', $payload);
		$context->track('next');
		$context->publish();
		self::assertSame([['first', 'next'], ['first'], ['next']], $this->requests);
		self::assertSame([['user', 'session', 'device_id'], ['user', 'session', 'device_id']], array_slice($this->unitTypes, 1));
		self::assertSame(1, $payload->calls);
		self::assertSame(0, $context->pending());
	}

	public function testDeferredMainRequestUsesUnitsAddedByTheFreshPublishCallback(): void {
		$context = $this->context(function ($type) use (&$context) {
			if ($type === 'Publish' && count($this->requests) === 2) {
				$context->setUnit('device_id', 'd1');
			}
		});
		$this->statuses = [413, 200, 200];
		$context->track('deferred');
		$context->publish();
		$context->track('fresh');
		$context->publish();
		self::assertSame([['deferred'], ['fresh'], ['deferred']], $this->requests);
		self::assertSame([['user', 'session'], ['user', 'session'], ['user', 'session', 'device_id']], $this->unitTypes);
		self::assertSame(0, $context->pending());
	}

	public function testSwitchbackRetryKeepsItsEarlierUnitsWhileFreshGoalsAdvance(): void {
		$experiment = self::switchback(2);
		$experiment->switchbackClusters = self::clusters('user_id', 'user_store', self::$UNIT_TYPE, self::$CLUSTER_PATH);
		$context = $this->context(null, null, self::dataOf($experiment));
		$context->setAttributeValues([self::$CLUSTER_PATH => self::$CLUSTER_KEY, 'user_store' => 'Faro']);
		$context->getTreatment('exp_sb');
		$context->setUnit('user_id', 'u1');
		$context->track('first');
		$this->statuses = [413, 200];
		$context->publish();
		self::assertSame(1, $context->pending());
		$context->track('second');
		$context->publish();
		self::assertSame([['exp_sb'], ['first'], ['second'], ['exp_sb']], $this->requests);
		self::assertSame([['store_id'], ['store_id', 'user_id'], ['store_id', 'user_id'], ['store_id']], $this->unitTypes);
		self::assertSame(0, $context->pending());
	}

	public function testAdvancesPastRetainedRejectionsOfBothKinds(): void {
		$context = $this->context();
		$sent = [];
		$this->onSend = function () use (&$sent) {
			$batch = end($this->requests);
			$reject = array_intersect(['bad1', 'bad2'], $batch);
			$this->statuses[] = $reject ? 413 : 200;
			if (!$reject) {
				$sent = array_merge($sent, $batch);
			}
		};
		$context->getTreatment('bad1');
		$context->getTreatment('ok1');
		$context->track('bad2');
		$context->track('ok2');
		$context->publish();
		$context->getTreatment('late1');
		$context->track('late2');
		$context->publish();
		self::assertSame(['ok1', 'ok2', 'late1', 'late2'], $sent);
		self::assertSame(2, $context->pending());
	}

	public function testSendsTheSameSerializedPropertyWhenSplitting(): void {
		$context = $this->context();
		$payload = new class implements \JsonSerializable {
			public int $calls = 0;
			public function jsonSerialize(): array {
				return ++$this->calls === 1 ? ['created', 'verified'] : [];
			}
		};
		$properties = [];
		$this->onSend = function ($data) use (&$properties) {
			foreach ($data['goals'] as $goal) {
				if ($goal['name'] === 'first') {
					$properties[] = $goal['properties'];
				}
			}
		};
		$this->statuses = [413, 200, 200];
		$context->track('first', $payload);
		$context->track('second');
		$context->publish();
		self::assertSame([['created', 'verified'], ['created', 'verified']], $properties);
		self::assertSame(1, $payload->calls);
		self::assertSame(0, $context->pending());
	}

	public function testSplitGoalBytesAreNotReusedForNewGoals(): void {
		$context = $this->context();
		$this->statuses = [413];
		$context->track('a');
		$context->track('b');
		$context->publish();
		foreach (range('c', 'p') as $name) {
			$context->track($name);
		}
		$context->publish();
		self::assertSame([['a', 'b'], ['a'], ['b'], range('c', 'p')], $this->requests);
		self::assertSame(0, $context->pending());
	}

	public function testEvictedGoalBytesAreNotReusedForNewGoals(): void {
		$context = $this->context();
		$context->maxRetainedEvents = 1;
		$this->statuses = [413, 500];
		foreach (range('a', 'h') as $name) {
			$context->track($name);
		}
		$context->publish();
		self::assertSame(1, $context->pending());
		foreach (range('i', 'z') as $name) {
			$context->track($name);
		}
		$context->publish();
		self::assertSame(range('h', 'z'), end($this->requests));
		self::assertSame(0, $context->pending());
	}

	public function testRetriesRecoveredGoalDespiteTwoRejectedExposures(): void {
		$context = $this->context();
		$this->statuses = [413, 413, 413, 413];
		$context->track('goal');
		$context->publish();
		$context->getTreatment('bad1');
		$context->getTreatment('bad2');
		$context->publish();
		self::assertSame(3, $context->pending());
		$this->onSend = function ($data) {
			$this->statuses[] = isset($data['exposures']) ? 413 : 200;
		};
		$context->publish();
		self::assertSame(2, $context->pending());
		self::assertSame(['goal'], $this->requests[4]);
	}

	public function testRetriesRecoveredAndFreshGoalsUnderContinuedRejections(): void {
		$context = $this->context();
		$this->statuses = [413];
		$context->track('recovered');
		$context->publish();
		$delivered = [];
		$this->onSend = function () use (&$delivered) {
			$batch = end($this->requests);
			$reject = preg_grep('/^bad/', $batch);
			$this->statuses[] = $reject ? 413 : 200;
			if (!$reject) {
				$delivered = array_merge($delivered, $batch);
			}
		};
		for ($i = 0; $i < 6; ++$i) {
			$context->track("fresh{$i}");
			$context->track("bad{$i}a");
			$context->track("bad{$i}b");
			$context->publish();
		}
		foreach (['recovered', 'fresh0', 'fresh1', 'fresh2'] as $name) {
			self::assertContains($name, $delivered);
		}
		self::assertSame(array_unique($delivered), $delivered);
		self::assertSame(19 - count($delivered), $context->pending());
	}

	public function testRotatesPreviouslyRejectedGoalsAfterPartialRecovery(): void {
		$context = $this->context();
		$limit = 0;
		$accepted = [];
		$this->onSend = function () use (&$limit, &$accepted) {
			$ok = end($this->sizes) <= $limit;
			$this->statuses[] = $ok ? 200 : 413;
			if ($ok) {
				$accepted = array_merge($accepted, end($this->requests));
			}
		};
		foreach (['large1', 'large2', 'small1', 'small2', 'small3'] as $name) {
			$context->track($name, (object) ['payload' => str_repeat('x', strpos($name, 'large') === 0 ? 3000 : 500)]);
		}
		for ($i = 0; $i < 4; ++$i) {
			$context->publish();
		}
		self::assertSame(5, $context->pending());
		$limit = 2000;
		for ($i = 0; $i < 4; ++$i) {
			$context->publish();
		}
		sort($accepted);
		self::assertSame(['small1', 'small2', 'small3'], $accepted);
		self::assertSame(2, $context->pending());
	}

	public function testGrowsBatchesAfterSplittingTwoLargeGoals(): void {
		$context = $this->context();
		$this->onSend = function () {
			$this->statuses[] = end($this->sizes) > 1024 * 1024 ? 413 : 200;
		};
		$payload = (object) ['payload' => str_repeat('x', 600000)];
		$context->track('a', $payload);
		$context->track('b', $payload);
		for ($i = 0; $i < 1000; ++$i) {
			$context->track((string) $i);
		}
		$context->publish();
		self::assertSame(0, $context->pending());
		self::assertLessThan(30, count($this->requests));
	}

	public function testTwoRejectedGoalsDoNotStarveFreshWork(): void {
		$published = [];
		$context = $this->context(function ($type, $event) use (&$published) {
			if ($type === 'Publish') {
				$published[] = array_column($event->goals, 'name');
			}
		});
		foreach (['bad1', 'bad2', 'good1', 'good2'] as $name) {
			$context->track($name);
		}
		$this->statuses = [413, 413, 413, 413, 200, 413, 413, 413];
		$context->publish();
		$context->track('late');
		$context->publish();
		self::assertSame([['good1', 'good2', 'late']], $published);
		self::assertSame(2, $context->pending());
		$context->publish();
		self::assertSame([['good1', 'good2', 'late'], ['bad1', 'bad2']], $published);
		self::assertSame(0, $context->pending());
	}

	public function testResetsBatchSizeAfterOneRejectedGoal(): void {
		$context = $this->context();
		for ($i = 0; $i < 16; ++$i) {
			$context->track((string) $i);
		}
		$this->statuses = array_fill(0, 5, 413);
		$context->publish();
		self::assertSame([16, 8, 4, 2, 1, 1, 14], array_map('count', $this->requests));
		self::assertSame(1, $context->pending());
	}

	public function testLimitsAttemptsAfter413AndKeepsTheRemainder(): void {
		$context = $this->context();
		$this->onSend = function () {
			$this->statuses[] = count(end($this->requests)) > 1 ? 413 : 200;
		};
		for ($i = 0; $i < 100; ++$i) {
			$context->track((string) $i);
		}
		$context->publish();
		self::assertCount(33, $this->requests);
		$sent = array_filter($this->requests, fn($batch) => count($batch) === 1);
		self::assertSame(100 - count($sent), $context->pending());
		$this->onSend = null;
		$context->publish();
		$sent[] = end($this->requests);
		self::assertSame(array_map('strval', range(0, 99)), array_merge(...array_values($sent)));
		self::assertSame(0, $context->pending());
	}

	public function testWaitingGoalGetsATurnAfterExposuresExhaustRecovery(): void {
		$context = $this->context();
		$accepted = [];
		$this->onSend = function () use (&$accepted) {
			$batch = end($this->requests);
			$this->statuses[] = count($batch) === 1 ? 200 : 413;
			if (count($batch) === 1) {
				$accepted[] = $batch[0];
			}
		};
		$context->track('waiting');
		$expected = ['waiting'];
		for ($round = 0; $round < 6; ++$round) {
			for ($i = 0; $i < 63; ++$i) {
				$name = "exposure-$round-$i";
				$context->getTreatment($name);
				$expected[] = $name;
			}
			$before = count($this->requests);
			$context->publish();
			self::assertLessThanOrEqual(33, count($this->requests) - $before);
			if ($round === 0) {
				self::assertSame(array_merge(array_slice($expected, 1), ['waiting']), $this->requests[0]);
				self::assertNotContains('waiting', $accepted);
			} else {
				self::assertContains('waiting', $accepted);
			}
			self::assertSame(count($expected) - count($accepted), $context->pending());
		}
		$this->onSend = null;
		$context->close();
		$accepted = array_merge($accepted, end($this->requests));
		sort($expected);
		sort($accepted);
		self::assertSame($expected, $accepted);
		self::assertSame(0, $context->pending());
	}

	public function testRejectedRetriesCannotConsumeTheWaitingGoalsTurn(): void {
		$context = $this->context();
		$accepted = [];
		$this->onSend = function () use (&$accepted) {
			$batch = end($this->requests);
			$ok = count($batch) === 1 && strpos($batch[0], 'bad') !== 0;
			$this->statuses[] = $ok ? 200 : 413;
			if ($ok) {
				$accepted[] = $batch[0];
			}
		};
		$context->track('bad1');
		$context->track('bad2');
		$context->publish();
		$context->track('waiting');
		for ($round = 0; $round < 3; ++$round) {
			for ($i = 0; $i < 63; ++$i) {
				$context->getTreatment("exposure-$round-$i");
			}
			$before = count($this->requests);
			$context->publish();
			self::assertLessThanOrEqual(33, count($this->requests) - $before);
			if ($round === 1) {
				self::assertSame([['bad1', 'bad2'], ['bad1'], ['bad2']], array_slice($this->requests, $before));
			}
		}
		self::assertContains('waiting', $accepted);
		self::assertSame(array_unique($accepted), $accepted);
		self::assertSame(192 - count($accepted), $context->pending());
	}

	public function testOneGoalGetsATurnAndHealthyBatchingResumes(): void {
		$context = $this->context();
		$this->onSend = function () {
			$this->statuses[] = count(end($this->requests)) === 1 ? 200 : 413;
		};
		for ($i = 0; $i < 63; ++$i) {
			$context->getTreatment("exposure-$i");
		}
		foreach (['first', 'second', 'third'] as $name) {
			$context->track($name);
		}
		$context->publish();
		$before = count($this->requests);
		$this->onSend = null;
		$context->publish();
		self::assertCount($before + 2, $this->requests);
		self::assertSame(['first'], $this->requests[$before]);
		self::assertSame(['second', 'third'], array_slice(end($this->requests), -2));
		$context->getTreatment('new');
		$context->track('fourth');
		$context->publish();
		self::assertSame(['new', 'fourth'], end($this->requests));
		self::assertSame(0, $context->pending());
	}

	public function testGoalTurnPreservesTheOldestRetryAndSwitchbackUnits(): void {
		$experiment = self::switchback(2);
		$experiment->switchbackClusters = self::clusters('user_id', 'user_store', self::$UNIT_TYPE, self::$CLUSTER_PATH);
		$context = $this->context(null, null, self::dataOf($experiment));
		$context->setAttributeValues([self::$CLUSTER_PATH => self::$CLUSTER_KEY, 'user_store' => 'Faro']);
		$this->statuses = [413];
		$context->track('deferred');
		$context->publish();
		$this->onSend = function () {
			$this->statuses[] = count(end($this->requests)) === 1 ? 200 : 413;
		};
		$context->track('waiting');
		for ($i = 0; $i < 63; ++$i) {
			$context->getTreatment("exposure-$i");
		}
		$context->publish();
		$context->getTreatment('exp_sb');
		$context->setUnit('user_id', 'u1');
		$before = count($this->requests);
		$context->publish();
		self::assertLessThanOrEqual(33, count($this->requests) - $before);
		self::assertSame([['deferred'], ['waiting'], ['exp_sb']], array_slice($this->requests, $before, 3));
		self::assertSame([['store_id', 'user_id'], ['store_id', 'user_id'], ['store_id']], array_slice($this->unitTypes, $before, 3));
	}

	public function testRecoveryLimitStopsBeforeSerializingTheNextGoal(): void {
		$this->verifyRecoveryLimit(false);
	}

	public function testRecoveryLimitRetainsTheGoalMeasuredBeyondTheByteLimit(): void {
		$this->verifyRecoveryLimit(true);
	}

	private function verifyRecoveryLimit(bool $byteLimit): void {
		$failure = null;
		$context = $this->context(static function ($type, $event) use (&$failure) {
			if ($type === 'Error') {
				$failure = $event;
			}
		});
		for ($i = 2; $i < 4500; ++$i) {
			$context->setUnit("unit$i", (string) $i);
		}
		for ($i = 0; $i < ($byteLimit ? 61 : 63); ++$i) {
			$context->track((string) $i);
		}
		if ($byteLimit) {
			$context->track('large', (object) ['payload' => str_repeat('x', 9 * 1024 * 1024)]);
		}
		$payload = new class implements \JsonSerializable {
			public int $calls = 0;
			public function jsonSerialize(): array {
				return ++$this->calls === 1 ? ['value' => 123] : [];
			}
		};
		$context->track('last', $payload);
		$this->statuses = [413];
		$context->publish();
		self::assertCount(33, $this->requests);
		self::assertSame(1, $context->pending());
		self::assertSame($byteLimit ? 1 : 0, $payload->calls);
		self::assertInstanceOf(HttpClientError::class, $failure);
		self::assertSame('Publish retry limit reached after HTTP 413', $failure->getMessage());
		self::assertSame(413, $failure->getPrevious()->getCode());
		$properties = null;
		$this->onSend = static function ($data) use (&$properties) {
			$properties = $data['goals'][0]['properties'];
		};
		$context->close();
		self::assertSame(['last'], $this->requests[33]);
		self::assertSame(['value' => 123], $properties);
		self::assertSame(1, $payload->calls);
		self::assertSame(0, $context->pending());
		self::assertTrue($context->isClosed());
	}

	public function testCustomPublisherCanRewriteAndSendALargeSnapshot(): void {
		$context = $this->context(null, fn($client) => new class($client) extends ContextPublisher {
			public function publish(PublishEvent $event): void {
				$event->goals = array_map(fn($goal) => (array) $goal, $event->goals);
				parent::publish($event);
			}
		});
		$payload = (object) ['payload' => str_repeat('x', 4750 * 1024)];
		$context->track('one', $payload);
		$context->track('two', $payload);
		$context->publish();
		$context->publish();
		self::assertSame([['one', 'two']], $this->requests);
		self::assertSame(0, $context->pending());
	}

	public function testCustomPublisherStillClosesAfterOneSendWhenPublishLoggerTracks(): void {
		$context = $this->context(function ($type) use (&$context) {
			if ($type === 'Publish') {
				$context->track('late');
			}
		}, fn($client) => new ContextPublisher($client));
		$context->track('first');
		$context->close();
		self::assertTrue($context->isClosed());
		self::assertSame([['first']], $this->requests);
	}

	public function testNestedCloseDrainsWorkAlreadyQueuedByACustomPublishLogger(): void {
		$closes = 0;
		$context = $this->context(function ($type) use (&$context, &$closes) {
			if ($type === 'Publish' && count($this->requests) === 1) {
				$context->track('late');
			} elseif ($type === 'Close' && ++$closes === 1) {
				$context->close();
			}
		}, fn($client) => new ContextPublisher($client));
		$context->track('first');
		$context->close();
		self::assertSame([['first'], ['late']], $this->requests);
		self::assertSame(1, $closes);
		self::assertSame(0, $context->pending());
		self::assertTrue($context->isClosed());
	}

	public function testCloseCallbackCanQueueAnExposure(): void {
		$context = $this->context(function ($type) use (&$context) {
			if ($type === 'Close') {
				$context->getTreatment('missing');
			}
		});
		$context->close();
		self::assertSame([['missing']], $this->requests);
		self::assertSame(0, $context->pending());
		self::assertTrue($context->isClosed());
	}

	public function testCustomPublisherDrainsCloseGoalEvenWhenPendingCountStaysTheSame(): void {
		$context = $this->context(function ($type) use (&$context) {
			if ($type === 'Publish' && count($this->requests) === 1) {
				$context->track('late');
			} elseif ($type === 'Close') {
				$context->publish();
				$context->track('audit');
			}
		}, fn($client) => new ContextPublisher($client));
		$context->track('first');
		$context->close();
		self::assertSame([['first'], ['late'], ['audit']], $this->requests);
		self::assertSame(0, $context->pending());
		self::assertTrue($context->isClosed());
	}

	public function testNestedCloseRequestDoesNotCarryOverToTheNextClose(): void {
		$closes = 0;
		$context = $this->context(function ($type) use (&$context, &$closes) {
			if ($type === 'Publish') {
				$context->track('late');
			} elseif ($type === 'Close' && ++$closes === 1) {
				$context->close();
			}
		}, fn($client) => new ContextPublisher($client));
		$context->track('first');
		$context->close();
		self::assertFalse($context->isClosed());
		self::assertSame([['first'], ['late']], $this->requests);
		$context->close();
		self::assertTrue($context->isClosed());
		self::assertSame([['first'], ['late'], ['late']], $this->requests);
		self::assertSame(1, $closes);
	}

	public function testCloseDuringPublishDrainsOnlyNewWorkAndKeepsFailuresRetryable(): void {
		$context = $this->context();
		$this->onSend = function () use ($context) {
			$this->onSend = null;
			$context->track('late');
			$context->close();
		};
		$this->statuses = [200, 401];
		$context->track('first');
		$context->publish();
		self::assertFalse($context->isClosed());
		self::assertSame(1, $context->pending());
		$context->publish();
		self::assertSame([['first'], ['late'], ['late']], $this->requests);
		self::assertTrue($context->isClosed());
	}

	public function testReadyLoggerCanCloseAnEmptyContextDuringCreation(): void {
		$http = $this->createMock(HttpClientInterface::class);
		$http->expects(self::never())->method('put');
		$client = new Client(new ClientConfig('https://example.com', 'key', 'website', 'production'), $http);
		$logger = new class implements ContextEventLogger {
			public array $events = [];
			public function handleEvent(Context $context, ContextEventLoggerEvent $event): void {
				$this->events[] = $event->getEvent();
				if ($event->getEvent() === ContextEventLoggerEvent::Ready) {
					$context->close();
				}
			}
		};
		$config = (new ContextConfig())->setUnits(['user' => '1'])->setEventLogger($logger);
		$context = (new SDK(new Config($client)))->createContextWithData($config, new ContextData());
		self::assertTrue($context->isClosed());
		$context->close();
		self::assertSame(['Ready', 'Close'], $logger->events);
	}

	public function testCloseDuringReadyDefersTheLoggersGoalUntilThePublisherIsInstalled(): void {
		$http = $this->createMock(HttpClientInterface::class);
		$response = new Response();
		$response->status = 200;
		$response->content = '{}';
		$http->expects(self::once())->method('put')->willReturn($response);
		$client = new Client(new ClientConfig('https://example.com', 'key', 'website', 'production'), $http);
		$logger = new class implements ContextEventLogger {
			public array $events = [];
			public function handleEvent(Context $context, ContextEventLoggerEvent $event): void {
				$this->events[] = $event->getEvent();
				if ($event->getEvent() === ContextEventLoggerEvent::Ready) {
					$context->close();
				} elseif ($event->getEvent() === ContextEventLoggerEvent::Close) {
					$context->track('audit');
					$context->close();
				}
			}
		};
		$config = (new ContextConfig())->setUnits(['user' => '1'])->setEventLogger($logger);
		$context = (new SDK(new Config($client)))->createContextWithData($config, new ContextData());
		self::assertFalse($context->isClosed());
		self::assertSame(1, $context->pending());
		$context->publish();
		self::assertTrue($context->isClosed());
		self::assertSame(0, $context->pending());
		self::assertSame(['Ready', 'Close', 'Goal', 'Publish'], $logger->events);
	}

	private function contextClosingFromLogger(int &$closes): Context {
		$context = $this->context(function ($type) use (&$context, &$closes) {
			if ($type === 'Close' && ++$closes === 1) {
				$context->track('audit');
				$context->close();
			}
		});
		return $context;
	}

	public function testNestedCloseDrainsTheCloseLoggersGoalOnce(): void {
		$closes = 0;
		$context = $this->contextClosingFromLogger($closes);
		$context->track('first');
		$context->close();
		self::assertSame([['first'], ['audit']], $this->requests);
		self::assertSame(1, $closes);
		self::assertSame(0, $context->pending());
		self::assertTrue($context->isClosed());
	}

	public function testFailedNestedCloseRetriesOnlyTheGoalWithoutRepeatingClose(): void {
		$closes = 0;
		$context = $this->contextClosingFromLogger($closes);
		$this->statuses = [200, 401, 200];
		$context->track('first');
		try {
			$context->close();
			self::fail('Expected the audit publish to fail');
		} catch (HttpClientError $error) {
			self::assertFalse($context->isClosed());
			self::assertSame(1, $context->pending());
		}
		$context->close();
		self::assertSame([['first'], ['audit'], ['audit']], $this->requests);
		self::assertSame(1, $closes);
		self::assertSame(0, $context->pending());
		self::assertTrue($context->isClosed());
	}

	public function testCloseLoggerDrainStopsIfPublishKeepsAddingWork(): void {
		$closes = 0;
		$context = $this->context(function ($type) use (&$context, &$closes) {
			if ($type === 'Close') {
				++$closes;
				$context->track('audit');
				$context->close();
			} elseif ($type === 'Publish' && count($this->requests) < 5) {
				$context->track('late');
				$context->close();
			}
		});
		$context->close();
		self::assertFalse($context->isClosed());
		self::assertSame([['audit']], $this->requests);
		self::assertSame(1, $context->pending());
		$context->publish();
		self::assertSame(1, $closes);
		self::assertFalse($context->isClosed());
		self::assertSame(1, $context->pending());
		$context->publish();
		self::assertSame(1, $closes);
		self::assertTrue($context->isClosed());
		self::assertSame(0, $context->pending());
	}

	public function testDeferredCloseIsConsumedBeforeTheCloseLoggerPublishes(): void {
		$closes = 0;
		$context = $this->context(function ($type) use (&$context, &$closes) {
			if ($type === 'Publish') {
				$context->close();
			}
			if ($type === 'Close' && ++$closes <= 3) {
				$context->publish();
			}
		});
		$context->track('first');
		$context->publish();
		self::assertSame(1, $closes);
		self::assertSame([['first']], $this->requests);
		self::assertTrue($context->isClosed());
	}

	public function testDeferredCloseRetriesAfterTheCloseLoggerThrows(): void {
		$closes = 0;
		$context = $this->context(function ($type) use (&$context, &$closes) {
			if ($type === 'Publish') {
				$context->close();
			}
			if ($type === 'Close' && ++$closes === 1) {
				throw new \RuntimeException('logger failed');
			}
		});
		$context->track('first');
		$context->publish();
		self::assertFalse($context->isClosed());
		$context->publish();
		self::assertSame(2, $closes);
		self::assertSame([['first']], $this->requests);
		self::assertTrue($context->isClosed());
	}

	public function testDeferredCloseLoggerCannotThrowThroughPublish(): void {
		$context = $this->context(function ($type) use (&$context) {
			if ($type === 'Publish') {
				$context->close();
			}
			if ($type === 'Close') {
				throw new \RuntimeException('logger failed');
			}
		});
		$context->track('first');
		$context->publish();
		self::assertFalse($context->isClosed());
		self::assertSame(0, $context->pending());
		$this->expectException(\RuntimeException::class);
		$context->close();
	}

	public function testCloseDrainsAGoalAddedByTheLogger(): void {
		$context = $this->context(function ($type) use (&$context) {
			if ($type === 'Publish' && count($this->requests) === 1) {
				$context->track('audit');
			}
		});
		$context->track('first');
		$context->close();
		self::assertSame([['first'], ['audit']], $this->requests);
		self::assertSame(0, $context->pending());
		self::assertTrue($context->isClosed());
	}

	public function testLoggerMayPublishAndReadOnClose(): void {
		$published = 0;
		$context = $this->context(function ($type) use (&$context, &$published) {
			if ($type === 'Publish' && ++$published === 1) {
				$context->track('audit');
				$context->publish();
			}
			if ($type === 'Close') {
				$context->getTreatment('missing');
			}
		});
		$context->track('first');
		$context->publish();
		self::assertSame([['first'], ['audit']], $this->requests);
		self::assertSame(2, $published);
		$context->close();
		self::assertTrue($context->isClosed());
	}
}
