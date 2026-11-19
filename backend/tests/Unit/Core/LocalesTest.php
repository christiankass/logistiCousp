<?php

namespace Tests\Unit\Core;

use App\Modules\Core\Support\Locales;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LocalesTest extends TestCase
{
    /** @return array<string, array{?string, ?string}> */
    public static function headers(): array
    {
        return [
            'vide' => [null, null],
            'français' => ['fr', 'fr'],
            'français RDC' => ['fr-CD', 'fr'],
            'anglais US' => ['en-US,en;q=0.9', 'en'],
            'priorité q' => ['fr;q=0.5, en;q=0.8', 'en'],
            'non pris en charge' => ['de, ln', null],
            'repli sur la 2e' => ['ln-CD, en;q=0.7', 'en'],
            'q=0 exclu' => ['en;q=0, fr;q=0.1', 'fr'],
        ];
    }

    #[DataProvider('headers')]
    public function test_from_accept_language(?string $header, ?string $expected): void
    {
        $this->assertSame($expected, Locales::fromAcceptLanguage($header));
    }
}
