<?php

namespace ABSmartly\SDK\Exception;

final class PublishTooLarge extends HttpClientError {
	public const TARGET_BYTES = 9 * 1024 * 1024;
	public const MAX_BYTES = 10 * 1024 * 1024;
}
