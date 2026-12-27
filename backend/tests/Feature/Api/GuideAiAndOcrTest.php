<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Vehicle;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class GuideAiAndOcrTest extends TestCase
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
        ]);
    }

    public function test_auto_guide_ai_extracts_vehicle_and_documents_for_auto_module_only(): void
    {
        Http::fake([
            '*/chat/completions' => function (ClientRequest $request) {
                $encoded = (string) json_encode($request->data(), JSON_UNESCAPED_UNICODE);

                if (str_contains($encoded, 'SOAT')) {
                    return Http::response($this->aiPayload([
                        'soat_expiry' => '30 de junio de 2027',
                        'rtm_expiry' => null,
                        'tax_expiry' => null,
                        'insurance_expiry' => null,
                        'extinguisher_expiry' => null,
                        'notes' => 'SOAT anual',
                    ]));
                }

                return Http::response($this->aiPayload([
                    'plate' => 'abc-123',
                    'brand' => 'renault',
                    'model' => 'duster',
                    'year' => 2016,
                    'odometer' => '85.300',
                    'fuel_type' => 'gasolina',
                    'tank_capacity' => 50,
                    'city_pico_placa' => 'Bogotá',
                ]));
            },
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/ai/guides/auto', [
            'section' => 'vehicle',
            'text' => 'Tengo un Renault Duster 2016 placa ABC123 con 85.300 km, gasolina, tanque 50 litros en Bogotá.',
        ])->assertOk()
            ->assertJsonPath('data.plate', 'ABC123')
            ->assertJsonPath('data.brand', 'renault')
            ->assertJsonPath('data.model', 'duster')
            ->assertJsonPath('data.year', 2016)
            ->assertJsonPath('data.odometer', '85300.00')
            ->assertJsonPath('data.fuel_type', 'gasoline')
            ->assertJsonPath('data.city_pico_placa', 'Bogotá');

        $this->actingAs($user)->postJson('/api/v1/ai/guides/auto', [
            'section' => 'documents',
            'text' => 'El SOAT vence el 30 de junio de 2027',
        ])->assertOk()
            ->assertJsonPath('data.soat_expiry', '2027-06-30')
            ->assertJsonPath('data.notes', 'SOAT anual');

        // A user without the auto module cannot call the auto guide helper.
        $calendarOnly = User::factory()->create();
        $calendarOnly->forceFill(['enabled_modules' => ['calendar']])->save();

        $this->actingAs($calendarOnly)->postJson('/api/v1/ai/guides/auto', [
            'section' => 'vehicle',
            'text' => 'Renault Duster 2016',
        ])->assertForbidden();
    }

    public function test_calendar_guide_ai_extracts_pillars_and_week_blocks(): void
    {
        Http::fake([
            '*/chat/completions' => function (ClientRequest $request) {
                $encoded = (string) json_encode($request->data(), JSON_UNESCAPED_UNICODE);

                if (str_contains($encoded, 'Lunes')) {
                    return Http::response($this->aiPayload([
                        'blocks' => [
                            [
                                'pillar' => 'Salud',
                                'title' => 'Gym',
                                'day_of_week' => 1,
                                'start_time' => '6:00',
                                'end_time' => '7:00',
                                'difficulty_level' => 3,
                                'is_frog' => true,
                            ],
                        ],
                    ]));
                }

                return Http::response($this->aiPayload([
                    'pillars' => [
                        ['name' => 'Salud', 'weekly_target_minutes' => 180, 'icon' => '💪', 'color_hex' => '#3FBF8F'],
                        ['name' => 'Estudio', 'weekly_target_minutes' => 300, 'icon' => '📚', 'color_hex' => '#5E83BA'],
                    ],
                ]));
            },
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/ai/guides/calendar', [
            'section' => 'pillars',
            'text' => 'Quiero gym 3 horas por semana y estudiar 5 horas.',
        ])->assertOk()
            ->assertJsonPath('data.pillars.0.name', 'Salud')
            ->assertJsonPath('data.pillars.0.weekly_target_minutes', 180)
            ->assertJsonPath('data.pillars.1.name', 'Estudio');

        $this->actingAs($user)->postJson('/api/v1/ai/guides/calendar', [
            'section' => 'week',
            'text' => 'Lunes 6 a 7 am gym',
        ])->assertOk()
            ->assertJsonPath('data.blocks.0.pillar', 'Salud')
            ->assertJsonPath('data.blocks.0.day_of_week', 1)
            ->assertJsonPath('data.blocks.0.start_time', '06:00')
            ->assertJsonPath('data.blocks.0.end_time', '07:00')
            ->assertJsonPath('data.blocks.0.is_frog', true);
    }

    public function test_maintenance_invoice_ocr_uses_tesseract_fallback_and_returns_maintenance_fields(): void
    {
        config(['services.nvidia.ocr_driver' => 'tesseract']);
        Process::fake([
            'tesseract --version' => Process::result(output: 'tesseract 5.4.0'),
            'tesseract *' => Process::result(output: "STARKE\nORDEN DE TRABAJO\nPASTILLAS DE FRENO 1.00 180.000\nMANO DE OBRA 95.000\nTOTAL 290.000"),
        ]);
        Http::fake([
            '*/chat/completions' => $this->aiResponse([
                'document_type' => 'maintenance',
                'plate' => 'ABC123',
                'date' => '2026-12-26',
                'odometer' => '85300',
                'shop_name' => 'STARKE',
                'maintenance_category' => 'brakes',
                'labor_cost' => '95.000',
                'parts_cost' => '180.000',
                'total_cost' => '290.000',
                'notes' => 'Cambio de pastillas y kit de frenos',
                'items' => [
                    ['part_name' => 'Pastillas de freno', 'brand' => 'Brembo', 'part_number' => 'P-001', 'quantity' => '1', 'unit_cost' => '180.000'],
                    ['part_name' => 'Kit de frenos', 'brand' => null, 'part_number' => null, 'quantity' => '1', 'unit_cost' => '70.000'],
                ],
            ]),
        ]);

        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZcQAAAABJRU5ErkJggg==');

        $this->actingAs($user)->post('/api/v1/vehicles/receipts/scan', [
            'image' => UploadedFile::fake()->createWithContent('factura.png', $png),
            'vehicle_id' => $vehicle->id,
            'kind' => 'maintenance',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.document_type', 'maintenance')
            ->assertJsonPath('data.shop_name', 'STARKE')
            ->assertJsonPath('data.category', 'brakes')
            ->assertJsonPath('data.labor_cost', '95000.00')
            ->assertJsonPath('data.parts_cost', '180000.00')
            ->assertJsonPath('data.total_cost', '290000.00')
            ->assertJsonPath('data.items.0.part_name', 'Pastillas de freno')
            ->assertJsonPath('data.items.0.brand', 'Brembo')
            ->assertJsonPath('data.items.0.quantity', '1.00')
            ->assertJsonPath('data.items.0.unit_cost', '180000.00')
            ->assertJsonPath('data.matched_vehicle_id', $vehicle->id);

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/chat/completions')
            && str_contains((string) json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'Texto extraído por OCR'));
    }

    public function test_telegram_photo_maintenance_invoice_asks_for_missing_odometer_then_saves_on_callback(): void
    {
        config(['services.nvidia.ocr_driver' => 'tesseract']);
        Process::fake([
            'tesseract --version' => Process::result(output: 'tesseract 5.4.0'),
            'tesseract *' => Process::result(output: 'STARKE PASTILLAS DE FRENO'),
        ]);

        Http::fake(function (ClientRequest $request) {
            $url = $request->url();

            if (str_contains($url, '/getFile')) {
                return Http::response(['ok' => true, 'result' => ['file_id' => 'large-file', 'file_path' => 'photos/factura.jpg']]);
            }

            if (str_contains($url, '/file/bot')) {
                return Http::response("\xFF\xD8\xFF\xE0fake-jpeg", 200, ['Content-Type' => 'image/jpeg']);
            }

            if (str_contains($url, '/chat/completions')) {
                return $this->aiResponse([
                    'document_type' => 'maintenance',
                    'plate' => 'ABC123',
                    'date' => '2026-12-26',
                    'odometer' => null,
                    'shop_name' => 'STARKE',
                    'maintenance_category' => 'brakes',
                    'labor_cost' => '95.000',
                    'parts_cost' => '180.000',
                    'total_cost' => '290.000',
                    'notes' => 'Pastillas de freno',
                    'items' => [
                        ['part_name' => 'Pastillas de freno', 'quantity' => '1', 'unit_cost' => '180.000'],
                    ],
                ]);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $user = User::factory()->create();
        $this->createVehicle($user, ['current_odometer' => 80000]);
        $user->forceFill(['telegram_chat_id' => '888555', 'telegram_linked_at' => now()])->save();

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 501,
            'message' => [
                'message_id' => 20,
                'chat' => ['id' => 888555],
                'photo' => [['file_id' => 'large-file', 'width' => 1280, 'height' => 1280]],
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'odómetro actual'));

        // User replies with the odometer; bot prepares maintenance confirmation.
        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 502,
            'message' => [
                'message_id' => 21,
                'chat' => ['id' => 888555],
                'text' => '85300',
            ],
        ])->assertOk();

        $callbackData = $this->telegramCallbackData('maint:save:');
        $this->assertNotNull($callbackData);

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 503,
            'callback_query' => [
                'id' => 'cb-maint',
                'data' => $callbackData,
                'message' => ['message_id' => 21, 'chat' => ['id' => 888555]],
            ],
        ])->assertOk();

        $vehicle = $user->vehicles()->firstOrFail();
        $this->assertDatabaseHas('maintenance_logs', [
            'vehicle_id' => $vehicle->id,
            'category' => 'brakes',
            'shop_name' => 'STARKE',
            'labor_cost' => '95000.00',
            'parts_cost' => '180000.00',
            'total_cost' => '275000.00',
        ]);
        $this->assertDatabaseHas('maintenance_items', ['part_name' => 'Pastillas de freno']);
        $this->assertSame('85300.00', (string) $vehicle->refresh()->current_odometer);
    }

    private function telegramCallbackData(string $prefix): ?string
    {
        foreach (Http::recorded() as [$request]) {
            /** @var ClientRequest $request */
            if (! str_contains($request->url(), '/sendMessage')) {
                continue;
            }

            $keyboard = $request->data()['reply_markup']['inline_keyboard'] ?? null;

            if (! is_array($keyboard)) {
                continue;
            }

            foreach ($keyboard as $row) {
                foreach ($row as $button) {
                    $data = (string) ($button['callback_data'] ?? '');
                    if (str_starts_with($data, $prefix)) {
                        return $data;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $extraction
     */
    private function aiResponse(array $extraction): PromiseInterface
    {
        return Http::response($this->aiPayload($extraction));
    }

    /**
     * @param  array<string, mixed>  $extraction
     * @return array<string, mixed>
     */
    private function aiPayload(array $extraction): array
    {
        return [
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => json_encode($extraction, JSON_UNESCAPED_UNICODE),
                    ],
                ],
            ],
        ];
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
