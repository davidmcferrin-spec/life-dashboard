<?php

declare(strict_types=1);

/**
 * A small stand-in for Home Assistant, REST and WebSocket, for tests. Run with a port.
 * What it is told to do is echoed back, so a test can see exactly what was sent.
 */
$server = stream_socket_server('tcp://127.0.0.1:' . $argv[1]);
$states = [
    ['entity_id' => 'light.kitchen', 'state' => 'on', 'attributes' => ['friendly_name' => 'Kitchen light'], 'last_changed' => '2026-12-29T00:00:00+00:00'],
    ['entity_id' => 'lock.front', 'state' => 'locked', 'attributes' => ['friendly_name' => 'Front door'], 'last_changed' => '2026-12-29T00:00:00+00:00'],
    ['entity_id' => 'sensor.office', 'state' => '71.5', 'attributes' => ['friendly_name' => 'Office', 'unit_of_measurement' => '°F', 'device_class' => 'temperature']],
    ['entity_id' => 'camera.door', 'state' => 'idle', 'attributes' => ['friendly_name' => 'Door camera']],
    ['entity_id' => 'person.ada', 'state' => 'home', 'attributes' => ['friendly_name' => 'Ada', 'latitude' => 40.0, 'longitude' => -100.0, 'gps_accuracy' => 12], 'last_changed' => '2026-12-29T00:00:00+00:00', 'last_updated' => '2026-12-29T17:59:00+00:00'],
    ['entity_id' => 'device_tracker.printer', 'state' => 'home', 'attributes' => ['friendly_name' => 'Printer'], 'last_changed' => '2026-12-29T00:00:00+00:00'],
    ['entity_id' => 'zone.home', 'state' => '1', 'attributes' => ['friendly_name' => 'Home'], 'last_changed' => '2026-12-29T00:00:00+00:00'],
    ['entity_id' => 'input_boolean.travel_mode', 'state' => 'off', 'attributes' => ['friendly_name' => 'Travel Mode'], 'last_changed' => '2026-12-29T00:00:00+00:00'],
];

function readBytes($client, int $size): string
{
    $out = '';
    while (strlen($out) < $size && !feof($client)) {
        $out .= (string) fread($client, $size - strlen($out));
    }

    return $out;
}

function frame(array $message): string
{
    $text = json_encode($message);
    $size = strlen($text);

    return "\x81" . ($size < 126 ? chr($size) : chr(126) . pack('n', $size)) . $text;
}

while ($client = stream_socket_accept($server, 60)) {
    stream_set_timeout($client, 5);
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && ($line = fgets($client)) !== false) {
        $head .= $line;
    }
    if ($head === '') {
        fclose($client);
        continue;
    }
    [$method, $target] = explode(' ', $head);
    $path = rawurldecode((string) parse_url($target, PHP_URL_PATH));
    parse_str((string) parse_url($target, PHP_URL_QUERY), $query);

    if (preg_match('/^Sec-WebSocket-Key: (\S+)/mi', $head, $m) === 1) {
        fwrite($client, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: "
            . base64_encode(sha1($m[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)) . "\r\n\r\n" . frame(['type' => 'auth_required']));
        while (($start = readBytes($client, 2)) !== '' && strlen($start) === 2) {
            $size = ord($start[1]) & 0x7F;
            $size = $size === 126 ? unpack('n', readBytes($client, 2))[1] : $size;
            $mask = readBytes($client, 4);
            $said = json_decode(readBytes($client, $size) ^ str_pad('', $size, $mask), true);
            if ((ord($start[0]) & 0x0F) === 10) {
                continue;
            }
            if (($said['type'] ?? '') === 'auth') {
                fwrite($client, frame(['type' => $said['access_token'] === 'good-token' ? 'auth_ok' : 'auth_invalid']));
                continue;
            }
            // A ping and a message in two parts are both allowed, so both are sent.
            fwrite($client, "\x89\x02hi");
            if ($said['type'] === 'only_ping') {
                continue;
            }
            $answer = json_encode(['id' => $said['id'] ?? 0, 'type' => 'result', 'success' => $said['type'] !== 'nope', 'result' => $said, 'error' => ['message' => 'Unknown command.']]);
            fwrite($client, "\x01" . chr(5) . substr($answer, 0, 5) . "\x80" . chr(126) . pack('n', strlen($answer) - 5) . substr($answer, 5));
            if ($said['type'] === 'subscribe_events') {
                fwrite($client, frame(['id' => 1, 'type' => 'event', 'event' => ['event_type' => 'state_changed']]));
            }
        }
        fclose($client);
        continue;
    }

    $size = preg_match('/^Content-Length: (\d+)/mi', $head, $m) === 1 ? (int) $m[1] : 0;
    $raw = readBytes($client, $size);
    $body = json_decode($raw, true);
    $status = '200 OK';
    $type = 'application/json';
    $out = match (true) {
        !str_contains($head, 'Authorization: Bearer good-token') => null,
        $path === '/api/' => ['message' => 'API running.'],
        $path === '/api/config' && $query === [] => ['version' => '2026.12.0', 'location_name' => 'Home'],
        $path === '/api/components' => ['light', 'lock'],
        $path === '/api/events' => [['event' => 'state_changed']],
        $path === '/api/calendars' => [['entity_id' => 'calendar.home']],
        $path === '/api/states' => $states,
        $method === 'GET' && str_starts_with($path, '/api/states/') => array_column($states, null, 'entity_id')[substr($path, 12)] ?? false,
        $path === '/api/services' && $method === 'GET' => [['domain' => 'lock', 'services' => ['lock' => ['name' => 'Lock', 'fields' => []], 'unlock' => ['name' => 'Unlock', 'fields' => ['code' => []]]]], ['domain' => 'light', 'services' => ['turn_on' => ['name' => 'Turn on', 'fields' => ['brightness_pct' => []]], 'turn_off' => ['name' => 'Turn off', 'fields' => []]]]],
        $path === '/api/template' && str_contains((string) ($body['template'] ?? ''), 'lifedash-states') => array_map(static fn (array $row): array => [$row['entity_id'], $row['state'], $row['last_changed'] ?? null, $row['attributes']['friendly_name'], $row['attributes']['unit_of_measurement'] ?? null, $row['attributes']['device_class'] ?? null], $states),
        $path === '/api/template' && str_contains((string) ($body['template'] ?? ''), 'lifedash-summary') => ['count' => count($states)] + array_map(static fn (string $domain): array => array_values(array_map(static fn (array $row): array => ['entity_id' => $row['entity_id'], 'name' => $row['attributes']['friendly_name'], 'state' => $row['state']], array_filter($states, static fn (array $row): bool => str_starts_with($row['entity_id'], $domain . '.')))), ['people' => 'person', 'zones' => 'zone', 'travel' => 'input_boolean']),
        $path === '/api/template' => str_contains((string) ($body['template'] ?? ''), 'areas()') ? '[{"id":"kitchen","name":"Kitchen","entities":["light.kitchen"]},{"id":"hall","name":"Hall","entities":["lock.front"]}]' : 'It is ' . ($body['template'] ?? ''),
        str_starts_with($path, '/api/history/period/') => [[['entity_id' => 'lock.front', 'state' => 'locked', 'last_changed' => '2026-12-29T00:00:00+00:00'], ['state' => 'unlocked', 'last_changed' => '2026-12-29T01:00:00+00:00']]],
        str_starts_with($path, '/api/logbook/') => [['entity_id' => 'lock.front', 'state' => 'unlocked', 'message' => 'unlocked', 'when' => '2026-12-29T01:00:00+00:00']],
        str_starts_with($path, '/api/calendars/') => [['summary' => 'Dentist', 'start' => '2026-12-30T15:00:00+00:00', 'end' => '2026-12-30T16:00:00+00:00']],
        $path === '/api/error_log' => "first\nurl?token=abc123\ngood-token here",
        str_starts_with($path, '/api/camera_proxy/') => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='),
        str_starts_with($path, '/api/services/') && isset($query['return_response']) => ['changed_states' => [], 'service_response' => ['ok' => true]],
        str_starts_with($path, '/api/services/') => [['entity_id' => ((array) ($body['entity_id'] ?? 'x.y'))[0], 'state' => 'done', 'attributes' => []]],
        default => ['method' => $method, 'path' => $path, 'query' => $query, 'raw' => $raw],
    };
    if ($out === null || $out === false) {
        $status = $out === null ? '401 Unauthorized' : '404 Not Found';
        $out = ['message' => $out === null ? 'Unauthorized' : 'Entity not found.'];
    }
    if (is_string($out)) {
        $type = str_starts_with($path, '/api/camera') ? 'image/png' : 'text/plain; charset=utf-8';
    } else {
        $out = json_encode($out);
    }
    fwrite($client, "HTTP/1.1 {$status}\r\nContent-Type: {$type}\r\nContent-Length: " . strlen($out) . "\r\nConnection: close\r\n\r\n" . $out);
    fclose($client);
}
