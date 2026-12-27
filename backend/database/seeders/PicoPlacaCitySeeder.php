<?php

namespace Database\Seeders;

use App\Models\PicoPlacaCity;
use Illuminate\Database\Seeder;

class PicoPlacaCitySeeder extends Seeder
{
    public function run(): void
    {
        PicoPlacaCity::updateOrCreate(
            ['slug' => 'bogota'],
            [
                'name' => 'Bogotá',
                'department' => 'Cundinamarca',
                'timezone' => 'America/Bogota',
                'digits_by_weekday' => [
                    '1' => [1, 2],
                    '2' => [3, 4],
                    '3' => [5, 6],
                    '4' => [7, 8],
                    '5' => [9, 0],
                ],
                'active_hours' => [
                    'start' => '06:00',
                    'end' => '20:30',
                ],
                'holidays' => [
                    '2026-01-01',
                    '2026-01-12',
                    '2026-03-23',
                    '2026-04-02',
                    '2026-04-03',
                    '2026-05-01',
                    '2026-05-18',
                    '2026-06-08',
                    '2026-06-15',
                    '2026-06-29',
                    '2026-07-20',
                    '2026-08-07',
                    '2026-08-17',
                    '2026-10-12',
                    '2026-11-02',
                    '2026-11-16',
                    '2026-12-08',
                ],
                'source_url' => 'https://www.bogota.gov.co/',
                'verified_at' => now(),
                'notes' => 'Rotación base de dos dígitos por día hábil. Verifica cambios oficiales de la Alcaldía de Bogotá.',
                'is_active' => true,
            ],
        );
    }
}
