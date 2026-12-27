<?php

namespace Database\Seeders;

use App\Models\VehicleCatalogModel;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Base de referencias compatibles investigada por marca / modelo / año.
 * Los valores son orientativos para el mercado colombiano y el usuario puede
 * ajustarlos en su ficha; no son valores de negocio configurables.
 */
class VehicleCatalogSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        foreach ($this->models() as $row) {
            $model = VehicleCatalogModel::firstOrCreate(
                [
                    'brand' => $row['brand'],
                    'model' => $row['model'],
                    'year_from' => $row['year_from'],
                    'year_to' => $row['year_to'],
                ],
                [
                    'engine' => $row['engine'] ?? null,
                    'fuel_type' => $row['fuel_type'],
                    'tank_capacity' => $row['tank_capacity'] ?? null,
                ],
            );

            foreach ($row['specs'] as $spec) {
                $model->specs()->firstOrCreate(
                    ['category' => $spec['category'], 'label' => $spec['label']],
                    [
                        'recommended_value' => $spec['value'],
                        'notes' => $spec['notes'] ?? null,
                    ],
                );
            }

            foreach ($row['rules'] as $rule) {
                $model->rules()->firstOrCreate(
                    ['title' => $rule['title']],
                    [
                        'category' => $rule['category'] ?? null,
                        'interval_km' => $rule['km'] ?? null,
                        'interval_months' => $rule['months'] ?? null,
                    ],
                );
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function models(): array
    {
        $oilFilter = fn (string $oem, string $alternate): array => [
            'category' => 'oil_filter',
            'label' => 'Filtro de aceite',
            'value' => "{$oem} / {$alternate}",
            'notes' => 'Referencia OEM y alternativa compatible.',
        ];

        $airFilter = fn (string $oem, string $alternate): array => [
            'category' => 'air_filter',
            'label' => 'Filtro de aire',
            'value' => "{$oem} / {$alternate}",
            'notes' => 'Revisar cada 10.000 km y cambiar si está saturado.',
        ];

        $fuelFilter = fn (string $oem, string $alternate): array => [
            'category' => 'fuel_filter',
            'label' => 'Filtro de gasolina',
            'value' => "{$oem} / {$alternate}",
        ];

        $sparkPlugs = fn (string $reference): array => [
            'category' => 'spark_plugs',
            'label' => 'Bujías',
            'value' => $reference,
            'notes' => 'Separación de electrodos 0,8 - 0,9 mm.',
        ];

        $oil = fn (string $viscosity, string $spec): array => [
            'category' => 'oil',
            'label' => 'Aceite de motor',
            'value' => "{$viscosity} {$spec}",
            'notes' => 'Capacidad aproximada con filtro incluido.',
        ];

        $battery = fn (string $size, string $cca): array => [
            'category' => 'battery',
            'label' => 'Batería',
            'value' => "{$size} · {$cca} CCA",
            'notes' => 'Verificar bornes y alternador en cada servicio.',
        ];

        $tires = fn (string $size, string $pressure): array => [
            'category' => 'tires',
            'label' => 'Medida de llantas',
            'value' => $size,
            'notes' => "Presión recomendada: {$pressure} psi (ver etiqueta en puerta conductor).",
        ];

        $tirePressure = fn (string $front, string $rear): array => [
            'category' => 'tire_pressure',
            'label' => 'Presión recomendada',
            'value' => "Delanteras {$front} psi / Traseras {$rear} psi",
            'notes' => 'Medir en frío, incluido el repuesto.',
        ];

        $bulbs = fn (string $low, string $high, string $fog): array => [
            'category' => 'bulbs',
            'label' => 'Bombillos',
            'value' => "Bajas {$low} · Altas {$high} · Exploradoras {$fog}",
            'notes' => 'Revisar luces de freno, reversa y direccionales.',
        ];

        return [
            [
                'brand' => 'Chevrolet',
                'model' => 'Spark GT',
                'year_from' => 2018,
                'year_to' => 2023,
                'engine' => '1.2 L 4 cilindros',
                'fuel_type' => 'gasoline',
                'tank_capacity' => 35,
                'specs' => [
                    $oil('5W-30', 'API SN / dexos1 · 3,75 L'),
                    $oilFilter('OEM 25193595', 'Fram PH9018 / Mann W 7022'),
                    $airFilter('OEM 28277591', 'Fram CA10168 / Mann C 27016'),
                    $fuelFilter('OEM 25121430', 'Fram G10280 / Mann WK 59'),
                    $sparkPlugs('NGK DCPR7E-N-10 / Denso IXU22'),
                    $battery('NS40ZL', '330 - 350'),
                    $tires('165/65 R14', '30'),
                    $tirePressure('30', '28'),
                    $bulbs('H4 12V 60/55W', 'H4 12V 60/55W', 'H8 12V 35W'),
                ],
                'rules' => [
                    ['title' => 'Cambio de aceite y filtro', 'category' => 'oil_filters', 'km' => 5000, 'months' => 6],
                    ['title' => 'Filtro de aire', 'category' => 'oil_filters', 'km' => 10000, 'months' => 12],
                    ['title' => 'Pastillas y líquido de frenos', 'category' => 'brakes', 'km' => 20000, 'months' => 24],
                    ['title' => 'Bujías', 'category' => 'electrical', 'km' => 30000, 'months' => 36],
                    ['title' => 'Rotación de llantas', 'category' => 'tires', 'km' => 10000, 'months' => 12],
                ],
            ],
            [
                'brand' => 'Chevrolet',
                'model' => 'Onix',
                'year_from' => 2020,
                'year_to' => 2024,
                'engine' => '1.0 L Turbo 3 cilindros',
                'fuel_type' => 'gasoline',
                'tank_capacity' => 38,
                'specs' => [
                    $oil('0W-20', 'API SP / dexos1 Gen 3 · 4,0 L'),
                    $oilFilter('OEM 12706599', 'Fram PH9018 / Mann W 712/75'),
                    $airFilter('OEM 12707734', 'Fram CA12050 / Mann C 27016'),
                    $fuelFilter('OEM 12707299', 'Fram G10280'),
                    $sparkPlugs('NGK ILNKR7C11 / Denso IXUH22I'),
                    $battery('NS40ZL', '350 - 380'),
                    $tires('185/65 R15', '30'),
                    $tirePressure('30', '28'),
                    $bulbs('H7 12V 55W', 'H7 12V 55W', 'H16 12V 19W'),
                ],
                'rules' => [
                    ['title' => 'Cambio de aceite y filtro', 'category' => 'oil_filters', 'km' => 10000, 'months' => 12],
                    ['title' => 'Pastillas y líquido de frenos', 'category' => 'brakes', 'km' => 25000, 'months' => 24],
                    ['title' => 'Bujías', 'category' => 'electrical', 'km' => 45000, 'months' => 48],
                    ['title' => 'Rotación de llantas', 'category' => 'tires', 'km' => 10000, 'months' => 12],
                ],
            ],
            [
                'brand' => 'Renault',
                'model' => 'Logan',
                'year_from' => 2018,
                'year_to' => 2023,
                'engine' => '1.6 L 16V',
                'fuel_type' => 'gasoline',
                'tank_capacity' => 50,
                'specs' => [
                    $oil('5W-30', 'RN0700 / RN0710 · 4,2 L'),
                    $oilFilter('OEM 8200768913', 'Fram PH6607 / Mann W 67/1'),
                    $airFilter('OEM 8200886705', 'Fram CA10049 / Mann C 2344'),
                    $fuelFilter('OEM 8200453605', 'Fram G10223'),
                    $sparkPlugs('NGK LZKAR7B-10 / Denso K20HR-U11'),
                    $battery('NS60L', '450 - 480'),
                    $tires('185/65 R15', '32'),
                    $tirePressure('32', '30'),
                    $bulbs('H4 12V 60/55W', 'H4 12V 60/55W', 'H11 12V 55W'),
                ],
                'rules' => [
                    ['title' => 'Cambio de aceite y filtro', 'category' => 'oil_filters', 'km' => 10000, 'months' => 12],
                    ['title' => 'Correa de repartición', 'category' => 'timing_belt', 'km' => 60000, 'months' => 48],
                    ['title' => 'Pastillas y líquido de frenos', 'category' => 'brakes', 'km' => 30000, 'months' => 24],
                    ['title' => 'Rotación de llantas', 'category' => 'tires', 'km' => 10000, 'months' => 12],
                ],
            ],
            [
                'brand' => 'Kia',
                'model' => 'Picanto',
                'year_from' => 2019,
                'year_to' => 2024,
                'engine' => '1.2 L 4 cilindros',
                'fuel_type' => 'gasoline',
                'tank_capacity' => 35,
                'specs' => [
                    $oil('5W-20', 'API SN Plus · 3,5 L'),
                    $oilFilter('OEM 2630035504', 'Fram PH9688 / Mann W 811/80'),
                    $airFilter('OEM 281131Y100', 'Fram CA11153 / Mann C 2731'),
                    $fuelFilter('OEM 311121R000', 'Fram G10280'),
                    $sparkPlugs('NGK SILZKR7B11 / Denso IXUH22'),
                    $battery('NS40ZL', '350 - 380'),
                    $tires('175/60 R15', '30'),
                    $tirePressure('30', '28'),
                    $bulbs('H4 12V 60/55W', 'H4 12V 60/55W', 'H11 12V 55W'),
                ],
                'rules' => [
                    ['title' => 'Cambio de aceite y filtro', 'category' => 'oil_filters', 'km' => 10000, 'months' => 12],
                    ['title' => 'Pastillas y líquido de frenos', 'category' => 'brakes', 'km' => 25000, 'months' => 24],
                    ['title' => 'Rotación de llantas', 'category' => 'tires', 'km' => 10000, 'months' => 12],
                ],
            ],
            [
                'brand' => 'Mazda',
                'model' => 'Mazda 2',
                'year_from' => 2020,
                'year_to' => 2024,
                'engine' => '1.5 L Skyactiv-G',
                'fuel_type' => 'gasoline',
                'tank_capacity' => 44,
                'specs' => [
                    $oil('0W-20', 'API SN / Mazda Genuine · 4,2 L'),
                    $oilFilter('OEM PE0114302A', 'Fram PH7317 / Mann W 67/1'),
                    $airFilter('OEM PE07133A0A', 'Fram CA11781 / Mann C 2201'),
                    $sparkPlugs('NGK PE5R-18-110', 'Denso IXUH22'),
                    $battery('NS40ZL', '380 - 400'),
                    $tires('185/65 R15', '32'),
                    $tirePressure('32', '30'),
                    $bulbs('H11 12V 55W', 'H9 12V 65W', 'H11 12V 55W'),
                ],
                'rules' => [
                    ['title' => 'Cambio de aceite y filtro', 'category' => 'oil_filters', 'km' => 10000, 'months' => 12],
                    ['title' => 'Filtro de aire y cabina', 'category' => 'oil_filters', 'km' => 20000, 'months' => 24],
                    ['title' => 'Pastillas y líquido de frenos', 'category' => 'brakes', 'km' => 30000, 'months' => 24],
                    ['title' => 'Rotación de llantas', 'category' => 'tires', 'km' => 10000, 'months' => 12],
                ],
            ],
            [
                'brand' => 'Hyundai',
                'model' => 'Grand i10',
                'year_from' => 2020,
                'year_to' => 2024,
                'engine' => '1.2 L 4 cilindros',
                'fuel_type' => 'gasoline',
                'tank_capacity' => 37,
                'specs' => [
                    $oil('5W-20', 'API SN Plus · 3,5 L'),
                    $oilFilter('OEM 2630035504', 'Fram PH9688 / Mann W 811/80'),
                    $airFilter('OEM 281130X000', 'Fram CA11153 / Mann C 2731'),
                    $sparkPlugs('NGK SILZKR7B11 / Denso IXUH22'),
                    $battery('NS40ZL', '350 - 380'),
                    $tires('165/65 R14', '30'),
                    $tirePressure('30', '28'),
                    $bulbs('H4 12V 60/55W', 'H4 12V 60/55W', 'H11 12V 55W'),
                ],
                'rules' => [
                    ['title' => 'Cambio de aceite y filtro', 'category' => 'oil_filters', 'km' => 10000, 'months' => 12],
                    ['title' => 'Pastillas y líquido de frenos', 'category' => 'brakes', 'km' => 25000, 'months' => 24],
                    ['title' => 'Rotación de llantas', 'category' => 'tires', 'km' => 10000, 'months' => 12],
                ],
            ],
            [
                'brand' => 'Suzuki',
                'model' => 'Swift',
                'year_from' => 2019,
                'year_to' => 2024,
                'engine' => '1.2 L DualJet',
                'fuel_type' => 'gasoline',
                'tank_capacity' => 37,
                'specs' => [
                    $oil('0W-20', 'API SN / Suzuki Ecstar · 3,6 L'),
                    $oilFilter('OEM 1651070L00', 'Fram PH6607 / Mann W 67/1'),
                    $airFilter('OEM 1378062R00', 'Fram CA11756'),
                    $sparkPlugs('NGK SILZKR6B10E / Denso IXUH22'),
                    $battery('NS40ZL', '350 - 380'),
                    $tires('175/65 R15', '30'),
                    $tirePressure('30', '28'),
                    $bulbs('H4 12V 60/55W', 'H4 12V 60/55W', 'H11 12V 55W'),
                ],
                'rules' => [
                    ['title' => 'Cambio de aceite y filtro', 'category' => 'oil_filters', 'km' => 10000, 'months' => 12],
                    ['title' => 'Pastillas y líquido de frenos', 'category' => 'brakes', 'km' => 25000, 'months' => 24],
                    ['title' => 'Rotación de llantas', 'category' => 'tires', 'km' => 10000, 'months' => 12],
                ],
            ],
        ];
    }
}
