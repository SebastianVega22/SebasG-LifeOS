<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\VehicleReceiptExtractorService;
use Illuminate\Console\Command;

class TestVehicleVision extends Command
{
    protected $signature = 'vehicles:test-vision
        {path? : Path to a receipt image}
        {--text= : Test text extraction instead of an image}';

    protected $description = 'Test vehicle receipt OCR/vision configuration with an image or text';

    public function handle(VehicleReceiptExtractorService $extractor): int
    {
        $user = new User;
        $user->settings = [];

        try {
            if ($this->option('text')) {
                $result = $extractor->extractFromText($user, null, (string) $this->option('text'));
                $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }

            $path = (string) ($this->argument('path') ?: '');

            if ($path === '' || ! is_file($path)) {
                $this->error('Provide a readable image path or use --text="..."');

                return self::FAILURE;
            }

            $binary = file_get_contents($path);
            $mime = mime_content_type($path) ?: 'image/jpeg';
            $result = $extractor->extractFromImage($user, null, (string) $binary, $mime);
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
