<?php

namespace ABSmartly\SDK\Tests\Http;

use ABSmartly\SDK\Exception\HttpClientError;
use ABSmartly\SDK\Http\ContentCoding;
use ABSmartly\SDK\Http\ReactHttpClient;
use PHPUnit\Framework\TestCase;
use React\Http\Browser;
use React\Http\Message\Response as ReactResponse;
use React\Http\Message\ResponseException;

use function React\Promise\reject;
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

	/** A Browser whose get() rejects as the default Browser does for an error status. */
	private function rejectingBrowser(ReactResponse $response): Browser {
		$browser = $this->createMock(Browser::class);
		$browser->method('withTimeout')->willReturnSelf();
		$browser->expects(self::once())->method('get')->willReturn(reject(new ResponseException($response)));
		return $browser;
	}

	public function testARejectedGzipErrorResponseIsDecodedAndKeepsItsType(): void {
		$client = new ReactHttpClient($this->rejectingBrowser(new ReactResponse(404, ['Content-Encoding' => 'gzip'], gzencode('not found'), '1.1', 'Not Found')));

		try {
			$client->get('http://x');
			self::fail('expected a ResponseException');
		} catch (ResponseException $e) {
			self::assertSame('HTTP status code 404 (Not Found)', $e->getMessage());
			self::assertSame(404, $e->getCode());
			self::assertSame('not found', (string) $e->getResponse()->getBody());
			self::assertSame('', $e->getResponse()->getHeaderLine('Content-Encoding'));
			self::assertSame('Not Found', $e->getResponse()->getReasonPhrase());
			self::assertInstanceOf(ResponseException::class, $e->getPrevious());
			self::assertSame(gzencode('not found'), (string) $e->getPrevious()->getResponse()->getBody());
		}
	}

	public function testARejectedErrorResponseThatDoesNotDecodeIsRethrownAsIs(): void {
		$error = new ResponseException(new ReactResponse(404, ['Content-Encoding' => 'gzip'], 'not gzip'));
		$browser = $this->createMock(Browser::class);
		$browser->method('withTimeout')->willReturnSelf();
		$browser->method('get')->willReturn(reject($error));

		try {
			(new ReactHttpClient($browser))->get('http://x');
			self::fail('expected a ResponseException');
		} catch (ResponseException $e) {
			self::assertSame($error, $e);
		}
	}

	public function testARejectedErrorResponseThatIsNotEncodedIsRethrownAsIs(): void {
		$error = new ResponseException(new ReactResponse(404, [], 'not found'));
		$browser = $this->createMock(Browser::class);
		$browser->method('withTimeout')->willReturnSelf();
		$browser->method('get')->willReturn(reject($error));

		try {
			(new ReactHttpClient($browser))->get('http://x');
			self::fail('expected a ResponseException');
		} catch (ResponseException $e) {
			self::assertSame($error, $e);
		}
	}

	public function testARejectedGzip503IsStillRetried(): void {
		$browser = $this->createMock(Browser::class);
		$browser->method('withTimeout')->willReturnSelf();
		$browser->expects(self::exactly(2))->method('get')->willReturnOnConsecutiveCalls(
			reject(new ResponseException(new ReactResponse(503, ['Content-Encoding' => 'gzip'], gzencode('down')))),
			resolve(new ReactResponse(200, ['Content-Encoding' => 'gzip'], gzencode(self::BODY)))
		);
		$client = new ReactHttpClient($browser);
		$client->retries = 1;

		$result = null;
		$client->getAsync('http://x')->then(function($r) use (&$result) { $result = $r; });
		\React\EventLoop\Loop::run();

		self::assertSame(self::BODY, $result->content);
	}

	/** 204 and 304 carry no body, whatever their Content-Encoding says. */
	public function testAnEmptyGzipLabelledResponseIsNotAnError(): void {
		foreach ([204, 304] as $status) {
			$client = new ReactHttpClient($this->browser('get', new ReactResponse($status, ['Content-Encoding' => 'gzip'], ''), $headers));
			$response = $client->get('http://x');

			self::assertSame($status, $response->status);
			self::assertSame('', $response->content);
		}
	}
}
