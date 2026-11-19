<?php

namespace App\Modules\Core\Support;

use Illuminate\Support\Arr;

/**
 * Compare les fichiers lang/fr et lang/en (PHP et JSON).
 */
class TranslationChecker
{
    /** @return list<string> */
    public function problems(string $langPath): array
    {
        $locales = Locales::supported();
        $catalogs = [];
        foreach ($locales as $locale) {
            $catalogs[$locale] = $this->load($langPath, $locale);
        }

        $problems = [];
        $allKeys = array_unique(array_merge(...array_map('array_keys', array_values($catalogs))));
        sort($allKeys);

        foreach ($allKeys as $key) {
            $params = [];
            foreach ($locales as $locale) {
                if (! array_key_exists($key, $catalogs[$locale])) {
                    $problems[] = "[{$locale}] clé manquante / missing key: {$key}";

                    continue;
                }
                $value = $catalogs[$locale][$key];
                if (! is_string($value) || trim($value) === '') {
                    $problems[] = "[{$locale}] valeur vide / empty value: {$key}";

                    continue;
                }
                preg_match_all('/:([a-zA-Z_]+)/', $value, $m);
                $p = array_unique($m[1]);
                sort($p);
                $params[$locale] = $p;
            }
            if (count($params) === count($locales) && count(array_unique(array_map('json_encode', $params))) > 1) {
                $problems[] = "paramètres différents / placeholder mismatch: {$key}";
            }
        }

        return $problems;
    }

    public function keyCount(string $langPath): int
    {
        return count($this->load($langPath, Locales::supported()[0]));
    }

    /** @return array<string, mixed> */
    private function load(string $langPath, string $locale): array
    {
        $flat = [];
        foreach (glob("{$langPath}/{$locale}/*.php") ?: [] as $file) {
            $group = basename($file, '.php');
            foreach (Arr::dot(require $file) as $k => $v) {
                $flat["{$group}.{$k}"] = $v;
            }
        }
        $json = "{$langPath}/{$locale}.json";
        if (is_file($json)) {
            foreach (json_decode((string) file_get_contents($json), true, flags: JSON_THROW_ON_ERROR) as $k => $v) {
                $flat["json:{$k}"] = $v;
            }
        }

        return $flat;
    }
}
