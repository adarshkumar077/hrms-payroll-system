<?php

namespace App\Http\Requests\Attendance;

use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * FormRequest that reproduces Nest's global ValidationPipe ({whitelist, forbidNonWhitelisted}) with
 * class-validator's message texts. Subclasses declare `schema()`:
 *
 *   field => ['string'|'number'|'boolean'|'date'|'enum', optional?: bool, values?: [..], min?: n]
 *
 * Failures render as the API's standard 400 (messages joined with ", ").
 */
abstract class NestDtoRequest extends FormRequest
{
    /** @return array<string, array<string,mixed>> */
    abstract protected function schema(): array;

    /** @var array<string,mixed> validated + whitelisted body */
    protected array $dto = [];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }

    /** Validated body (only declared fields that were sent). */
    public function dto(): array
    {
        return $this->dto;
    }

    public function validateResolved(): void
    {
        $body = $this->isJson() ? $this->json()->all() : $this->request->all();
        if (! is_array($body)) {
            $body = [];
        }
        $messages = [];
        $out = [];
        foreach ($this->schema() as $field => $spec) {
            $present = array_key_exists($field, $body) && $body[$field] !== null;
            $optional = (bool) ($spec['optional'] ?? false);
            if (! $present) {
                if (! $optional) {
                    array_push($messages, ...$this->check($field, $spec, null));
                } elseif (array_key_exists($field, $body)) {
                    $out[$field] = null;
                }

                continue;
            }
            $errs = $this->check($field, $spec, $body[$field]);
            if ($errs) {
                array_push($messages, ...$errs);
            } else {
                $out[$field] = $body[$field];
            }
        }
        foreach (array_keys($body) as $k) {
            if (! array_key_exists($k, $this->schema())) {
                $messages[] = "property {$k} should not exist";
            }
        }
        if ($messages) {
            throw ValidationException::withMessages(['body' => $messages]);
        }
        $this->dto = $out;
    }

    /** @return string[] */
    private function check(string $field, array $spec, mixed $v): array
    {
        $type = $spec[0];
        $ok = match ($type) {
            'string' => is_string($v),
            'number' => (is_int($v) || is_float($v)) && is_finite((float) $v),
            'boolean' => is_bool($v),
            'date' => is_string($v) && (self::isIsoDate($v) || (! empty($spec['allowTime']) && preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $v) === 1)),
            'enum' => is_string($v) && in_array($v, $spec['values'], true),
            default => false,
        };
        if (! $ok) {
            return [match ($type) {
                'string' => "{$field} must be a string",
                'number' => "{$field} must be a number conforming to the specified constraints",
                'boolean' => "{$field} must be a boolean value",
                'date' => "{$field} must be a valid ISO 8601 date string",
                default => "{$field} must be one of the following values: ".implode(', ', $spec['values']),
            }];
        }
        if (isset($spec['min']) && $v < $spec['min']) {
            return ["{$field} must not be less than {$spec['min']}"];
        }

        return [];
    }

    public static function isIsoDate(string $v): bool
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:[.,]\d+)?)?(?:Z|[+-]\d{2}(?::?\d{2})?)?)?$/', $v, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            && (! isset($m[4]) || ((int) $m[4] <= 24 && (int) $m[5] <= 59));
    }

    protected function failedValidation(ValidatorContract $validator): void
    {
        throw new ValidationException($validator);
    }
}
