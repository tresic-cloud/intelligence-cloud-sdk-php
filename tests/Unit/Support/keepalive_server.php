<?php

/**
 * A tiny HTTP/1.1 keep-alive server for the connection-reuse tests: php keepalive_server.php LOGFILE
 * Prints its port on the first line of stdout. Every request is logged as one JSON line
 * {"conn":N,"nth":N,"method":"POST","path":"/api/v1/...","body":"..."}.
 * Behaviour: a POST that arrives on a connection that already served a request is read, logged and then the
 * connection is closed without an answer (what a gateway does to a reused connection it has just dropped).
 * GET with the bearer token "old" answers 401; any other request answers normally.
 */
declare(strict_types=1);

$log = $argv[1];
$srv = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($srv === false) {
    fwrite(STDERR, "$errstr\n");
    exit(1);
}
echo substr(strrchr((string) stream_socket_get_name($srv, false), ':'), 1), "\n";
flush();

$conns = [];   // id => [stream, buffer, served]
$nextId = 1;
$json = static function (int $status, string $body): string {
    $text = [200 => 'OK', 201 => 'Created', 401 => 'Unauthorized'][$status];
    return "HTTP/1.1 $status $text\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: keep-alive\r\n\r\n" . $body;
};
while (true) {
    $read = [$srv];
    foreach ($conns as $c) {
        $read[] = $c[0];
    }
    $w = $e = null;
    if (stream_select($read, $w, $e, 1) === false) {
        continue;
    }
    foreach ($read as $s) {
        if ($s === $srv) {
            $c = stream_socket_accept($srv, 0);
            if ($c !== false) {
                $conns[$nextId] = [$c, '', 0];
                $nextId++;
            }
            continue;
        }
        $id = array_search($s, array_column($conns, 0), true);
        $id = array_keys($conns)[$id];
        $data = fread($s, 65536);
        if ($data === '' || $data === false) {
            fclose($s);
            unset($conns[$id]);
            continue;
        }
        $conns[$id][1] .= $data;
        while (($end = strpos($conns[$id][1], "\r\n\r\n")) !== false) {
            $head = substr($conns[$id][1], 0, $end);
            $len = preg_match('/^content-length:\s*(\d+)/mi', $head, $m) ? (int) $m[1] : 0;
            if (strlen($conns[$id][1]) < $end + 4 + $len) {
                break;
            }
            $body = substr($conns[$id][1], $end + 4, $len);
            $conns[$id][1] = substr($conns[$id][1], $end + 4 + $len);
            [$method, $path] = explode(' ', strtok($head, "\r\n"));
            $served = $conns[$id][2]++;
            file_put_contents($log, json_encode(['conn' => $id, 'nth' => $served, 'method' => $method, 'path' => $path, 'body' => $body]) . "\n", FILE_APPEND);
            if ($method === 'POST' && $served > 0) {
                fclose($s);
                unset($conns[$id]);
                break;
            }
            if ($method === 'GET' && stripos($head, 'Bearer old') !== false) {
                fwrite($s, $json(401, '{"error":{"code":"UNAUTHORIZED","message":"expired"}}'));
            } elseif ($path === '/api/v1/auth/refresh') {
                fwrite($s, $json(200, '{"access_token":"good","refresh_token":"R1","token_type":"Bearer","expires_in":900}'));
            } elseif ($method === 'POST') {
                fwrite($s, $json(201, '{"data":{"id":"g1","type":"group","attributes":{"group_name":"A"}}}'));
            } else {
                fwrite($s, $json(200, '{"data":{"id":"u1","type":"user","attributes":{}}}'));
            }
        }
    }
}
