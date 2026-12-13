<?php
/**
 * Router for the PHP built-in server used by LocalServerIntegrationTest.
 */

$logFile = getenv('ABSMARTLY_TEST_LOG');

$headers = [];
foreach ($_SERVER as $key => $value) {
	if (strpos($key, 'HTTP_') === 0) {
		$name = strtolower(str_replace('_', '-', substr($key, 5)));
		$headers[$name] = $value;
	}
}
if (isset($_SERVER['CONTENT_TYPE'])) {
	$headers['content-type'] = $_SERVER['CONTENT_TYPE'];
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
parse_str($_SERVER['QUERY_STRING'] ?? '', $query);
$body = file_get_contents('php://input');

if ($logFile) {
	$record = json_encode([
		'method' => $method,
		'path' => $path,
		'query' => $query,
		'headers' => $headers,
		'body' => $body,
	]);
	file_put_contents($logFile, $record . "\n", FILE_APPEND | LOCK_EX);
}

header('Content-Type: application/json');
$gzipTest = $headers['x-test-gzip'] ?? '';
$requestCount = $logFile ? count(file($logFile)) : 1;
if ($method === 'GET' && $gzipTest === 'error-not-gzip') {
	http_response_code(404);
	header('Content-Encoding: gzip');
	echo 'not found';
	return;
}
if ($method === 'GET' && $gzipTest === 'error-plain') {
	http_response_code(404);
	echo 'not found';
	return;
}
if ($method === 'GET' && $gzipTest === 'error-quotes-503') {
	// A gzip 404 whose body reads like a retryable error message.
	http_response_code(404);
	header('Content-Encoding: gzip');
	echo gzencode('HTTP Client returned an HTTP error 503: upstream');
	return;
}
if ($method === 'PUT' && $gzipTest === 'put-gzip') {
	// An unrequested coding on a publish response.
	header('Content-Encoding: gzip');
	echo gzencode('{}');
	return;
}
if ($method === 'GET' && $gzipTest === 'error-gzip') {
	http_response_code(500);
	header('Content-Encoding: gzip');
	echo gzencode('server error');
	return;
}
if ($method === 'GET' && $gzipTest === 'retry' && $requestCount === 1) {
	// The first attempt is a gzip 503; the retry gets the plain context below.
	http_response_code(503);
	header('Content-Encoding: gzip');
	echo gzencode('unavailable');
	return;
}
if ($method === 'GET' && $gzipTest === 'lowercase') {
	// HTTP/2 sends every header name in lower case.
	header('content-encoding: gzip');
	echo gzencode('{"experiments":[]}');
	return;
}
if ($method === 'GET' && $gzipTest === 'stacked') {
	// Two Content-Encoding lines: gzip applied first, then br.
	header('Content-Encoding: gzip');
	header('Content-Encoding: br', false);
	echo brotli_compress(gzencode('{"experiments":[]}'));
	return;
}
if ($method === 'GET') {
	$contextFile = getenv('ABSMARTLY_TEST_CONTEXT');
	$context = $contextFile ? (string) file_get_contents($contextFile) : '';
	$context = $context !== '' ? $context : '{"experiments":[]}';

	// Serves br, else gzip, when the request advertised it (with q > 0) and this PHP can encode it, as a CDN would.
	$accepted = [];
	foreach (explode(',', $headers['accept-encoding'] ?? '') as $part) {
		$params = array_map('trim', explode(';', $part));
		$q = 1.0;
		foreach (array_slice($params, 1) as $param) {
			if (stripos($param, 'q=') === 0) {
				$q = (float) substr($param, 2);
			}
		}
		if ($params[0] !== '') {
			$accepted[strtolower($params[0])] = $q;
		}
	}
	header('Vary: Accept-Encoding');
	// X-Test-Gzip forces gzip over br for its test cases.
	if (($accepted['br'] ?? 0) > 0 && function_exists('brotli_compress') && $gzipTest === '') {
		header('Content-Encoding: br');
		$context = brotli_compress($context);
	}
	elseif (($accepted['gzip'] ?? 0) > 0) {
		header('Content-Encoding: gzip');
		if ($gzipTest === 'incomplete') {
			// A correctly framed body whose single gzip member stops before its end.
			$context = deflate_add(deflate_init(ZLIB_ENCODING_GZIP), substr($context, 0, 10), ZLIB_SYNC_FLUSH);
		}
		elseif ($gzipTest === 'members') {
			// Two gzip members, which RFC 1952 allows.
			$half = intdiv(strlen($context), 2);
			$context = gzencode(substr($context, 0, $half)) . gzencode(substr($context, $half));
		}
		else {
			$context = gzencode($context);
		}
	}
	echo $context;
} else {
	echo '{}';
}
