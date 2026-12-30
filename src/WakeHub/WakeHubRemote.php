<?php

declare(strict_types=1);

namespace Dashboard\WakeHub;

use Dashboard\Support\ValidationException;

/**
 * Remote keys, app ids, and text for a Roku, Samsung, or Android TV.
 * The allowlists match Wake Hub so a bad value never leaves the dashboard.
 */
final class WakeHubRemote
{
    public const UPDATE = 'Update Wake Hub to use this.';

    public const ROKU_TUNE_UPDATE = 'Update Wake Hub to tune channels on Roku.';

    public const TEXT_MAX = 200;

    public const KEY_SEQUENCE_MAX = 16;

    public const ICON_MAX_BYTES = 262144;

    public const ICON_TYPES = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp'];

    public const ROKU_KEYS = [
        'Home', 'Rev', 'Fwd', 'Play', 'Select', 'Left', 'Right', 'Down', 'Up', 'Back',
        'InstantReplay', 'Info', 'Backspace', 'Search', 'Enter', 'FindRemote',
        'VolumeDown', 'VolumeMute', 'VolumeUp', 'PowerOff', 'PowerOn', 'Power',
        'ChannelUp', 'ChannelDown', 'InputTuner', 'InputHDMI1', 'InputHDMI2',
        'InputHDMI3', 'InputHDMI4', 'InputAV1',
    ];

    public const ROKU_OFF_KEYS = ['PowerOff', 'Power'];

    public const ANDROID_KEYS = [
        'Home' => 'KEYCODE_HOME', 'Back' => 'KEYCODE_BACK', 'Up' => 'KEYCODE_DPAD_UP',
        'Down' => 'KEYCODE_DPAD_DOWN', 'Left' => 'KEYCODE_DPAD_LEFT', 'Right' => 'KEYCODE_DPAD_RIGHT',
        'Select' => 'KEYCODE_DPAD_CENTER', 'Enter' => 'KEYCODE_ENTER', 'Menu' => 'KEYCODE_MENU',
        'Search' => 'KEYCODE_SEARCH', 'Play' => 'KEYCODE_MEDIA_PLAY', 'Pause' => 'KEYCODE_MEDIA_PAUSE',
        'PlayPause' => 'KEYCODE_MEDIA_PLAY_PAUSE', 'Stop' => 'KEYCODE_MEDIA_STOP',
        'Next' => 'KEYCODE_MEDIA_NEXT', 'Previous' => 'KEYCODE_MEDIA_PREVIOUS',
        'Rewind' => 'KEYCODE_MEDIA_REWIND', 'FastForward' => 'KEYCODE_MEDIA_FAST_FORWARD',
        'VolumeUp' => 'KEYCODE_VOLUME_UP', 'VolumeDown' => 'KEYCODE_VOLUME_DOWN',
        'VolumeMute' => 'KEYCODE_VOLUME_MUTE', 'Mute' => 'KEYCODE_MUTE',
        'Wake' => 'KEYCODE_WAKEUP', 'Sleep' => 'KEYCODE_SLEEP',
        'ChannelUp' => 'KEYCODE_CHANNEL_UP', 'ChannelDown' => 'KEYCODE_CHANNEL_DOWN',
        'Info' => 'KEYCODE_INFO', 'Guide' => 'KEYCODE_GUIDE', 'Settings' => 'KEYCODE_SETTINGS',
        'Tv' => 'KEYCODE_TV', 'Input' => 'KEYCODE_TV_INPUT', 'Delete' => 'KEYCODE_DEL',
        '0' => 'KEYCODE_0', '1' => 'KEYCODE_1', '2' => 'KEYCODE_2', '3' => 'KEYCODE_3',
        '4' => 'KEYCODE_4', '5' => 'KEYCODE_5', '6' => 'KEYCODE_6', '7' => 'KEYCODE_7',
        '8' => 'KEYCODE_8', '9' => 'KEYCODE_9',
    ];

    public const ANDROID_OFF_KEYS = ['Sleep'];

    public const SAMSUNG_OFF_KEYS = ['KEY_POWER', 'KEY_POWEROFF'];

    public const MEDIA_TYPES = ['movie', 'series', 'season', 'episode', 'shortFormVideo', 'tvSpecial'];

    public const SEARCH_TYPES = ['movie', 'tv-show', 'person', 'channel', 'game'];

    public const EVENTS = ['press', 'down', 'up'];

    /**
     * @param array<string, mixed> $input
     * @return array{keys: list<string>, event: string, delay_ms: int, confirm: bool}
     */
    public static function keys(string $kind, array $input): array
    {
        $sequence = [];
        if (isset($input['keys'])) {
            if (!is_array($input['keys']) || !array_is_list($input['keys'])) {
                throw ValidationException::withFields(['keys' => 'keys must be a list.']);
            }
            foreach ($input['keys'] as $one) {
                $sequence[] = self::key($kind, $one);
            }
        }
        if (array_key_exists('key', $input) && $input['key'] !== null && $input['key'] !== '') {
            $sequence[] = self::key($kind, $input['key']);
        }
        if ($sequence === []) {
            throw ValidationException::withFields(['key' => 'Send key or keys.']);
        }
        if (count($sequence) > self::KEY_SEQUENCE_MAX) {
            throw ValidationException::withFields(['keys' => 'A key sequence is limited to ' . self::KEY_SEQUENCE_MAX . ' keys.']);
        }
        $event = strtolower(trim((string) ($input['event'] ?? 'press')));
        if ($kind === 'samsung') {
            $event = 'press';
        } elseif (!in_array($event, self::EVENTS, true)) {
            throw ValidationException::withFields(['event' => 'event must be press, down, or up.']);
        }
        $delay = self::delay($kind, $input['delay_ms'] ?? null, 80, $kind === 'roku' ? 400 : 400);
        $confirm = ($input['confirm'] ?? false) === true;
        if (self::needsConfirm($kind, $sequence) && $confirm !== true) {
            throw new WakeHubException(
                'That key can turn the TV off. Set confirm to true to send it.',
                'confirmation_required',
                409,
                ['keys' => $sequence]
            );
        }

        return ['keys' => $sequence, 'event' => $event, 'delay_ms' => $delay, 'confirm' => $confirm];
    }

    public static function key(string $kind, mixed $value): string
    {
        if ($kind === 'roku') {
            return self::rokuKey($value);
        }
        if ($kind === 'android_tv') {
            return self::androidKey($value);
        }
        if ($kind === 'samsung') {
            $text = trim((string) $value);
            if (preg_match('/^KEY_[A-Z0-9_]{1,32}$/', $text) !== 1) {
                throw ValidationException::withFields(['key' => 'key must look like KEY_VOLUP.']);
            }

            return $text;
        }

        throw ValidationException::withFields(['device_id' => 'Remote keys are for a Roku, Samsung, or Android TV.']);
    }

    /** @param list<string> $keys */
    public static function needsConfirm(string $kind, array $keys): bool
    {
        $hold = match ($kind) {
            'roku' => self::ROKU_OFF_KEYS,
            'android_tv' => self::ANDROID_OFF_KEYS,
            'samsung' => self::SAMSUNG_OFF_KEYS,
            default => [],
        };
        foreach ($keys as $key) {
            if (in_array($key, $hold, true)) {
                return true;
            }
        }

        return false;
    }

    public static function text(string $kind, mixed $value): string
    {
        if ($kind !== 'roku' && $kind !== 'android_tv') {
            throw ValidationException::withFields(['device_id' => 'Text is for a Roku or Android TV.']);
        }
        $text = (string) $value;
        if ($text === '') {
            throw ValidationException::withFields(['text' => 'text cannot be empty.']);
        }
        if (mb_strlen($text) > self::TEXT_MAX) {
            throw ValidationException::withFields(['text' => 'text is limited to ' . self::TEXT_MAX . ' characters.']);
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $text) === 1) {
            throw ValidationException::withFields(['text' => 'text cannot include control characters.']);
        }

        return $text;
    }

    public const CHANNEL = '/^[0-9]{1,4}(?:\.[0-9]{1,2})?$/';

    public const CANNOT_TUNE = 'This device cannot tune channels';

    /**
     * @param list<array<string, mixed>> $apps
     */
    public static function resolveApp(string $kind, array $apps, string $query): string
    {
        $want = mb_strtolower(trim($query));
        if ($want === '') {
            throw ValidationException::withFields(['app' => 'Name an app.']);
        }
        $exact = [];
        $prefix = [];
        foreach ($apps as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['id'] ?? $row['app_id'] ?? $row['package'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            if ($id === '') {
                continue;
            }
            $label = $name !== '' ? $name : $id;
            $folded = mb_strtolower($label);
            $idFold = mb_strtolower($id);
            if ($folded === $want || $idFold === $want) {
                $exact[$id] = $label;
            } elseif (str_starts_with($folded, $want) || str_starts_with($idFold, $want)) {
                $prefix[$id] = $label;
            }
        }
        $hits = $exact !== [] ? $exact : $prefix;
        if (count($hits) === 1) {
            $id = (string) array_key_first($hits);

            return $kind === 'roku' ? self::rokuAppId($id) : self::androidLaunch($id);
        }
        if ($hits === []) {
            throw ValidationException::withFields(['app' => 'No app named ' . trim($query) . '.']);
        }
        $names = array_values($hits);
        throw ValidationException::withFields(['app' => 'Several apps match: ' . implode(', ', $names) . '.']);
    }

    public static function looksLikeAppId(string $kind, string $value): bool
    {
        $text = trim($value);
        if ($kind === 'roku') {
            return preg_match('/^(?:dev|[0-9]{1,16})$/', $text) === 1;
        }
        if ($kind === 'android_tv') {
            return preg_match('/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/', $text) === 1
                || preg_match('/^[a-z][a-z0-9+.-]*:\/\/[^\s]{1,240}$/', $text) === 1;
        }

        return false;
    }

    public static function channel(mixed $value): string
    {
        $text = trim((string) $value);
        if (preg_match(self::CHANNEL, $text) !== 1) {
            throw ValidationException::withFields(['channel' => 'channel must be digits, with an optional subchannel such as 5.1.']);
        }

        return $text;
    }

    /**
     * @return list<string>
     */
    public static function tuneKeys(string $kind, string $channel): array
    {
        $channel = self::channel($channel);
        $keys = [];
        if ($kind === 'android_tv') {
            if (str_contains($channel, '.')) {
                return [];
            }
            foreach (str_split($channel) as $char) {
                $keys[] = $char;
            }
            $keys[] = 'Enter';

            return $keys;
        }
        if ($kind === 'samsung') {
            foreach (str_split($channel) as $char) {
                $keys[] = $char === '.' ? 'KEY_MINUS' : 'KEY_' . $char;
            }
            $keys[] = 'KEY_ENTER';

            return $keys;
        }

        throw ValidationException::withFields(['device_id' => self::CANNOT_TUNE]);
    }

    public static function rokuAppId(mixed $value): string
    {
        $text = trim((string) $value);
        if (preg_match('/^(?:dev|[0-9]{1,16})$/', $text) !== 1) {
            throw ValidationException::withFields(['app_id' => 'Roku app id must be digits or dev.']);
        }

        return $text;
    }

    public static function androidLaunch(mixed $value): string
    {
        $text = trim((string) $value);
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/', $text) === 1) {
            return $text;
        }
        if (preg_match('/^[a-z][a-z0-9+.-]*:\/\/[^\s]{1,240}$/', $text) === 1) {
            return $text;
        }

        throw ValidationException::withFields(['app' => 'Android TV launch target must be a package name or a deep link.']);
    }

    public static function contentId(mixed $value): string
    {
        $text = trim((string) $value);
        if (preg_match('/^[A-Za-z0-9._:~-]{1,255}$/', $text) !== 1) {
            throw ValidationException::withFields(['content_id' => 'content id must be 1 to 255 letters, digits, or ._:-~']);
        }

        return $text;
    }

    public static function mediaType(mixed $value): string
    {
        $text = trim((string) $value);
        if (!in_array($text, self::MEDIA_TYPES, true)) {
            throw ValidationException::withFields(['media_type' => 'media type must be movie, series, season, episode, shortFormVideo, or tvSpecial.']);
        }

        return $text;
    }

    /**
     * @param mixed $value
     * @return array<string, string>
     */
    public static function inputParams(mixed $value): array
    {
        if (!is_array($value) || $value === [] || array_is_list($value)) {
            throw ValidationException::withFields(['params' => 'input needs at least one named parameter.']);
        }
        if (count($value) > 16) {
            throw ValidationException::withFields(['params' => 'input is limited to 16 parameters.']);
        }
        $cleaned = [];
        foreach ($value as $rawKey => $rawValue) {
            $name = trim((string) $rawKey);
            if (preg_match('/^[A-Za-z][A-Za-z0-9._-]{0,63}$/', $name) !== 1) {
                throw ValidationException::withFields(['params' => 'input names must start with a letter and stay short.']);
            }
            $text = (string) ($rawValue ?? '');
            if (strlen($text) > 255 || preg_match('/[\x00-\x1f\x7f]/', $text) === 1) {
                throw ValidationException::withFields(['params' => 'input values must be short plain text.']);
            }
            $cleaned[$name] = $text;
        }

        return $cleaned;
    }

    /**
     * @return array{keyword: string, type?: string, title?: string, season?: string}
     */
    public static function search(mixed $keyword, mixed $kind = null, mixed $title = null, mixed $season = null): array
    {
        $word = trim((string) $keyword);
        if ($word === '' || mb_strlen($word) > 80 || preg_match('/[\x00-\x1f\x7f]/', $word) === 1) {
            throw ValidationException::withFields(['keyword' => 'search needs a short keyword.']);
        }
        $params = ['keyword' => $word];
        if ($kind !== null && $kind !== '') {
            $text = trim((string) $kind);
            if (!in_array($text, self::SEARCH_TYPES, true)) {
                throw ValidationException::withFields(['type' => 'search type must be movie, tv-show, person, channel, or game.']);
            }
            $params['type'] = $text;
        }
        if ($title !== null && $title !== '') {
            $text = trim((string) $title);
            if (mb_strlen($text) > 80 || preg_match('/[\x00-\x1f\x7f]/', $text) === 1) {
                throw ValidationException::withFields(['title' => 'search title is too long.']);
            }
            $params['title'] = $text;
        }
        if ($season !== null && $season !== '') {
            $text = trim((string) $season);
            if (preg_match('/^[0-9]+$/', $text) !== 1 || (int) $text < 1 || (int) $text > 99) {
                throw ValidationException::withFields(['season' => 'search season must be 1 to 99.']);
            }
            $params['season'] = $text;
        }

        return $params;
    }

    public static function pairCode(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $text = strtoupper(trim((string) $value));
        if (preg_match('/^[0-9A-F]{6}$/', $text) !== 1) {
            throw ValidationException::withFields(['code' => 'pairing code must be 6 hex characters.']);
        }

        return $text;
    }

    public static function delay(string $kind, mixed $value, int $default, int $maximum): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_bool($value) || (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1))) {
            throw ValidationException::withFields(['delay_ms' => 'delay_ms must be a number of milliseconds.']);
        }
        $delay = (int) $value;
        if ($delay < 0 || $delay > $maximum) {
            throw ValidationException::withFields(['delay_ms' => 'delay_ms must be between 0 and ' . $maximum . ' milliseconds.']);
        }

        return $delay;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{app_id: string, content_type: string, size: int, bytes: string}
     */
    public static function icon(array $payload): array
    {
        $appId = self::rokuAppId($payload['app_id'] ?? '');
        $kind = strtolower(trim((string) ($payload['content_type'] ?? '')));
        if (!in_array($kind, self::ICON_TYPES, true)) {
            throw new WakeHubException('The app icon was not an image.', 'wakehub_invalid', 502);
        }
        $raw = (string) ($payload['data_base64'] ?? '');
        $bytes = base64_decode($raw, true);
        if (!is_string($bytes) || $bytes === '') {
            throw new WakeHubException('The app icon was not an image.', 'wakehub_invalid', 502);
        }
        if (strlen($bytes) > self::ICON_MAX_BYTES) {
            throw new WakeHubException('The app icon was larger than the size cap.', 'wakehub_invalid', 502);
        }
        $seen = self::imageType($bytes);
        if ($seen === null) {
            throw new WakeHubException('The app icon was not an image.', 'wakehub_invalid', 502);
        }
        $type = $kind === 'image/jpg' ? 'image/jpeg' : $kind;
        if ($type !== $seen && !($type === 'image/jpeg' && $seen === 'image/jpeg')) {
            throw new WakeHubException('The app icon was not an image.', 'wakehub_invalid', 502);
        }

        return ['app_id' => $appId, 'content_type' => $seen, 'size' => strlen($bytes), 'bytes' => $bytes];
    }

    public static function older(WakeHubException $e): bool
    {
        $hub = (int) ($e->extra['hub_status'] ?? 0);

        return in_array($e->status, [404, 405], true) || in_array($hub, [404, 405], true);
    }

    public static function missing(): WakeHubException
    {
        return new WakeHubException(self::UPDATE, 'wakehub_update', 409);
    }

    public static function rokuTuneMissing(): WakeHubException
    {
        return new WakeHubException(self::ROKU_TUNE_UPDATE, 'wakehub_update', 409);
    }

    /** A hub that cannot tune says so itself. A missing route is an older hub. */
    public static function rokuTuneOlder(WakeHubException $e): bool
    {
        if (str_contains($e->getMessage(), self::CANNOT_TUNE)) {
            return false;
        }
        if (self::older($e)) {
            return true;
        }
        $text = strtolower($e->getMessage() . ' ' . $e->codeName);

        return str_contains($text, 'unknown action') || str_contains($text, 'unknown_action');
    }

    private static function rokuKey(mixed $value): string
    {
        $raw = (string) $value;
        $text = trim($raw);
        if (in_array($text, self::ROKU_KEYS, true)) {
            return $text;
        }
        $lit = str_starts_with($raw, 'Lit_') ? $raw : $text;
        if (str_starts_with($lit, 'Lit_') && strlen($lit) > 4) {
            $char = substr($lit, 4);
            if (strlen($char) === 1 && preg_match('/[\x00-\x1f\x7f]/', $char) !== 1) {
                return 'Lit_' . $char;
            }
            throw ValidationException::withFields(['key' => 'Roku Lit_ keys take one character.']);
        }

        throw ValidationException::withFields(['key' => 'Roku key is not in the documented remote set.']);
    }

    private static function androidKey(mixed $value): string
    {
        $text = trim((string) $value);
        if (isset(self::ANDROID_KEYS[$text])) {
            return $text;
        }
        $upper = strtoupper($text);
        foreach (self::ANDROID_KEYS as $name => $code) {
            if ($upper === $code || $upper === strtoupper($name)) {
                return $name;
            }
        }

        throw ValidationException::withFields(['key' => 'Android TV key is not in the allowlist.']);
    }

    private static function imageType(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return 'image/png';
        }
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) {
            return 'image/gif';
        }
        if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }
}
