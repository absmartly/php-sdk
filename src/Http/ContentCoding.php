<?php

namespace ABSmartly\SDK\Http;

use ABSmartly\SDK\Exception\HttpClientError;

use function array_reverse;
use function brotli_uncompress;
use function explode;
use function function_exists;
use function implode;
use function in_array;
use function inflate_add;
use function inflate_get_read_len;
use function inflate_get_status;
use function inflate_init;
use function sprintf;
use function strcasecmp;
use function strlen;
use function strtolower;
use function substr;
use function trim;

use const ZLIB_ENCODING_GZIP;
use const ZLIB_FINISH;
use const ZLIB_NO_FLUSH;
use const ZLIB_STREAM_END;

/**
 * Response content codings for the built-in clients' GET: which codings this PHP can decode, and decoding a body served
 * with them. gzip needs ext-zlib and br needs ext-brotli (https://github.com/kjdev/php-ext-brotli); neither is
 * required, so a coding is only advertised when its decoder is loaded.
 *
 * @internal
 */
final class ContentCoding {
	private const GZIP_SLICE = 65536;

	/**
	 * The codings this PHP can decode, in preference order.
	 *
	 * @return string[]
	 */
	public static function supported(): array {
		$codings = [];
		if (function_exists('brotli_uncompress')) {
			$codings[] = 'br';
		}
		if (function_exists('inflate_init')) {
			$codings[] = 'gzip';
		}
		return $codings;
	}

	/** The Accept-Encoding value for $codings. */
	public static function acceptEncoding(array $codings): string {
		return implode(', ', $codings);
	}

	/**
	 * Decodes a body served with $contentEncoding (a Content-Encoding value such as "gzip"; several codings are undone
	 * last first). An empty body, a body with no coding, only "identity", or a coding that was not advertised is
	 * returned unchanged.
	 *
	 * @param string[] $codings The codings that were advertised, as from supported().
	 * @throws HttpClientError When a body in an advertised coding does not decode.
	 */
	public static function decode(string $body, string $contentEncoding, array $codings): string {
		// A 204 or 304 may be labelled with a coding but has no body.
		if ($body === '') {
			return $body;
		}
		$original = $body;
		foreach (array_reverse(explode(',', $contentEncoding)) as $coding) {
			$coding = strtolower(trim($coding));
			if ($coding === '' || $coding === 'identity') {
				continue;
			}
			if ($coding === 'x-gzip') {
				$coding = 'gzip';
			}
			if (!in_array($coding, $codings, true)) {
				return $original;
			}

			$decoded = $coding === 'gzip' ? self::gunzip($body) : @brotli_uncompress($body);
			if ($decoded === false) {
				throw new HttpClientError(sprintf('HTTP Client failed to decode the %s response body', $coding));
			}
			$body = $decoded;
		}

		return $body;
	}

	/**
	 * Decodes every member of a gzip body (RFC 1952 section 2.2), as Java's GZIPInputStream and Node's gunzip do;
	 * gzdecode() stops after the first. Bytes after the last member that do not start another one are ignored.
	 *
	 * @return string|false
	 */
	private static function gunzip(string $body) {
		$decoded = '';
		$length = strlen($body);
		$offset = 0;
		do {
			// Each member is inflated from slices of at most GZIP_SLICE bytes, never a copy of the whole rest.
			$context = inflate_init(ZLIB_ENCODING_GZIP);
			$start = $offset;
			do {
				$slice = substr($body, $offset, self::GZIP_SLICE);
				$offset += strlen($slice);
				$member = @inflate_add($context, $slice, $offset >= $length ? ZLIB_FINISH : ZLIB_NO_FLUSH);
				if ($member === false) {
					return false;
				}
				$decoded .= $member;
			} while (inflate_get_status($context) !== ZLIB_STREAM_END && $offset < $length);
			if (inflate_get_status($context) !== ZLIB_STREAM_END) {
				return false;
			}
			$offset = $start + inflate_get_read_len($context);
		} while (substr($body, $offset, 2) === "\x1f\x8b");

		return $decoded;
	}

	/** Whether $headers (name => value) set $name, compared case-insensitively. */
	public static function hasHeader(array $headers, string $name): bool {
		foreach ($headers as $header => $value) {
			if (strcasecmp((string) $header, $name) === 0) {
				return true;
			}
		}
		return false;
	}
}
