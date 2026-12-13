<?php

namespace ABSmartly\SDK\Http;

use ABSmartly\SDK\Exception\HttpClientError;

use function array_reverse;
use function brotli_uncompress;
use function explode;
use function function_exists;
use function gzdecode;
use function implode;
use function in_array;
use function sprintf;
use function strcasecmp;
use function strtolower;
use function trim;

/**
 * Response content codings for ReactHttpClient's GET: which codings this PHP can decode, and decoding a body served
 * with them. gzip needs ext-zlib and br needs ext-brotli (https://github.com/kjdev/php-ext-brotli); neither is
 * required, so a coding is only advertised when its decoder is loaded.
 *
 * @internal
 */
final class ContentCoding {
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
		if (function_exists('gzdecode')) {
			$codings[] = 'gzip';
		}
		return $codings;
	}

	/** The Accept-Encoding value for $codings, or null when there are none. */
	public static function acceptEncoding(array $codings): ?string {
		return $codings ? implode(', ', $codings) : null;
	}

	/**
	 * Decodes a body served with $contentEncoding (a Content-Encoding value such as "gzip"; several codings are undone
	 * last first). An empty body, a body with no coding, only "identity", or a coding that was not advertised is returned unchanged,
	 * as before the SDK decoded responses.
	 *
	 * @param string[] $codings The codings that were advertised, as from supported().
	 * @throws HttpClientError When a body in an advertised coding does not decode.
	 */
	public static function decode(string $body, string $contentEncoding, array $codings): string {
		// An empty body (a 204, a 304, ...) has nothing to decode, as libcurl also treats it.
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

			$decoded = $coding === 'gzip' ? @gzdecode($body) : @brotli_uncompress($body);
			if ($decoded === false) {
				throw new HttpClientError(sprintf('HTTP Client failed to decode the %s response body', $coding));
			}
			$body = $decoded;
		}

		return $body;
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
