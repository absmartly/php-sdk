<?php

namespace ABSmartly\SDK\Tests\Http;

use ABSmartly\SDK\Exception\HttpClientError;
use ABSmartly\SDK\Http\ContentCoding;
use PHPUnit\Framework\TestCase;

use function brotli_compress;
use function function_exists;
use function gzencode;

class ContentCodingTest extends TestCase {
	private const BODY = '{"experiments":[]}';

	public function testSupportedListsGzipWithZlibAndBrOnlyWithTheBrotliExtension(): void {
		$expected = function_exists('brotli_uncompress') ? ['br', 'gzip'] : ['gzip'];
		self::assertSame($expected, ContentCoding::supported());
		self::assertSame(function_exists('brotli_uncompress') ? 'br, gzip' : 'gzip', ContentCoding::acceptEncoding(ContentCoding::supported()));
	}

	public function testABodyWithoutACodingIsReturnedUnchanged(): void {
		self::assertSame(self::BODY, ContentCoding::decode(self::BODY, '', ['gzip']));
		self::assertSame(self::BODY, ContentCoding::decode(self::BODY, 'identity', ['gzip']));
		self::assertSame('', ContentCoding::decode('', '', ['gzip']));
		self::assertSame('', ContentCoding::decode('', 'gzip', ['gzip']));
	}

	public function testDecodesGzipCaseInsensitivelyAndItsAlias(): void {
		self::assertSame(self::BODY, ContentCoding::decode(gzencode(self::BODY), 'gzip', ['gzip']));
		self::assertSame(self::BODY, ContentCoding::decode(gzencode(self::BODY), ' GZIP ', ['gzip']));
		self::assertSame(self::BODY, ContentCoding::decode(gzencode(self::BODY), 'x-gzip', ['gzip']));
	}

	public function testUndoesSeveralCodingsLastFirst(): void {
		self::assertSame(self::BODY, ContentCoding::decode(gzencode(gzencode(self::BODY)), 'gzip, gzip', ['gzip']));
		self::assertSame(self::BODY, ContentCoding::decode(gzencode(self::BODY), 'identity, gzip', ['gzip']));
		// "gzip, deflate" means gzip was applied first: the outer deflate is not advertised, so the body is left as
		// received. Decoding first to last would try gzip on deflate bytes and fail.
		$deflated = gzcompress(gzencode(self::BODY));
		self::assertSame($deflated, ContentCoding::decode($deflated, 'gzip, deflate', ['gzip']));
	}

	public function testDecodesEveryMemberOfAGzipBody(): void {
		$members = gzencode('{"experiments":') . gzencode('[]}');
		self::assertSame(self::BODY, ContentCoding::decode($members, 'gzip', ['gzip']));
		self::assertSame(self::BODY, ContentCoding::decode(gzencode(self::BODY) . 'trailing', 'gzip', ['gzip']));
	}

	public function testDecodesGzipMembersLongerThanOneSlice(): void {
		$first = str_repeat('a', 200000) . random_bytes(100000);
		$second = random_bytes(150000);
		self::assertSame($first . $second, ContentCoding::decode(gzencode($first) . gzencode($second), 'gzip', ['gzip']));
	}

	public function testATruncatedGzipBodyThrows(): void {
		$this->expectException(HttpClientError::class);
		ContentCoding::decode(substr(gzencode(self::BODY), 0, -4), 'gzip', ['gzip']);
	}

	public function testACodingThatWasNotAdvertisedIsLeftAsReceived(): void {
		$gzip = gzencode(self::BODY);
		self::assertSame($gzip, ContentCoding::decode($gzip, 'gzip', []));
		self::assertSame('raw', ContentCoding::decode('raw', 'deflate', ['gzip']));
		self::assertSame('raw', ContentCoding::decode('raw', 'zstd', ['br', 'gzip']));
		self::assertSame($gzip, ContentCoding::decode($gzip, 'zstd, gzip', ['gzip']));
	}

	public function testABodyThatDoesNotDecodeThrows(): void {
		$this->expectException(HttpClientError::class);
		$this->expectExceptionMessage('HTTP Client failed to decode the gzip response body');
		ContentCoding::decode(self::BODY, 'gzip', ['gzip']);
	}

	public function testDecodesBrotli(): void {
		if (!function_exists('brotli_compress')) {
			self::markTestSkipped('ext-brotli is not loaded');
		}
		self::assertSame(self::BODY, ContentCoding::decode(brotli_compress(self::BODY), 'br', ['br', 'gzip']));
		// "br, gzip" means br was applied first, so gzip is undone first.
		self::assertSame(self::BODY, ContentCoding::decode(gzencode(brotli_compress(self::BODY)), 'br, gzip', ['br', 'gzip']));
	}

	public function testHasHeaderIgnoresCase(): void {
		self::assertTrue(ContentCoding::hasHeader(['accept-encoding' => 'identity'], 'Accept-Encoding'));
		self::assertFalse(ContentCoding::hasHeader(['X-Agent' => 'a'], 'Accept-Encoding'));
	}
}
