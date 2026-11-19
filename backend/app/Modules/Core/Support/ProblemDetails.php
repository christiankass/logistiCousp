<?php

namespace App\Modules\Core\Support;

use App\Modules\Core\Exceptions\ApiProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Transforme les exceptions en réponses application/problem+json traduites.
 */
class ProblemDetails
{
    /** Codes HTTP sans code métier dédié. */
    private const GENERIC = [
        400 => 'VALIDATION',
        401 => 'NON_AUTHENTIFIE',
        403 => 'PERMISSION',
        404 => 'INTROUVABLE',
        405 => 'METHODE_NON_AUTORISEE',
        409 => 'CONFLIT',
        422 => 'REGLE_METIER',
        429 => 'TROP_DE_REQUETES',
        503 => 'SERVICE_INDISPONIBLE',
    ];

    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        return match (true) {
            $e instanceof ApiProblem => self::make($request, $e->problemCode, $e->status, $e->detailParams, $e->errors, $e->extra, $e->headers),
            $e instanceof ValidationException => self::make($request, 'VALIDATION', 400, [], self::validationErrors($e)),
            $e instanceof AuthenticationException => self::make($request, 'NON_AUTHENTIFIE', 401),
            $e instanceof AuthorizationException => self::make($request, 'PERMISSION', 403),
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => self::make($request, 'INTROUVABLE', 404),
            $e instanceof MethodNotAllowedHttpException => self::make($request, 'METHODE_NON_AUTORISEE', 405),
            $e instanceof ThrottleRequestsException => self::make($request, 'TROP_DE_REQUETES', 429, [], [], [], $e->getHeaders()),
            $e instanceof HttpExceptionInterface => self::make($request, self::GENERIC[$e->getStatusCode()] ?? 'ERREUR_INTERNE', $e->getStatusCode(), [], [], [], $e->getHeaders()),
            default => config('app.debug') ? null : self::make($request, 'ERREUR_INTERNE', 500),
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<array<string, mixed>>  $errors
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $headers
     */
    public static function make(Request $request, string $code, int $status, array $params = [], array $errors = [], array $extra = [], array $headers = []): JsonResponse
    {
        $key = 'errors.'.$code;
        $title = trans()->has($key.'.title') ? __($key.'.title') : __('errors.ERREUR_INTERNE.title');

        $body = [
            'type' => rtrim(config('sigls.api.errors_base_uri'), '/').'/'.Str::slug(strtolower($code)),
            'title' => $title,
            'status' => $status,
            'code' => $code,
        ];
        if (trans()->has($key.'.detail')) {
            $body['detail'] = __($key.'.detail', $params);
        }
        if ($errors !== []) {
            $body['errors'] = $errors;
        }
        $body += $extra;
        $body['request_id'] = $request->attributes->get('request_id');

        return new JsonResponse($body, $status, $headers + ['Content-Type' => 'application/problem+json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return list<array<string, mixed>> */
    private static function validationErrors(ValidationException $e): array
    {
        $out = [];
        foreach ($e->validator->failed() as $field => $rules) {
            $messages = $e->validator->errors()->get($field);
            $i = 0;
            foreach (array_keys($rules) as $rule) {
                $out[] = ['field' => $field, 'code' => Str::upper(Str::snake($rule)), 'message' => $messages[$i++] ?? null];
            }
        }

        if ($out === []) {
            foreach ($e->validator->errors()->messages() as $field => $messages) {
                foreach ($messages as $message) {
                    $out[] = ['field' => $field, 'code' => 'INVALIDE', 'message' => $message];
                }
            }
        }

        return $out;
    }
}
