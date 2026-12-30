<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Home\HomeRead;
use Dashboard\Homelab\HomelabException;
use PHPUnit\Framework\TestCase;

final class HomeReadTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private int $port = 0;

    private string $script = '';

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->script !== '' && is_file($this->script)) {
            unlink($this->script);
        }
        parent::tearDown();
    }

    public function testAListLargerThanFiveHundredKilobytesIsRead(): void
    {
        $this->serve(<<<'PHP'
$rows = [];
for ($i = 0; $i < 4000; $i++) {
    $rows[] = ['entity_id' => 'sensor.n' . $i, 'state' => str_repeat('x', 140), 'attributes' => ['friendly_name' => 'N' . $i]];
}
echo json_encode($rows);
PHP);
        $rows = (new HomeRead('http://127.0.0.1:' . $this->port, 'tok', 8))->json('GET', '/api/states');
        self::assertIsArray($rows);
        self::assertGreaterThan(500_000, strlen((string) json_encode($rows)));
        self::assertCount(4000, $rows);
    }

    public function testATimeoutSaysSo(): void
    {
        $this->serve('usleep(2500000); echo "[]";');
        try {
            (new HomeRead('http://127.0.0.1:' . $this->port, 'secret-token', 1))->states();
            self::fail('A timeout was treated as a list.');
        } catch (HomelabException $e) {
            self::assertStringContainsString('in time', $e->getMessage());
            self::assertStringNotContainsString('not readable', $e->getMessage());
            self::assertStringNotContainsString('secret-token', $e->getMessage());
        }
    }

    public function testAMalformedAnswerSaysSo(): void
    {
        $this->serve('echo "not-json";');
        try {
            (new HomeRead('http://127.0.0.1:' . $this->port, 'tok', 3))->states();
            self::fail('Malformed JSON was accepted.');
        } catch (HomelabException $e) {
            self::assertStringContainsString('JSON', $e->getMessage());
            self::assertStringNotContainsString('not readable', $e->getMessage());
        }
    }

    private function serve(string $body): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $this->script = tempnam(sys_get_temp_dir(), 'ld-ha-');
        file_put_contents($this->script, "<?php\n\$s = stream_socket_server('tcp://127.0.0.1:' . \$argv[1]);\nwhile (\$c = stream_socket_accept(\$s, 20)) {\n    fread(\$c, 8192);\n    ob_start();\n    {$body}\n    \$out = ob_get_clean();\n    fwrite(\$c, \"HTTP/1.1 200 OK\\r\\nContent-Type: application/json\\r\\nContent-Length: \" . strlen(\$out) . \"\\r\\nConnection: close\\r\\n\\r\\n\" . \$out);\n    fclose(\$c);\n}\n");
        $null = ['file', '/dev/null', 'w'];
        $this->server = proc_open([PHP_BINARY, $this->script, (string) $this->port], [['file', '/dev/null', 'r'], $null, $null], $pipes) ?: null;
        for ($i = 0; $i < 50; $i++) {
            $try = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $code, $text, 0.2);
            if ($try !== false) {
                fclose($try);

                return;
            }
            usleep(50_000);
        }
        self::fail('The stand-in did not start.');
    }
}
