<?php

namespace App\Console\Commands;

use App\Services\VehicleAlertService;
use Illuminate\Console\Command;

class ScanVehicleAlerts extends Command
{
    protected $signature = 'vehicles:scan-alerts';

    protected $description = 'Generate in-app vehicle alerts for legal expirations, maintenance, consumption, tires and odometer reminders';

    public function handle(VehicleAlertService $alerts): int
    {
        $created = $alerts->scanAll();

        $this->info("Created {$created} vehicle alert(s).");

        return self::SUCCESS;
    }
}
