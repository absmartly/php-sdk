<?php

namespace ABSmartly\SDK\Tests\Http;

use ABSmartly\SDK\Http\HTTPClient;

/** HTTPClient over the loopback server's plain HTTP; HTTPClient itself only allows HTTPS. */
class PlainHttpHTTPClient extends HTTPClient {
	protected function transfer(int $timeoutMs) {
		$handle = new \ReflectionProperty(HTTPClient::class, 'curlHandle');
		if (PHP_VERSION_ID < 80100) {
			$handle->setAccessible(true);
		}
		curl_setopt($handle->getValue($this), CURLOPT_PROTOCOLS, CURLPROTO_HTTP);
		return parent::transfer($timeoutMs);
	}
}
