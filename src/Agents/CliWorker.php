<?php

declare(strict_types=1);

namespace Dashboard\Agents;

/**
 * Claude Code and Grok CLI share the OpenCode job queue.
 * API keys stay in the child environment. The argument list is never a shell string.
 */
final class CliWorker
{
    /** @var list<string> */
    public const BACKENDS = ['opencode', 'claude', 'grok'];

    public const OPENCODE_MODEL = '/^[a-z0-9][a-z0-9._-]{0,39}\/[A-Za-z0-9][A-Za-z0-9._:@\/#-]{0,119}$/';

    public const CLI_MODEL = '/^[A-Za-z0-9][A-Za-z0-9._:@\/-]{0,119}$/';

    /** @var list<string> */
    public const SEARCH = [
        '/usr/local/bin',
        '/usr/bin',
        '/var/lib/lifedash/.local/bin',
        '/home/lifedash/.local/bin',
    ];

    public static function label(string $backend): string
    {
        return match ($backend) {
            'claude' => 'Claude Code',
            'grok' => 'Grok CLI',
            default => 'OpenCode',
        };
    }

    public static function missing(string $backend): string
    {
        return self::label($backend) . ' is not installed on this machine yet.';
    }

    public static function modelOk(string $backend, string $model): bool
    {
        if ($model === '' || str_starts_with($model, '-') || str_contains($model, '..') || preg_match('/\s/', $model) === 1) {
            return false;
        }
        if ($backend === 'opencode') {
            return preg_match(self::OPENCODE_MODEL, $model) === 1;
        }
        if ($backend === 'claude' || $backend === 'grok') {
            return preg_match(self::CLI_MODEL, $model) === 1;
        }

        return false;
    }

    public static function providerOf(string $backend, string $model): string
    {
        $slash = strpos($model, '/');
        if ($slash !== false && $slash > 0) {
            return substr($model, 0, $slash);
        }

        return match ($backend) {
            'claude' => 'anthropic',
            'grok' => 'xai',
            default => 'ollama',
        };
    }

    public static function pathOk(string $path, string $name): bool
    {
        if (($name !== 'claude' && $name !== 'grok') || basename($path) !== $name) {
            return false;
        }
        if (strlen($path) > 180 || str_contains($path, '..') || preg_match('/[[:space:][:cntrl:]]/', $path) === 1) {
            return false;
        }
        foreach (self::SEARCH as $dir) {
            if ($path === $dir . '/' . $name) {
                return true;
            }
        }

        // Install roots only. A checkout under repos/ is not a CLI path.
        return preg_match('#^/var/lib/lifedash/\.local/(?:[A-Za-z0-9._-]+/)*' . $name . '$#', $path) === 1;
    }

    public static function knownBinary(string $path): bool
    {
        return self::pathOk($path, 'claude') || self::pathOk($path, 'grok');
    }

    /**
     * Configured path when it is a safe binary, otherwise the first installed search path.
     *
     * @param array<string, mixed> $cfg
     * @param null|callable(string): bool $exists
     */
    public static function chosen(string $backend, array $cfg, ?callable $exists = null): ?string
    {
        if ($backend !== 'claude' && $backend !== 'grok') {
            return null;
        }
        $exists ??= static fn (string $path): bool => is_file($path) && is_executable($path);
        $configured = trim((string) ($cfg[$backend . '_binary'] ?? ''));
        if ($configured !== '') {
            return self::pathOk($configured, $backend) ? $configured : null;
        }
        foreach (self::SEARCH as $dir) {
            $path = $dir . '/' . $backend;
            if ($exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $cfg
     * @param null|callable(string): bool $exists
     */
    public static function installed(string $backend, array $cfg, ?callable $exists = null): bool
    {
        $exists ??= static fn (string $path): bool => is_file($path) && is_executable($path);
        if ($backend === 'opencode') {
            $path = (string) ($cfg['binary'] ?? Command::OPENCODE);

            return Command::opencodePath($path) && $exists($path);
        }
        $path = self::chosen($backend, $cfg, $exists);

        return $path !== null && $exists($path);
    }

    /**
     * @param array<string, mixed> $cfg
     * @param null|callable(string): bool $exists
     * @param null|callable(string): ?string $version
     * @return array{claude: array<string, mixed>, grok: array<string, mixed>}
     */
    public static function status(array $cfg, ?callable $exists = null, ?callable $version = null): array
    {
        $out = [];
        foreach (['claude', 'grok'] as $backend) {
            $installed = self::installed($backend, $cfg, $exists);
            $binary = $installed ? self::chosen($backend, $cfg, $exists) : null;
            $reported = null;
            if ($installed && is_string($binary)) {
                $reported = $version !== null ? $version($binary) : self::version($binary);
            }
            $out[$backend] = [
                'installed' => $installed,
                'binary'    => $binary,
                'version'   => is_string($reported) && $reported !== '' ? $reported : null,
                'model'     => (string) ($cfg[$backend . '_model'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Short timeout so a stuck `opencode models` does not hold the status card.
     *
     * @param list<string> $ollamaModels
     * @param null|callable(): array{code?: int, out?: string} $run
     * @return list<array{provider: string, models: list<string>}>
     */
    public static function providers(string $binary, bool $installed, array $ollamaModels, ?callable $run = null): array
    {
        $ids = [];
        if ($installed && Command::opencodePath($binary)) {
            try {
                $ran = $run !== null ? $run() : (new Command())->run($binary, ['models'], 2, $binary);
            } catch (\Throwable) {
                $ran = ['code' => 1, 'out' => ''];
            }
            if (is_array($ran) && (int) ($ran['code'] ?? 1) === 0) {
                $ids = self::modelIds((string) ($ran['out'] ?? ''));
            }
        }
        if ($ids === []) {
            foreach ($ollamaModels as $name) {
                if (!is_string($name) || $name === '') {
                    continue;
                }
                $id = str_contains($name, '/') ? $name : 'ollama/' . $name;
                if (self::modelOk('opencode', $id)) {
                    $ids[] = $id;
                }
            }
        }

        return self::group($ids);
    }

    /**
     * @param array<string, mixed> $cfg
     * @return array{binary: string, args: list<string>, env: array<string, string>, cwd: string}
     */
    public static function command(string $backend, array $cfg, string $dir, string $prompt): array
    {
        $binary = self::chosen($backend, $cfg);
        if ($binary === null) {
            $binary = self::SEARCH[0] . '/' . $backend;
            if (!self::pathOk($binary, $backend)) {
                throw new \InvalidArgumentException('Unknown CLI.');
            }
        }
        $model = (string) ($cfg['model'] ?? '');
        if ($backend === 'claude') {
            // Flags come first. The prompt follows -- so a leading dash is not a flag.
            $args = ['-p', '--output-format', 'stream-json', '--verbose', '--permission-mode', 'acceptEdits', '--add-dir', $dir];
            if ($model !== '') {
                $args[] = '--model';
                $args[] = $model;
            }
            $args[] = '--';
            $args[] = $prompt;
        } else {
            // --single= keeps a leading dash inside the value.
            $args = [];
            if ($model !== '') {
                $args[] = '--model';
                $args[] = $model;
            }
            $args[] = '--single=' . $prompt;
        }
        $env = [];
        if ($backend === 'claude') {
            $key = (string) ($cfg['anthropic_api_key'] ?? '');
            if ($key !== '') {
                $env['ANTHROPIC_API_KEY'] = $key;
            }
        }
        if ($backend === 'grok') {
            $key = (string) ($cfg['xai_api_key'] ?? '');
            if ($key !== '') {
                $env['XAI_API_KEY'] = $key;
            }
        }

        return [
            'binary' => $binary,
            'args'   => $args,
            'env'    => $env,
            'cwd'    => $dir,
        ];
    }

    /**
     * @return array{
     *   diff: string,
     *   tests: string,
     *   text: string,
     *   tool_output: string,
     *   tool_errors: string,
     *   steps: int,
     *   prompt_tokens: ?int,
     *   completion_tokens: ?int,
     *   total_tokens: ?int,
     *   cost_usd: ?string
     * }
     */
    public static function parse(string $backend, string $stdout): array
    {
        if ($backend === '' || $backend === 'opencode') {
            return OpenCodeOutput::parse($stdout);
        }
        $stdout = mb_substr($stdout, 0, 200000);
        $base = self::blank();
        $pieces = [];
        $result = null;
        $saw = false;
        $trimmed = trim($stdout);
        $decoded = null;
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            try {
                $decoded = json_decode($trimmed, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $decoded = null;
            }
        }
        if (is_array($decoded) && !array_is_list($decoded)) {
            self::applyEvent($base, $decoded, $pieces, $result);
            $saw = true;
        } elseif (is_array($decoded) && array_is_list($decoded)) {
            foreach ($decoded as $item) {
                if (is_array($item) && !array_is_list($item)) {
                    self::applyEvent($base, $item, $pieces, $result);
                    $saw = true;
                }
            }
        } else {
            foreach (preg_split("/\r\n|\n|\r/", $stdout) ?: [] as $line) {
                $line = trim((string) $line);
                if ($line === '' || $line[0] !== '{') {
                    continue;
                }
                try {
                    $row = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    continue;
                }
                if (!is_array($row) || array_is_list($row)) {
                    continue;
                }
                self::applyEvent($base, $row, $pieces, $result);
                $saw = true;
            }
        }
        if (is_string($result) && $result !== '') {
            $base['text'] = $result;
        } elseif ($pieces !== []) {
            $base['text'] = trim(implode("\n", $pieces));
        } elseif (!$saw) {
            $base['text'] = trim($stdout);
        }
        if ($base['steps'] < 1 && $base['text'] !== '') {
            $base['steps'] = 1;
        }
        if ($base['total_tokens'] === null && ($base['prompt_tokens'] !== null || $base['completion_tokens'] !== null)) {
            $base['total_tokens'] = (int) ($base['prompt_tokens'] ?? 0) + (int) ($base['completion_tokens'] ?? 0);
        }
        $base['text'] = mb_substr((string) $base['text'], 0, 12000);
        $base['steps'] = min(100000, (int) $base['steps']);

        return $base;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $obj
     * @param list<string> $pieces
     */
    private static function applyEvent(array &$base, array $obj, array &$pieces, ?string &$result): void
    {
        $type = (string) ($obj['type'] ?? '');
        if (isset($obj['num_turns']) && is_int($obj['num_turns']) && $obj['num_turns'] >= 0) {
            $base['steps'] = $obj['num_turns'];
        } elseif ($type === 'assistant') {
            $base['steps'] = (int) $base['steps'] + 1;
        }
        if ($type === 'result' && is_string($obj['result'] ?? null)) {
            $result = trim($obj['result']);
        }
        foreach (self::textsFrom($obj) as $text) {
            if ($type !== 'result' && !in_array($text, $pieces, true)) {
                $pieces[] = $text;
            }
        }
        $usage = $obj['usage'] ?? null;
        if (!is_array($usage) && isset($obj['message']) && is_array($obj['message'])) {
            $usage = $obj['message']['usage'] ?? null;
        }
        if (is_array($usage)) {
            $prompt = self::count($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? null);
            $completion = self::count($usage['output_tokens'] ?? $usage['completion_tokens'] ?? null);
            $total = self::count($usage['total_tokens'] ?? null);
            if ($prompt !== null) {
                $base['prompt_tokens'] = $prompt;
            }
            if ($completion !== null) {
                $base['completion_tokens'] = $completion;
            }
            if ($total !== null) {
                $base['total_tokens'] = $total;
            }
        }
        $cost = self::money($obj['total_cost_usd'] ?? $obj['cost_usd'] ?? $obj['cost'] ?? null);
        if ($cost !== null) {
            $base['cost_usd'] = $cost;
        }
    }

    /**
     * @param array<string, mixed> $obj
     * @return list<string>
     */
    private static function textsFrom(array $obj): array
    {
        $out = [];
        foreach (['text', 'output', 'response'] as $key) {
            if (isset($obj[$key]) && is_string($obj[$key]) && trim($obj[$key]) !== '') {
                $out[] = trim($obj[$key]);
            }
        }
        $message = $obj['message'] ?? null;
        if (!is_array($message)) {
            return $out;
        }
        $content = $message['content'] ?? null;
        if (is_string($content) && trim($content) !== '') {
            $out[] = trim($content);
        }
        if (!is_array($content)) {
            return $out;
        }
        foreach ($content as $part) {
            if (!is_array($part) || !is_string($part['text'] ?? null)) {
                continue;
            }
            $text = trim($part['text']);
            if ($text !== '') {
                $out[] = $text;
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function modelIds(string $stdout): array
    {
        $ids = [];
        $trimmed = trim($stdout);
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            try {
                $decoded = json_decode($trimmed, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $decoded = null;
            }
            if (is_array($decoded)) {
                $rows = array_is_list($decoded) ? $decoded : ($decoded['models'] ?? $decoded['providers'] ?? []);
                if (is_array($rows)) {
                    foreach ($rows as $row) {
                        $id = is_string($row) ? $row : (is_array($row) ? (string) ($row['id'] ?? $row['model'] ?? $row['name'] ?? '') : '');
                        if (self::modelOk('opencode', $id)) {
                            $ids[] = $id;
                        }
                    }
                }
            }
        }
        if ($ids !== []) {
            return $ids;
        }
        $pattern = '/(?:^|\s)([a-z0-9][a-z0-9._-]{0,39}\/[A-Za-z0-9][A-Za-z0-9._:@\/-]{0,119})(?=\s|$)/m';
        if (preg_match_all($pattern, $stdout, $found) < 1) {
            return [];
        }
        foreach ($found[1] as $id) {
            if (is_string($id) && self::modelOk('opencode', $id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param list<string> $ids
     * @return list<array{provider: string, models: list<string>}>
     */
    private static function group(array $ids): array
    {
        $grouped = [];
        foreach ($ids as $id) {
            $provider = self::providerOf('opencode', $id);
            $grouped[$provider][] = $id;
        }
        $out = [];
        foreach ($grouped as $provider => $models) {
            $out[] = ['provider' => $provider, 'models' => array_values(array_unique($models))];
        }

        return $out;
    }

    private static function version(string $binary): ?string
    {
        $ran = (new Command())->run($binary, ['--version'], 2, $binary);
        if ((int) ($ran['code'] ?? 1) !== 0) {
            return null;
        }
        $line = trim(strtok($ran['out'], "\r\n") ?: '');
        if ($line === '' || strlen($line) > 120) {
            return null;
        }

        return $line;
    }

    private static function count(mixed $value): ?int
    {
        if (is_int($value) && $value >= 0 && $value <= 100000000) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    private static function money(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            if ($value < 0 || $value > 1000000) {
                return null;
            }

            return number_format((float) $value, 6, '.', '');
        }
        if (!is_string($value) || preg_match('/^\d+(\.\d{1,6})?$/', $value) !== 1) {
            return null;
        }

        return number_format((float) $value, 6, '.', '');
    }

    /**
     * @return array{
     *   diff: string,
     *   tests: string,
     *   text: string,
     *   tool_output: string,
     *   tool_errors: string,
     *   steps: int,
     *   prompt_tokens: ?int,
     *   completion_tokens: ?int,
     *   total_tokens: ?int,
     *   cost_usd: ?string
     * }
     */
    private static function blank(): array
    {
        return [
            'diff'               => '',
            'tests'              => '',
            'text'               => '',
            'tool_output'        => '',
            'tool_errors'        => '',
            'steps'              => 0,
            'prompt_tokens'      => null,
            'completion_tokens'  => null,
            'total_tokens'       => null,
            'cost_usd'           => null,
        ];
    }
}
