<?php

namespace App\Support;

/**
 * Minimal dependency-free PDF 1.4 writer using the built-in Helvetica fonts.
 * Kept intentionally small: the Hoja de Vida is a text/table report that must
 * fit the 2 GB memory budget without adding Composer packages or a browser.
 */
final class PdfWriter
{
    private const WIDTH = 595.28;

    private const HEIGHT = 841.89;

    private const MARGIN = 42.0;

    /** @var array<int, string> */
    private array $pages = [];

    private string $current = '';

    private float $y;

    public function __construct(
        private readonly string $title = 'VeyraLife',
    ) {
        $this->y = self::HEIGHT - self::MARGIN;
    }

    public function addPage(): void
    {
        if (trim($this->current) !== '') {
            $this->pages[] = $this->current;
        }

        $this->current = '';
        $this->y = self::HEIGHT - self::MARGIN;
    }

    public function spacer(float $height = 8.0): void
    {
        $this->y -= $height;
    }

    public function rule(): void
    {
        $this->ensureSpace(8.0);
        $this->current .= sprintf(
            "0.80 0.82 0.86 RG 0.6 w %.2F %.2F m %.2F %.2F l S\n",
            self::MARGIN,
            $this->y,
            self::WIDTH - self::MARGIN,
            $this->y,
        );
        $this->y -= 8.0;
    }

    public function heading(string $text): void
    {
        $this->ensureSpace(34.0);
        $this->spacer(6.0);
        $this->write(14.0, true, $text);
        $this->rule();
    }

    public function subheading(string $text): void
    {
        $this->ensureSpace(22.0);
        $this->spacer(4.0);
        $this->write(11.0, true, $text);
    }

    /**
     * @param  array<int, string>  $lines
     */
    public function bulletList(array $lines, float $size = 9.5): void
    {
        foreach ($lines as $line) {
            $this->paragraph('• '.$line, $size, false, 6.0);
        }
    }

    /**
     * @param  array<int, array{0: string, 1: string}>  $pairs
     */
    public function keyValueGrid(array $pairs, float $size = 9.5): void
    {
        $columnWidth = (self::WIDTH - self::MARGIN * 2) / 2;
        $maxRows = (int) ceil(count($pairs) / 2);

        for ($row = 0; $row < $maxRows; $row++) {
            $left = $pairs[$row * 2] ?? null;
            $right = $pairs[$row * 2 + 1] ?? null;
            $this->ensureSpace(16.0);

            if ($left !== null) {
                $this->drawAt(self::MARGIN, $size, true, $left[0].': ');
                $this->drawAt(self::MARGIN + $this->textWidth($left[0].': ', $size, true), $size, false, $left[1]);
            }

            if ($right !== null) {
                $x = self::MARGIN + $columnWidth;
                $this->drawAt($x, $size, true, $right[0].': ');
                $this->drawAt($x + $this->textWidth($right[0].': ', $size, true), $size, false, $right[1]);
            }

            $this->y -= $size * 1.55;
        }
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     * @param  array<int, float|int>  $widths  Relative column widths.
     */
    public function table(array $headers, array $rows, array $widths, float $size = 8.8): void
    {
        $this->tableRow($headers, $widths, $size, true);
        $this->tableRow(array_fill(0, count($headers), ''), $widths, 1.0, false, true);

        foreach ($rows as $row) {
            $this->tableRow($row, $widths, $size, false);
        }

        $this->spacer(6.0);
    }

    public function paragraph(string $text, float $size = 9.5, bool $bold = false, float $indent = 0.0): void
    {
        $width = self::WIDTH - self::MARGIN * 2 - $indent;
        $lines = $this->wrap($text, $width, $size, $bold);

        foreach ($lines as $line) {
            $this->ensureSpace($size * 1.5);
            $this->drawAt(self::MARGIN + $indent, $size, $bold, $line);
            $this->y -= $size * 1.45;
        }

        $this->y -= 1.5;
    }

    public function build(): string
    {
        if (trim($this->current) !== '' || $this->pages === []) {
            $this->pages[] = $this->current;
        }

        $objects = [];
        $pageIds = [];

        foreach ($this->pages as $index => $content) {
            $pageIds[] = 5 + ($index * 2);
        }

        $kids = implode(' ', array_map(fn (int $id): string => "{$id} 0 R", $pageIds));

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = "<< /Type /Pages /Kids [{$kids}] /Count ".count($pageIds).' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        foreach ($this->pages as $index => $content) {
            $pageId = 5 + ($index * 2);
            $contentId = $pageId + 1;
            $stream = $content;

            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::WIDTH.' '.self::HEIGHT.'] '
                .'/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.$contentId.' 0 R >>';
            $objects[$contentId] = '<< /Length '.strlen($stream).' >>'."\nstream\n".$stream.'endstream';
        }

        $infoId = max(array_keys($objects)) + 1;
        $objects[$infoId] = '<< /Title ('.$this->escape($this->title).') /Producer (VeyraLife Auto) >>';

        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $maxId = $infoId;
        $pdf .= "xref\n0 ".($maxId + 1)."\n";
        $pdf .= "0000000000 65535 f \n";

        for ($id = 1; $id <= $maxId; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
        }

        $pdf .= "trailer\n<< /Size ".($maxId + 1)." /Root 1 0 R /Info {$infoId} 0 R >>\n";
        $pdf .= "startxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, string>  $row
     * @param  array<int, float|int>  $widths
     */
    private function tableRow(array $headers, array $widths, float $size, bool $bold = false, bool $lineOnly = false): void
    {
        $totalWidth = self::WIDTH - self::MARGIN * 2;
        $sum = array_sum($widths) ?: 1;
        $x = self::MARGIN;
        $this->ensureSpace($size * 1.6);

        if ($lineOnly) {
            $this->current .= sprintf(
                "0.80 0.82 0.86 RG 0.5 w %.2F %.2F m %.2F %.2F l S\n",
                self::MARGIN,
                $this->y,
                self::WIDTH - self::MARGIN,
                $this->y,
            );
            $this->y -= 4.0;

            return;
        }

        foreach ($headers as $index => $cell) {
            $columnWidth = $totalWidth * ($widths[$index] / $sum);
            $text = $this->truncate((string) $cell, $columnWidth - 6, $size, $bold);
            $this->drawAt($x, $size, $bold, $text);
            $x += $columnWidth;
        }

        $this->y -= $size * 1.6;
    }

    private function write(float $size, bool $bold, string $text): void
    {
        $this->drawAt(self::MARGIN, $size, $bold, $text);
        $this->y -= $size * 1.5;
    }

    private function drawAt(float $x, float $size, bool $bold, string $text): void
    {
        $font = $bold ? 'F2' : 'F1';
        $this->current .= sprintf(
            "BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
            $font,
            $size,
            $x,
            $this->y,
            $this->escape($text),
        );
    }

    private function ensureSpace(float $needed): void
    {
        if ($this->y - $needed < self::MARGIN) {
            $this->addPage();
        }
    }

    /**
     * @return array<int, string>
     */
    private function wrap(string $text, float $width, float $size, bool $bold): array
    {
        $lines = [];

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $paragraph) {
            $words = preg_split('/\s+/', trim($paragraph)) ?: [];
            $line = '';

            foreach ($words as $word) {
                $candidate = $line === '' ? $word : $line.' '.$word;

                if ($line !== '' && $this->textWidth($candidate, $size, $bold) > $width) {
                    $lines[] = $line;
                    $line = $word;
                } else {
                    $line = $candidate;
                }
            }

            $lines[] = $line;
        }

        return $lines === [] ? [''] : $lines;
    }

    private function truncate(string $text, float $width, float $size, bool $bold): string
    {
        if ($this->textWidth($text, $size, $bold) <= $width) {
            return $text;
        }

        $trimmed = $text;

        while ($trimmed !== '' && $this->textWidth($trimmed.'…', $size, $bold) > $width) {
            $trimmed = mb_substr($trimmed, 0, -1);
        }

        return $trimmed.'…';
    }

    private function textWidth(string $text, float $size, bool $bold): float
    {
        $factor = $bold ? 0.55 : 0.52;

        return mb_strlen($text) * $size * $factor;
    }

    private function escape(string $text): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);

        if ($converted === false) {
            $converted = mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
        }

        $result = '';

        foreach (str_split($converted) as $char) {
            $code = ord($char);

            if ($char === '\\' || $char === '(' || $char === ')') {
                $result .= '\\'.$char;
            } elseif ($code < 32 || $code > 126) {
                $result .= sprintf('\\%03o', $code);
            } else {
                $result .= $char;
            }
        }

        return $result;
    }
}
