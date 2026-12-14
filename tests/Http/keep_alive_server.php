<?php
/**
 * A one-process HTTP/1.1 server for HTTPClientConnectionReuseTest that keeps connections open, unlike the PHP
 * built-in server. Each response body is "<connection number> <Accept-Encoding or ->", gzip-encoded when gzip was
 * advertised. Usage: php keep_alive_server.php <port-file>
 */

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
	fwrite(STDERR, "listen failed: $errstr\n");
	exit(1);
}
$name = stream_socket_get_name($server, false);
file_put_contents($argv[1], substr($name, strrpos($name, ':') + 1));

$clients = [];
$buffers = [];
$connections = 0;
while (true) {
	$read = array_merge([$server], $clients);
	$write = $except = null;
	if (stream_select($read, $write, $except, 30) === false) {
		exit(1);
	}
	foreach ($read as $socket) {
		if ($socket === $server) {
			$client = stream_socket_accept($server);
			$id = (int) $client;
			$clients[$id] = $client;
			$buffers[$id] = ['number' => ++$connections, 'data' => ''];
			continue;
		}
		$id = (int) $socket;
		$chunk = fread($socket, 65536);
		if ($chunk === '' || $chunk === false) {
			fclose($socket);
			unset($clients[$id], $buffers[$id]);
			continue;
		}
		$buffers[$id]['data'] .= $chunk;
		while (($end = strpos($buffers[$id]['data'], "\r\n\r\n")) !== false) {
			$head = substr($buffers[$id]['data'], 0, $end);
			$length = preg_match('/^content-length:\s*(\d+)/mi', $head, $m) ? (int) $m[1] : 0;
			if (strlen($buffers[$id]['data']) < $end + 4 + $length) {
				break;
			}
			$buffers[$id]['data'] = (string) substr($buffers[$id]['data'], $end + 4 + $length);
			$encoding = preg_match('/^accept-encoding:\s*(.*?)\s*$/mi', $head, $m) ? $m[1] : '-';
			$body = $buffers[$id]['number'] . ' ' . $encoding;
			$headers = "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nConnection: keep-alive\r\n";
			if (preg_match('/\bgzip\b/i', $encoding)) {
				$body = gzencode($body);
				$headers .= "Content-Encoding: gzip\r\n";
			}
			fwrite($socket, $headers . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
		}
	}
}
