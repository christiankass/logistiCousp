<?php

namespace App\Modules\Core\Support;

use DateTimeInterface;
use IntlDateFormatter;
use NumberFormatter;

/**
 * Formatage des dates, nombres et montants selon la langue courante,
 * pour les e-mails, PDF et exports (l'API, elle, renvoie des valeurs brutes).
 *
 * fr : 1 234,5 · 19/11/2026 · 1 500,00 $US
 * en : 1,234.5 · 19/11/2026 · US$1,500.00
 */
class LocaleFormatter
{
    public function __construct(private readonly ?string $locale = null) {}

    public function number(float|int|string $value, int $decimals = 3): string
    {
        $f = new NumberFormatter($this->icuLocale(), NumberFormatter::DECIMAL);
        $f->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 0);
        $f->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $decimals);

        return $this->normalizeSpaces((string) $f->format((float) $value));
    }

    /** Montant dans une devise ISO 4217 (CDF, USD…). */
    public function money(float|int|string $amount, string $currency): string
    {
        $f = new NumberFormatter($this->icuLocale(), NumberFormatter::CURRENCY);

        return $this->normalizeSpaces((string) $f->formatCurrency((float) $amount, strtoupper($currency)));
    }

    /** Date, ou date et heure, dans le fuseau du site (Africa/Kinshasa par défaut). */
    public function date(DateTimeInterface $date, bool $withTime = false, string $timezone = 'Africa/Kinshasa'): string
    {
        $f = new IntlDateFormatter(
            $this->icuLocale(),
            IntlDateFormatter::SHORT,
            $withTime ? IntlDateFormatter::SHORT : IntlDateFormatter::NONE,
            $timezone,
            null,
            $withTime ? 'dd/MM/yyyy HH:mm' : 'dd/MM/yyyy',
        );

        return (string) $f->format($date);
    }

    private function icuLocale(): string
    {
        return ($this->locale ?? app()->getLocale()) === 'en' ? 'en_GB' : 'fr_CD';
    }

    /** Espaces insécables ICU remplacées par une espace simple, pour des sorties stables. */
    private function normalizeSpaces(string $s): string
    {
        return str_replace(["\u{202F}", "\u{00A0}"], ' ', $s);
    }
}
