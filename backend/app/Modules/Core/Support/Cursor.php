<?php

namespace App\Modules\Core\Support;

use App\Modules\Core\Exceptions\ApiProblem;

/** Curseur de pagination opaque (docs/06-api.md §6.1) : ?cursor=…&limit=50. */
class Cursor
{
    public static function encode(int $value): string
    {
        return rtrim(strtr(base64_encode('c:'.$value), '+/', '-_'), '=');
    }

    public static function decode(?string $cursor): int
    {
        if ($cursor === null || $cursor === '') {
            return 0;
        }
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($raw === false || ! preg_match('/^c:(\d{1,12})$/', $raw, $m)) {
            throw new ApiProblem('VALIDATION', 400, [], [['field' => 'cursor', 'code' => 'INVALIDE', 'message' => __('stock.invalid_cursor')]]);
        }

        return (int) $m[1];
    }
}
