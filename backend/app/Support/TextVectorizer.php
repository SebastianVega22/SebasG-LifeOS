<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Lightweight local text vectorizer used by the assistant memory.
 *
 * It hashes unigrams and bigrams into a fixed-size normalized vector so the
 * assistant can retrieve relevant past conversations without an external
 * embedding provider or extra secrets.
 */
final class TextVectorizer
{
    private const DIMENSIONS = 96;

    private const STOPWORDS = [
        'a', 'al', 'algo', 'algun', 'alguna', 'alguno', 'ante', 'antes', 'como', 'con', 'contra',
        'cuando', 'de', 'del', 'desde', 'donde', 'dos', 'el', 'ella', 'ellas', 'ellos', 'en',
        'entre', 'era', 'es', 'esa', 'ese', 'eso', 'esta', 'este', 'esto', 'estos', 'ha', 'hasta',
        'hay', 'la', 'las', 'le', 'les', 'lo', 'los', 'mas', 'me', 'mi', 'mis', 'mucho', 'muy',
        'no', 'nos', 'o', 'para', 'pero', 'poco', 'por', 'porque', 'que', 'quien', 'se', 'sin',
        'sobre', 'son', 'su', 'sus', 'tambien', 'te', 'tiene', 'todo', 'tu', 'tus', 'un', 'una',
        'uno', 'unos', 'y', 'ya', 'yo', 'the', 'and', 'for', 'from', 'with', 'that', 'this', 'are',
        'was', 'were', 'have', 'has', 'had', 'not', 'you', 'your', 'our', 'but', 'can', 'will',
        'o', 'os', 'as', 'um', 'uma', 'e', 'em', 'do', 'da', 'dos', 'das', 'no', 'na', 'nas', 'que',
        'com', 'para', 'por', 'se', 'meu', 'minha', 'meus', 'minhas', 'seu', 'sua', 'de', 'ao',
    ];

    /**
     * @return list<float>
     */
    public static function embed(string $text, int $dimensions = self::DIMENSIONS): array
    {
        $normalized = mb_strtolower(Str::ascii($text), 'UTF-8');
        preg_match_all('/[a-z0-9]+/u', $normalized, $matches);

        $tokens = array_values(array_filter(
            $matches[0] ?? [],
            fn (string $token): bool => strlen($token) >= 2 && ! in_array($token, self::STOPWORDS, true),
        ));

        if ($tokens === []) {
            return array_fill(0, $dimensions, 0.0);
        }

        $vector = array_fill(0, $dimensions, 0.0);

        foreach ($tokens as $index => $token) {
            $weight = 1.0;
            self::addToken($vector, $token, $weight, $dimensions);

            if (isset($tokens[$index + 1])) {
                self::addToken($vector, $token.'_'.$tokens[$index + 1], 0.65, $dimensions);
            }
        }

        $norm = sqrt(array_sum(array_map(fn (float $value): float => $value * $value, $vector)));

        if ($norm <= 0.0) {
            return array_fill(0, $dimensions, 0.0);
        }

        return array_map(
            fn (float $value): float => round($value / $norm, 6),
            $vector,
        );
    }

    /**
     * @param  list<float>  $left
     * @param  list<float>  $right
     */
    public static function cosine(array $left, array $right): float
    {
        if ($left === [] || $right === []) {
            return 0.0;
        }

        $length = min(count($left), count($right));
        $dot = 0.0;
        $normLeft = 0.0;
        $normRight = 0.0;

        for ($i = 0; $i < $length; $i++) {
            $a = (float) ($left[$i] ?? 0);
            $b = (float) ($right[$i] ?? 0);
            $dot += $a * $b;
            $normLeft += $a * $a;
            $normRight += $b * $b;
        }

        if ($normLeft <= 0.0 || $normRight <= 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($normLeft) * sqrt($normRight));
    }

    /**
     * @param  list<float>  $vector
     */
    private static function addToken(array &$vector, string $token, float $weight, int $dimensions): void
    {
        $hash = crc32($token);
        $bucket = $hash % $dimensions;
        $sign = (($hash >> 16) & 1) === 0 ? 1.0 : -1.0;
        $vector[$bucket] += $sign * $weight;
    }
}
