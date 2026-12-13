<?php

namespace ABSmartly\SDK\Tests\Http;

use PHPUnit\Framework\TestCase;

class HTTPClientConnectionReuseTest extends TestCase {
	/** @var resource|null */
	private $process;
	private array $pipes = [];
	private string $url;

	protected function setUp(): void {
		$portFile = tempnam(sys_get_temp_dir(), 'absmartly_port_');
		file_put_contents($portFile, '');
		$this->process = proc_open([PHP_BINARY, __DIR__ . '/keep_alive_server.php', $portFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $this->pipes);
		self::assertIsResource($this->process);
		$deadline = microtime(true) + 15.0;
		while (($port = (string) file_get_contents($portFile)) === '' && microtime(true) < $deadline) {
			usleep(20000);
		}
		unlink($portFile);
		self::assertNotSame('', $port, 'keep-alive server did not start');
		$this->url = "http://127.0.0.1:$port/context";
	}

	protected function tearDown(): void {
		foreach ($this->pipes as $pipe) {
			fclose($pipe);
		}
		proc_terminate($this->process);
		proc_close($this->process);
	}

	/**
	 * Each request that does not decode (a PUT, a POST, a GET with the caller's own Accept-Encoding) follows a
	 * decoding GET directly, adds no Accept-Encoding, returns the body as served, and keeps using the connection.
	 */
	public function testEveryRequestAfterADecodingGetKeepsTheConnection(): void {
		$client = new PlainHttpHTTPClient();
		[$connection, $advertised] = explode(' ', $client->get($this->url)->content, 2);
		self::assertStringContainsString('gzip', $advertised);

		$requests = [
			'PUT' => fn() => $client->put($this->url, [], [], '{}')->content,
			'POST' => fn() => $client->post($this->url, [], [], '{}')->content,
			'GET with its own Accept-Encoding' => fn() => gzdecode($client->get($this->url, [], ['Accept-Encoding' => 'gzip'])->content),
		];
		foreach ($requests as $name => $request) {
			self::assertSame("$connection $advertised", $client->get($this->url)->content, "decoding GET before the $name");
			$expected = $name === 'GET with its own Accept-Encoding' ? "$connection gzip" : "$connection -";
			self::assertSame($expected, $request(), $name);
		}
		self::assertSame("$connection $advertised", $client->get($this->url)->content);
	}
}
