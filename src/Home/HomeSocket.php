<?php

declare(strict_types=1);

namespace Dashboard\Home;

/**
 * One command to Home Assistant's WebSocket API, and its answer. Registries, statistics, and traces
 * are only there. A connection is opened for each command and closed after it.
 */
final class HomeSocket
{
    private string $buffer = '';

    /** @var resource */
    private $stream;

    private function __construct(private float $deadline) {}

    /**
     * @param array<string, mixed> $command type, and what that type needs
     * @param int $listen seconds to collect events after the answer, for a command that keeps sending
     * @return array<string, mixed> the result message: success, and result or error, and events when it listened
     */
    public static function ask(string $base, string $token, array $command, int $listen = 0, int $seconds = 20): array
    {
        $self = new self(microtime(true) + $seconds);
        try {
            $self->open($base);
            $self->expect('auth_required');
            $self->send(['type' => 'auth', 'access_token' => $token]);
            $self->expect('auth_ok');
            $self->send(['id' => 1] + $command);
            while (true) {
                $message = $self->message();
                if (($message['id'] ?? null) === 1 && ($message['type'] ?? '') === 'result') {
                    return $listen > 0 && ($message['success'] ?? false) === true ? $message + ['events' => $self->listen($listen)] : $message;
                }
            }
        } finally {
            if (is_resource($self->stream ?? null)) {
                fclose($self->stream);
            }
        }
    }

    /** A connection that stays open, for a service that listens. */
    public static function connect(string $base, string $token): self
    {
        $self = new self(microtime(true) + 20);
        $self->open($base);
        $self->expect('auth_required');
        $self->send(['type' => 'auth', 'access_token' => $token]);
        $self->expect('auth_ok');

        return $self;
    }

    /** @param array<string, mixed> $command with its own id. The answer comes through next(). */
    public function tell(array $command): void
    {
        $this->send($command);
    }

    /**
     * The next message, or null when none came in that time or only a ping did.
     *
     * @return array<string, mixed>|null
     */
    public function next(float $seconds): ?array
    {
        if ($this->buffer === '') {
            // TLS can hold bytes that select does not see, so read before waiting.
            stream_set_blocking($this->stream, false);
            $chunk = (string) fread($this->stream, 65_536);
            if ($chunk === '') {
                $read = [$this->stream];
                $none = null;
                $ready = @stream_select($read, $none, $none, (int) $seconds, (int) (($seconds - (int) $seconds) * 1_000_000));
                $chunk = $ready ? (string) fread($this->stream, 65_536) : '';
            }
            $over = $chunk === '' && feof($this->stream);
            stream_set_blocking($this->stream, true);
            if ($over) {
                throw new \RuntimeException('Home Assistant closed the connection.');
            }
            if ($chunk === '') {
                return null;
            }
            $this->buffer = $chunk;
        }
        $this->deadline = microtime(true) + 20;

        return $this->message(true);
    }

    public function close(): void
    {
        if (is_resource($this->stream ?? null)) {
            fclose($this->stream);
        }
    }

    /** @return list<mixed> what arrived in that time, up to 200 */
    private function listen(int $seconds): array
    {
        $this->deadline = microtime(true) + $seconds;
        $events = [];
        try {
            while (count($events) < 200) {
                $message = $this->message();
                if (($message['type'] ?? '') === 'event') {
                    $events[] = $message['event'] ?? null;
                }
            }
        } catch (\RuntimeException $e) {
            if (microtime(true) < $this->deadline) {
                throw $e;
            }
        }

        return $events;
    }

    private function open(string $base): void
    {
        $parts = parse_url($base);
        $tls = ($parts['scheme'] ?? '') === 'https';
        $host = (string) ($parts['host'] ?? '');
        $port = (int) ($parts['port'] ?? ($tls ? 443 : 80));
        $stream = @stream_socket_client(($tls ? 'tls://' : 'tcp://') . $host . ':' . $port, $code, $text, 5);
        if ($stream === false) {
            throw new \RuntimeException('Home Assistant did not answer.');
        }
        $this->stream = $stream;
        $key = base64_encode(random_bytes(16));
        $this->write('GET ' . rtrim((string) ($parts['path'] ?? ''), '/') . "/api/websocket HTTP/1.1\r\nHost: " . $host . ':' . $port
            . "\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: " . $key . "\r\n\r\n");
        while (!str_contains($this->buffer, "\r\n\r\n")) {
            $this->fill();
            if (strlen($this->buffer) > 16_384) {
                throw new \RuntimeException('Home Assistant did not open a WebSocket.');
            }
        }
        [$head, $this->buffer] = explode("\r\n\r\n", $this->buffer, 2);
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (preg_match('#^HTTP/1\.1 101 #', $head) !== 1 || preg_match('/^Sec-WebSocket-Accept:\s*(\S+)/mi', $head, $m) !== 1 || !hash_equals($accept, $m[1])) {
            throw new \RuntimeException('Home Assistant did not open a WebSocket.');
        }
    }

    private function expect(string $type): void
    {
        $got = $this->message()['type'] ?? '';
        if ($got === 'auth_invalid') {
            throw new \RuntimeException('Home Assistant refused the token.');
        }
        if ($got !== $type) {
            throw new \RuntimeException('Home Assistant gave an answer that was not expected.');
        }
    }

    /** @param array<string, mixed> $message */
    private function send(array $message): void
    {
        $this->frame(1, json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** A client's frames are always masked. */
    private function frame(int $kind, string $data): void
    {
        $size = strlen($data);
        $mask = random_bytes(4);
        $head = chr(0x80 | $kind) . match (true) {
            $size < 126 => chr(0x80 | $size),
            $size < 65_536 => chr(0x80 | 126) . pack('n', $size),
            default => chr(0x80 | 127) . pack('J', $size),
        };
        $this->write($head . $mask . ($data ^ str_pad('', $size, $mask)));
    }

    /** @return array<string, mixed> */
    private function message(bool $orNothing = false): ?array
    {
        $text = '';
        while (true) {
            [$first, $second] = array_values(unpack('C2', $this->take(2)));
            $size = $second & 0x7F;
            if ($size === 126) {
                $size = unpack('n', $this->take(2))[1];
            } elseif ($size === 127) {
                $size = unpack('J', $this->take(8))[1];
            }
            if ($size < 0 || $size + strlen($text) > HomeStates::MAX_BYTES) {
                throw new \RuntimeException('The answer is too large. Ask for less at a time.');
            }
            $data = $this->take($size);
            $kind = $first & 0x0F;
            if ($kind === 8) {
                throw new \RuntimeException('Home Assistant closed the connection.');
            }
            if ($kind === 9) {
                $this->frame(10, $data);
            }
            if ($kind > 2) {
                // A ping alone is not a message. Waiting for one here would hold up a quiet house.
                if ($orNothing && $text === '' && $this->buffer === '') {
                    return null;
                }
                continue;
            }
            $text .= $data;
            if (($first & 0x80) !== 0) {
                $message = json_decode($text, true);

                return is_array($message) ? $message : throw new \RuntimeException('Home Assistant gave an answer that was not expected.');
            }
        }
    }

    private function take(int $size): string
    {
        while (strlen($this->buffer) < $size) {
            $this->fill();
        }
        $out = substr($this->buffer, 0, $size);
        $this->buffer = substr($this->buffer, $size);

        return $out;
    }

    private function fill(): void
    {
        $left = $this->deadline - microtime(true);
        if ($left <= 0) {
            throw new \RuntimeException('Home Assistant did not answer in time.');
        }
        stream_set_timeout($this->stream, (int) $left, (int) (($left - (int) $left) * 1_000_000));
        $chunk = fread($this->stream, 65_536);
        if ($chunk === false || $chunk === '') {
            if (feof($this->stream)) {
                throw new \RuntimeException('Home Assistant closed the connection.');
            }

            return;
        }
        $this->buffer .= $chunk;
    }

    private function write(string $data): void
    {
        for ($sent = 0; $sent < strlen($data); $sent += $wrote) {
            $wrote = @fwrite($this->stream, substr($data, $sent));
            if ($wrote === false || $wrote === 0) {
                throw new \RuntimeException('Home Assistant closed the connection.');
            }
        }
    }
}
