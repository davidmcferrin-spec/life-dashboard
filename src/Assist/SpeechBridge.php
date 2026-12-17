<?php

declare(strict_types=1);

namespace Dashboard\Assist;

use Dashboard\Speech\SpeechTranscriber;
use Dashboard\Speech\SpeechUnavailableException;
use Dashboard\Support\ValidationException;

/**
 * Optional local speech URLs. A blank URL leaves recognition and speech to the browser,
 * or to a whisper binary already installed on this machine.
 */
final class SpeechBridge
{
    public function __construct(
        private readonly ModelTransport $http,
        private readonly AssistConfig $config,
        private readonly ?SpeechTranscriber $whisper = null,
    ) {}

    /**
     * @return array{text: string}
     */
    public function transcribeRequest(): array
    {
        if ($this->config->sttUrl === '') {
            return ($this->whisper ?? SpeechTranscriber::make())->fromRequest();
        }
        $clip = self::clip();
        $headers = ['Accept' => 'application/json', 'Content-Type' => $clip['mime']];
        if ($this->config->sttToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->config->sttToken;
        }
        $res = $this->http->post($this->config->sttUrl, $headers, $clip['bytes'], 30, $this->config->sttToken);
        if ($res['status'] === 0) {
            throw new SpeechUnavailableException('The speech service did not answer.');
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new SpeechUnavailableException('The speech service returned an error.');
        }
        $text = self::transcript($res['json']);
        if ($text === '') {
            throw ValidationException::withFields(['audio' => 'The speech service returned no text.']);
        }

        return ['text' => $text];
    }

    /**
     * @return array{engine: string, text: string, mime?: string, audio_base64?: string}
     */
    public function speak(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            throw ValidationException::withFields(['text' => 'Nothing to speak.']);
        }
        $text = mb_substr($text, 0, 600);
        if ($this->config->ttsUrl === '') {
            return ['engine' => 'browser', 'text' => $text];
        }
        $body = json_encode(['text' => $text], JSON_THROW_ON_ERROR);
        $headers = ['Accept' => 'audio/wav, audio/mpeg, application/json', 'Content-Type' => 'application/json'];
        if ($this->config->ttsToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->config->ttsToken;
        }
        $res = $this->http->post($this->config->ttsUrl, $headers, $body, 30, $this->config->ttsToken);
        if ($res['status'] < 200 || $res['status'] >= 300 || $res['raw'] === '') {
            return ['engine' => 'browser', 'text' => $text];
        }
        $type = strtolower($res['content_type']);
        if (str_contains($type, 'audio/wav') || str_contains($type, 'audio/mpeg') || str_contains($type, 'audio/mp3')) {
            return [
                'engine'       => 'local',
                'text'         => $text,
                'mime'         => str_contains($type, 'mpeg') || str_contains($type, 'mp3') ? 'audio/mpeg' : 'audio/wav',
                'audio_base64' => base64_encode($res['raw']),
            ];
        }
        $json = $res['json'];
        if (is_array($json) && is_string($json['audio_base64'] ?? null) && $json['audio_base64'] !== '') {
            $mime = is_string($json['mime'] ?? null) && str_starts_with($json['mime'], 'audio/') ? $json['mime'] : 'audio/wav';

            return [
                'engine'       => 'local',
                'text'         => $text,
                'mime'         => $mime,
                'audio_base64' => $json['audio_base64'],
            ];
        }

        return ['engine' => 'browser', 'text' => $text];
    }

    /**
     * @param array<string, mixed>|null $json
     */
    public static function transcript(?array $json): string
    {
        if ($json === null) {
            return '';
        }
        foreach (['text', 'transcript'] as $key) {
            if (is_string($json[$key] ?? null) && trim($json[$key]) !== '') {
                return mb_substr(trim($json[$key]), 0, 500);
            }
        }

        return '';
    }

    /**
     * @return array{bytes: string, mime: string}
     */
    private static function clip(): array
    {
        $file = $_FILES['audio'] ?? null;
        if (is_array($file) && is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw ValidationException::withFields(['audio' => 'The audio upload did not finish.']);
            }
            $bytes = file_get_contents((string) $file['tmp_name']);
            $mime = (string) ($file['type'] ?? 'application/octet-stream');

            return self::checked(is_string($bytes) ? $bytes : '', $mime);
        }
        $raw = file_get_contents('php://input');
        $raw = is_string($raw) ? $raw : '';
        $type = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
        if (str_contains($type, 'application/json') || str_starts_with(ltrim($raw), '{')) {
            $parsed = SpeechTranscriber::bytesFromJson($raw);

            return self::checked($parsed['bytes'], $parsed['mime']);
        }
        $mime = str_starts_with($type, 'audio/') ? $type : 'application/octet-stream';

        return self::checked($raw, $mime);
    }

    /**
     * @return array{bytes: string, mime: string}
     */
    private static function checked(string $bytes, string $mime): array
    {
        if ($bytes === '') {
            throw ValidationException::withFields(['audio' => 'Choose an audio file.']);
        }
        if (strlen($bytes) > SpeechTranscriber::MAX_BYTES) {
            throw ValidationException::withFields(['audio' => 'Audio must be 8 MB or smaller.']);
        }

        return ['bytes' => $bytes, 'mime' => $mime];
    }
}
