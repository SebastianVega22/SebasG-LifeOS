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
        $path = sys_get_temp_dir().'/veyra_receipt_'.bin2hex(random_bytes(8)).$extension;

        try {
            file_put_contents($path, $binary);
            $result = Process::timeout(60)->run(
                'tesseract '.escapeshellarg($path).' stdout -l spa --psm 6',
            );

            if (! $result->successful()) {
                throw new \RuntimeException('Tesseract no pudo leer la imagen.');
            }

            $text = trim($result->output());

            if ($text === '') {
                throw new \RuntimeException('No se detectó texto en la imagen.');
            }

            return $text;
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
}
