<?php

namespace ABSmartly\SDK\Tests\Http;

use ABSmartly\SDK\SDK;
use ABSmartly\SDK\Client\Client;
use ABSmartly\SDK\Client\ClientConfig;
use ABSmartly\SDK\Config;
use ABSmartly\SDK\Context\ContextConfig;
use ABSmartly\SDK\Exception\HttpClientError;
use ABSmartly\SDK\Http\HTTPClient;
use ABSmartly\SDK\Http\HttpClientInterface;
use ABSmartly\SDK\Http\ReactHttpClient;
use PHPUnit\Framework\TestCase;

/**
 * ReactHttpClient supports the loopback HTTP server; curl HTTPClient requires HTTPS.
 */
class LocalServerIntegrationTest extends TestCase {
	/** @var resource|null */
	private $serverProcess;
	private array $pipes = [];
	private string $logFile;
	/** The GET /context body; left empty, the router serves no experiments. */
	private string $contextFile;
	private int $port;

	private function findFreePort(): int {
		$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
		self::assertIsResource($sock, "failed to allocate port: $errstr");
		$name = stream_socket_get_name($sock, false);
		$port = (int) substr($name, strrpos($name, ':') + 1);
		fclose($sock);
		return $port;
	}

	protected function setUp(): void {
		$this->logFile = tempnam(sys_get_temp_dir(), 'absmartly_reqs_');
		file_put_contents($this->logFile, '');
		$this->contextFile = tempnam(sys_get_temp_dir(), 'absmartly_context_');
		file_put_contents($this->contextFile, '');

		$router = __DIR__ . '/local_server_router.php';
		$this->port = $this->findFreePort();

		$descriptors = [
			0 => ['pipe', 'r'],
			1 => ['pipe', 'w'],
			2 => ['pipe', 'w'],
		];

		// Array form avoids a cmd.exe wrapper on Windows; getenv() (not $_ENV, often
		// empty) keeps SystemRoot etc., without which the server can't open sockets.
		$cmd = [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", $router];
		$env = ['ABSMARTLY_TEST_LOG' => $this->logFile, 'ABSMARTLY_TEST_CONTEXT' => $this->contextFile] + getenv();
		$this->serverProcess = proc_open($cmd, $descriptors, $this->pipes, null, $env);
		self::assertIsResource($this->serverProcess, 'failed to start PHP built-in server');

		$deadline = microtime(true) + 15.0;
		while (microtime(true) < $deadline) {
			$conn = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $errno, $errstr, 0.2);
			if (is_resource($conn)) {
				fclose($conn);
				return;
			}
			usleep(50000);
		}
		self::fail('local server did not become ready');
	}

	protected function tearDown(): void {
		foreach ($this->pipes as $pipe) {
			if (is_resource($pipe)) {
				fclose($pipe);
			}
		}
		if (is_resource($this->serverProcess)) {
			proc_terminate($this->serverProcess);
			proc_close($this->serverProcess);
		}
		if (isset($this->logFile) && is_file($this->logFile)) {
			unlink($this->logFile);
		}
		if (isset($this->contextFile) && is_file($this->contextFile)) {
			unlink($this->contextFile);
		}
	}

	private function recordedRequests(): array {
		$lines = array_filter(explode("\n", (string) file_get_contents($this->logFile)));
		return array_map(static fn($l) => json_decode($l, true, 512, JSON_THROW_ON_ERROR), $lines);
	}

	public function testBothTransportsSplitAnHtml413(): void {
		foreach ([new PlainHttpHTTPClient(), new ReactHttpClient(), new ReactHttpClient((new \React\Http\Browser())->withRejectErrorResponse(false))] as $transport) {
			file_put_contents($this->logFile, '');
			$config = new ClientConfig("http://127.0.0.1:{$this->port}", 'key', 'size-test', 'dev');
			$sdk = new SDK(new Config(new Client($config, $transport)));
			$context = $sdk->createContext((new ContextConfig())->setUnit('user_id', '123'));
			$context->track('a');
			$context->track('b');
			$context->publish();
			$requests = array_slice($this->recordedRequests(), 1);
			self::assertSame([['a', 'b'], ['a'], ['b']], array_map(static function ($request) {
				return array_column(json_decode($request['body'])->goals, 'name');
			}, $requests));
			self::assertSame(0, $context->pending());
		}
	}

	public function testRealGetAndPutContext(): void {
		$endpoint = "http://127.0.0.1:{$this->port}";

		$clientConfig = new ClientConfig($endpoint, 'test-api-key', 'website', 'dev');
		$client = new Client($clientConfig, new ReactHttpClient());
		$sdk = new SDK(new Config($client));

		$contextConfig = new ContextConfig();
		$contextConfig->setUnit('user_id', '123456789');

		$context = $sdk->createContext($contextConfig);
		self::assertTrue($context->isReady());

		$requests = $this->recordedRequests();
		$get = null;
		foreach ($requests as $r) {
			if ($r['method'] === 'GET') {
				$get = $r;
				break;
			}
		}
		self::assertNotNull($get, 'expected a GET /context');
		self::assertSame('/context', $get['path']);
		self::assertSame('website', $get['query']['application'] ?? null);
		self::assertSame('dev', $get['query']['environment'] ?? null);

		$context->trackWithProperties('payment', (object) ['value' => 99]);
		$context->publish();

		$requests = $this->recordedRequests();
		$put = null;
		foreach ($requests as $r) {
			if ($r['method'] === 'PUT') {
				$put = $r;
				break;
			}
		}
		self::assertNotNull($put, 'expected a PUT /context');
		self::assertSame('/context', $put['path']);

		$h = $put['headers'];
		self::assertSame('test-api-key', $h['x-api-key'] ?? null);
		self::assertSame('website', $h['x-application'] ?? null);
		self::assertSame('dev', $h['x-environment'] ?? null);
		self::assertSame('0', $h['x-application-version'] ?? null);
		self::assertNotEmpty($h['x-agent'] ?? null);
		self::assertStringContainsString('application/json', $h['content-type'] ?? '');

		$body = json_decode($put['body'], true, 512, JSON_THROW_ON_ERROR);
		self::assertArrayHasKey('hashed', $body);
		self::assertIsArray($body['units']);
		self::assertNotEmpty($body['units']);
		self::assertArrayHasKey('type', $body['units'][0]);
		self::assertArrayHasKey('uid', $body['units'][0]);
		self::assertArrayHasKey('publishedAt', $body);
		self::assertIsInt($body['publishedAt']);
		self::assertArrayHasKey('goals', $body);
		self::assertNotEmpty($body['goals']);
		self::assertSame('payment', $body['goals'][0]['name']);

		$sdk->close();
	}

	public function testSwitchbackPublishesOriginalUnitsBeforeCurrentUnits(): void {
		$data = json_decode(file_get_contents(__DIR__ . '/../Fixtures/json/switchback_context.json'), false, 512, JSON_THROW_ON_ERROR);
		$data->experiments[0]->switchbackStartAt = 0;
		file_put_contents($this->contextFile, json_encode($data, JSON_THROW_ON_ERROR));
		$clientConfig = new ClientConfig("http://127.0.0.1:{$this->port}", 'test-api-key', 'website', 'dev');
		$sdk = new SDK(new Config(new Client($clientConfig, new ReactHttpClient())));

		$contextConfig = new ContextConfig();
		$contextConfig->setUnit('store_id', 'store-1');

		$context = $sdk->createContext($contextConfig);
		self::assertTrue($context->isReady());
		$context->setAttributeValue('store', ['key' => 'porto']);
		$context->getTreatment('exp_test_switchback');
		$context->setUnit('device_id', 'device-1');
		$context->trackWithProperties('payment');
		$context->publish();

		$puts = array_values(array_filter($this->recordedRequests(), static fn($r) => $r['method'] === 'PUT'));
		self::assertCount(2, $puts);
		$early = json_decode($puts[0]['body'], true, 512, JSON_THROW_ON_ERROR);
		$later = json_decode($puts[1]['body'], true, 512, JSON_THROW_ON_ERROR);
		$store = ['type' => 'store_id', 'uid' => \ABSmartly\SDK\Utils::hashUnit('store-1')];
		$device = ['type' => 'device_id', 'uid' => \ABSmartly\SDK\Utils::hashUnit('device-1')];
		self::assertSame([$store], $early['units']);
		self::assertSame(['exp_test_switchback'], array_column($early['exposures'] ?? [], 'name'));
		self::assertSame('store_id', $early['exposures'][0]['unit']);
		self::assertEmpty($early['goals'] ?? []);
		self::assertSame([$store, $device], $later['units']);
		self::assertSame(['payment'], array_column($later['goals'] ?? [], 'name'));
		self::assertEmpty($later['exposures'] ?? []);

		$sdk->close();
	}

	// A held-out unit reads control and the collector receives the holdout's exposure in place of the experiment's.
	public function testRealGetAndPutContextPublishesTheHoldoutExposureOfAHeldOutUnit(): void {
		file_put_contents($this->contextFile, (string) file_get_contents(__DIR__ . '/../Fixtures/json/holdouts_context.json'));
		$clientConfig = new ClientConfig("http://127.0.0.1:{$this->port}", 'test-api-key', 'website', 'dev');
		$sdk = new SDK(new Config(new Client($clientConfig, new ReactHttpClient())));

		$contextConfig = new ContextConfig();
		$contextConfig->setUnit('session_id', 'e791e240fcd3df7d238cfc285f475e8152fcc0ec');
		$context = $sdk->createContext($contextConfig);
		self::assertTrue($context->isReady());

		self::assertSame(0, $context->getTreatment('exp_test_holdout'));
		$context->publish();

		$puts = array_values(array_filter($this->recordedRequests(), static fn($r) => $r['method'] === 'PUT'));
		self::assertCount(1, $puts, 'expected one PUT /context');
		$body = json_decode($puts[0]['body'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame([[11, 'holdout_a', 'session_id', 0]], array_map(
			static fn($e) => [$e['id'], $e['name'], $e['unit'], $e['variant']], $body['exposures'] ?? []));

		$sdk->close();
	}

	private function contextOverHttp(HttpClientInterface $httpClient): array {
		file_put_contents($this->contextFile, (string) file_get_contents(__DIR__ . '/../Fixtures/json/context.json'));
		$clientConfig = new ClientConfig("http://127.0.0.1:{$this->port}", 'test-api-key', 'website', 'dev');
		$sdk = new SDK(new Config(new Client($clientConfig, $httpClient)));

		$contextConfig = new ContextConfig();
		$contextConfig->setUnit('session_id', 'e791e240fcd3df7d238cfc285f475e8152fcc0ec');
		$context = $sdk->createContext($contextConfig);
		self::assertTrue($context->isReady());
		self::assertSame(1, $context->getTreatment('exp_test_ab'));
		// The refresh is served different data, so only a decoded refresh body can change the experiments.
		file_put_contents($this->contextFile, (string) file_get_contents(__DIR__ . '/../Fixtures/json/refreshed_no_exp_test_abc.json'));
		$context->refresh();
		self::assertFalse($context->isFailed());
		self::assertSame(['exp_test_ab', 'exp_test_not_eligible', 'exp_test_fullon', 'exp_test_new'], $context->getExperiments());
		$context->publish();
		$sdk->close();

		$gets = array_values(array_filter($this->recordedRequests(), static fn($r) => $r['method'] === 'GET'));
		$puts = array_values(array_filter($this->recordedRequests(), static fn($r) => $r['method'] === 'PUT'));
		self::assertCount(2, $gets, 'expected the create and the refresh GET /context');
		self::assertCount(1, $puts, 'expected one PUT /context');
		return [$gets, $puts[0]];
	}

	/** The context GET (create and refresh) advertises gzip, gets a gzip body and decodes it; the PUT advertises none. */
	public function testReactHttpClientFetchesTheContextCompressed(): void {
		[$gets, $put] = $this->contextOverHttp(new ReactHttpClient());

		$expected = function_exists('brotli_uncompress') ? 'br, gzip' : 'gzip';
		self::assertSame([$expected, $expected], array_map(static fn($r) => $r['headers']['accept-encoding'] ?? null, $gets));
		self::assertArrayNotHasKey('accept-encoding', $put['headers']);
	}

	public function testCurlHTTPClientFetchesTheContextCompressed(): void {
		[$gets, $put] = $this->contextOverHttp(new PlainHttpHTTPClient());

		$expected = function_exists('brotli_uncompress') ? 'br, gzip' : 'gzip';
		self::assertSame([$expected, $expected], array_map(static fn($r) => $r['headers']['accept-encoding'] ?? null, $gets));
		self::assertArrayNotHasKey('accept-encoding', $put['headers']);
	}

	/** The cURL handle HTTPClient holds, read so a test can tell whether it was replaced. */
	private static function curlHandle(HTTPClient $client) {
		$handle = new \ReflectionProperty(HTTPClient::class, 'curlHandle');
		if (PHP_VERSION_ID < 80100) {
			$handle->setAccessible(true);
		}
		return $handle->getValue($client);
	}

	/** A PUT after a decoding GET keeps the handle, and so its open connections. */
	public function testCurlHTTPClientKeepsItsHandleBetweenAGetAndAPut(): void {
		$client = new PlainHttpHTTPClient();
		$url = "http://127.0.0.1:{$this->port}/context";

		$client->get($url);
		$handle = self::curlHandle($client);
		$client->put($url, [], [], '{}');
		self::assertSame($handle, self::curlHandle($client));
		self::assertSame('{"experiments":[]}', $client->get($url)->content);
		self::assertSame($handle, self::curlHandle($client));

		$encodings = array_map(static fn($r) => $r['headers']['accept-encoding'] ?? null, $this->recordedRequests());
		self::assertNotNull($encodings[0]);
		self::assertSame([$encodings[0], null, $encodings[0]], $encodings);
	}

	/** A GET with the caller's own Accept-Encoding is sent with it, and its body is returned as served. */
	public function testCurlHTTPClientLeavesACallersOwnAcceptEncodingAlone(): void {
		$client = new PlainHttpHTTPClient();
		$content = $client->get("http://127.0.0.1:{$this->port}/context", [], ['Accept-Encoding' => 'gzip'])->content;

		self::assertSame("\x1f\x8b", substr($content, 0, 2));
		self::assertSame('{"experiments":[]}', gzdecode($content));
		self::assertSame('gzip', $this->recordedRequests()[0]['headers']['accept-encoding'] ?? null);
	}

	/** After a decoding GET, a GET with the caller's own Accept-Encoding gets the body as served, on every runtime. */
	public function testCurlHTTPClientStopsDecodingForACallersOwnAcceptEncodingAfterADecodingGet(): void {
		$client = new PlainHttpHTTPClient();
		$url = "http://127.0.0.1:{$this->port}/context";

		self::assertSame('{"experiments":[]}', $client->get($url)->content);
		$content = $client->get($url, [], ['Accept-Encoding' => 'gzip'])->content;
		self::assertSame("\x1f\x8b", substr($content, 0, 2));
		self::assertSame('gzip', $this->recordedRequests()[1]['headers']['accept-encoding'] ?? null);
	}

	/** A PUT after a decoding GET still refuses plain HTTP. */
	public function testCurlHTTPClientStillRefusesPlainHttpForAPutAfterAGet(): void {
		$client = new HTTPClient();
		$url = "http://127.0.0.1:{$this->port}/context";
		try {
			$client->get($url);
		} catch (HttpClientError $e) {
		}
		try {
			$client->put($url, [], [], '{}');
			self::fail('a PUT over plain HTTP must be refused');
		} catch (HttpClientError $e) {
			self::assertStringContainsString('HTTP Client returned error 1:', $e->getMessage());
		}
		self::assertSame([], $this->recordedRequests());
	}

	/** After close(), the next GET advertises compression again. */
	public function testCurlHTTPClientAdvertisesCompressionAfterClose(): void {
		$client = new PlainHttpHTTPClient();
		$url = "http://127.0.0.1:{$this->port}/context";
		$client->get($url);
		$client->close();
		self::assertSame('{"experiments":[]}', $client->get($url)->content);

		$encodings = array_map(static fn($r) => $r['headers']['accept-encoding'] ?? null, $this->recordedRequests());
		self::assertCount(2, $encodings);
		self::assertNotNull($encodings[1]);
		self::assertSame($encodings[0], $encodings[1]);
	}

	/** An Accept-Encoding the injected Browser sends by default is kept, as a per-call one is, and nothing is decoded. */
	public function testReactHttpClientKeepsABrowserDefaultAcceptEncoding(): void {
		$browser = (new \React\Http\Browser())->withHeader('accept-encoding', 'gzip;q=1');
		$content = (new ReactHttpClient($browser))->get("http://127.0.0.1:{$this->port}/context")->content;

		self::assertSame("\x1f\x8b", substr($content, 0, 2));
		self::assertSame('{"experiments":[]}', gzdecode($content));
		self::assertSame('gzip;q=1', $this->recordedRequests()[0]['headers']['accept-encoding'] ?? null);
	}

	public function testReactHttpClientKeepsABrowserDefaultIdentity(): void {
		$browser = (new \React\Http\Browser())->withHeader('Accept-Encoding', 'identity');
		$content = (new ReactHttpClient($browser))->get("http://127.0.0.1:{$this->port}/context")->content;

		self::assertSame('{"experiments":[]}', $content);
		self::assertSame('identity', $this->recordedRequests()[0]['headers']['accept-encoding'] ?? null);
	}

	/** A gzip body of several members (RFC 1952 section 2.2) is decoded whole, not cut after the first. */
	public function testReactHttpClientDecodesAMultiMemberGzipBodyWhole(): void {
		$client = new ReactHttpClient();
		$content = $client->get("http://127.0.0.1:{$this->port}/context", [], ['X-Test-Gzip' => 'members'])->content;

		self::assertSame('{"experiments":[]}', $content);
	}

	public function testCurlHTTPClientDecodesAMultiMemberGzipBodyWhole(): void {
		$client = new PlainHttpHTTPClient();
		$content = $client->get("http://127.0.0.1:{$this->port}/context", [], ['X-Test-Gzip' => 'members'])->content;

		self::assertSame('{"experiments":[]}', $content);
	}

	/** A correctly framed response whose gzip member never ends fails; it is never returned as a partial success. */
	public function testBothClientsRejectAnIncompleteGzipBody(): void {
		foreach ([new ReactHttpClient(), new PlainHttpHTTPClient()] as $client) {
			try {
				$client->get("http://127.0.0.1:{$this->port}/context", [], ['X-Test-Gzip' => 'incomplete']);
				self::fail(get_class($client) . ' returned an incomplete gzip body');
			} catch (HttpClientError $e) {
				self::assertSame('HTTP Client failed to decode the gzip response body', $e->getMessage(), get_class($client));
			}
			$complete = $client->get("http://127.0.0.1:{$this->port}/context")->content;
			self::assertSame('{"experiments":[]}', $complete, get_class($client));
		}
	}
	/** An error response labelled gzip that does not decode keeps the released error message, with its body as received. */
	public function testCurlHTTPClientReportsAnUndecodableErrorBodyAsAnHttpError(): void {
		$this->expectException(HttpClientError::class);
		$this->expectExceptionMessage("HTTP Client returned an HTTP error 404 for URL http://127.0.0.1:{$this->port}/context: Response Body: not found");
		(new PlainHttpHTTPClient())->get("http://127.0.0.1:{$this->port}/context", [], ['X-Test-Gzip' => 'error-not-gzip']);
	}

	public function testCurlHTTPClientReportsAGzipErrorBodyDecoded(): void {
		$this->expectException(HttpClientError::class);
		$this->expectExceptionMessage("HTTP Client returned an HTTP error 500 for URL http://127.0.0.1:{$this->port}/context: Response Body: server error");
		(new PlainHttpHTTPClient())->get("http://127.0.0.1:{$this->port}/context", [], ['X-Test-Gzip' => 'error-gzip']);
	}

	/** Each attempt is decoded from its own Content-Encoding: a gzip 503 retried into a plain 200 returns the 200. */
	public function testCurlHTTPClientDecodesEachRetryFromItsOwnContentEncoding(): void {
		$client = new PlainHttpHTTPClient();
		$client->retries = 1;
		$client->totalTimeout = 10000;
		$response = $client->get("http://127.0.0.1:{$this->port}/context", [], ['X-Test-Gzip' => 'retry']);

		self::assertSame(200, $response->status);
		self::assertSame('{"experiments":[]}', $response->content);
		self::assertCount(2, $this->recordedRequests());
	}

	/** Two Content-Encoding lines are one list: both codings are undone, the last first. */
	public function testCurlHTTPClientUndoesEveryContentEncodingLine(): void {
		if (!function_exists('brotli_compress')) {
			self::markTestSkipped('ext-brotli is not loaded');
		}
		$content = (new PlainHttpHTTPClient())->get("http://127.0.0.1:{$this->port}/context", [], ['X-Test-Gzip' => 'stacked'])->content;

		self::assertSame('{"experiments":[]}', $content);
	}

	public function testCurlHTTPClientReadsALowerCaseContentEncoding(): void {
		$content = (new PlainHttpHTTPClient())->get("http://127.0.0.1:{$this->port}/context", [], ['X-Test-Gzip' => 'lowercase'])->content;

		self::assertSame('{"experiments":[]}', $content);
	}

	/** @dataProvider rejectedErrorBodies */
	public function testReactHttpClientLeavesARejectedErrorBodyReadable(string $case, string $expectedBody): void {
		$client = new ReactHttpClient();
		$client->retries = 0;
		try {
			$client->get("http://127.0.0.1:{$this->port}/context", [], ['X-Test-Gzip' => $case]);
			self::fail('expected a ResponseException');
		} catch (\React\Http\Message\ResponseException $e) {
			self::assertSame($expectedBody, $e->getResponse()->getBody()->getContents());
		}
	}

	/** The decoded replacement keeps the original exception, whose body is still readable as received. */
	public function testReactHttpClientLeavesTheOriginalOfADecodedErrorReadable(): void {
		$client = new ReactHttpClient();
		$client->retries = 0;
		try {
			$client->get("http://127.0.0.1:{$this->port}/context", [], ['X-Test-Gzip' => 'error-gzip']);
			self::fail('expected a ResponseException');
		} catch (\React\Http\Message\ResponseException $e) {
			self::assertSame(gzencode('server error'), $e->getPrevious()->getResponse()->getBody()->getContents());
		}
	}

	/** With error responses resolved rather than rejected, a 503 is still retried by its status. */
	public function testReactHttpClientRetriesAResolved503(): void {
		$client = new ReactHttpClient((new \React\Http\Browser())->withRejectErrorResponse(false));
		$client->retries = 1;
		$response = $client->get("http://127.0.0.1:{$this->port}/context", [], ['X-Test-Gzip' => 'retry']);

		self::assertSame('{"experiments":[]}', $response->content);
		self::assertCount(2, $this->recordedRequests());
	}

	/** A PUT does not decode its response, even one labelled with a coding. */
	public function testCurlHTTPClientReturnsAPutResponseAsReceived(): void {
		$content = (new PlainHttpHTTPClient())->put("http://127.0.0.1:{$this->port}/context", [], ['X-Test-Gzip' => 'put-gzip'], '{}')->content;

		self::assertSame(gzencode('{}'), $content);
	}

	public static function rejectedErrorBodies(): array {
		return [
			'not encoded' => ['error-plain', 'not found'],
			'labelled gzip but not gzip' => ['error-not-gzip', 'not found'],
			'gzip, decoded' => ['error-gzip', 'server error'],
		];
	}

	/** Retries follow the status, never text in a response body the error message quotes. */
	public function testReactHttpClientDoesNotRetryAnErrorWhoseBodyQuotesARetryableStatus(): void {
		$client = new ReactHttpClient((new \React\Http\Browser())->withRejectErrorResponse(false));
		$client->retries = 1;
		try {
			$client->get("http://127.0.0.1:{$this->port}/context", [], ['X-Test-Gzip' => 'error-quotes-503']);
			self::fail('expected an HttpClientError');
		} catch (HttpClientError $e) {
			self::assertSame('HTTP Client returned an HTTP error 404: Response Body: HTTP Client returned an HTTP error 503: upstream', $e->getMessage());
		}
		self::assertCount(1, $this->recordedRequests());
	}
}
