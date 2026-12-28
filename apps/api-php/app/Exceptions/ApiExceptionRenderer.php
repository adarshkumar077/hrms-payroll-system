<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Port of apps/api/src/common/filters/all-exceptions.filter.ts (Nest AllExceptionsFilter).
 *
 * Body shape (every error, including validation):
 *   { statusCode, message: string, code?: string, requestId: 8 chars, timestamp: ISO, path: req.url }
 * NOTE: Nest's ValidationPipe messages (array) are JOINED with ", " into one string by the
 * filter and there is no `error` field; this port does the same.
 */
final class ApiExceptionRenderer
{
    private const GENERIC = 'Something went wrong. Please try again.';

    public static function render(Throwable $e, Request $request): JsonResponse
    {
        $requestId = substr((string) Str::uuid(), 0, 8);
        $status = 500;
        $message = self::GENERIC;
        $code = null;
        $keepMessage = false; // HttpException / mapped DB error messages survive the >=500 rewrite

        if ($e instanceof ValidationException) {
            $status = 400;
            $messages = [];
            foreach ($e->errors() as $list) {
                foreach ($list as $m) {
                    $messages[] = $m;
                }
            }
            $message = implode(', ', $messages);
            $keepMessage = true;
        } elseif ($e instanceof AuthenticationException) {
            $status = 401;
            $message = 'Unauthorized';
            $keepMessage = true;
        } elseif ($e instanceof AuthorizationException) {
            $status = 403;
            $message = $e->getMessage() !== '' && $e->getMessage() !== 'This action is unauthorized.' ? $e->getMessage() : 'Forbidden resource';
            $keepMessage = true;
        } elseif ($e instanceof ModelNotFoundException) {
            $status = 404;
            $message = 'Record not found.';
            $keepMessage = true;
        } elseif ($e instanceof NotFoundHttpException && $e->getPrevious() instanceof ModelNotFoundException) {
            $status = 404;
            $message = 'Record not found.';
            $keepMessage = true;
        } elseif ($e instanceof NotFoundHttpException || $e instanceof MethodNotAllowedHttpException) {
            // Express/Nest answers 404 "Cannot METHOD /url" for unknown routes (any method).
            $status = 404;
            $message = 'Cannot '.$request->method().' '.$request->getRequestUri();
            $keepMessage = true;
            if ($e instanceof NotFoundHttpException && $e->getMessage() !== '' && ! str_contains($e->getMessage(), 'could not be found')) {
                $message = $e->getMessage(); // deliberate abort(404, '...')
            }
        } elseif ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $message = $e->getMessage() !== '' ? $e->getMessage() : (self::STATUS_TEXT[$status] ?? self::GENERIC);
            // Throttle middleware → Nest ThrottlerException text; a deliberate ApiException(429, msg)
            // keeps its message (Nest HttpException, e.g. OTP cooldown "Please wait N seconds...").
            if ($status === 429 && ! ($e instanceof ApiException && $e->getMessage() !== '')) {
                $message = 'ThrottlerException: Too Many Requests';
            }
            if ($e instanceof ApiException) {
                $code = $e->errorCode;
            }
            $keepMessage = true;
        } elseif ($e instanceof QueryException) {
            [$status, $message] = self::mapQueryException($e);
            $keepMessage = true;
        } elseif (preg_match('/ECONNREFUSED|ETIMEDOUT|connection/i', $e->getMessage())) {
            $status = 503;
            $message = 'Database temporarily unavailable.';
        }

        if ($status === 401) {
            $message = $message ?: 'Session expired.';
        } elseif ($status === 403) {
            $message = $message ?: 'Permission denied.';
        } elseif ($status === 404) {
            $message = $message ?: 'Record not found.';
        } elseif ($status === 400) {
            $message = $message ?: 'Invalid request.';
        } elseif ($status >= 500) {
            if (! $keepMessage || $message === '' || $message === self::GENERIC) {
                $detail = $e->getMessage() !== '' && ! preg_match('/prisma|internal|SQLSTATE/i', $e->getMessage())
                    ? mb_substr($e->getMessage(), 0, 240)
                    : null;
                $message = $detail ?? "Server error (ref {$requestId}). Please try again.";
            }
        }

        if ($status >= 500) {
            report($e);
        }

        return new JsonResponse([
            'statusCode' => $status,
            'message' => $message,
            ...($code ? ['code' => $code] : []),
            'requestId' => $requestId,
            'timestamp' => gmdate('Y-m-d\TH:i:s').'.'.sprintf('%03d', (int) (fmod(microtime(true), 1) * 1000)).'Z',
            'path' => $request->getRequestUri(),
        ], $status);
    }

    /** Equivalent of mapPrismaError(), keyed on PostgreSQL SQLSTATE. @return array{int,string} */
    private static function mapQueryException(QueryException $e): array
    {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());
        switch ($state) {
            case '23505': // unique_violation  (Prisma P2002)
                $field = '';
                if (preg_match('/Key \(([^)]+)\)=/', (string) ($e->errorInfo[2] ?? $e->getMessage()), $m)) {
                    // Key (company_id, employee_code)=... -> report the non-tenant column (Prisma meta.target[0])
                    $cols = array_map('trim', explode(',', $m[1]));
                    $field = $cols[0] === 'company_id' && isset($cols[1]) ? $cols[1] : $cols[0];
                }
                $known = [
                    'employee_code' => 'Employee Code already exists. Please enter a unique Employee Code.',
                    'login_id' => 'This Employee Code is already used as a login ID. Choose a different code.',
                    'email' => 'This email or username is already registered. Use a different value.',
                    'mobile' => 'This mobile number is already registered. Use a different mobile number.',
                ];

                return [409, $known[$field] ?? ($field !== ''
                    ? 'A record with this '.str_replace('_', ' ', $field).' already exists.'
                    : 'A record with this value already exists.')];
            case '23503': // foreign_key_violation (P2003)
                return [400, 'Invalid reference — related record not found.'];
            case '42P01': // undefined_table (P2021)
                return [503, 'Database schema is out of date (missing table). Run migrations, then refresh.'];
            case '42703': // undefined_column (P2022)
                return [503, 'Database schema is out of date (missing column). Run migrations, then refresh.'];
            case '22P05':
            case '22021':
                return [400, 'Text contains characters (such as emoji) that this database cannot store. Remove them and try again, or recreate the local DB as UTF8.'];
            default:
                return [500, 'Database temporarily unavailable.'];
        }
    }

    /** Nest/http-status default texts for HttpException without a message. */
    private const STATUS_TEXT = [
        400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found',
        405 => 'Method Not Allowed', 409 => 'Conflict', 413 => 'Payload Too Large', 422 => 'Unprocessable Entity',
        429 => 'Too Many Requests', 500 => 'Internal Server Error', 503 => 'Service Unavailable',
    ];
}
