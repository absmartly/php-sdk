<?php

namespace ABSmartly\SDK\Tests\Context;

use ABSmartly\SDK\Client\Client;
use ABSmartly\SDK\Client\ClientConfig;
use ABSmartly\SDK\Config;
use ABSmartly\SDK\Context\Context;
use ABSmartly\SDK\Context\ContextConfig;
use ABSmartly\SDK\Context\ContextData;
use ABSmartly\SDK\Exception\HttpClientError;
use ABSmartly\SDK\Http\HttpClientInterface;
use ABSmartly\SDK\Http\Response;
use ABSmartly\SDK\SDK;
use PHPUnit\Framework\TestCase;

class PublishBatchesTest extends TestCase {
	private array $requests = [];
	private array $sizes = [];
	private array $statuses = [];
	private $onSend;

	private function context(): Context {
		$http = $this->createMock(HttpClientInterface::class);
		$http->method('put')->willReturnCallback(function ($url, $query, $headers, $body) {
			$this->sizes[] = strlen($body);
			$this->requests[] = array_column(json_decode($body, true, 512, JSON_THROW_ON_ERROR)['goals'], 'name');
			if ($this->onSend) {
				($this->onSend)();
			}
			$response = new Response();
			$response->status = array_shift($this->statuses) ?? 200;
			$response->content = 'response mentioning 413';
			return $response;
		});
		$client = new Client(new ClientConfig('https://example.com', 'key', 'app', 'env'), $http);
		$config = (new ContextConfig())->setUnits(['user' => '1', 'session' => '2']);
		return (new SDK(new Config($client)))->createContextWithData($config, new ContextData());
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

	public function testOversizedGoalStaysPendingAndDoesNotBlockLaterGoals(): void {
		$context = $this->context();
		$context->track('huge', (object) ['payload' => str_repeat('x', 10 * 1024 * 1024)]);
		$context->track('next');
		try {
			$context->close();
			self::fail('Expected a size rejection');
		} catch (HttpClientError $error) {
			self::assertFalse($context->isClosed());
		}
		self::assertSame(1, $context->pending());
		self::assertSame([['next']], $this->requests);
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
			$context->publish();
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
		self::assertSame([['a', 'c', 'd', 'e'], ['a', 'c'], ['a'], ['c']], array_slice($this->requests, 3));
		self::assertSame(4, $context->pending());
	}
}
