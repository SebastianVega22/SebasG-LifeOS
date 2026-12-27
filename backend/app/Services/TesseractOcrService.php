<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;

/**
 * Local OCR fallback using Tesseract. Keeps invoice images inside the server.
 */
final class TesseractOcrService
{
    public function available(): bool
    {
        try {
            return Process::timeout(5)->run('tesseract --version')->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public function extract(string $binary, string $mime): string
    {
        if (! $this->available()) {
            throw new \RuntimeException('Tesseract OCR no está instalado en el servidor.');
        }

        $extension = match (true) {
            str_contains($mime, 'png') => '.png',
            str_contains($mime, 'webp') => '.webp',
            default => '.jpg',
        };
        $base = sys_get_temp_dir().'/veyra_receipt_'.bin2hex(random_bytes(8));
        $path = $base.$extension;
        $processed = $base.'_processed.png';

        try {
            file_put_contents($path, $binary);
            $input = $this->preprocess($path, $processed) ?? $path;
            $outputs = [];

            foreach ([4, 6] as $psm) {
                $result = Process::timeout(60)->run(
                    'tesseract '.escapeshellarg($input)." stdout -l spa --psm {$psm}",
                );

                if ($result->successful()) {
                    $text = trim($result->output());
                    if ($text !== '') {
                        $outputs[] = $text;
                    }
                }
            }

            if ($outputs === []) {
                throw new \RuntimeException('Tesseract no pudo leer la imagen.');
            }

            usort($outputs, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

            return $outputs[0];
        } finally {
            foreach ([$path, $processed] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }

    private function preprocess(string $input, string $output): ?string
    {
        try {
            $available = Process::timeout(5)->run('magick -version')->successful();
        } catch (\Throwable) {
            return null;
        }

        if (! $available) {
            return null;
        }

        try {
            Process::timeout(30)->run(
                'magick '.escapeshellarg($input).' -resize 200% -colorspace Gray -contrast-stretch 1%x1% -sharpen 0x1 '.escapeshellarg($output),
            );
        } catch (\Throwable) {
            return null;
        }

        return is_file($output) ? $output : null;
    }
}
