<?php

namespace App\Modules\Core\Exceptions;

use RuntimeException;

/**
 * Erreur métier rendue au format RFC 9457 Problem Details.
 *
 * Le code est stable et ne dépend pas de la langue ; le titre et le détail
 * sont traduits à partir de lang/{fr,en}/errors.php.
 */
class ApiProblem extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $detailParams  paramètres du message de détail
     * @param  list<array<string, mixed>>  $errors
     * @param  array<string, mixed>  $extra  membres supplémentaires (ex. proposal)
     * @param  array<string, string>  $headers  en-têtes HTTP (ex. Retry-After)
     */
    public function __construct(
        public readonly string $problemCode,
        public readonly int $status,
        public readonly array $detailParams = [],
        public readonly array $errors = [],
        public readonly array $extra = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($problemCode, $status);
    }

    /** @param  array<string, mixed>  $params */
    public static function forbidden(string $code = 'PERMISSION', array $params = []): self
    {
        return new self($code, 403, $params);
    }
}
