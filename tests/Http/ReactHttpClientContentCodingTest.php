<?php

namespace ABSmartly\SDK\Tests\Http;

use ABSmartly\SDK\Exception\HttpClientError;
use ABSmartly\SDK\Http\ContentCoding;
use ABSmartly\SDK\Http\ReactHttpClient;
use PHPUnit\Framework\TestCase;
use React\Http\Browser;
use React\Http\Message\Response as ReactResponse;

use function React\Promise\resolve;

class ReactHttpClientContentCodingTest extends TestCase {
	private const BODY = '{"experiments":[]}';

	/** A Browser whose $method answers $response once and records the headers it was given. */
	private function browser(string $method, ReactResponse $response, ?array &$sentHeaders): Browser {
		$browser = $this->createMock(Browser::class);
		$browser->method('withTimeout')->willReturnSelf();
		$browser->expects(self::once())->method($method)
			->willReturnCallback(function(string $url, array $headers) use ($response, &$sentHeaders) {
				$sentHeaders = $headers;
				return resolve($response);
			});
		return $browser;
	}

	public function testGetAdvertisesTheCodingsThisPhpDecodes(): void {
		$client = new ReactHttpClient($this->browser('get', new ReactResponse(200, [], self::BODY), $headers));
		$client->get('http://x', [], ['X-Agent' => 'a']);

		self::assertSame(['X-Agent' => 'a', 'Accept-Encoding' => ContentCoding::acceptEncoding(ContentCoding::supported())], $headers);
		self::assertStringContainsString('gzip', $headers['Accept-Encoding']);
	}

	public function testGetDecodesAGzipResponse(): void {
		$client = new ReactHttpClient($this->browser('get', new ReactResponse(200, ['Content-Encoding' => 'gzip'], gzencode(self::BODY)), $headers));

		self::assertSame(self::BODY, $client->get('http://x')->content);
	}

	public function testGetDecodesABrotliResponse(): void {
		if (!function_exists('brotli_compress')) {
			self::markTestSkipped('ext-brotli is not loaded');
		}
		$client = new ReactHttpClient($this->browser('get', new ReactResponse(200, ['Content-Encoding' => 'br'], brotli_compress(self::BODY)), $headers));

		self::assertSame(self::BODY, $client->get('http://x')->content);
		self::assertSame('br, gzip', $headers['Accept-Encoding']);
	}

	public function testGetKeepsAResponseWithoutContentEncoding(): void {
		$client = new ReactHttpClient($this->browser('get', new ReactResponse(200, [], self::BODY), $headers));

		self::assertSame(self::BODY, $client->get('http://x')->content);
	}

	public function testGetRejectsAGzipResponseThatDoesNotDecode(): void {
		$client = new ReactHttpClient($this->browser('get', new ReactResponse(200, ['Content-Encoding' => 'gzip'], self::BODY), $headers));

		$this->expectException(HttpClientError::class);
		$this->expectExceptionMessage('HTTP Client failed to decode the gzip response body');
		$client->get('http://x');
	}

	public function testGetReportsAnErrorResponseThatDoesNotDecodeAsAnHttpError(): void {
		$client = new ReactHttpClient($this->browser('get', new ReactResponse(503, ['Content-Encoding' => 'gzip'], 'down'), $headers));

		$this->expectException(HttpClientError::class);
		$this->expectExceptionMessage('HTTP Client returned an HTTP error 503: Response Body: down');
		$client->retries = 0;
		$client->get('http://x');
	}

	public function testGetDecodesAGzipErrorBody(): void {
		$client = new ReactHttpClient($this->browser('get', new ReactResponse(404, ['Content-Encoding' => 'gzip'], gzencode('not found')), $headers));

		$this->expectException(HttpClientError::class);
		$this->expectExceptionMessage('HTTP Client returned an HTTP error 404: Response Body: not found');
		$client->get('http://x');
	}

	public function testACallersOwnAcceptEncodingIsSentAsIsAndItsResponseLeftUndecoded(): void {
		$gzip = gzencode(self::BODY);
		$client = new ReactHttpClient($this->browser('get', new ReactResponse(200, ['Content-Encoding' => 'gzip'], $gzip), $headers));

		self::assertSame($gzip, $client->get('http://x', [], ['accept-encoding' => 'gzip'])->content);
		self::assertSame(['accept-encoding' => 'gzip'], $headers);
	}

	public function testPutAndPostAdvertiseNoCodingAndAreNotDecoded(): void {
		$gzip = gzencode('{}');
		foreach (['put', 'post'] as $method) {
			$client = new ReactHttpClient($this->browser($method, new ReactResponse(200, ['Content-Encoding' => 'gzip'], $gzip), $headers));

			self::assertSame($gzip, $client->$method('http://x', [], ['X-Agent' => 'a'], '{}')->content);
			self::assertSame(['X-Agent' => 'a'], $headers);
		}
	}
}
