<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Support\JsonHttp;
use PHPUnit\Framework\TestCase;

final class JsonHttpReasonTest extends TestCase
{
    public function testHttpsToAPlainHttpServerSaysSo(): void
    {
        $router = tempnam(sys_get_temp_dir(), 'ld-http-');
        // Answers in plain http whatever it is sent, as Home Assistant's server does.
        file_put_contents($router, '<?php $s = stream_socket_server("tcp://127.0.0.1:" . $argv[1]); while ($c = stream_socket_accept($s, 20)) { fread($c, 4096); fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: 11\r\nConnection: close\r\n\r\n{\"ok\":true}"); fclose($c); }');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::assertSame('The connection was refused. Check the port, and that the service is running.', JsonHttp::get('http://127.0.0.1:' . $port . '/', [], 2)['error']);

        $server = proc_open([PHP_BINARY, $router, (string) $port], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);
        try {
            for ($i = 0; $i < 50 && JsonHttp::get('http://127.0.0.1:' . $port . '/', [], 2)['status'] !== 200; $i++) {
                usleep(100_000);
            }
            self::assertSame(['ok' => true], JsonHttp::get('http://127.0.0.1:' . $port . '/', [], 2)['json']);
            $error = JsonHttp::get('https://127.0.0.1:' . $port . '/', [], 3)['error'];
            self::assertStringContainsString('try http://', $error);
        } finally {
            proc_terminate($server);
            proc_close($server);
            unlink($router);
        }
    }

    public function testTheReasonNeverRepeatsTheAddress(): void
    {
        self::assertStringContainsString('certificate', JsonHttp::reason("Peer certificate CN=`box.example' did not match expected CN=`10.0.0.1'"));
        self::assertStringContainsString('name was not found', JsonHttp::reason('php_network_getaddresses: getaddrinfo for box.example failed'));
        self::assertSame('The service dropped the connection. It may be restarting.', JsonHttp::reason('file_get_contents(http://box.example/): Failed to open stream: HTTP request failed!'));
        self::assertSame('The service did not answer in time.', JsonHttp::reason('file_get_contents(https://box.example/?key=abc): Failed to open stream: Connection timed out'));
    }
}
