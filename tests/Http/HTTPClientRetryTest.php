<?php

namespace ABSmartly\SDK\Tests\Http;

use ABSmartly\SDK\Http\HTTPClient;
use PHPUnit\Framework\TestCase;

/**
 * Drives HTTPClient's retry loop with a fake clock and a scripted transport, so no network or real sleeping is involved.
 */
class FakeClockHTTPClient extends HTTPClient {
	public float $now = 0.0;
	/** @var array<int, array{0: int, 1: bool}> Per attempt: [elapsed ms, retryable] */
	public array $script = [];
	public array $attemptTimeouts = [];
	public array $connectTimeouts = [];
	public array $sleeps = [];

	protected function transfer(int $timeoutMs) {
		$this->attemptTimeouts[] = $timeoutMs;
		$this->connectTimeouts[] = $this->timeout;
		[$elapsed] = $this->script[count($this->attemptTimeouts) - 1];
		$this->now += $elapsed;
		return 'body';
	}

	protected function isRetryable(): bool {
		return $this->script[count($this->attemptTimeouts) - 1][1];
	}

	protected function nowMs(): float {
		return $this->now;
	}

	protected function sleepMs(int $milliseconds): void {
		$this->sleeps[] = $milliseconds;
		$this->now += $milliseconds;
	}

	public function run(string $method = 'get'): void {
		// transfer() is faked, so no request leaves the process; get()/put()/post() only set up a real, never-executed
		// cURL handle.
		$this->$method('https://demo.absmartly.io/v1/context');
	}
}

class HTTPClientRetryTest extends TestCase {
	private function client(int $totalTimeout, int $retries, array $script): FakeClockHTTPClient {
		$client = new FakeClockHTTPClient();
		$client->timeout = 3000;
		$client->totalTimeout = $totalTimeout;
		$client->retries = $retries;
		$client->script = $script;
		return $client;
	}

	public function testConnectTimeoutStaysConstantAcrossAttempts(): void {
		$client = $this->client(60000, 2, array_fill(0, 3, [0, true]));
		$client->timeout = 1234;
		$client->run('get');

		// $timeout is the connect timeout: it is applied unchanged on every attempt.
		self::assertSame([1234, 1234, 1234], $client->connectTimeouts);
	}

	public function testWithoutATotalBudgetAGetIsSentOnceAsInV103(): void {
		$client = $this->client(0, 5, array_fill(0, 6, [0, true]));
		$client->run('get');

		// No total budget: cURL gets no overall timeout (0) and nothing is retried, so a synchronous createContext
		// against an unreachable collector costs one connect timeout, as in v1.0.3.
		self::assertSame([0], $client->attemptTimeouts);
		self::assertSame([], $client->sleeps);
	}

	public function testTotalTimeoutBoundsTheWholeRetrySequence(): void {
		$client = $this->client(3000, 5, array_merge([[3000, true]], array_fill(0, 5, [0, true])));
		$client->run();

		self::assertSame([3000], $client->attemptTimeouts);
		self::assertSame([], $client->sleeps);
		self::assertLessThanOrEqual(3000, $client->now);
	}

	public function testEachRetryOnlyGetsTheRemainingTime(): void {
		$client = $this->client(1000, 5, [[200, true], [300, true], [0, false]]);
		$client->run();

		// 1000 - 200 - 50ms back-off = 750; 750 - 300 - 100ms back-off = 350.
		self::assertSame([1000, 750, 350], $client->attemptTimeouts);
		self::assertSame([50, 100], $client->sleeps);
	}

	public function testNoRetryStartsWhenTheBackOffWouldPassTheDeadline(): void {
		$client = $this->client(1000, 5, [[960, true], [0, false]]);
		$client->run();

		self::assertSame([1000], $client->attemptTimeouts);
		self::assertSame([], $client->sleeps);
	}

	public function testNoRetryStartsWhenTheBackOffSleepOverrunsTheDeadline(): void {
		$client = new class extends FakeClockHTTPClient {
			protected function sleepMs(int $milliseconds): void {
				// The sleep overruns: it returns after the deadline even though the budget covered the back-off.
				$this->sleeps[] = $milliseconds;
				$this->now += 1000;
			}
		};
		$client->timeout = 3000;
		$client->totalTimeout = 1000;
		$client->retries = 5;
		$client->script = [[100, true], [0, false]];
		$client->run();

		self::assertSame([1000], $client->attemptTimeouts);
		self::assertSame([50], $client->sleeps);
	}

	public function testRetryLimitStillApplies(): void {
		$client = $this->client(60000, 2, array_fill(0, 5, [0, true]));
		$client->run();

		self::assertCount(3, $client->attemptTimeouts);
		self::assertSame([50, 100], $client->sleeps);
	}

	public function testZeroRetriesSendsOnce(): void {
		$client = $this->client(3000, 0, [[0, true], [0, true]]);
		$client->run();

		self::assertCount(1, $client->attemptTimeouts);
	}

	public function testBackOffIsCappedForLargeRetryCounts(): void {
		$client = $this->client(PHP_INT_MAX >> 12, 70, array_fill(0, 71, [0, true]));
		$client->run();

		self::assertCount(71, $client->attemptTimeouts);
		self::assertSame(1000, max($client->sleeps));
		self::assertSame(1000, end($client->sleeps));
	}

	public function testGetRetriesRetryableFailures(): void {
		$client = $this->client(60000, 5, [[0, true], [0, true], [0, false]]);
		$client->run('get');

		self::assertCount(3, $client->attemptTimeouts);
		self::assertSame([50, 100], $client->sleeps);
	}

	public function testPutIsNeverRetried(): void {
		$client = $this->client(60000, 5, array_fill(0, 6, [0, true]));
		$client->run('put');

		self::assertCount(1, $client->attemptTimeouts);
		self::assertSame([], $client->sleeps);
	}

	public function testPostIsNeverRetried(): void {
		$client = $this->client(60000, 5, array_fill(0, 6, [0, true]));
		$client->run('post');

		self::assertCount(1, $client->attemptTimeouts);
		self::assertSame([], $client->sleeps);
	}

	/** @dataProvider headerLines */
	public function testContentEncodingIsReadFromTheFinalResponsesHeaderLines(array $lines, string $expected): void {
		$read = new \ReflectionMethod(HTTPClient::class, 'contentEncodingAfter');
		if (PHP_VERSION_ID < 80100) {
			$read->setAccessible(true);
		}
		$contentEncoding = '';
		foreach ($lines as $line) {
			$contentEncoding = $read->invoke(null, $contentEncoding, "$line\r\n");
		}
		self::assertSame($expected, $contentEncoding);
	}

	public static function headerLines(): array {
		return [
			'HTTP/1.1' => [['HTTP/1.1 200 OK', 'Content-Encoding: gzip', ''], 'gzip'],
			'HTTP/2 lower case' => [['HTTP/2 200', 'content-encoding: gzip', ''], 'gzip'],
			'two lines' => [['HTTP/1.1 200 OK', 'Content-Encoding: gzip', 'CONTENT-ENCODING:  br ', ''], 'gzip, br'],
			'none' => [['HTTP/1.1 200 OK', 'Content-Type: application/json', ''], ''],
			'retried over HTTP/2' => [['HTTP/2 503', 'content-encoding: gzip', '', 'HTTP/2 200', ''], ''],
			'after a 100 Continue' => [['HTTP/1.1 100 Continue', 'Content-Encoding: br', '', 'HTTP/1.1 200 OK', 'Content-Encoding: gzip', ''], 'gzip'],
			'not a Content-Encoding' => [['HTTP/1.1 200 OK', 'X-Content-Encoding: br', ''], ''],
			'no space after the colon' => [['HTTP/1.1 200 OK', 'Content-Encoding:gzip', ''], 'gzip'],
			'a longer header name' => [['HTTP/1.1 200 OK', 'Content-Encoding-Extra: br', ''], ''],
		];
	}
}
