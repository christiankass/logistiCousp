<?php

namespace App\Modules\Core\Support;

/**
 * Langues prises en charge par SIGLS : français et anglais.
 */
final class Locales
{
    /** @return list<string> */
    public static function supported(): array
    {
        return config('sigls.locales');
    }

    public static function isSupported(?string $locale): bool
    {
        return $locale !== null && in_array($locale, self::supported(), true);
    }

    /**
     * Première langue prise en charge d'un en-tête Accept-Language, selon
     * l'ordre de préférence (q). « en-US » donne « en », « fr-CD » donne « fr ».
     */
    public static function fromAcceptLanguage(?string $header): ?string
    {
        if ($header === null || trim($header) === '') {
            return null;
        }

        $candidates = [];
        foreach (explode(',', $header) as $i => $part) {
            $pieces = array_map('trim', explode(';', $part));
            $tag = strtolower($pieces[0]);
            $q = 1.0;
            foreach (array_slice($pieces, 1) as $param) {
                if (str_starts_with($param, 'q=')) {
                    $q = (float) substr($param, 2);
                }
            }
            if ($q > 0 && $tag !== '') {
                $candidates[] = ['lang' => explode('-', $tag)[0], 'q' => $q, 'i' => $i];
            }
        }
        usort($candidates, fn ($a, $b) => [$b['q'], $a['i']] <=> [$a['q'], $b['i']]);

        foreach ($candidates as $c) {
            if (self::isSupported($c['lang'])) {
                return $c['lang'];
            }
        }

        return null;
    }
}
