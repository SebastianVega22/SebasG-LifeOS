<?php

namespace Tests\Feature\Api;

use App\Models\PicoPlacaCity;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\PicoPlacaCitySeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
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

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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
                'labor_cost' => '0',
                'parts_cost' => '180.000',
                'services_cost' => '95.000',
                'total_cost' => '275.000',
                'notes' => 'Cambio de pastillas y kit de frenos',
                'items' => [
                    ['kind' => 'part', 'part_name' => 'Pastillas de freno', 'brand' => 'Brembo', 'part_number' => 'P-001', 'quantity' => '1', 'unit_cost' => '180.000'],
                    ['kind' => 'service', 'part_name' => 'Mano de obra', 'brand' => null, 'part_number' => null, 'quantity' => '1', 'unit_cost' => '95.000'],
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
            ->assertJsonPath('data.labor_cost', '0.00')
            ->assertJsonPath('data.parts_cost', '180000.00')
            ->assertJsonPath('data.services_cost', '95000.00')
            ->assertJsonPath('data.total_cost', '275000.00')
            ->assertJsonPath('data.items.0.part_name', 'Pastillas de freno')
            ->assertJsonPath('data.items.0.kind', 'part')
            ->assertJsonPath('data.items.0.brand', 'Brembo')
            ->assertJsonPath('data.items.0.quantity', '1.00')
            ->assertJsonPath('data.items.0.unit_cost', '180000.00')
            ->assertJsonPath('data.items.1.kind', 'service')
            ->assertJsonPath('data.items.1.part_name', 'Mano de obra')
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
                    'services_cost' => '0',
                    'total_cost' => '275.000',
                    'notes' => 'Pastillas de freno',
                    'items' => [
                        ['kind' => 'part', 'part_name' => 'Pastillas de freno', 'quantity' => '1', 'unit_cost' => '180.000'],
                    ],
                ]);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $user = User::factory()->create();
        $this->createVehicle($user, ['current_odometer' => 0]);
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

    public function test_maintenance_scan_extracts_services_and_uses_vehicle_odometer_when_invoice_says_zero(): void
    {
        config(['services.nvidia.ocr_driver' => 'tesseract']);
        Process::fake([
            'tesseract --version' => Process::result(output: 'tesseract 5.4.0'),
            'tesseract *' => Process::result(output: 'STARKE PASTILLAS BALANCEO MANO DE OBRA ALINEACION'),
        ]);
        Http::fake([
            '*/chat/completions' => $this->aiResponse([
                'document_type' => 'maintenance',
                'plate' => 'UTL032',
                'date' => '2026-12-26',
                'odometer' => '0',
                'shop_name' => 'STARKE',
                'maintenance_category' => 'brakes',
                'labor_cost' => '0',
                'parts_cost' => '180.000',
                'services_cost' => '210.000',
                'total_cost' => '390.000',
                'notes' => 'Cambio de pastillas y bandas de freno',
                'items' => [
                    ['kind' => 'part', 'part_name' => 'PASTILLAS/BANDAS FRENO', 'quantity' => '1', 'unit_cost' => '180.000'],
                    ['kind' => 'service', 'part_name' => 'BALANCEO', 'quantity' => '4', 'unit_cost' => '17.500'],
                    ['kind' => 'service', 'part_name' => 'MANO DE OBRA FRENOS', 'quantity' => '1', 'unit_cost' => '70.000'],
                    ['kind' => 'service', 'part_name' => 'ALINEACIÓN', 'quantity' => '1', 'unit_cost' => '70.000'],
                ],
            ]),
        ]);

        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['plate' => 'UTL032', 'current_odometer' => 85300]);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZcQAAAABJRU5ErkJggg==');

        $response = $this->actingAs($user)->post('/api/v1/vehicles/receipts/scan', [
            'image' => UploadedFile::fake()->createWithContent('factura.png', $png),
            'vehicle_id' => $vehicle->id,
            'kind' => 'maintenance',
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.document_type', 'maintenance')
            ->assertJsonPath('data.odometer', null)
            ->assertJsonPath('data.parts_cost', '180000.00')
            ->assertJsonPath('data.services_cost', '210000.00')
            ->assertJsonPath('data.labor_cost', '0.00')
            ->assertJsonPath('data.total_cost', '390000.00')
            ->assertJsonPath('data.items.0.kind', 'part')
            ->assertJsonPath('data.items.1.kind', 'service')
            ->assertJsonPath('data.items.1.quantity', '4.00')
            ->assertJsonPath('data.items.2.part_name', 'MANO DE OBRA FRENOS')
            ->assertJsonPath('data.items.3.kind', 'service');

        $this->assertSame('390000.00', $response->json('data.total_cost'));
    }

    public function test_telegram_unknown_text_offers_maintenance_or_fuel_buttons_and_continues_with_choice(): void
    {
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), '/chat/completions')) {
                return $this->aiResponse([
                    'document_type' => 'maintenance',
                    'plate' => 'ABC123',
                    'date' => '2026-12-26',
                    'odometer' => null,
                    'shop_name' => 'STARKE',
                    'maintenance_category' => 'brakes',
                    'labor_cost' => 0,
                    'parts_cost' => 180000,
                    'services_cost' => 70000,
                    'total_cost' => 250000,
                    'notes' => 'Balanceo y pastillas',
                    'items' => [
                        ['kind' => 'part', 'part_name' => 'Pastillas de freno', 'quantity' => 1, 'unit_cost' => 180000],
                        ['kind' => 'service', 'part_name' => 'Balanceo', 'quantity' => 4, 'unit_cost' => 17500],
                    ],
                ]);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $user = User::factory()->create();
        $this->createVehicle($user, ['current_odometer' => 80000]);
        $user->forceFill(['telegram_chat_id' => '888777', 'telegram_linked_at' => now()])->save();

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 601,
            'message' => [
                'message_id' => 30,
                'chat' => ['id' => 888777],
                'text' => 'Hola, quiero anotar algo del carro',
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'mantenimiento o una tanqueada')
            && isset($request->data()['reply_markup']['inline_keyboard'][0][0]['callback_data'])
            && str_starts_with((string) $request->data()['reply_markup']['inline_keyboard'][0][0]['callback_data'], 'intent:maint:'));

        $token = $this->telegramCallbackData('intent:maint:');
        $this->assertNotNull($token);

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 602,
            'callback_query' => [
                'id' => 'cb-intent',
                'data' => $token,
                'message' => ['message_id' => 30, 'chat' => ['id' => 888777]],
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Revisa tu mantenimiento')
            && str_contains((string) ($request->data()['text'] ?? ''), '[Servicio] Balanceo')
            && str_contains((string) ($request->data()['text'] ?? ''), '80.000 km (actual del vehículo)'));
    }

    public function test_telegram_unrecognized_photo_offers_intent_buttons_and_reprocesses_with_hint(): void
    {
        config(['services.nvidia.ocr_driver' => 'nvidia']);

        Http::fake(function (ClientRequest $request) {
            $url = $request->url();

            if (str_contains($url, '/getFile')) {
                return Http::response(['ok' => true, 'result' => ['file_id' => 'large-file', 'file_path' => 'photos/foto.jpg']]);
            }

            if (str_contains($url, '/file/bot')) {
                return Http::response("\xFF\xD8\xFF\xE0fake-jpeg", 200, ['Content-Type' => 'image/jpeg']);
            }

            if (str_contains($url, '/chat/completions')) {
                $encoded = (string) json_encode($request->data(), JSON_UNESCAPED_UNICODE);

                if (str_contains($encoded, 'Tipo sugerido: maintenance')) {
                    return $this->aiResponse([
                        'document_type' => 'maintenance',
                        'plate' => 'ABC123',
                        'date' => '2026-12-26',
                        'odometer' => 0,
                        'shop_name' => 'STARKE',
                        'maintenance_category' => 'brakes',
                        'labor_cost' => 0,
                        'parts_cost' => 180000,
                        'services_cost' => 0,
                        'total_cost' => 180000,
                        'notes' => 'Pastillas',
                        'items' => [
                            ['kind' => 'part', 'part_name' => 'Pastillas de freno', 'quantity' => 1, 'unit_cost' => 180000],
                        ],
                    ]);
                }

                return $this->aiResponse([
                    'document_type' => 'unknown',
                    'plate' => null,
                    'date' => null,
                    'odometer' => null,
                    'shop_name' => null,
                    'maintenance_category' => null,
                    'labor_cost' => null,
                    'parts_cost' => null,
                    'services_cost' => null,
                    'total_cost' => null,
                    'notes' => null,
                    'items' => [],
                ]);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $user = User::factory()->create();
        $this->createVehicle($user, ['current_odometer' => 80000]);
        $user->forceFill(['telegram_chat_id' => '888782', 'telegram_linked_at' => now()])->save();
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 641,
            'message' => [
                'message_id' => 70,
                'chat' => ['id' => 888782],
                'photo' => [['file_id' => 'large-file', 'width' => 1280, 'height' => 1280]],
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'mantenimiento o una tanqueada')
            && isset($request->data()['reply_markup']['inline_keyboard'][0][1]['callback_data'])
            && str_starts_with((string) $request->data()['reply_markup']['inline_keyboard'][0][1]['callback_data'], 'intent:fuel:'));

        $token = $this->telegramCallbackData('intent:maint:');
        $this->assertNotNull($token);

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 642,
            'callback_query' => [
                'id' => 'cb-intent-photo',
                'data' => $token,
                'message' => ['message_id' => 70, 'chat' => ['id' => 888782]],
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Revisa tu mantenimiento')
            && str_contains((string) ($request->data()['text'] ?? ''), '80.000 km (actual del vehículo)'));
    }

    public function test_telegram_photo_with_odometer_zero_uses_vehicle_odometer_and_service_items_are_saved(): void
    {
        config(['services.nvidia.ocr_driver' => 'tesseract']);
        Process::fake([
            'tesseract --version' => Process::result(output: 'tesseract 5.4.0'),
            'tesseract *' => Process::result(output: 'STARKE PASTILLAS BALANCEO MANO DE OBRA ALINEACION'),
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
                    'odometer' => 0,
                    'shop_name' => 'STARKE',
                    'maintenance_category' => 'brakes',
                    'labor_cost' => 0,
                    'parts_cost' => 180000,
                    'services_cost' => 210000,
                    'total_cost' => 390000,
                    'notes' => 'Cambio de pastillas',
                    'items' => [
                        ['kind' => 'part', 'part_name' => 'PASTILLAS/BANDAS FRENO', 'quantity' => 1, 'unit_cost' => 180000],
                        ['kind' => 'service', 'part_name' => 'BALANCEO', 'quantity' => 4, 'unit_cost' => 17500],
                        ['kind' => 'service', 'part_name' => 'MANO DE OBRA FRENOS', 'quantity' => 1, 'unit_cost' => 70000],
                        ['kind' => 'service', 'part_name' => 'ALINEACIÓN', 'quantity' => 1, 'unit_cost' => 70000],
                    ],
                ]);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $user = User::factory()->create();
        $this->createVehicle($user, ['current_odometer' => 85300]);
        $user->forceFill(['telegram_chat_id' => '888778', 'telegram_linked_at' => now()])->save();

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 611,
            'message' => [
                'message_id' => 40,
                'chat' => ['id' => 888778],
                'photo' => [['file_id' => 'large-file', 'width' => 1280, 'height' => 1280]],
            ],
        ])->assertOk();

        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), '¿Cuál es el odómetro actual'));

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), '85.300 km (actual del vehículo)')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Total: COP 390.000')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Mano de obra y servicios: COP 210.000')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Repuestos: COP 180.000'));

        $callbackData = $this->telegramCallbackData('maint:save:');
        $this->assertNotNull($callbackData);

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 612,
            'callback_query' => [
                'id' => 'cb-maint-services',
                'data' => $callbackData,
                'message' => ['message_id' => 40, 'chat' => ['id' => 888778]],
            ],
        ])->assertOk();

        $vehicle = $user->vehicles()->firstOrFail();
        $this->assertDatabaseHas('maintenance_logs', [
            'vehicle_id' => $vehicle->id,
            'shop_name' => 'STARKE',
            'odometer' => '85300.00',
            'labor_cost' => '0.00',
            'parts_cost' => '180000.00',
            'services_cost' => '210000.00',
            'total_cost' => '390000.00',
        ]);
        $this->assertDatabaseHas('maintenance_items', ['part_name' => 'BALANCEO', 'kind' => 'service', 'quantity' => '4.00']);
        $this->assertDatabaseHas('maintenance_items', ['part_name' => 'ALINEACIÓN', 'kind' => 'service']);
        $this->assertDatabaseHas('maintenance_items', ['part_name' => 'MANO DE OBRA FRENOS', 'kind' => 'service']);
    }

    public function test_telegram_pending_maintenance_can_be_updated_by_text_instead_of_starting_fuel_flow(): void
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

            if (! str_contains($url, '/chat/completions')) {
                return Http::response(['ok' => true, 'result' => []]);
            }

            $encoded = (string) json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if (str_contains($encoded, 'Corrección/agregado del usuario')) {
                return $this->aiResponse([
                    'document_type' => 'maintenance',
                    'plate' => 'ABC123',
                    'date' => '2026-12-26',
                    'odometer' => 85300,
                    'shop_name' => 'STARKE',
                    'maintenance_category' => 'brakes',
                    'labor_cost' => 0,
                    'parts_cost' => 180000,
                    'services_cost' => 140000,
                    'total_cost' => 320000,
                    'notes' => 'Pastillas de freno',
                    'items' => [
                        ['kind' => 'part', 'part_name' => 'Pastillas de freno', 'quantity' => 1, 'unit_cost' => 180000],
                        ['kind' => 'service', 'part_name' => 'Balanceo', 'quantity' => 1, 'unit_cost' => 70000],
                        ['kind' => 'service', 'part_name' => 'Alineación', 'quantity' => 1, 'unit_cost' => 70000],
                    ],
                ]);
            }

            return $this->aiResponse([
                'document_type' => 'maintenance',
                'plate' => 'ABC123',
                'date' => '2026-12-26',
                'odometer' => 85300,
                'shop_name' => 'STARKE',
                'maintenance_category' => 'brakes',
                'labor_cost' => 0,
                'parts_cost' => 180000,
                'services_cost' => 0,
                'total_cost' => 180000,
                'notes' => 'Pastillas de freno',
                'items' => [
                    ['kind' => 'part', 'part_name' => 'Pastillas de freno', 'quantity' => 1, 'unit_cost' => 180000],
                ],
            ]);
        });

        $user = User::factory()->create();
        $this->createVehicle($user, ['current_odometer' => 85300]);
        $user->forceFill(['telegram_chat_id' => '888779', 'telegram_linked_at' => now()])->save();
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 621,
            'message' => [
                'message_id' => 50,
                'chat' => ['id' => 888779],
                'photo' => [['file_id' => 'large-file', 'width' => 1280, 'height' => 1280]],
            ],
        ])->assertOk();

        $callbackData = $this->telegramCallbackData('maint:save:');
        $this->assertNotNull($callbackData);

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 622,
            'message' => [
                'message_id' => 51,
                'chat' => ['id' => 888779],
                'text' => 'El balanceo y alineación también se le hizo',
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Balanceo')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Alineación')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Total: COP 320.000'));

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 623,
            'callback_query' => [
                'id' => 'cb-maint-update',
                'data' => $callbackData,
                'message' => ['message_id' => 51, 'chat' => ['id' => 888779]],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('maintenance_logs', [
            'vehicle_id' => $user->vehicles()->firstOrFail()->id,
            'parts_cost' => '180000.00',
            'services_cost' => '140000.00',
            'total_cost' => '320000.00',
        ]);
        $this->assertDatabaseHas('maintenance_items', ['part_name' => 'Balanceo', 'kind' => 'service']);
        $this->assertDatabaseHas('maintenance_items', ['part_name' => 'Alineación', 'kind' => 'service']);
    }

    public function test_telegram_fuel_with_missing_odometer_uses_vehicle_odometer_or_asks_when_both_are_zero(): void
    {
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), '/chat/completions')) {
                return $this->aiResponse([
                    'document_type' => 'fuel',
                    'plate' => 'ABC123',
                    'date' => '2026-12-26',
                    'odometer' => 0,
                    'volume' => 10,
                    'unit_price' => 16500,
                    'total_cost' => 165000,
                    'is_full_tank' => true,
                    'station' => 'Terpel',
                    'fuel_grade' => 'corriente',
                ]);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['current_odometer' => 24300]);
        $user->forceFill(['telegram_chat_id' => '888780', 'telegram_linked_at' => now()])->save();
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 631,
            'message' => [
                'message_id' => 60,
                'chat' => ['id' => 888780],
                'text' => 'Tanqueé 10 galones a 16.500 en Terpel',
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), '24.300 km (actual del vehículo)'));

        // A vehicle with no stored odometer must ask the user for one.
        $zeroUser = User::factory()->create();
        $this->createVehicle($zeroUser, ['plate' => 'XYZ987', 'current_odometer' => 0]);
        $zeroUser->forceFill(['telegram_chat_id' => '888781', 'telegram_linked_at' => now()])->save();

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 632,
            'message' => [
                'message_id' => 61,
                'chat' => ['id' => 888781],
                'text' => 'Tanqueé 10 galones a 16.500 en Terpel',
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), '¿Cuál es el odómetro actual'));

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 633,
            'message' => [
                'message_id' => 62,
                'chat' => ['id' => 888781],
                'text' => '25000',
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), '25.000 km'));
    }

    public function test_telegram_greeting_offers_maintenance_and_fuel_buttons_without_creating_an_empty_record(): void
    {
        Http::fake(fn () => Http::response(['ok' => true, 'result' => []]));

        $user = User::factory()->create();
        $this->createVehicle($user, ['current_odometer' => 88750]);
        $user->forceFill(['telegram_chat_id' => '889001', 'telegram_linked_at' => now()])->save();
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 701,
            'message' => [
                'message_id' => 80,
                'chat' => ['id' => 889001],
                'text' => 'Hola',
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), '¡Hola! ¿Qué quieres registrar en VeyraLife Auto?')
            && str_starts_with((string) ($request->data()['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? ''), 'intent:maint:')
            && str_starts_with((string) ($request->data()['reply_markup']['inline_keyboard'][0][1]['callback_data'] ?? ''), 'intent:fuel:'));

        $token = $this->telegramCallbackData('intent:maint:');
        $this->assertNotNull($token);

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 702,
            'callback_query' => [
                'id' => 'cb-greeting-maint',
                'data' => $token,
                'message' => ['message_id' => 80, 'chat' => ['id' => 889001]],
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Está bien. Cuéntame por audio o mensaje qué mantenimiento le hiciste al carro')
            && str_contains((string) ($request->data()['text'] ?? ''), 'combinar la factura con un audio o mensaje'));

        // Saying "Hola" again after choosing maintenance must repeat the prompt, not extract a zero maintenance.
        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 703,
            'message' => [
                'message_id' => 81,
                'chat' => ['id' => 889001],
                'text' => 'Hola',
            ],
        ])->assertOk();

        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/chat/completions'));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Revisa tu mantenimiento antes de guardar'));
        $this->assertDatabaseCount('maintenance_logs', 0);
    }

    public function test_telegram_greeting_fuel_choice_sends_fuel_prompt_with_audio_and_invoice_options(): void
    {
        Http::fake(fn () => Http::response(['ok' => true, 'result' => []]));

        $user = User::factory()->create();
        $this->createVehicle($user);
        $user->forceFill(['telegram_chat_id' => '889002', 'telegram_linked_at' => now()])->save();
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 711,
            'message' => [
                'message_id' => 82,
                'chat' => ['id' => 889002],
                'text' => 'Buenas tardes',
            ],
        ])->assertOk();

        $token = $this->telegramCallbackData('intent:fuel:');
        $this->assertNotNull($token);

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 712,
            'callback_query' => [
                'id' => 'cb-greeting-fuel',
                'data' => $token,
                'message' => ['message_id' => 82, 'chat' => ['id' => 889002]],
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && (string) ($request->data()['text'] ?? '') === 'Perfecto. Cuéntame por audio o mensaje la tanqueada (galones, valor y odómetro), o mándame directamente la factura.');

        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/chat/completions'));
    }

    public function test_telegram_fuel_voice_note_is_transcribed_and_prepared_for_confirmation(): void
    {
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();

            if (str_contains($url, '/chat/completions')) {
                $encoded = (string) json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                if (str_contains($encoded, 'input_audio')) {
                    return Http::response([
                        'choices' => [[
                            'message' => ['role' => 'assistant', 'content' => 'Tanqueé 10 galones a 16.500 en Terpel, odómetro 24.300'],
                        ]],
                    ]);
                }

                return $this->aiResponse([
                    'document_type' => 'fuel',
                    'plate' => 'ABC123',
                    'date' => '2026-12-26',
                    'odometer' => 0,
                    'volume' => 10,
                    'unit_price' => 16500,
                    'total_cost' => 165000,
                    'is_full_tank' => true,
                    'station' => 'Terpel',
                    'fuel_grade' => 'corriente',
                ]);
            }

            if (str_contains($url, '/getFile')) {
                return Http::response(['ok' => true, 'result' => ['file_id' => 'voice-fuel', 'file_path' => 'voice/fuel.wav']]);
            }

            if (str_contains($url, '/file/bot')) {
                return Http::response('RIFFfake-wav', 200, ['Content-Type' => 'audio/wav']);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $user = User::factory()->create();
        $this->createVehicle($user, ['current_odometer' => 24300]);
        $user->forceFill(['telegram_chat_id' => '889003', 'telegram_linked_at' => now()])->save();
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 721,
            'message' => [
                'message_id' => 83,
                'chat' => ['id' => 889003],
                'voice' => ['file_id' => 'voice-fuel', 'duration' => 6, 'mime_type' => 'audio/wav'],
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/chat/completions')
            && str_contains((string) json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'input_audio')
            && str_contains((string) json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning'));

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Revisa tu tanqueada antes de guardar')
            && str_contains((string) ($request->data()['text'] ?? ''), '24.300 km (actual del vehículo)'));
    }

    public function test_telegram_maintenance_text_without_prices_asks_for_each_missing_value_before_confirming(): void
    {
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), '/chat/completions')) {
                return $this->aiResponse([
                    'document_type' => 'maintenance',
                    'plate' => 'ABC123',
                    'date' => '2026-12-27',
                    'odometer' => 0,
                    'shop_name' => null,
                    'maintenance_category' => 'tires',
                    'labor_cost' => 0,
                    'parts_cost' => 0,
                    'services_cost' => 0,
                    'total_cost' => 0,
                    'notes' => null,
                    'items' => [],
                ]);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $user = User::factory()->create();
        $this->createVehicle($user, ['current_odometer' => 88750]);
        $user->forceFill(['telegram_chat_id' => '889004', 'telegram_linked_at' => now()])->save();
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 731,
            'message' => [
                'message_id' => 84,
                'chat' => ['id' => 889004],
                'text' => 'Le hice balanceo y alineación al carro',
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Me falta el valor de Balanceo. ¿Cuánto costó?'));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Revisa tu mantenimiento antes de guardar'));

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 732,
            'message' => [
                'message_id' => 85,
                'chat' => ['id' => 889004],
                'text' => '70.000',
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Me falta el valor de Alineación. ¿Cuánto costó?'));

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 733,
            'message' => [
                'message_id' => 86,
                'chat' => ['id' => 889004],
                'text' => '70 mil',
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Revisa tu mantenimiento antes de guardar')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Total: COP 140.000'));

        $callbackData = $this->telegramCallbackData('maint:save:');
        $this->assertNotNull($callbackData);

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 734,
            'callback_query' => [
                'id' => 'cb-maintenance-values',
                'data' => $callbackData,
                'message' => ['message_id' => 86, 'chat' => ['id' => 889004]],
            ],
        ])->assertOk();

        $vehicle = $user->vehicles()->firstOrFail();
        $this->assertDatabaseHas('maintenance_logs', [
            'vehicle_id' => $vehicle->id,
            'odometer' => '88750.00',
            'parts_cost' => '0.00',
            'services_cost' => '140000.00',
            'total_cost' => '140000.00',
        ]);
        $this->assertDatabaseHas('maintenance_items', ['part_name' => 'Balanceo', 'kind' => 'service', 'unit_cost' => '70000.00']);
        $this->assertDatabaseHas('maintenance_items', ['part_name' => 'Alineación', 'kind' => 'service', 'unit_cost' => '70000.00']);
    }

    public function test_telegram_photo_recovers_services_from_ocr_and_audio_follow_up_completes_labor(): void
    {
        config(['services.nvidia.ocr_driver' => 'tesseract']);
        Process::fake([
            'tesseract --version' => Process::result(output: 'tesseract 5.4.0'),
            'tesseract *' => Process::result(output: "STARKE\nPASTILLAS/BANDAS FRENO 1 180.000\nBALANCEO 4 17.500 70.000\nALINEACIÓN 70.000\nTOTAL 390.000"),
        ]);

        Http::fake(function (ClientRequest $request) {
            $url = $request->url();

            if (str_contains($url, '/getFile')) {
                return Http::response(['ok' => true, 'result' => ['file_id' => 'photo-or-voice', 'file_path' => 'photos/factura.jpg']]);
            }

            if (str_contains($url, '/file/bot')) {
                return Http::response("\xFF\xD8\xFF\xE0fake", 200, ['Content-Type' => 'image/jpeg']);
            }

            if (str_contains($url, '/chat/completions')) {
                $encoded = (string) json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                if (str_contains($encoded, 'input_audio')) {
                    return Http::response([
                        'choices' => [[
                            'message' => ['role' => 'assistant', 'content' => 'También le hicieron mano de obra por 70 mil'],
                        ]],
                    ]);
                }

                if (str_contains($encoded, 'Corrección/agregado del usuario')) {
                    return $this->aiResponse([
                        'document_type' => 'maintenance',
                        'plate' => 'ABC123',
                        'date' => '2026-12-26',
                        'odometer' => 88750,
                        'shop_name' => 'STARKE',
                        'maintenance_category' => 'brakes',
                        'labor_cost' => 0,
                        'parts_cost' => 180000,
                        'services_cost' => 210000,
                        'total_cost' => 390000,
                        'notes' => 'Pastillas y servicios',
                        'items' => [
                            ['kind' => 'part', 'part_name' => 'PASTILLAS/BANDAS FRENO', 'quantity' => 1, 'unit_cost' => 180000],
                            ['kind' => 'service', 'part_name' => 'BALANCEO', 'quantity' => 4, 'unit_cost' => 17500],
                            ['kind' => 'service', 'part_name' => 'ALINEACIÓN', 'quantity' => 1, 'unit_cost' => 70000],
                            ['kind' => 'service', 'part_name' => 'MANO DE OBRA FRENOS', 'quantity' => 1, 'unit_cost' => 70000],
                        ],
                    ]);
                }

                return $this->aiResponse([
                    'document_type' => 'maintenance',
                    'plate' => 'ABC123',
                    'date' => '2026-12-26',
                    'odometer' => 0,
                    'shop_name' => 'STARKE',
                    'maintenance_category' => 'brakes',
                    'labor_cost' => 0,
                    'parts_cost' => 180000,
                    'services_cost' => 0,
                    'total_cost' => 390000,
                    'notes' => 'Pastillas',
                    'items' => [
                        ['kind' => 'part', 'part_name' => 'PASTILLAS/BANDAS FRENO', 'quantity' => 1, 'unit_cost' => 180000],
                    ],
                ]);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $user = User::factory()->create();
        $this->createVehicle($user, ['current_odometer' => 88750]);
        $user->forceFill(['telegram_chat_id' => '889005', 'telegram_linked_at' => now()])->save();
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 741,
            'message' => [
                'message_id' => 87,
                'chat' => ['id' => 889005],
                'photo' => [['file_id' => 'photo-or-voice', 'width' => 1280, 'height' => 1280]],
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'BALANCEO')
            && str_contains((string) ($request->data()['text'] ?? ''), 'ALINEACIÓN')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Total: COP 320.000'));

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 742,
            'message' => [
                'message_id' => 88,
                'chat' => ['id' => 889005],
                'voice' => ['file_id' => 'photo-or-voice', 'duration' => 5, 'mime_type' => 'audio/wav'],
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/chat/completions')
            && str_contains((string) json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'input_audio'));
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'MANO DE OBRA FRENOS')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Total: COP 390.000'));

        $callbackData = $this->telegramCallbackData('maint:save:');
        $this->assertNotNull($callbackData);

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 743,
            'callback_query' => [
                'id' => 'cb-photo-audio',
                'data' => $callbackData,
                'message' => ['message_id' => 88, 'chat' => ['id' => 889005]],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('maintenance_logs', [
            'vehicle_id' => $user->vehicles()->firstOrFail()->id,
            'parts_cost' => '180000.00',
            'services_cost' => '210000.00',
            'total_cost' => '390000.00',
        ]);
        $this->assertDatabaseHas('maintenance_items', ['part_name' => 'BALANCEO', 'kind' => 'service', 'quantity' => '4.00']);
    }

    public function test_telegram_maintenance_draft_by_text_is_completed_when_invoice_photo_arrives(): void
    {
        config(['services.nvidia.ocr_driver' => 'tesseract']);
        Process::fake([
            'tesseract --version' => Process::result(output: 'tesseract 5.4.0'),
            'tesseract *' => Process::result(output: "STARKE\nPASTILLAS FRENO 1 180.000\nBALANCEO 4 17.500\nALINEACIÓN 70.000"),
        ]);

        Http::fake(function (ClientRequest $request) {
            $url = $request->url();

            if (str_contains($url, '/getFile')) {
                return Http::response(['ok' => true, 'result' => ['file_id' => 'draft-photo', 'file_path' => 'photos/factura.jpg']]);
            }

            if (str_contains($url, '/file/bot')) {
                return Http::response("\xFF\xD8\xFF\xE0fake", 200, ['Content-Type' => 'image/jpeg']);
            }

            if (str_contains($url, '/chat/completions')) {
                $encoded = (string) json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                if (str_contains($encoded, 'Texto extraído por OCR')) {
                    return $this->aiResponse([
                        'document_type' => 'maintenance',
                        'plate' => 'ABC123',
                        'date' => '2026-12-27',
                        'odometer' => 0,
                        'shop_name' => 'STARKE',
                        'maintenance_category' => 'brakes',
                        'labor_cost' => 0,
                        'parts_cost' => 180000,
                        'services_cost' => 0,
                        'total_cost' => 320000,
                        'notes' => 'Pastillas',
                        'items' => [
                            ['kind' => 'part', 'part_name' => 'PASTILLAS FRENO', 'quantity' => 1, 'unit_cost' => 180000],
                        ],
                    ]);
                }

                return $this->aiResponse([
                    'document_type' => 'maintenance',
                    'plate' => null,
                    'date' => '2026-12-27',
                    'odometer' => 0,
                    'shop_name' => null,
                    'maintenance_category' => 'tires',
                    'labor_cost' => 0,
                    'parts_cost' => 0,
                    'services_cost' => 0,
                    'total_cost' => 0,
                    'notes' => null,
                    'items' => [],
                ]);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $user = User::factory()->create();
        $this->createVehicle($user, ['current_odometer' => 88750]);
        $user->forceFill(['telegram_chat_id' => '889006', 'telegram_linked_at' => now()])->save();
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 751,
            'message' => [
                'message_id' => 89,
                'chat' => ['id' => 889006],
                'text' => 'Le hice balanceo y alineación al carro',
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Me falta el valor de Balanceo. ¿Cuánto costó?'));

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 752,
            'message' => [
                'message_id' => 90,
                'chat' => ['id' => 889006],
                'photo' => [['file_id' => 'draft-photo', 'width' => 1280, 'height' => 1280]],
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Revisa tu mantenimiento antes de guardar')
            && str_contains((string) ($request->data()['text'] ?? ''), 'BALANCEO')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Total: COP 320.000'));

        $callbackData = $this->telegramCallbackData('maint:save:');
        $this->assertNotNull($callbackData);

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 753,
            'callback_query' => [
                'id' => 'cb-draft-photo',
                'data' => $callbackData,
                'message' => ['message_id' => 90, 'chat' => ['id' => 889006]],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('maintenance_logs', [
            'vehicle_id' => $user->vehicles()->firstOrFail()->id,
            'parts_cost' => '180000.00',
            'services_cost' => '140000.00',
            'total_cost' => '320000.00',
        ]);
        $this->assertDatabaseHas('maintenance_items', ['part_name' => 'BALANCEO', 'kind' => 'service', 'quantity' => '4.00', 'unit_cost' => '17500.00']);
        $this->assertDatabaseHas('maintenance_items', ['part_name' => 'ALINEACIÓN', 'kind' => 'service', 'quantity' => '1.00', 'unit_cost' => '70000.00']);
    }

    public function test_telegram_audio_failure_shows_friendly_message_without_technical_details(): void
    {
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();

            if (str_contains($url, '/chat/completions')) {
                return Http::response(['error' => 'provider down 503'], 503);
            }

            if (str_contains($url, '/getFile')) {
                return Http::response(['ok' => true, 'result' => ['file_id' => 'broken-voice', 'file_path' => 'voice/broken.wav']]);
            }

            if (str_contains($url, '/file/bot')) {
                return Http::response('RIFFfake-wav', 200, ['Content-Type' => 'audio/wav']);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $user = User::factory()->create();
        $this->createVehicle($user);
        $user->forceFill(['telegram_chat_id' => '889007', 'telegram_linked_at' => now()])->save();
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 761,
            'message' => [
                'message_id' => 91,
                'chat' => ['id' => 889007],
                'voice' => ['file_id' => 'broken-voice', 'duration' => 4, 'mime_type' => 'audio/wav'],
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'No pude escuchar el audio. ¿Me lo escribes o me envías la factura?'));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && (str_contains((string) ($request->data()['text'] ?? ''), '503')
                || str_contains((string) ($request->data()['text'] ?? ''), 'provider down')));
    }

    public function test_telegram_answers_pico_y_placa_queries_by_text_and_command_without_ai_extraction(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-27 14:00:00', 'UTC'));
        $this->seed(PicoPlacaCitySeeder::class);
        $city = PicoPlacaCity::query()->where('slug', 'bogota')->firstOrFail();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => []]));

        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['plate' => 'UTL032', 'plate_last_digit' => '2']);
        $vehicle->update(['pico_placa_city_id' => $city->id, 'city_pico_placa' => 'Bogotá']);
        $user->forceFill(['telegram_chat_id' => '889008', 'telegram_linked_at' => now()])->save();
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 771,
            'message' => [
                'message_id' => 92,
                'chat' => ['id' => 889008],
                'text' => '¿Tengo pico y placa hoy?',
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), '🚗 Pico y placa · UTL032')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Bogotá · Último dígito: 2')
            && str_contains((string) ($request->data()['text'] ?? ''), 'No tienes pico y placa ese día')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Próxima restricción: 28/12/2026'));

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 772,
            'message' => [
                'message_id' => 93,
                'chat' => ['id' => 889008],
                'text' => '¿Tengo pico y placa mañana?',
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'El 2026-12-28 aplica pico y placa para tu placa')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Dígitos del día: 1, 2'));

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 773,
            'message' => [
                'message_id' => 94,
                'chat' => ['id' => 889008],
                'text' => '/picoplaca 2026-12-28',
            ],
        ])->assertOk();

        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/chat/completions'));
    }

    public function test_telegram_answers_pico_y_placa_from_voice_note(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-27 14:00:00', 'UTC'));
        $this->seed(PicoPlacaCitySeeder::class);
        $city = PicoPlacaCity::query()->where('slug', 'bogota')->firstOrFail();

        Http::fake(function (ClientRequest $request) {
            $url = $request->url();

            if (str_contains($url, '/chat/completions')) {
                return Http::response([
                    'choices' => [[
                        'message' => ['role' => 'assistant', 'content' => '¿Tengo pico y placa mañana?'],
                    ]],
                ]);
            }

            if (str_contains($url, '/getFile')) {
                return Http::response(['ok' => true, 'result' => ['file_id' => 'voice-pico', 'file_path' => 'voice/pico.wav']]);
            }

            if (str_contains($url, '/file/bot')) {
                return Http::response('RIFFfake-wav', 200, ['Content-Type' => 'audio/wav']);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['plate' => 'UTL032', 'plate_last_digit' => '2']);
        $vehicle->update(['pico_placa_city_id' => $city->id, 'city_pico_placa' => 'Bogotá']);
        $user->forceFill(['telegram_chat_id' => '889009', 'telegram_linked_at' => now()])->save();
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret-123'];

        $this->withHeaders($headers)->postJson('/api/v1/telegram/webhook', [
            'update_id' => 781,
            'message' => [
                'message_id' => 95,
                'chat' => ['id' => 889009],
                'voice' => ['file_id' => 'voice-pico', 'duration' => 4, 'mime_type' => 'audio/wav'],
            ],
        ])->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request->data()['text'] ?? ''), 'Pico y placa · UTL032')
            && str_contains((string) ($request->data()['text'] ?? ''), 'El 2026-12-28 aplica pico y placa para tu placa'));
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
