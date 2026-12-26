<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GuideIncomeContextTest extends TestCase
{
    use RefreshDatabase;

    public function test_guide_asks_for_bonus_when_salary_and_role_are_known(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = User::factory()->create();

        Http::fake([
            '*/chat/completions' => $this->fakeResponse([
                'occupation' => 'Desarrollador de software',
                'monthly_income' => 4200000,
                'extraordinary_income' => 0,
                'questions' => [],
                'reply' => 'Entendí tu cargo y tu salario.',
            ]),
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'income',
                'text' => 'Soy desarrollador de software y gano 4.200.000 al mes.',
                'context' => [
                    'occupation' => '',
                    'monthly_income' => '',
                    'extraordinary_income' => '',
                ],
                'history' => [],
            ])
            ->assertOk()
            ->assertJsonPath('data.data.occupation', 'Desarrollador de software')
            ->assertJsonPath('data.data.monthly_income', '4200000.00')
            ->assertJsonPath('data.data.extraordinary_income', '0.00');

        $questions = $response->json('data.questions');
        $this->assertIsArray($questions);
        $this->assertContains(
            '¿Recibes prima, bonificación o algún ingreso extraordinario? Por ejemplo, la prima de junio y diciembre.',
            $questions,
        );

        Http::assertSent(function ($request): bool {
            $system = $request->data()['messages'][0]['content'] ?? '';

            return str_contains($system, 'extraordinary_income es la prima')
                && str_contains($system, '¿Recibes prima, bonificación o algún ingreso extraordinario?');
        });
    }

    public function test_guide_calculates_half_salary_as_bonus_and_does_not_ask_again(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = User::factory()->create();

        Http::fake([
            '*/chat/completions' => $this->fakeResponse([
                'occupation' => '',
                'monthly_income' => 0,
                'extraordinary_income' => 0,
                'questions' => [],
                'reply' => 'Listo, registré tu prima.',
            ]),
        ]);

        $firstMessage = 'Soy desarrollador de software y gano 4.200.000 al mes.';
        $firstReply = '¿Recibes prima, bonificación o algún ingreso extraordinario? Por ejemplo, la prima de junio y diciembre.';

        $response = $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'income',
                'text' => 'Recibo la mitad de mi salario en junio y diciembre.',
                'context' => [
                    'occupation' => 'Desarrollador de software',
                    'monthly_income' => '4200000.00',
                    'extraordinary_income' => '0.00',
                ],
                'history' => [
                    ['role' => 'user', 'content' => $firstMessage],
                    ['role' => 'assistant', 'content' => $firstReply],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.data.occupation', 'Desarrollador de software')
            ->assertJsonPath('data.data.monthly_income', '4200000.00')
            ->assertJsonPath('data.data.extraordinary_income', '2100000.00');

        $this->assertNotContains(
            '¿Recibes prima, bonificación o algún ingreso extraordinario? Por ejemplo, la prima de junio y diciembre.',
            $response->json('data.questions'),
        );
    }

    public function test_guide_respects_explicit_bonus_amount_and_no_bonus_answer(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = User::factory()->create();

        Http::fake([
            '*/chat/completions' => Http::sequence()
                ->push($this->fakePayload([
                    'occupation' => 'Analista',
                    'monthly_income' => 3000000,
                    'extraordinary_income' => 2000000,
                    'questions' => [],
                    'reply' => 'Registré tu prima de 2 millones.',
                ]))
                ->push($this->fakePayload([
                    'occupation' => 'Analista',
                    'monthly_income' => 3000000,
                    'extraordinary_income' => 0,
                    'questions' => [],
                    'reply' => 'Entendido, no tienes primas.',
                ])),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'income',
                'text' => 'Gano 3 millones y recibo prima de 2 millones en junio.',
                'context' => ['occupation' => 'Analista', 'monthly_income' => '3000000.00', 'extraordinary_income' => '0.00'],
                'history' => [],
            ])
            ->assertOk()
            ->assertJsonPath('data.data.extraordinary_income', '2000000.00');

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'income',
                'text' => 'No recibo primas ni bonos.',
                'context' => ['occupation' => 'Analista', 'monthly_income' => '3000000.00', 'extraordinary_income' => '0.00'],
                'history' => [
                    ['role' => 'user', 'content' => 'Gano 3 millones.'],
                    ['role' => 'assistant', 'content' => '¿Recibes prima, bonificación o algún ingreso extraordinario?'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.data.extraordinary_income', '0.00')
            ->assertJsonPath('data.questions', []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function fakePayload(array $payload): array
    {
        return [
            'choices' => [[
                'message' => ['content' => json_encode($payload)],
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fakeResponse(array $payload): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response($this->fakePayload($payload));
    }
}
