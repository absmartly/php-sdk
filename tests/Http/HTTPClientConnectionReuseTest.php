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
	 * Decoding off after on (a PUT, a POST, a GET with the caller's own Accept-Encoding) sends no added
	 * Accept-Encoding, returns the body as served, and keeps using the same connection.
	 */
	public function testTurningDecodingOffKeepsTheConnectionAndSendsNoAcceptEncoding(): void {
		$client = new PlainHttpHTTPClient();

		$first = $client->get($this->url)->content;
		[$connection, $advertised] = explode(' ', $first, 2);
		self::assertStringContainsString('gzip', $advertised);

		self::assertSame("$connection -", $client->put($this->url, [], [], '{}')->content);
		self::assertSame("$connection -", $client->post($this->url, [], [], '{}')->content);
		$raw = $client->get($this->url, [], ['Accept-Encoding' => 'gzip'])->content;
		self::assertSame("\x1f\x8b", substr($raw, 0, 2));
		self::assertSame("$connection gzip", gzdecode($raw));
		self::assertSame($first, $client->get($this->url)->content);
	}
}
