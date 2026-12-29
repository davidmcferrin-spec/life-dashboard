<?php

declare(strict_types=1);

namespace Dashboard\Homelab;

use Dashboard\DB\Database;
use Dashboard\Settings\PreferenceService;

/**
 * Whether the enabled homelab services answer right now.
 *
 * It opens a TCP connection to every service at once, so a full round takes at most
 * WAIT_SECONDS. No key is sent. The result is kept for FRESH_SECONDS, and a page
 * render only reads what is kept, so Home never waits on the LAN.
 */
final class Reach
{
    public const PREF = 'homelab_reach';
    public const FRESH_SECONDS = 120;
    /** An older answer says nothing about now, so it is dropped instead of shown. */
    public const STALE_SECONDS = 1800;
    private const WAIT_SECONDS = 1.5;

    public function __construct(private readonly Database $db) {}

    /**
     * @param array<string, array<string, mixed>> $view HomelabService::view()
     * @return array<string, bool> service id to "it answered", enabled services only
     */
    public function read(int $userId, array $view, bool $refresh = false): array
    {
        $urls = self::urls($view);
        if ($urls === []) {
            return [];
        }
        $prefs = new PreferenceService($this->db);
        $kept = json_decode((string) ($prefs->get($userId, self::PREF, '') ?? ''), true);
        $age = is_array($kept) ? time() - (int) ($kept['at'] ?? 0) : PHP_INT_MAX;
        $same = is_array($kept) && ($kept['of'] ?? '') === self::fingerprint($urls);
        if ($refresh && (!$same || $age > self::FRESH_SECONDS)) {
            $up = self::probe($urls);
            $prefs->set($userId, self::PREF, json_encode(
                ['at' => time(), 'of' => self::fingerprint($urls), 'up' => $up],
                JSON_THROW_ON_ERROR
            ));

            return $up;
        }
        if (!$same || $age > self::STALE_SECONDS || !is_array($kept['up'] ?? null)) {
            return [];
        }

        return array_map(static fn (mixed $value): bool => (bool) $value, $kept['up']);
    }

    /**
     * @param array<string, string> $urls
     * @return array<string, bool>
     */
    public static function probe(array $urls): array
    {
        $up = [];
        $waiting = [];
        foreach ($urls as $id => $url) {
            $up[$id] = false;
            $target = self::target($url);
            if ($target === null) {
                continue;
            }
            $socket = @stream_socket_client(
                $target,
                $code,
                $message,
                self::WAIT_SECONDS,
                STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
            );
            if (is_resource($socket)) {
                stream_set_blocking($socket, false);
                $waiting[$id] = $socket;
            }
        }
        $until = microtime(true) + self::WAIT_SECONDS;
        while ($waiting !== [] && ($left = $until - microtime(true)) > 0) {
            $read = null;
            $write = $waiting;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, (int) max(1000, $left * 1_000_000));
            if ($ready === false || $ready === 0) {
                break;
            }
            foreach ($write as $id => $socket) {
                // A refused connection is also "writable". Only a live one has a peer.
                $up[$id] = @stream_socket_get_name($socket, true) !== false;
                fclose($socket);
                unset($waiting[$id]);
            }
        }
        foreach ($waiting as $socket) {
            fclose($socket);
        }

        return $up;
    }

    public static function target(string $url): ?string
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        if ($host === '') {
            return null;
        }
        $port = (int) ($parts['port'] ?? (($parts['scheme'] ?? '') === 'https' ? 443 : 80));

        return 'tcp://' . $host . ':' . $port;
    }

    /**
     * @param array<string, array<string, mixed>> $view
     * @return array<string, string>
     */
    private static function urls(array $view): array
    {
        $urls = [];
        foreach (Catalog::ids() as $id) {
            $url = trim((string) ($view[$id]['base_url'] ?? ''));
            if ($url !== '' && !empty($view[$id]['ready'])) {
                $urls[$id] = $url;
            }
        }

        return $urls;
    }

    /**
     * @param array<string, string> $urls
     */
    private static function fingerprint(array $urls): string
    {
        return substr(hash('sha256', json_encode($urls, JSON_THROW_ON_ERROR)), 0, 16);
    }
}
