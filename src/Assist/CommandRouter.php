<?php

declare(strict_types=1);

namespace Dashboard\Assist;

/**
 * Routine questions that can be answered from dashboard data.
 * Anything else is left for a model.
 */
final class CommandRouter
{
    /**
     * @return array{id: string, query: string}|null
     */
    public static function match(string $raw): ?array
    {
        $text = self::normalize($raw);
        if ($text === '' || mb_strlen($text) > 500) {
            return null;
        }
        if (str_starts_with($text, '/')) {
            return self::slash($text);
        }
        $text = self::unwrap($text);
        if ($text === '') {
            return null;
        }
        $vault = self::vault($text);
        if ($vault !== null) {
            return $vault;
        }
        foreach (self::phrases() as $id => $phrases) {
            if (in_array($text, $phrases, true)) {
                return ['id' => $id, 'query' => ''];
            }
        }
        $topic = FactTopics::direct($raw);

        return $topic === null ? null : ['id' => 'facts', 'query' => $topic];
    }

    private static function normalize(string $raw): string
    {
        $text = str_replace(["\u{2019}", "\u{2018}"], "'", trim($raw));
        $text = mb_strtolower($text);
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $text = preg_replace('/[.?!]+$/u', '', $text) ?? $text;

        return trim($text);
    }

    private static function unwrap(string $text): string
    {
        $text = preg_replace('/^(?:please |hey |ok |show me |show |list |get |check )+/u', '', $text) ?? $text;
        $text = preg_replace('/(?: please| right now| now| today)$/u', '', $text) ?? $text;
        $text = preg_replace('/(?: on spotify| on plex| on jellyfin| on media)$/u', '', $text) ?? $text;

        return trim($text);
    }

    /**
     * @return array{id: string, query: string}|null
     */
    private static function slash(string $text): ?array
    {
        $parts = explode(' ', $text, 2);
        $command = $parts[0];
        $rest = trim($parts[1] ?? '');
        $map = [
            '/playing'   => 'now_playing',
            '/now'       => 'now_playing',
            '/spotify'   => 'now_playing',
            '/media'     => 'now_playing',
            '/host'      => 'host',
            '/unraid'    => 'homelab',
            '/homelab'   => 'homelab',
            '/todos'     => 'todos_open',
            '/tasks'     => 'todos_open',
            '/overdue'   => 'todos_overdue',
            '/dashboard' => 'dashboard',
            '/home'      => 'dashboard',
            '/summary'   => 'dashboard',
            '/status'    => 'dashboard',
        ];
        if (isset($map[$command])) {
            return $rest === '' ? ['id' => $map[$command], 'query' => ''] : null;
        }
        if (in_array($command, ['/vault', '/page', '/lookup'], true)) {
            return self::vaultQuery($rest);
        }

        return null;
    }

    /**
     * @return array{id: string, query: string}|null
     */
    private static function vault(string $text): ?array
    {
        $patterns = [
            '/^vault[: ]+(.+)$/u',
            '/^(?:find|search|lookup|look up) (?:the )?(?:vault |page |pages )(?:for |about )?(.+)$/u',
            '/^what does (?:the )?vault say about (.+)$/u',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $match) === 1) {
                return self::vaultQuery(trim($match[1]));
            }
        }

        return null;
    }

    /**
     * @return array{id: string, query: string}|null
     */
    private static function vaultQuery(string $query): ?array
    {
        $query = trim($query, " \t\"'");
        $len = mb_strlen($query);
        if ($len < 2 || $len > 80) {
            return null;
        }

        return ['id' => 'vault', 'query' => $query];
    }

    /**
     * @return array<string, list<string>>
     */
    private static function phrases(): array
    {
        return [
            'now_playing' => [
                "what's playing",
                "whats playing",
                'what is playing',
                'now playing',
                'currently playing',
                'what song is this',
                'what song is playing',
                'what track is this',
                'what track is playing',
                'what am i listening to',
                "what's on spotify",
                'whats on spotify',
                'what is on spotify',
                "what's on plex",
                'whats on plex',
                "what's on jellyfin",
                'whats on jellyfin',
                'media status',
                'spotify status',
            ],
            'todos_overdue' => [
                'overdue todos',
                'overdue tasks',
                'late todos',
                'past due',
                "what's overdue",
                'whats overdue',
                'what is overdue',
            ],
            'todos_open' => [
                'open todos',
                'open tasks',
                'my todos',
                'my tasks',
                'todo list',
                "what's on my list",
                'whats on my list',
                'what do i have to do',
                'what do i need to do',
            ],
            'host' => [
                'host status',
                "how's the host",
                'how is the host',
                "how's the server",
                'how is the server',
                'server status',
                'machine status',
            ],
            'homelab' => [
                'unraid status',
                "how's unraid",
                'how is unraid',
                'homelab status',
                "how's the homelab",
                'how is the homelab',
                'array status',
                'is unraid up',
                'is the array up',
            ],
            'dashboard' => [
                'dashboard',
                'dashboard status',
                "what's on the dashboard",
                'whats on the dashboard',
                'quick look',
                'status',
            ],
        ];
    }
}
