<?php

namespace Tests\Feature\Api;

use App\Mail\VehicleHistoryMail;
use App\Models\PicoPlacaCity;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\VehicleAlertNotification;
use App\Services\VehicleAlertService;
use Database\Seeders\PicoPlacaCitySeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class VehicleIntegrationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.bot_token' => '123456:TEST_TOKEN',
            'services.telegram.webhook_secret' => 'webhook-secret-123',
            'services.telegram.bot_username' => 'VeyraLifeAutoBot',
            'services.telegram.api_base_url' => 'https://api.telegram.org',
            'services.nvidia.key' => 'nvapi-test-key',
            'services.nvidia.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.nvidia.model' => 'test/text-model',
            'services.nvidia.vision_model' => 'meta/llama-3.2-90b-vision-instruct',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_telegram_webhook_requires_the_configured_secret_header(): void
    {
        $this->postJson('/api/v1/telegram/webhook', ['update_id' => 1])
            ->assertForbidden();

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'wrong')
            ->postJson('/api/v1/telegram/webhook', ['update_id' => 1])
            ->assertForbidden();

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-secret-123')
            ->postJson('/api/v1/telegram/webhook', ['update_id' => 1])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    public function test_user_can_generate_link_token_and_link_telegram_chat(): void
    {
        Http::fake($this->telegramAndAiFake());
        $user = User::factory()->create(['name' => 'Sebas']);
        $this->createVehicle($user);

        $response = $this->actingAs($user)->postJson('/api/v1/integrations/telegram/link')
            ->assertOk()
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.bot_username', 'VeyraLifeAutoBot');

        $token = (string) $response->json('data.token');
        $this->assertNotSame('', $token);
        $this->assertStringContainsString('https://t.me/VeyraLifeAutoBot?start=', (string) $response->json('data.url'));

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-secret-123')
            ->postJson('/api/v1/telegram/webhook', [
                'update_id' => 10,
                'message' => [
                    'message_id' => 1,
                    'chat' => ['id' => 777001],
                    'text' => '/start '.$token,
                ],
            ])->assertOk();

        $user->refresh();
        $this->assertSame('777001', $user->telegram_chat_id);
        $this->assertNotNull($user->telegram_linked_at);

        $this->actingAs($user)->getJson('/api/v1/integrations/telegram')
            ->assertOk()
            ->assertJsonPath('data.linked', true)
            ->assertJsonPath('data.configured', true);

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Vinculé este chat'));

        // Reusing the same token fails because it is single-use.
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-secret-123')
            ->postJson('/api/v1/telegram/webhook', [
                'update_id' => 11,
                'message' => [
                    'message_id' => 2,
                    'chat' => ['id' => 777002],
                    'text' => '/start '.$token,
                ],
            ])->assertOk();

        $this->assertDatabaseMissing('users', ['telegram_chat_id' => '777002']);

        $this->actingAs($user)->deleteJson('/api/v1/integrations/telegram/link')
            ->assertOk()
            ->assertJsonPath('data.linked', false);
        $this->assertNull($user->refresh()->telegram_chat_id);
    }

    public function test_telegram_natural_language_fuel_log_asks_confirmation_and_saves_on_callback(): void
    {
        Carbon::setTestNow('2026-12-26 10:00:00');
        Http::fake($this->telegramAndAiFake([
            'plate' => 'abc 123',
            'date' => '2026-12-26',
            'odometer' => '24.300',
            'volume' => '10',
            'unit_price' => '16.500',
            'total_cost' => null,
            'is_full_tank' => true,
            'station' => 'Terpel',
            'fuel_grade' => 'corriente',
        ]));

        $user = User::factory()->create();
        $this->createVehicle($user, ['current_odometer' => 20000]);
        $this->linkTelegram($user, '888001');

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-secret-123')
            ->postJson('/api/v1/telegram/webhook', [
                'update_id' => 20,
                'message' => [
                    'message_id' => 5,
                    'chat' => ['id' => 888001],
                    'text' => 'Tanqueé 10 galones a 16.500, odómetro 24.300 en Terpel',
                ],
            ])->assertOk();

        $this->assertDatabaseCount('fuel_logs', 0);

        $sendMessage = $this->telegramSendMessageWithKeyboard();
        $this->assertNotNull($sendMessage);
        $text = (string) ($sendMessage->data()['text'] ?? '');
        $this->assertStringContainsString('Revisa tu tanqueada', $text);
        $this->assertStringContainsString('24.300 km', $text);
        $this->assertStringContainsString('Terpel', $text);

        $keyboard = $sendMessage->data()['reply_markup']['inline_keyboard'];
        $saveData = (string) $keyboard[0][0]['callback_data'];
        $this->assertStringStartsWith('fuel:save:', $saveData);
        $this->assertSame('fuel:edit:', substr((string) $keyboard[0][1]['callback_data'], 0, 10));

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-secret-123')
            ->postJson('/api/v1/telegram/webhook', [
                'update_id' => 21,
                'callback_query' => [
                    'id' => 'cb-1',
                    'data' => $saveData,
                    'message' => [
                        'message_id' => 5,
                        'chat' => ['id' => 888001],
                    ],
                ],
            ])->assertOk();

        $this->assertDatabaseHas('fuel_logs', [
            'vehicle_id' => $user->vehicles()->firstOrFail()->id,
            'source' => 'telegram',
            'station' => 'Terpel',
            'fuel_grade' => 'corriente',
        ]);

        $log = $user->vehicles()->firstOrFail()->fuelLogs()->firstOrFail();
        $this->assertSame('24300.00', (string) $log->odometer);
        $this->assertSame('10.000', (string) $log->volume);
        $this->assertSame('165000.00', (string) $log->total_cost);
        $this->assertSame('24300.00', (string) $user->vehicles()->firstOrFail()->current_odometer);

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/answerCallbackQuery')
            && ($request->data()['callback_query_id'] ?? null) === 'cb-1');
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/editMessageReplyMarkup'));
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Tanqueada guardada'));
    }

    public function test_telegram_callback_edit_discards_pending_without_saving(): void
    {
        Carbon::setTestNow('2026-12-26 10:00:00');
        Http::fake($this->telegramAndAiFake([
            'plate' => null,
            'date' => null,
            'odometer' => 15000,
            'volume' => 8,
            'unit_price' => 16000,
            'total_cost' => 128000,
            'is_full_tank' => true,
            'station' => null,
            'fuel_grade' => null,
        ]));

        $user = User::factory()->create();
        $this->createVehicle($user, ['current_odometer' => 14000]);
        $this->linkTelegram($user, '888002');

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-secret-123')
            ->postJson('/api/v1/telegram/webhook', [
                'update_id' => 30,
                'message' => [
                    'message_id' => 8,
                    'chat' => ['id' => 888002],
                    'text' => 'Tanqueada completa 8 galones, 15000 km',
                ],
            ])->assertOk();

        $keyboard = $this->telegramSendMessageWithKeyboard()->data()['reply_markup']['inline_keyboard'];
        $editData = (string) $keyboard[0][1]['callback_data'];

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-secret-123')
            ->postJson('/api/v1/telegram/webhook', [
                'update_id' => 31,
                'callback_query' => [
                    'id' => 'cb-2',
                    'data' => $editData,
                    'message' => [
                        'message_id' => 8,
                        'chat' => ['id' => 888002],
                    ],
                ],
            ])->assertOk();

        $this->assertDatabaseCount('fuel_logs', 0);
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'corregida'));
    }

    public function test_telegram_photo_receipt_uses_nvidia_vision_ocr_and_saves_source_telegram(): void
    {
        Carbon::setTestNow('2026-12-26 10:00:00');
        Http::fake($this->telegramAndAiFake([
            'plate' => 'XYZ987',
            'date' => '2026-12-25',
            'odometer' => 31000,
            'volume' => 12,
            'unit_price' => 17000,
            'total_cost' => 204000,
            'is_full_tank' => true,
            'station' => 'Primax',
            'fuel_grade' => 'extra',
        ]));

        $user = User::factory()->create();
        $this->createVehicle($user, ['plate' => 'ABC123', 'current_odometer' => 30000]);
        $this->createVehicle($user, ['plate' => 'XYZ987', 'current_odometer' => 30500]);
        $this->linkTelegram($user, '888003');

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-secret-123')
            ->postJson('/api/v1/telegram/webhook', [
                'update_id' => 40,
                'message' => [
                    'message_id' => 9,
                    'chat' => ['id' => 888003],
                    'caption' => 'Tanqueada de ayer',
                    'photo' => [
                        ['file_id' => 'small-file', 'width' => 90, 'height' => 90],
                        ['file_id' => 'large-file', 'width' => 1280, 'height' => 1280],
                    ],
                ],
            ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/getFile')
            && ($request->data()['file_id'] ?? null) === 'large-file');
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/file/bot123456:TEST_TOKEN/photos/factura.jpg'));
        Http::assertSent(function (ClientRequest $request): bool {
            if (! str_contains($request->url(), '/chat/completions')) {
                return false;
            }

            $body = $request->data();
            $content = $body['messages'][1]['content'] ?? null;

            return ($body['model'] ?? null) === 'meta/llama-3.2-90b-vision-instruct'
                && is_array($content)
                && str_starts_with((string) ($content[1]['image_url']['url'] ?? ''), 'data:image/jpeg;base64,');
        });

        $keyboard = $this->telegramSendMessageWithKeyboard()->data()['reply_markup']['inline_keyboard'];
        $saveData = (string) $keyboard[0][0]['callback_data'];

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-secret-123')
            ->postJson('/api/v1/telegram/webhook', [
                'update_id' => 41,
                'callback_query' => [
                    'id' => 'cb-3',
                    'data' => $saveData,
                    'message' => [
                        'message_id' => 9,
                        'chat' => ['id' => 888003],
                    ],
                ],
            ])->assertOk();

        $target = $user->vehicles()->where('plate', 'XYZ987')->firstOrFail();
        $this->assertDatabaseHas('fuel_logs', [
            'vehicle_id' => $target->id,
            'source' => 'telegram',
            'station' => 'Primax',
            'date' => '2026-12-25',
        ]);
        $this->assertDatabaseCount('fuel_logs', 1);
    }

    public function test_receipt_scan_endpoint_extracts_fields_with_nvidia_vision(): void
    {
        Http::fake([
            '*/chat/completions' => $this->aiResponse([
                'plate' => 'ABC123',
                'date' => '2026-12-26',
                'odometer' => 25000,
                'volume' => 9.5,
                'unit_price' => 16000,
                'total_cost' => 152000,
                'is_full_tank' => true,
                'station' => 'Mobil',
                'fuel_grade' => 'corriente',
            ]),
        ]);

        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['current_odometer' => 24000]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZcQAAAABJRU5ErkJggg==');
        $file = UploadedFile::fake()->createWithContent('factura.png', $png);

        $this->actingAs($user)->post('/api/v1/vehicles/receipts/scan', [
            'image' => $file,
            'vehicle_id' => $vehicle->id,
            'caption' => 'Factura Mobil',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.odometer', '25000.00')
            ->assertJsonPath('data.volume', '9.500')
            ->assertJsonPath('data.total_cost', '152000.00')
            ->assertJsonPath('data.station', 'Mobil')
            ->assertJsonPath('data.matched_vehicle_id', $vehicle->id)
            ->assertJsonPath('data.volume_unit', 'gal');

        Http::assertSent(function (ClientRequest $request) use ($vehicle): bool {
            $body = $request->data();

            $encoded = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return str_contains($request->url(), '/chat/completions')
                && ($body['model'] ?? null) === 'meta/llama-3.2-90b-vision-instruct'
                && str_contains($encoded, $vehicle->plate)
                && str_contains($encoded, 'data:image/png;base64,');
        });
    }

    public function test_receipt_scan_reports_missing_ai_configuration(): void
    {
        config(['services.nvidia.key' => '']);
        $user = User::factory()->create();
        $this->createVehicle($user);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZcQAAAABJRU5ErkJggg==');

        $this->actingAs($user)->post('/api/v1/vehicles/receipts/scan', [
            'image' => UploadedFile::fake()->createWithContent('factura.png', $png),
        ], ['Accept' => 'application/json'])
            ->assertStatus(503)
            ->assertJsonPath('message', 'El lector con IA no está disponible en este momento. Intenta más tarde o registra los datos manualmente.');
    }

    public function test_email_history_pdf_endpoint_sends_mailable_attachment(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'owner@example.test']);
        $vehicle = $this->createVehicle($user);

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/history-pdf/email")
            ->assertOk()
            ->assertJsonPath('data.sent_to', 'owner@example.test')
            ->assertJsonPath('data.filename', 'hoja-de-vida-ABC123.pdf');

        Mail::assertSent(VehicleHistoryMail::class, function (VehicleHistoryMail $mail) use ($vehicle, $user): bool {
            return $mail->hasTo($user->email)
                && $mail->vehicle->is($vehicle)
                && $mail->filename === 'hoja-de-vida-ABC123.pdf'
                && str_starts_with($mail->pdf, '%PDF-1.4');
        });

        $other = User::factory()->create();
        $this->actingAs($other)->postJson("/api/v1/vehicles/{$vehicle->id}/history-pdf/email")
            ->assertNotFound();
    }

    public function test_alert_scan_sends_email_and_telegram_for_linked_user(): void
    {
        Carbon::setTestNow('2026-06-20 09:00:00');
        Http::fake($this->telegramAndAiFake());

        $user = User::factory()->create(['email' => 'alerts@example.test']);
        $this->linkTelegram($user, '999001');
        $vehicle = $this->createVehicle($user, ['current_odometer' => 12000]);

        $vehicle->documents()->create([
            'type' => 'soat',
            'expiry_date' => '2026-07-01',
            'cost' => 450000,
        ]);

        app(VehicleAlertService::class)->scanVehicle($vehicle);

        $this->assertDatabaseCount('notifications', 1);
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && ($request->data()['chat_id'] ?? null) === '999001'
            && str_contains((string) ($request->data()['text'] ?? ''), 'VeyraLife Auto'));

        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $this->assertSame('[VeyraLife Auto] Vencimiento legal · Chevrolet Spark', $email->getSubject());
        $this->assertSame('alerts@example.test', $email->getTo()[0]->getAddress());
    }

    public function test_alert_scan_creates_pico_y_placa_alert_once_per_restricted_day(): void
    {
        $this->seed(PicoPlacaCitySeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-06-01 14:00:00', 'UTC'));
        Http::fake($this->telegramAndAiFake());

        $user = User::factory()->create(['email' => 'pico@example.test']);
        $this->linkTelegram($user, '999002');
        $city = PicoPlacaCity::query()->where('slug', 'bogota')->firstOrFail();
        $vehicle = $this->createVehicle($user, ['plate' => 'UTL032', 'plate_last_digit' => '2']);
        $vehicle->update(['pico_placa_city_id' => $city->id, 'city_pico_placa' => 'Bogotá']);

        app(VehicleAlertService::class)->scanVehicle($vehicle);

        $this->assertDatabaseCount('notifications', 1);
        $notification = $user->notifications()->firstOrFail();
        $this->assertSame('pico_placa', $notification->data['type']);
        $this->assertSame('Pico y placa · Chevrolet Spark', $notification->data['title']);
        $this->assertStringContainsString('Hoy aplica pico y placa en Bogotá entre 06:00 y 20:30.', $notification->data['message']);

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && ($request->data()['chat_id'] ?? null) === '999002'
            && str_contains((string) ($request->data()['text'] ?? ''), 'Pico y placa')
            && str_contains((string) ($request->data()['text'] ?? ''), 'UTL032'));

        // Running the scan again on the same day must not duplicate the alert.
        app(VehicleAlertService::class)->scanVehicle($vehicle->refresh());
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_vehicle_alert_notification_declares_mail_and_database_channels(): void
    {
        $user = User::factory()->create();
        $notification = new VehicleAlertNotification([
            'title' => 'Alerta',
            'message' => 'Mensaje',
            'vehicle_label' => 'Chevrolet Spark ABC123',
        ]);

        $this->assertSame(['database', 'mail'], $notification->via($user));
        $this->assertSame(['database'], $notification->via(new User(['email' => null])));
        $mail = $notification->toMail($user);
        $this->assertStringContainsString('VeyraLife Auto', (string) $mail->subject);
    }

    public function test_telegram_set_webhook_command_registers_public_url_with_secret(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => true,
                'description' => 'Webhook was set',
            ]),
        ]);

        $this->artisan('telegram:set-webhook', [
            '--url' => 'https://lifeos.veyradev.uk/api/v1/telegram/webhook',
        ])->assertSuccessful();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/setWebhook')
            && ($request->data()['url'] ?? null) === 'https://lifeos.veyradev.uk/api/v1/telegram/webhook'
            && ($request->data()['secret_token'] ?? null) === 'webhook-secret-123');

        $this->artisan('telegram:set-webhook', ['--url' => 'http://insecure.test/webhook'])
            ->assertFailed();
    }

    /**
     * @param  array<string, mixed>  $extraction
     * @return array<string, mixed>
     */
    private function telegramAndAiFake(array $extraction = []): array
    {
        $extraction = array_merge([
            'plate' => null,
            'date' => null,
            'odometer' => null,
            'volume' => null,
            'unit_price' => null,
            'total_cost' => null,
            'is_full_tank' => true,
            'station' => null,
            'fuel_grade' => null,
        ], $extraction);

        $aiResponse = $this->aiResponse($extraction);

        return [
            'https://api.telegram.org/*' => function (ClientRequest $request) {
                $url = $request->url();

                if (str_contains($url, '/getFile')) {
                    return Http::response([
                        'ok' => true,
                        'result' => ['file_id' => 'large-file', 'file_path' => 'photos/factura.jpg'],
                    ]);
                }

                if (str_contains($url, '/file/bot')) {
                    return Http::response("\xFF\xD8\xFF\xE0fake-jpeg", 200, ['Content-Type' => 'image/jpeg']);
                }

                return Http::response(['ok' => true, 'result' => []]);
            },
            'https://integrate.api.nvidia.com/*' => $aiResponse,
        ];
    }

    /**
     * @param  array<string, mixed>  $extraction
     * @return PromiseInterface
     */
    private function aiResponse(array $extraction)
    {
        return Http::response([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => json_encode($extraction, JSON_UNESCAPED_UNICODE),
                    ],
                ],
            ],
        ]);
    }

    private function telegramSendMessageWithKeyboard(): ?ClientRequest
    {
        foreach (Http::recorded() as [$request, $response]) {
            /** @var ClientRequest $request */
            if (! str_contains($request->url(), '/sendMessage')) {
                continue;
            }

            $data = $request->data();

            if (isset($data['reply_markup']['inline_keyboard'])) {
                return $request;
            }
        }

        return null;
    }

    private function linkTelegram(User $user, string $chatId): void
    {
        $user->forceFill([
            'telegram_chat_id' => $chatId,
            'telegram_linked_at' => now(),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createVehicle(User $user, array $overrides = []): Vehicle
    {
        return $user->vehicles()->create(array_merge([
            'brand' => 'Chevrolet',
            'model' => 'Spark',
            'year' => 2021,
            'plate' => 'ABC123',
            'plate_last_digit' => '3',
            'fuel_type' => 'gasoline',
            'volume_unit' => 'gal',
            'current_odometer' => 0,
        ], $overrides));
    }
}
