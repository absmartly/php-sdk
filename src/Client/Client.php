<?php

namespace ABSmartly\SDK\Client;

use ABSmartly\SDK\Context\ContextData;
use ABSmartly\SDK\Exception\HttpClientError;
use ABSmartly\SDK\Exception\PublishTooLarge;
use ABSmartly\SDK\Http\HttpClientInterface;
use ABSmartly\SDK\Http\AsyncHttpClientInterface;
use ABSmartly\SDK\Http\HTTPClient;
use ABSmartly\SDK\PublishEvent;
use React\Promise\PromiseInterface;

use function is_array;
use function json_decode;
use function json_encode;
use function React\Promise\reject;
use function React\Promise\resolve;
use function preg_match;
use function property_exists;
use function rtrim;

use const JSON_THROW_ON_ERROR;

class Client implements AsyncClientInterface {
	/** The SDK version, sent in the X-Agent header. Keep in step with the release tag (checked by the release workflow). */
	public const SDK_VERSION = '1.3.1';
	public const SDK_NAME = 'absmartly-php-sdk';
	/** @deprecated Use SDK_VERSION. */
	protected const VERSION = self::SDK_VERSION;
	private HttpClientInterface $httpClient;
	private string $url;
	private array $query;
	private array $headers;

	public function __construct(ClientConfig $clientConfig, ?HttpClientInterface $HTTPClient = null) {
		if (!$HTTPClient) {
			$HTTPClient = new HTTPClient();
		}
		$this->httpClient = $HTTPClient;

		if (property_exists($this->httpClient, 'timeout')) {
			$this->httpClient->timeout = $clientConfig->getTimeout();
		}
		if (property_exists($this->httpClient, 'retries')) {
			$this->httpClient->retries = $clientConfig->getRetries();
		}

		$this->url = rtrim($clientConfig->getEndpoint(), '/') .'/context';
		$this->query = [
			'application' => $clientConfig->getApplication(),
			'environment' => $clientConfig->getEnvironment(),
		];

		$this->headers = [
			'Content-Type' => 'application/json; charset=utf-8',
			'X-Agent' => self::SDK_NAME . '/' . static::VERSION,
			'X-API-Key' => $clientConfig->getApiKey(),
			'X-Environment' => $clientConfig->getEnvironment(),
			'X-Application' => $clientConfig->getApplication(),
			'X-Application-Version' => self::applicationVersionHeader($clientConfig->getApplicationVersion()),
		];
	}


	/**
	 * The collector parses X-Application-Version as a whole number and rejects the request otherwise, so a version
	 * that is not one (such as "2.4.1") is sent as "0", as when no version is configured.
	 */
	private static function applicationVersionHeader(?string $applicationVersion): string {
		if ($applicationVersion === null || preg_match('/^\d{1,18}$/D', $applicationVersion) !== 1) {
			return '0';
		}

		return $applicationVersion;
	}

	/** The value sent as the X-Agent header, "<name>/<version>", e.g. "absmartly-php-sdk/1.3.1". */
	public function getAgent(): string {
		return $this->headers['X-Agent'];
	}

	public function getApplication(): string {
		return $this->query['application'];
	}

	public function getEnvironment(): string {
		return $this->query['environment'];
	}

	public function getContextData(): ContextData {
		$response = $this->httpClient->get($this->url, $this->query, $this->headers);
		return self::contextData($this->decode($response->content));
	}

	public function getContextDataAsync(): PromiseInterface {
		if (!$this->httpClient instanceof AsyncHttpClientInterface) {
			try {
				return resolve($this->getContextData());
			} catch (\Throwable $e) {
				return reject($e);
			}
		}

		return $this->httpClient
			->getAsync($this->url, $this->query, $this->headers)
			->then(fn($response) => self::contextData($this->decode($response->content)));
	}

	public function publish(PublishEvent $publishEvent): void {
		$data = $this->encode($publishEvent);
		$this->httpClient->put($this->url, $this->query, $this->headers, $data);
	}

	public function publishBatch(PublishEvent $publishEvent): void {
		$data = $this->encode($publishEvent);
		$count = count($publishEvent->goals) + count($publishEvent->exposures);
		if (strlen($data) > ($count === 1 ? PublishTooLarge::MAX_BYTES : PublishTooLarge::TARGET_BYTES)) {
			throw new PublishTooLarge('Publish event exceeds the collector size limit');
		}
		$response = $this->httpClient->put($this->url, $this->query, $this->headers, $data);
		if (isset($response->status) && ($response->status < 200 || $response->status >= 300)) {
			throw new HttpClientError('HTTP Client returned an HTTP error ' . $response->status, $response->status);
		}
	}

	public function publishAsync(PublishEvent $publishEvent): PromiseInterface {
		if (!$this->httpClient instanceof AsyncHttpClientInterface) {
			try {
				$this->publish($publishEvent);
				return resolve(null);
			} catch (\Throwable $e) {
				return reject($e);
			}
		}

		try {
			$data = $this->encode($publishEvent);
		} catch (\Throwable $e) {
			return reject($e);
		}
		return $this->httpClient->putAsync($this->url, $this->query, $this->headers, $data);
	}

	private static function contextData(object $decoded): ContextData {
		$holdouts = property_exists($decoded, 'holdouts') && is_array($decoded->holdouts) ? $decoded->holdouts : [];
		return new ContextData($decoded->experiments, $holdouts);
	}

	public function decode(string $jsonString): object {
		return json_decode($jsonString, false, 512, JSON_THROW_ON_ERROR);
	}

	public function encode(object $object): string {
		return json_encode($object, JSON_THROW_ON_ERROR);
	}

	public function close(): void {
		$this->httpClient->close();
	}

	public function isAsync(): bool {
		return $this->httpClient instanceof AsyncHttpClientInterface;
	}
}
