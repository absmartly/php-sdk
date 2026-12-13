<?php /** @noinspection PhpElementIsNotAvailableInCurrentPhpVersionInspection */

namespace ABSmartly\SDK\Http;

use ABSmartly\SDK\Exception\HttpClientError;
use CurlHandle;

use function curl_close;
use function curl_errno;
use function curl_exec;
use function curl_getinfo;
use function curl_init;
use function curl_setopt;
use function curl_setopt_array;
use function curl_strerror;
use function ceil;
use function hrtime;
use function http_build_query;
use function max;
use function rtrim;
use function min;
use function sprintf;
use function stripos;
use function strlen;
use function strncmp;
use function strpos;
use function substr;
use function trim;
use function usleep;

use const CURL_SSLVERSION_TLSv1_2;
use const PHP_VERSION_ID;
use const CURLE_HTTP_RETURNED_ERROR;
use const CURLINFO_EFFECTIVE_URL;
use const CURLINFO_HTTP_CODE;
use const CURLOPT_CONNECTTIMEOUT_MS;
use const CURLOPT_CUSTOMREQUEST;
use const CURLOPT_HEADERFUNCTION;
use const CURLOPT_HTTPHEADER;
use const CURLOPT_MAXREDIRS;
use const CURLOPT_POSTFIELDS;
use const CURLOPT_PROTOCOLS;
use const CURLOPT_REDIR_PROTOCOLS;
use const CURLOPT_RETURNTRANSFER;
use const CURLOPT_SSL_VERIFYHOST;
use const CURLOPT_SSL_VERIFYPEER;
use const CURLOPT_SSLVERSION;
use const CURLOPT_TIMEOUT_MS;
use const CURLOPT_URL;
use const CURLPROTO_HTTPS;

class HTTPClient implements HttpClientInterface {
	/**
	 * @var CurlHandle|resource
	 */
	private $curlHandle;
	/**
	 * Number of times a GET request is retried after a transport error or an HTTP 5xx, 408 or 429 response. Retries
	 * are opt-in: as in v1.0.3, a request is sent once unless $totalTimeout sets a total budget that bounds them. PUT
	 * and POST are always sent once: replaying them could publish the same events twice.
	 */
	public int $retries = 5;
	/**
	 * Connect timeout in milliseconds (CURLOPT_CONNECTTIMEOUT_MS), as in v1.0.3. It bounds establishing the
	 * connection only, not the complete request. 0 means no connect timeout.
	 */
	public int $timeout = 3000;
	/**
	 * Optional total budget in milliseconds for the whole request, including retries and back-off. When greater
	 * than 0 it is applied as CURLOPT_TIMEOUT_MS per attempt, bounded by the remaining time, and enables the GET
	 * retries ($retries). 0 (the default) means no total limit and no retries, as in v1.0.3.
	 */
	public int $totalTimeout = 0;

	/** @var string[] The content codings the current request advertised; its response is decoded from them. */
	private array $codings = [];
	/** The current response's Content-Encoding, read by the handle's header callback. */
	private \stdClass $responseHeaders;

	private const RETRY_BASE_DELAY_MS = 50;
	private const RETRY_MAX_DELAY_MS = 1000;
	// 50ms << 5 already exceeds the 1s cap; capping the shift keeps it from overflowing on large retry counts.
	private const RETRY_MAX_SHIFT = 5;

	private function setupRequest(string $url, array $query = [], array $headers = [], string $type = 'GET', ?string $data = null): void {
		$this->curlInit();
		// The SDK decodes the body itself rather than through CURLOPT_ENCODING: libcurl returns the decoded part of a
		// truncated gzip body without an error.
		$this->codings = $type === 'GET' && !ContentCoding::hasHeader($headers, 'Accept-Encoding') ? ContentCoding::supported() : [];
		if ($this->codings) {
			$headers['Accept-Encoding'] = ContentCoding::acceptEncoding($this->codings);
		}
		$flatHeaders = [];
		foreach ($headers as $header => $value) {
			$flatHeaders[] = "$header: $value";
		}

		if ($query) {
			$queryParams = http_build_query($query);
			if (strpos($url, '?') === false) {
				$url .= '?';
			}
			else {
				$url = rtrim($url, '&') . '&';
			}

			$url .= $queryParams;
		}

		curl_setopt($this->curlHandle, CURLOPT_URL, $url);
		curl_setopt($this->curlHandle, CURLOPT_HTTPHEADER, $flatHeaders);
		curl_setopt($this->curlHandle, CURLOPT_CUSTOMREQUEST, $type);
		curl_setopt($this->curlHandle, CURLOPT_POSTFIELDS, $data);
	}

	/**
	 * Sends the request, retrying transport errors and HTTP 5xx, 408 and 429 responses when $retry is true and a
	 * total budget ($totalTimeout) is set. The budget bounds the whole sequence: each attempt only gets the time that
	 * is left, and no retry starts once the remaining time cannot cover its back-off. A $totalTimeout of 0 or less
	 * means no total limit and a single attempt, as in v1.0.3; the connect timeout ($timeout) always applies.
	 */
	private function fetchResponse(bool $retry): Response {
		$hasDeadline = $this->totalTimeout > 0;
		$deadline = $this->nowMs() + $this->totalTimeout;
		$attempt = 0;
		while (true) {
			// cURL treats a timeout of 0 as "no timeout", so never pass less than 1ms when a deadline applies.
			$attemptTimeout = $hasDeadline ? max(1, (int) ceil($deadline - $this->nowMs())) : 0;
			$returnedResponse = $this->transfer($attemptTimeout);

			if (!$retry || !$hasDeadline || $attempt >= $this->retries || !$this->isRetryable()) {
				break;
			}

			$delay = min(self::RETRY_BASE_DELAY_MS << min($attempt, self::RETRY_MAX_SHIFT), self::RETRY_MAX_DELAY_MS);
			if ($deadline - $this->nowMs() <= $delay) {
				break;
			}

			$this->sleepMs($delay);
			// The sleep can overrun; don't start an attempt once the total budget is spent.
			if ($this->nowMs() >= $deadline) {
				break;
			}
			++$attempt;
		}

		$status = (int) curl_getinfo($this->curlHandle, CURLINFO_HTTP_CODE);
		$body = $returnedResponse === false ? null : $this->decodedBody($returnedResponse, $status);
		$this->throwOnError($body);

		$response = new Response();
		$response->content = (string) $body;
		$response->status = $status;

		return $response;
	}

	/** A body in a coding the request advertised, decoded; an error response that does not decode is kept as received. */
	private function decodedBody(string $body, int $status): string {
		if (!$this->codings) {
			return $body;
		}
		try {
			return ContentCoding::decode($body, $this->responseHeaders->contentEncoding, $this->codings);
		} catch (HttpClientError $e) {
			if ($status < 400) {
				throw $e;
			}
			return $body;
		}
	}

	public function get(string $url, array $query = [], array $headers = []): Response {
		$this->setupRequest($url, $query, $headers);
		return $this->fetchResponse(true);
	}

	public function put(string $url, array $query = [], array $headers = [], string $body = ''): Response {
		$this->setupRequest($url, $query, $headers, 'PUT', $body);
		return $this->fetchResponse(false);
	}

	public function post(string $url, array $query = [], array $headers = [], string $body = ''): Response {
		$this->setupRequest($url, $query, $headers, 'POST', $body);
		return $this->fetchResponse(false);
	}

	/**
	 * @return string|false
	 */
	protected function transfer(int $timeoutMs) {
		// $timeout stays the connect timeout only, as in v1.0.3. $timeoutMs is the remaining total budget and is
		// only applied when a total timeout was opted in; 0 means cURL imposes no overall limit.
		curl_setopt($this->curlHandle, CURLOPT_CONNECTTIMEOUT_MS, $this->timeout);
		curl_setopt($this->curlHandle, CURLOPT_TIMEOUT_MS, $timeoutMs);

		return curl_exec($this->curlHandle);
	}

	protected function nowMs(): float {
		return hrtime(true) / 1e6;
	}

	protected function sleepMs(int $milliseconds): void {
		usleep($milliseconds * 1000);
	}

	protected function isRetryable(): bool {
		if (curl_errno($this->curlHandle) !== 0) {
			return true;
		}

		$status = (int) curl_getinfo($this->curlHandle, CURLINFO_HTTP_CODE);
		return $status >= 500 || $status === 408 || $status === 429;
	}

	private function throwOnError(?string $responseBody): void {
		$http_status = curl_getinfo($this->curlHandle, CURLINFO_HTTP_CODE);

		if ($http_status >= 400) {
			throw new HttpClientError(
				sprintf('HTTP Client returned an HTTP error %d for URL %s: Response Body: %s',
					curl_getinfo($this->curlHandle, CURLINFO_HTTP_CODE),
					curl_getinfo($this->curlHandle, CURLINFO_EFFECTIVE_URL),
					$responseBody,
				)
			);
		}

		if ($error = curl_errno($this->curlHandle)) {
			throw new HttpClientError(sprintf('HTTP Client returned error %d: %s', $error, curl_strerror($error)));
		}
	}

	private function curlInit(): void {
		if (isset($this->curlHandle)) {
			return;
		}
		$this->curlHandle = curl_init();

		if ($this->curlHandle === false) {
			throw new HttpClientError('Failed to initialize cURL. Is the curl extension loaded?');
		}

		// https://php.watch/articles/php-curl-security-hardening
		curl_setopt_array($this->curlHandle, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, // Always use HTTPS, never HTTP
			CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_MAXREDIRS => 3,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
		]);

		// The callback writes to its own object, not $this, so the handle does not keep the client alive.
		$this->responseHeaders = new \stdClass();
		$this->responseHeaders->contentEncoding = '';
		$responseHeaders = $this->responseHeaders;
		curl_setopt($this->curlHandle, CURLOPT_HEADERFUNCTION, static function($handle, string $line) use ($responseHeaders): int {
			$responseHeaders->contentEncoding = self::contentEncodingAfter($responseHeaders->contentEncoding, $line);
			return strlen($line);
		});
	}

	/**
	 * The Content-Encoding of a response after reading its header $line, from the value so far. A status line of any
	 * HTTP version starts a new response (a 1xx or a retried attempt), so only the final one's coding counts.
	 * Header names are case-insensitive, and HTTP/2 always sends them in lower case.
	 */
	private static function contentEncodingAfter(string $contentEncoding, string $line): string {
		if (strncmp($line, 'HTTP/', 5) === 0) {
			return '';
		}
		if (stripos($line, 'content-encoding:') !== 0) {
			return $contentEncoding;
		}
		$coding = trim(substr($line, 17));
		return $contentEncoding === '' ? $coding : "$contentEncoding, $coding";
	}

	public function close(): void {
		// curl_close() is a no-op since PHP 8.0 and deprecated since 8.5.
		if (isset($this->curlHandle) && PHP_VERSION_ID < 80000) {
			curl_close($this->curlHandle);
			$this->curlHandle = null;
		}
	}

	public function __destruct() {
		$this->close();
	}
}
