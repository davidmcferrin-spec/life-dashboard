<?php

declare(strict_types=1);

namespace Dashboard\Assist;

/** One short sentence a voice reply can speak. */
final class CommandBrief
{
    /**
     * @param array<string, mixed> $data
     */
    public static function speak(string $shortcut, array $data): string
    {
        $text = match ($shortcut) {
            'now_playing'   => self::playing($data),
            'host'          => self::host($data),
            'homelab'       => self::homelab($data),
            'todos_open'    => self::todos($data, 'open'),
            'todos_overdue' => self::todos($data, 'overdue'),
            'vault'         => self::vault($data),
            'dashboard'     => self::dashboard($data),
            'facts'         => implode(' ', array_filter($data['lines'] ?? [], 'is_string')),
            default         => 'I do not have a shortcut for that.',
        };

        return mb_substr($text, 0, 600);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function playing(array $data): string
    {
        $lines = [];
        $spotify = is_array($data['spotify'] ?? null) ? $data['spotify'] : [];
        if (!empty($spotify['denied'])) {
            $lines[] = self::detail($spotify, 'Spotify is not available for this login.');
        } elseif (!empty($spotify['is_playing']) && is_string($spotify['name'] ?? null) && $spotify['name'] !== '') {
            $who = self::names($spotify['artists'] ?? []);
            $lines[] = $who === ''
                ? 'Spotify is playing ' . $spotify['name'] . '.'
                : 'Spotify is playing ' . $spotify['name'] . ' by ' . $who . '.';
        } elseif (!empty($spotify['connected'])) {
            $lines[] = 'Nothing is playing on Spotify.';
        }
        foreach (['jellyfin' => 'Jellyfin', 'plex' => 'Plex'] as $key => $label) {
            $block = is_array($data[$key] ?? null) ? $data[$key] : [];
            if (!empty($block['denied'])) {
                $lines[] = self::detail($block, $label . ' is not available for this login.');
                continue;
            }
            $titles = self::names($block['titles'] ?? []);
            if ($titles !== '') {
                $lines[] = $label . ' is playing ' . $titles . '.';
            }
        }
        if ($lines === []) {
            return 'Nothing is playing.';
        }

        return implode(' ', $lines);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function host(array $data): string
    {
        if (!empty($data['denied'])) {
            return self::detail($data, 'Host status is not available for this login.');
        }
        if (empty($data['ok'])) {
            $detail = trim((string) ($data['detail'] ?? ''));

            return $detail !== '' ? $detail : 'Host status is not available.';
        }
        $name = trim((string) ($data['hostname'] ?? ''));
        $bits = [];
        if ($name !== '') {
            $bits[] = $name;
        }
        if (isset($data['cpu_percent']) && is_numeric($data['cpu_percent'])) {
            $bits[] = 'CPU ' . self::percent($data['cpu_percent']) . ' percent';
        }
        if (isset($data['memory_percent']) && is_numeric($data['memory_percent'])) {
            $bits[] = 'memory ' . self::percent($data['memory_percent']) . ' percent';
        }
        if ($bits === []) {
            return 'The host answered, with no CPU or memory reading.';
        }

        return 'Host ' . implode(', ', $bits) . '.';
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function homelab(array $data): string
    {
        $unraid = is_array($data['unraid'] ?? null) ? $data['unraid'] : [];
        if (!empty($unraid['denied'])) {
            return self::detail($unraid, 'Unraid is not available for this login.');
        }
        if (empty($unraid['configured'])) {
            $detail = trim((string) ($unraid['detail'] ?? ''));

            return $detail !== '' ? $detail : 'Unraid is not connected.';
        }
        $name = trim((string) ($unraid['hostname'] ?? ''));
        $state = trim((string) ($unraid['array'] ?? ''));
        $online = !empty($unraid['online']) ? 'online' : 'offline';
        $line = 'Unraid';
        if ($name !== '') {
            $line .= ' ' . $name;
        }
        $line .= ' is ' . $online;
        if ($state !== '') {
            $line .= ', array ' . $state;
        }

        return $line . '.';
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function todos(array $data, string $kind): string
    {
        if (!empty($data['denied'])) {
            return self::detail($data, 'Todos are not available for this login.');
        }
        $count = (int) ($data['count'] ?? 0);
        if ($count === 0) {
            return $kind === 'overdue' ? 'No overdue todos.' : 'No open todos.';
        }
        $word = $kind === 'overdue' ? 'overdue todos' : 'open todos';
        if ($count >= 50) {
            $label = '50 or more ' . $word;
        } else {
            $label = $count === 1
                ? ($kind === 'overdue' ? '1 overdue todo' : '1 open todo')
                : ($count . ' ' . $word);
        }
        $titles = [];
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $due = trim((string) ($item['due_date'] ?? ''));
            $titles[] = $due !== '' ? $title . ' due ' . $due : $title;
            if (count($titles) >= 5) {
                break;
            }
        }
        if ($titles === []) {
            return $label . '.';
        }

        return $label . ': ' . implode('; ', $titles) . '.';
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function vault(array $data): string
    {
        if (!empty($data['denied'])) {
            return self::detail($data, 'Vault search is not available for this login.');
        }
        $count = (int) ($data['count'] ?? 0);
        $query = trim((string) ($data['q'] ?? ''));
        if ($count === 0) {
            return $query === '' ? 'No vault pages matched.' : 'No vault pages matched ' . $query . '.';
        }
        $titles = self::names(array_map(
            static fn (mixed $hit): string => is_array($hit) ? (string) ($hit['title'] ?? '') : '',
            is_array($data['hits'] ?? null) ? array_slice($data['hits'], 0, 5) : []
        ));
        $label = $count === 1 ? '1 vault page' : $count . ' vault pages';

        return $titles === '' ? $label . '.' : $label . ': ' . $titles . '.';
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function dashboard(array $data): string
    {
        $parts = [];
        foreach (['now_playing', 'host', 'homelab', 'todos_open', 'todos_overdue'] as $key) {
            if (!is_array($data[$key] ?? null)) {
                continue;
            }
            $parts[] = self::speak($key, $data[$key]);
        }
        if ($parts === []) {
            return 'The dashboard has nothing to report.';
        }

        return implode(' ', $parts);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function detail(array $data, string $fallback): string
    {
        $detail = trim((string) ($data['detail'] ?? ''));

        return $detail !== '' ? $detail : $fallback;
    }

    private static function percent(mixed $value): string
    {
        return (string) (int) round((float) $value);
    }

    /**
     * @param mixed $names
     */
    private static function names(mixed $names): string
    {
        if (!is_array($names)) {
            return '';
        }
        $out = [];
        foreach ($names as $name) {
            if (!is_string($name)) {
                continue;
            }
            $name = trim($name);
            if ($name !== '') {
                $out[] = $name;
            }
        }

        return implode(', ', array_slice($out, 0, 5));
    }
}
