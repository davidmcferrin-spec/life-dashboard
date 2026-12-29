<?php

declare(strict_types=1);

namespace Dashboard\Assist;

use Dashboard\DB\Database;
use Dashboard\Homelab\HomelabException;
use Dashboard\Homelab\HomelabService;
use Dashboard\Host\HostMonitor;
use Dashboard\Search\SearchService;
use Dashboard\Spotify\SpotifyAccount;
use Dashboard\Spotify\SpotifyPlayback;
use Dashboard\Support\ValidationException;
use Dashboard\Todo\TodoService;
use InvalidArgumentException;
use RuntimeException;

/** Reads the dashboard. A source that is down becomes a short detail, not a failed command. */
final class LiveFacts implements FactSource
{
    public function __construct(private readonly Database $db) {}

    public function load(int $userId, array $match, FactAccess $access): array
    {
        return match ($match['id']) {
            'now_playing'   => $this->playing($userId, $access),
            'host'          => $this->host($access),
            'homelab'       => $this->homelab($userId, $access),
            'todos_open'    => $this->todos($userId, false, $access),
            'todos_overdue' => $this->todos($userId, true, $access),
            'vault'         => $this->vault($userId, $match['query'], $access),
            'dashboard'     => [
                'now_playing'   => $this->playing($userId, $access),
                'host'          => $this->host($access),
                'homelab'       => $this->homelab($userId, $access),
                'todos_open'    => $this->todos($userId, false, $access),
                'todos_overdue' => $this->todos($userId, true, $access),
            ],
            'facts'         => ['lines' => (new DashboardFacts($this->db))->lines($userId, explode(',', $match['query']), $access)],
            default         => [],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function playing(int $userId, FactAccess $access): array
    {
        $jellyfin = $access->denial('jellyfin');
        $plex = $access->denial('plex');
        $spotify = $access->denial('spotify');

        return [
            'spotify'  => $spotify !== null ? $this->deniedSpotify($spotify) : $this->spotify($userId),
            'jellyfin' => $jellyfin !== null ? $this->deniedMedia($jellyfin) : $this->media($userId, 'jellyfin'),
            'plex'     => $plex !== null ? $this->deniedMedia($plex) : $this->media($userId, 'plex'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deniedSpotify(string $detail): array
    {
        return [
            'denied'     => true,
            'connected'  => false,
            'is_playing' => false,
            'name'       => null,
            'artists'    => [],
            'detail'     => $detail,
        ];
    }

    /**
     * @return array{denied: true, configured: false, titles: list<string>, detail: string}
     */
    private function deniedMedia(string $detail): array
    {
        return ['denied' => true, 'configured' => false, 'titles' => [], 'detail' => $detail];
    }

    /**
     * @return array<string, mixed>
     */
    private function spotify(int $userId): array
    {
        try {
            $playback = new SpotifyPlayback(new SpotifyAccount($this->db));
            $now = $playback->cachedNow($userId, false);
            if ($now === null) {
                $fresh = $playback->now($userId);
                $now = is_array($fresh['now'] ?? null) ? $fresh['now'] : null;
            }
        } catch (RuntimeException | InvalidArgumentException) {
            return ['connected' => false, 'is_playing' => false, 'name' => null, 'artists' => []];
        }
        if (!is_array($now)) {
            return ['connected' => true, 'is_playing' => false, 'name' => null, 'artists' => []];
        }
        $artists = [];
        foreach ($now['artists'] ?? [] as $artist) {
            if (is_string($artist) && $artist !== '') {
                $artists[] = $artist;
            }
        }

        return [
            'connected'  => true,
            'is_playing' => !empty($now['is_playing']),
            'name'       => is_string($now['name'] ?? null) ? $now['name'] : null,
            'artists'    => $artists,
        ];
    }

    /**
     * @return array{configured: bool, titles: list<string>, detail: string}
     */
    private function media(int $userId, string $service): array
    {
        try {
            $lab = HomelabService::fromDatabase($this->db);
            $sessions = $service === 'jellyfin' ? $lab->jellyfinSessions($userId) : $lab->plexSessions($userId);
        } catch (HomelabException $e) {
            return ['configured' => false, 'titles' => [], 'detail' => $e->getMessage()];
        } catch (RuntimeException | InvalidArgumentException) {
            return ['configured' => false, 'titles' => [], 'detail' => ''];
        }
        $titles = [];
        foreach ($sessions['items'] ?? [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $title = $service === 'jellyfin' ? (string) ($item['now_playing'] ?? '') : (string) ($item['title'] ?? '');
            if ($service === 'jellyfin' && empty($item['playing'])) {
                continue;
            }
            if ($title !== '') {
                $titles[] = $title;
            }
        }

        return ['configured' => true, 'titles' => $titles, 'detail' => ''];
    }

    /**
     * @return array<string, mixed>
     */
    private function host(FactAccess $access): array
    {
        $denied = $access->denial('host');
        if ($denied !== null) {
            return [
                'denied'         => true,
                'ok'             => false,
                'detail'         => $denied,
                'hostname'       => null,
                'cpu_percent'    => null,
                'memory_percent' => null,
            ];
        }
        try {
            $snap = (new HostMonitor($this->db))->live();
        } catch (RuntimeException | InvalidArgumentException) {
            return ['ok' => false, 'detail' => 'Host status is not available.', 'hostname' => null, 'cpu_percent' => null, 'memory_percent' => null];
        }
        $host = is_array($snap['host'] ?? null) ? $snap['host'] : [];
        $cpu = is_array($snap['cpu'] ?? null) ? $snap['cpu'] : [];
        $memory = is_array($snap['memory'] ?? null) ? $snap['memory'] : [];
        $error = trim((string) ($snap['error'] ?? ''));

        return [
            'ok'             => $error === '',
            'detail'         => $error,
            'hostname'       => is_string($host['hostname'] ?? null) ? $host['hostname'] : null,
            'cpu_percent'    => is_numeric($cpu['package_percent'] ?? null) ? (float) $cpu['package_percent'] : null,
            'memory_percent' => is_numeric($memory['used_percent'] ?? null) ? (float) $memory['used_percent'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function homelab(int $userId, FactAccess $access): array
    {
        $denied = $access->denial('unraid');
        if ($denied !== null) {
            return ['unraid' => [
                'denied'     => true,
                'configured' => false,
                'detail'     => $denied,
                'online'     => false,
                'hostname'   => '',
                'array'      => '',
            ]];
        }
        try {
            $status = HomelabService::fromDatabase($this->db)->unraidStatus($userId);
        } catch (HomelabException $e) {
            return ['unraid' => ['configured' => false, 'detail' => $e->getMessage(), 'online' => false, 'hostname' => '', 'array' => '']];
        } catch (RuntimeException | InvalidArgumentException) {
            return ['unraid' => ['configured' => false, 'detail' => 'Unraid did not answer.', 'online' => false, 'hostname' => '', 'array' => '']];
        }

        return ['unraid' => [
            'configured' => true,
            'detail'     => '',
            'online'     => !empty($status['online']),
            'hostname'   => (string) ($status['hostname'] ?? ''),
            'array'      => (string) ($status['array'] ?? ''),
        ]];
    }

    /**
     * @return array{count: int, items: list<array{title: string, due_date: ?string}>}
     */
    private function todos(int $userId, bool $overdue, FactAccess $access): array
    {
        $denied = $access->denial('todos');
        if ($denied !== null) {
            return ['denied' => true, 'count' => 0, 'items' => [], 'detail' => $denied];
        }
        try {
            $rows = TodoService::fromDatabase($this->db)->agentList($userId, [
                'status'  => 'open',
                'overdue' => $overdue,
                'limit'   => 50,
            ]);
        } catch (RuntimeException | InvalidArgumentException | ValidationException) {
            return ['count' => 0, 'items' => []];
        }
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'title'    => (string) ($row['title'] ?? ''),
                'due_date' => isset($row['due_date']) && is_string($row['due_date']) ? $row['due_date'] : null,
            ];
        }

        return ['count' => count($items), 'items' => $items];
    }

    /**
     * @return array{q: string, count: int, hits: list<array{title: string, url: string}>}
     */
    private function vault(int $userId, string $query, FactAccess $access): array
    {
        $denied = $access->denial('vault');
        if ($denied !== null) {
            return ['denied' => true, 'q' => $query, 'count' => 0, 'hits' => [], 'detail' => $denied];
        }
        try {
            $found = (new SearchService($this->db))->search($userId, $query, ['pages'], null);
        } catch (RuntimeException | InvalidArgumentException | ValidationException) {
            return ['q' => $query, 'count' => 0, 'hits' => []];
        }
        $hits = [];
        foreach ($found['hits'] ?? [] as $hit) {
            if (!is_array($hit)) {
                continue;
            }
            $hits[] = [
                'title' => (string) ($hit['title'] ?? ''),
                'url'   => (string) ($hit['url'] ?? ''),
            ];
            if (count($hits) >= 5) {
                break;
            }
        }

        return ['q' => $query, 'count' => count($found['hits'] ?? []), 'hits' => $hits];
    }
}
