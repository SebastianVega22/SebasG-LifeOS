<?php

namespace App\Console\Commands;

use App\Services\TelegramBotService;
use Illuminate\Console\Command;

class SetupTelegramWebhook extends Command
{
    protected $signature = 'telegram:set-webhook
        {--url= : Public HTTPS URL for the webhook (defaults to APP_URL/api/v1/telegram/webhook)}
        {--delete : Remove the configured webhook}';

    protected $description = 'Register or remove the VeyraLife Auto Telegram bot webhook';

    public function handle(TelegramBotService $telegram): int
    {
        if (! $telegram->configured()) {
            $this->error('TELEGRAM_BOT_TOKEN is not configured.');

            return self::FAILURE;
        }

        try {
            if ($this->option('delete')) {
                $telegram->deleteWebhook();
                $this->info('Telegram webhook removed.');

                return self::SUCCESS;
            }

            $secret = trim((string) config('services.telegram.webhook_secret'));

            if ($secret === '') {
                $this->error('TELEGRAM_WEBHOOK_SECRET is not configured; the webhook endpoint requires it.');

                return self::FAILURE;
            }

            $url = trim((string) ($this->option('url') ?: rtrim((string) config('app.url'), '/').'/api/v1/telegram/webhook'));

            if (! str_starts_with($url, 'https://')) {
                $this->error('Telegram requires a public HTTPS webhook URL. Use --url=https://...');

                return self::FAILURE;
            }

            $response = $telegram->setWebhook($url, $secret);
            $description = (string) ($response['description'] ?? 'Webhook configured.');

            $this->info($description);
            $this->line('URL: '.$url);

            return self::SUCCESS;
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
