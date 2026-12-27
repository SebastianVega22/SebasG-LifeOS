<?php

namespace App\Services;

use App\Exceptions\AiNotConfiguredException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

/**
 * Transcribes Telegram voice notes and audio files using NVIDIA's hosted
 * multimodal model (audio input via chat completions).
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
        $wav = $this->toWav($binary, $mime, $filename);

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout((int) config('services.nvidia.transcription_timeout', 60))
            ->post("{$baseUrl}/chat/completions", [
                'model' => $model,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'Transcribe literalmente el audio en su idioma original, sin traducir ni comentar. Devuelve solo el texto hablado, sin comillas ni explicaciones. Si no hay voz, responde con una cadena vacía.',
                        ],
                        [
                            'type' => 'input_audio',
                            'input_audio' => [
                                'data' => base64_encode($wav),
                                'format' => 'wav',
                            ],
                        ],
                    ],
                ]],
                'max_tokens' => 2048,
                'temperature' => 0,
                'chat_template_kwargs' => ['enable_thinking' => false],
            ]);

        $response->throw();
        $content = data_get($response->json(), 'choices.0.message.content');
        $text = is_array($content)
            ? collect($content)->map(fn (mixed $part): string => is_array($part) ? (string) ($part['text'] ?? '') : (string) $part)->implode("\n")
            : (string) $content;
        $text = trim($text, " \t\n\r\0\x0B\"'");

        if ($text === '') {
            throw new \RuntimeException('La transcripción del audio llegó vacía.');
        }

        return [
            'text' => $text,
            'language' => $language,
            'model' => $model,
        ];
    }

    private function toWav(string $binary, string $mime, string $filename): string
    {
        if (str_contains(mb_strtolower($mime), 'wav') || str_ends_with(mb_strtolower($filename), '.wav')) {
            return $binary;
        }

        $directory = sys_get_temp_dir().'/veyra-audio-'.bin2hex(random_bytes(8));
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION)) ?: 'ogg';
        $extension = preg_replace('/[^a-z0-9]/', '', $extension) ?: 'ogg';
        $extension = $extension === 'oga' ? 'ogg' : $extension;
        $input = $directory.'/input.'.$extension;
        $output = $directory.'/output.wav';

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new \RuntimeException('No se pudo preparar el audio temporal.');
        }

        try {
            if (file_put_contents($input, $binary) === false) {
                throw new \RuntimeException('No se pudo guardar el audio temporal.');
            }

            $command = 'ffmpeg -y -i '.escapeshellarg($input)
                .' -ar 16000 -ac 1 -c:a pcm_s16le '.escapeshellarg($output).' 2>&1';
            $result = Process::timeout(30)->run($command);

            if (! $result->successful() || ! is_file($output) || filesize($output) === 0) {
                throw new \RuntimeException('No se pudo convertir el audio a WAV.');
            }

            $wav = file_get_contents($output);

            if ($wav === false || $wav === '') {
                throw new \RuntimeException('No se pudo leer el audio convertido.');
            }

            return $wav;
        } finally {
            @unlink($input);
            @unlink($output);
            @rmdir($directory);
        }
    }
}
