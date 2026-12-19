<?php

declare(strict_types=1);

namespace Dashboard\Agents;

/**
 * Merges dashboard routing into the interactive OpenCode config.
 * The review directory is never written.
 */
final class OpenCodeConfigSync
{
    public const DEFAULT_PATH = Command::OPENCODE_CONFIG;

    public const PATH = self::DEFAULT_PATH;

    /** @var list<string> */
    public const PLUGINS = ['opencode-auto-model', 'opencode-auto-router'];

    /** @var list<string> */
    public const ROLES = ['plan', 'build', 'explore', 'review'];

    /** @var list<string> */
    public const TIERS = ['simple', 'medium', 'complex', 'reasoning'];

    public static function virtualModel(string $plugin): string
    {
        return match ($plugin) {
            'opencode-auto-model' => 'router/auto',
            'opencode-auto-router' => 'auto-router/default',
            default => '',
        };
    }

    /**
     * Managed fragment only. Provider keys and secrets stay out of the preview.
     *
     * @param array<string, mixed> $view
     * @return array<string, mixed>
     */
    public static function preview(array $view): array
    {
        $out = ['model' => (string) ($view['model'] ?? '')];
        $small = (string) ($view['small_model'] ?? '');
        if ($small !== '') {
            $out['small_model'] = $small;
        }
        $agents = [];
        $roles = is_array($view['agent_models'] ?? null) ? $view['agent_models'] : [];
        foreach (self::ROLES as $role) {
            $picked = trim((string) ($roles[$role] ?? ''));
            if ($picked !== '') {
                $agents[$role] = ['model' => $picked];
            }
        }
        if ($agents !== []) {
            $out['agent'] = $agents;
        }
        $entry = self::pluginEntry($view);
        $out['plugins'] = $entry === null ? [] : [$entry];

        return $out;
    }

    /**
     * @return array{synced: bool, notice: string}
     */
    public static function status(?string $path = null): array
    {
        $path ??= self::PATH;
        if (self::linked($path) || !self::writable($path)) {
            return ['synced' => false, 'notice' => self::unwritable($path)];
        }
        if (is_file($path) && self::read($path) === null) {
            return ['synced' => false, 'notice' => self::invalid($path)];
        }

        return ['synced' => true, 'notice' => ''];
    }

    /**
     * @param array<string, mixed> $view
     * @return array{synced: bool, notice: string, preview: array<string, mixed>}
     */
    public static function apply(array $view, ?string $path = null): array
    {
        $path ??= self::PATH;
        $preview = self::preview($view);
        if (self::linked($path)) {
            return ['synced' => false, 'notice' => self::unwritable($path), 'preview' => $preview];
        }
        $ready = self::status($path);
        if (!$ready['synced']) {
            return ['synced' => false, 'notice' => $ready['notice'], 'preview' => $preview];
        }
        $loaded = [];
        if (is_file($path)) {
            $decoded = self::read($path);
            if (!is_array($decoded)) {
                return ['synced' => false, 'notice' => self::invalid($path), 'preview' => $preview];
            }
            $loaded = $decoded;
        }
        $next = self::mergeFile($loaded, $view);
        $json = json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || !self::replace($path, $json)) {
            return ['synced' => false, 'notice' => self::unwritable($path), 'preview' => $preview];
        }

        return ['synced' => true, 'notice' => '', 'preview' => $preview];
    }

    /**
     * @param array<string, mixed> $loaded
     * @param array<string, mixed> $view
     * @return array<string, mixed>
     */
    public static function mergeFile(array $loaded, array $view): array
    {
        $loaded['model'] = (string) ($view['model'] ?? '');
        $small = (string) ($view['small_model'] ?? '');
        if ($small === '') {
            unset($loaded['small_model']);
        } else {
            $loaded['small_model'] = $small;
        }
        $roles = is_array($view['agent_models'] ?? null) ? $view['agent_models'] : [];
        if (!array_key_exists('agent', $loaded) || is_array($loaded['agent'])) {
            $agents = is_array($loaded['agent'] ?? null) ? $loaded['agent'] : [];
            foreach (self::ROLES as $role) {
                $current = $agents[$role] ?? [];
                if (!is_array($current)) {
                    $current = [];
                }
                $picked = trim((string) ($roles[$role] ?? ''));
                if ($picked === '') {
                    unset($current['model']);
                } else {
                    $current['model'] = $picked;
                }
                if ($current === []) {
                    unset($agents[$role]);
                } else {
                    $agents[$role] = $current;
                }
            }
            if ($agents === []) {
                unset($loaded['agent']);
            } else {
                $loaded['agent'] = $agents;
            }
        }
        $entry = self::pluginEntry($view);
        foreach (['plugins', 'plugin'] as $key) {
            $list = $loaded[$key] ?? [];
            if (!is_array($list) || !array_is_list($list)) {
                continue;
            }
            $kept = [];
            foreach ($list as $item) {
                if (self::managed($item)) {
                    continue;
                }
                $kept[] = $item;
            }
            if ($key === 'plugins' && $entry !== null) {
                $kept[] = $entry;
            }
            if ($kept === []) {
                unset($loaded[$key]);
            } else {
                $loaded[$key] = $kept;
            }
        }
        if ($entry !== null && !isset($loaded['plugins'])) {
            $loaded['plugins'] = [$entry];
        }

        return $loaded;
    }

    /**
     * opencode-auto-model reads options.models (id to when to use it), decider, and fallback.
     * opencode-auto-router reads options.tiers and fallback.
     *
     * @param array<string, mixed> $view
     * @return array{package: string, options: array<string, mixed>}|string|null
     */
    private static function pluginEntry(array $view): array|string|null
    {
        $plugin = (string) ($view['auto_router_plugin'] ?? 'none');
        if (!in_array($plugin, self::PLUGINS, true)) {
            return null;
        }
        $fallback = trim((string) ($view['auto_router_fallback'] ?? ''));
        if ($fallback === '') {
            $fallback = trim((string) ($view['model'] ?? ''));
        }
        // A router id as its own fallback would loop the first decision.
        if ($fallback === self::virtualModel($plugin)) {
            $fallback = '';
        }
        $tiers = [];
        $stored = is_array($view['auto_router_tiers'] ?? null) ? $view['auto_router_tiers'] : [];
        foreach (self::TIERS as $tier) {
            $picked = trim((string) ($stored[$tier] ?? ''));
            if ($picked !== '') {
                $tiers[$tier] = $picked;
            }
        }
        $options = [];
        if ($fallback !== '') {
            $options['fallback'] = $fallback;
        }
        if ($plugin === 'opencode-auto-model') {
            $decider = trim((string) ($view['auto_router_decider'] ?? ''));
            if ($decider !== '') {
                $options['decider'] = $decider;
            }
            if ($tiers !== []) {
                $models = [];
                foreach ($tiers as $tier => $id) {
                    $models[$id] = $tier;
                }
                $options['models'] = $models;
            }
        } elseif ($tiers !== []) {
            $options['tiers'] = $tiers;
        }
        if ($options === []) {
            return $plugin;
        }

        return ['package' => $plugin, 'options' => $options];
    }

    private static function managed(mixed $item): bool
    {
        $name = '';
        if (is_string($item)) {
            $name = $item;
        } elseif (is_array($item)) {
            if (is_string($item['package'] ?? null)) {
                $name = $item['package'];
            } elseif (is_string($item[0] ?? null)) {
                $name = $item[0];
            }
        }
        $name = trim($name);
        foreach (self::PLUGINS as $plugin) {
            if ($name === $plugin || str_starts_with($name, $plugin . '@')) {
                return true;
            }
        }

        return false;
    }

    // A symlink on the file or any parent would let rename() leave this directory.
    private static function linked(string $path): bool
    {
        $current = $path;
        while ($current !== '' && $current !== '.' && $current !== '/') {
            if (is_link($current)) {
                return true;
            }
            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }
            $current = $parent;
        }

        return false;
    }

    private static function writable(string $path): bool
    {
        if (self::linked($path)) {
            return false;
        }
        $dir = dirname($path);
        if (!is_dir($dir) || !is_writable($dir)) {
            return false;
        }
        if (is_file($path)) {
            return is_writable($path);
        }

        return !file_exists($path);
    }

    /**
     * The temp file is mode 0640 before any JSON is written, so a crash cannot leave it world-readable.
     */
    private static function replace(string $path, string $json): bool
    {
        $tmp = dirname($path) . '/.opencode.' . bin2hex(random_bytes(4));
        $mask = umask(0137);
        $handle = @fopen($tmp, 'xb');
        umask($mask);
        if (!is_resource($handle)) {
            return false;
        }
        $ready = false;
        try {
            if (!@chmod($tmp, 0640)) {
                return false;
            }
            $payload = $json . "\n";
            if (@fwrite($handle, $payload) !== strlen($payload) || !@fflush($handle)) {
                return false;
            }
            @fclose($handle);
            $handle = null;
            if (!@rename($tmp, $path)) {
                return false;
            }
            $ready = true;
            @chmod($path, 0640);

            return true;
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
            if (!$ready) {
                @unlink($tmp);
            }
        }
    }

    /** @return array<string, mixed>|null */
    private static function read(string $path): ?array
    {
        $raw = @file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw);
        if (!$decoded instanceof \stdClass) {
            return null;
        }
        $object = json_decode($raw, true);

        return is_array($object) ? $object : null;
    }

    private static function unwritable(string $path): string
    {
        return 'OpenCode config at ' . $path . ' could not be updated. Settings are saved. The file was left as it is.';
    }

    private static function invalid(string $path): string
    {
        return 'OpenCode config at ' . $path . ' is not a JSON object, so it was left as it is. Settings are saved.';
    }
}
