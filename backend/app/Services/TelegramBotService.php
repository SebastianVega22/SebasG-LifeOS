<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Minimal Telegram Bot API client. Every credential comes from config/env.
 */
final class TelegramBotService
{
    public function configured(): bool
    {
        return trim((string) config('services.telegram.bot_token')) !== '';
    }

    /**
     * @param  array<string, mixed>|null  $replyMarkup
     * @return array<string, mixed>
     */
    public function sendMessage(int|string $chatId, string $text, ?array $replyMarkup = null): array
    {
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
        ];

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        return $this->call('sendMessage', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $showAlert = false): array
    {
        $payload = ['callback_query_id' => $callbackQueryId];

        if ($text !== null && $text !== '') {
            $payload['text'] = $text;
            $payload['show_alert'] = $showAlert;
        }

        return $this->call('answerCallbackQuery', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function editMessageReplyMarkup(int|string $chatId, int $messageId, array $replyMarkup): array
    {
        return $this->call('editMessageReplyMarkup', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => $replyMarkup,
        ]);
    }

    public function getFile(string $fileId): string
    {
        $response = $this->call('getFile', ['file_id' => $fileId]);
        $path = (string) ($response['result']['file_path'] ?? '');

        if ($path === '') {
            throw new \RuntimeException('Telegram did not return a file path.');
        }

        return $path;
    }

    public function downloadFile(string $filePath): string
    {
        $token = $this->token();
        $base = rtrim((string) config('services.telegram.api_base_url'), '/');
        $response = Http::timeout((int) config('services.telegram.timeout', 15))
            ->get("{$base}/file/bot{$token}/".ltrim($filePath, '/'));

        if ($response->failed()) {
            throw new \RuntimeException('Telegram file download failed: '.$response->status());
        }

        return $response->body();
    }

    public function username(): ?string
    {
        $configured = trim((string) config('services.telegram.bot_username'));

        if ($configured !== '') {
            return ltrim($configured, '@');
        }

        if (! $this->configured()) {
            return null;
        }

        try {
            $response = Cache::remember('telegram:bot:me', now()->addHour(), fn (): array => $this->call('getMe'));
            $username = trim((string) ($response['result']['username'] ?? ''));

            return $username !== '' ? $username : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function deepLink(string $startToken): ?string
    {
        $username = $this->username();

        if ($username === null) {
            return null;
        }

        return 'https://t.me/'.$username.'?start='.rawurlencode($startToken);
    }

    /**
     * @return array<string, mixed>
     */
    public function setWebhook(string $url, ?string $secretToken = null): array
    {
        $payload = [
            'url' => $url,
            'allowed_updates' => ['message', 'callback_query'],
        ];

        if ($secretToken !== null && $secretToken !== '') {
            $payload['secret_token'] = $secretToken;
        }

        return $this->call('setWebhook', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteWebhook(): array
    {
        return $this->call('deleteWebhook');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $method, array $payload = []): array
    {
        $token = $this->token();
        $base = rtrim((string) config('services.telegram.api_base_url'), '/');

        $response = Http::timeout((int) config('services.telegram.timeout', 15))
            ->acceptJson()
            ->post("{$base}/bot{$token}/{$method}", $payload);

        if ($response->failed()) {
            $description = (string) ($response->json('description') ?? $response->body());
            throw new \RuntimeException('Telegram API error ('.$method.'): '.$description);
        }

        $json = $response->json();

        if (! is_array($json) || ($json['ok'] ?? false) !== true) {
            $description = is_array($json) ? (string) ($json['description'] ?? 'unknown error') : 'invalid response';
            throw new \RuntimeException('Telegram API error ('.$method.'): '.$description);
        }

        return $json;
    }

    private function token(): string
    {
        $token = trim((string) config('services.telegram.bot_token'));

        if ($token === '') {
            throw new \RuntimeException('Telegram bot token is not configured.');
        }

        return $token;
    }
}
