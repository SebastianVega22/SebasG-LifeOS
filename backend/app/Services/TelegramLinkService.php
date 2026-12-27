<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Issues short-lived link tokens so a Telegram chat can be bound to a
 * VeyraLife account without exposing credentials or user ids in the URL.
 */
final class TelegramLinkService
{
    private const TTL_MINUTES = 15;

    public function __construct(
        private readonly TelegramBotService $telegram,
    ) {}

    /**
     * @return array{token: string, url: string|null, expires_in: int}
     */
    public function create(User $user): array
    {
        $token = Str::random(48);

        Cache::put($this->key($token), $user->id, now()->addMinutes(self::TTL_MINUTES));

        return [
            'token' => $token,
            'url' => $this->telegram->deepLink($token),
            'expires_in' => self::TTL_MINUTES * 60,
        ];
    }

    public function consume(string $token): ?int
    {
        if ($token === '') {
            return null;
        }

        $key = $this->key($token);
        $userId = Cache::get($key);

        if ($userId === null) {
            return null;
        }

        Cache::forget($key);

        return (int) $userId;
    }

    public function link(User $user, int|string $chatId): void
    {
        $chatId = (string) $chatId;

        User::query()
            ->where('telegram_chat_id', $chatId)
            ->whereKeyNot($user->id)
            ->update([
                'telegram_chat_id' => null,
                'telegram_linked_at' => null,
            ]);

        $user->forceFill([
            'telegram_chat_id' => $chatId,
            'telegram_linked_at' => now(),
        ])->save();
    }

    public function unlink(User $user): void
    {
        $user->forceFill([
            'telegram_chat_id' => null,
            'telegram_linked_at' => null,
        ])->save();
    }

    private function key(string $token): string
    {
        return 'telegram:link:'.$token;
    }
}
