<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class FriendlyErrorsTest extends TestCase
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
            'services.nvidia.vision_model' => 'test/vision-model',
            'services.nvidia.vision_fallback_models' => [],
            'services.nvidia.ocr_driver' => 'auto',
        ]);
    }

    public function test_telegram_ocr_fallback_survives_logging_failure_and_never_leaks_provider_details(): void
    {
        Log::shouldReceive('warning')->andThrow(new \RuntimeException('The stream or file "/var/www/html/storage/logs/laravel.log" could not be opened'));
        Log::shouldReceive('error')->andThrow(new \RuntimeException('The stream or file "/var/www/html/storage/logs/laravel.log" could not be opened'));

        Process::fake([
            'tesseract --version' => Process::result(output: 'tesseract 5.5.0'),
            'tesseract *' => Process::result(output: "STARKE ORDEN DE TRABAJO\nPlaca ABC123\nOdometro 85300\nPastillas de freno 180000\nMano de obra 95000\nTOTAL 290000"),
        ]);

        Http::fake(function (ClientRequest $request) {
            $url = $request->url();

            if (str_contains($url, '/getFile')) {
                return Http::response(['ok' => true, 'result' => ['file_id' => 'file-1', 'file_path' => 'photos/factura.jpg']]);
            }

            if (str_contains($url, '/file/bot')) {
                return Http::response("\xFF\xD8\xFF\xE0fake-jpeg", 200, ['Content-Type' => 'image/jpeg']);
            }

            if (str_contains($url, '/chat/completions')) {
                if (($request->data()['model'] ?? null) === 'test/vision-model') {
                    return Http::response(['error' => ['message' => 'content safety screening is temporarily unavailable']], 503);
                }

                return Http::response([
                    'choices' => [[
                        'message' => [
                            'role' => 'assistant',
                            'content' => json_encode([
                                'document_type' => 'maintenance',
                                'plate' => 'ABC123',
                                'date' => '2026-12-26',
                                'odometer' => '85300',
                                'shop_name' => 'STARKE',
                                'maintenance_category' => 'brakes',
                                'labor_cost' => '95000',
                                'parts_cost' => '180000',
                                'total_cost' => '290000',
                                'notes' => 'Pastillas de freno',
                                'items' => [
                                    ['part_name' => 'Pastillas de freno', 'quantity' => '1', 'unit_cost' => '180000'],
                                ],
                            ], JSON_UNESCAPED_UNICODE),
                        ],
                    ]],
                ]);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $user = User::factory()->create();
        $this->createVehicle($user);
        $user->forceFill(['telegram_chat_id' => '777123', 'telegram_linked_at' => now()])->save();

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-secret-123')
            ->postJson('/api/v1/telegram/webhook', [
                'update_id' => 900,
                'message' => [
                    'message_id' => 1,
                    'chat' => ['id' => 777123],
                    'caption' => 'Es un mantenimiento',
                    'photo' => [['file_id' => 'file-1', 'width' => 1280, 'height' => 1280]],
                ],
            ])->assertOk();

        $messages = [];
        foreach (Http::recorded() as [$request]) {
            /** @var ClientRequest $request */
            if (str_contains($request->url(), '/sendMessage')) {
                $messages[] = (string) ($request->data()['text'] ?? '');
            }
        }

        $combined = implode("\n", $messages);
        $this->assertStringContainsString('Revisa tu mantenimiento antes de guardar', $combined);
        $this->assertStringNotContainsString('503', $combined);
        $this->assertStringNotContainsString('content safety', $combined);
        $this->assertStringNotContainsString('laravel.log', $combined);
        $this->assertStringNotContainsString('Permission denied', $combined);
        $this->assertStringNotContainsString('/var/www', $combined);
        $this->assertStringNotContainsString('vision-model', $combined);
    }

    public function test_scan_receipt_api_returns_friendly_message_without_technical_details(): void
    {
        config(['services.nvidia.ocr_driver' => 'nvidia']);

        Http::fake([
            '*/chat/completions' => Http::response([
                'error' => ['message' => 'content safety screening is temporarily unavailable'],
            ], 503),
        ]);

        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZcQAAAABJRU5ErkJggg==');

        $response = $this->actingAs($user)->post('/api/v1/vehicles/receipts/scan', [
            'image' => UploadedFile::fake()->createWithContent('factura.png', $png),
            'vehicle_id' => $vehicle->id,
        ], ['Accept' => 'application/json'])
            ->assertStatus(502)
            ->assertJsonPath('message', 'No pude leer la factura. Intenta con una foto más nítida y bien iluminada, o registra los datos manualmente.');

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('503', $body);
        $this->assertStringNotContainsString('content safety', $body);
        $this->assertStringNotContainsString('vision-model', $body);
        $this->assertStringNotContainsString('/var/www', $body);
        $this->assertStringNotContainsString('Tesseract', $body);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createVehicle(User $user, array $overrides = []): Vehicle
    {
        return $user->vehicles()->create(array_merge([
            'brand' => 'Renault',
            'model' => 'Duster',
            'year' => 2016,
            'plate' => 'ABC123',
            'plate_last_digit' => '3',
            'fuel_type' => 'gasoline',
            'volume_unit' => 'gal',
            'current_odometer' => 0,
        ], $overrides));
    }
}
