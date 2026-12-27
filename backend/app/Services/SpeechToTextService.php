<?php

namespace App\Services;

use App\Exceptions\AiNotConfiguredException;
use Illuminate\Support\Facades\Http;

/**
 * Transcribes Telegram voice notes and audio files with the configured
 * NVIDIA speech-to-text endpoint.
 */
final class SpeechToTextService
{
    public function configured(): bool
    {
        return trim((string) config('services.nvidia.key')) !== ''
            && trim((string) config('services.nvidia.transcription_model')) !== '';
    }

    /**
     * @return array{text: string, language: string, model: string}
     */
    public function transcribe(string $binary, string $mime, string $filename = 'audio.ogg'): array
    {
        if (! $this->configured()) {
            throw new AiNotConfiguredException;
        }

        $apiKey = trim((string) config('services.nvidia.key'));
        $baseUrl = rtrim((string) config('services.nvidia.base_url'), '/');
        $model = trim((string) config('services.nvidia.transcription_model'));
        $language = trim((string) config('services.nvidia.transcription_language', 'es')) ?: 'es';

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout((int) config('services.nvidia.transcription_timeout', 60))
            ->attach('file', $binary, $filename, ['Content-Type' => $mime])
            ->post("{$baseUrl}/audio/transcriptions", [
                'model' => $model,
                'language' => $language,
                'response_format' => 'json',
            ]);

        $response->throw();
        $body = $response->json();
        $text = is_array($body) ? (string) ($body['text'] ?? '') : trim((string) $response->body());

        if (trim($text) === '') {
            throw new \RuntimeException('La transcripción del audio llegó vacía.');
        }

        return [
            'text' => trim($text),
            'language' => $language,
            'model' => $model,
        ];
    }
}
