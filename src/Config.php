<?php

namespace ABSmartly\SDK;

use ABSmartly\SDK\Client\Client;
use ABSmartly\SDK\Context\AsyncContextDataProvider;
use ABSmartly\SDK\Context\ContextDataProvider;
use ABSmartly\SDK\Context\ContextPublisher;
use ABSmartly\SDK\Context\BatchPublisher;
use ABSmartly\SDK\Context\ContextEventHandler;
use ABSmartly\SDK\Context\ContextEventLogger;

class Config {
	private Client $client;
	private ContextDataProvider $contextDataProvider;
	private ContextEventHandler $contextEventHandler;
	private ?ContextEventLogger $contextEventLogger = null;

	public function __construct(Client $client) {
		$this->client = $client;
	}

	public function getClient(): Client {
		return $this->client;
	}

	public function setContextDataProvider(ContextDataProvider $contextDataProvider): Config {
		$this->contextDataProvider = $contextDataProvider;
		return $this;
	}

	public function setContextPublisher(ContextPublisher $contextEventHandler): Config {
		$this->contextEventHandler = $contextEventHandler;
		return $this;
	}

	/**
	 * @deprecated Use setContextPublisher() instead.
	 */
	public function setContextEventHandler(ContextEventHandler $contextEventHandler): Config {
		$this->contextEventHandler = $contextEventHandler;
		return $this;
	}

	public function getContextDataProvider(): ContextDataProvider {
		if (!isset($this->contextDataProvider)) {
			$this->contextDataProvider = $this->client->isAsync()
				? new AsyncContextDataProvider($this->client)
				: new ContextDataProvider($this->client);
		}
		return $this->contextDataProvider;
	}

	public function getContextEventHandler(): ContextEventHandler {
		if (!isset($this->contextEventHandler)) {
			$this->contextEventHandler = get_class($this->client) === Client::class
				? new BatchPublisher($this->client)
				: new ContextPublisher($this->client);
		}

		return $this->contextEventHandler;
	}

	public function setContextEventLogger(?ContextEventLogger $logger): self {
		$this->contextEventLogger = $logger;
		return $this;
	}

	public function getContextEventLogger(): ?ContextEventLogger {
		return $this->contextEventLogger;
	}
}
