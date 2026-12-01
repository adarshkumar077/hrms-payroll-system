<?php

namespace App\Services\Payroll;

use App\Exceptions\ApiException;

/**
 * Minimal class-validator emulation for the payroll DTOs (apps/api/src/payroll/dto/money.dto.ts)
 * under Nest's ValidationPipe({ whitelist, forbidNonWhitelisted, transform }): unknown keys →
 * "property X should not exist" (reported first), then per-property constraint messages, all joined
 * with ", " into one 400.
 *
 * Spec per property: ['optional' => bool, 'rules' => [...]] where rules are, in class-validator
 * reporting order: 'string', 'number', 'boolean', 'array', 'date', ['enum', [...]], ['min', n],
 * ['nested', spec] (array of objects validated with a nested spec).
 */
final class DtoValidator
{
    /** @param array<string,array{optional?:bool,rules:array}> $spec */
    public static function validate(mixed $body, array $spec): array
    {
        $body = is_array($body) ? $body : [];
        $errors = self::collect($body, $spec, '');
        if ($errors) {
            throw new ApiException(400, implode(', ', $errors));
        }

        return $body;
    }

    private static function collect(array $body, array $spec, string $prefix): array
    {
        $errors = [];
        foreach (array_keys($body) as $key) {
            if (! array_key_exists($key, $spec)) {
                $errors[] = "property {$prefix}{$key} should not exist";
            }
        }
        foreach ($spec as $prop => $def) {
            $present = array_key_exists($prop, $body) && $body[$prop] !== null;
            if (! $present && ($def['optional'] ?? false)) {
                continue;
            }
            $v = $body[$prop] ?? null;
            $name = $prefix.$prop;
            // class-validator reports the decorator closest to the property first (reverse order).
            foreach (array_reverse($def['rules']) as $rule) {
                [$kind, $arg] = is_array($rule) ? [$rule[0], $rule[1] ?? null] : [$rule, null];
                switch ($kind) {
                    case 'string':
                        if (! is_string($v)) {
                            $errors[] = "{$name} must be a string";
                        }
                        break;
                    case 'number':
                        if (! (is_int($v) || is_float($v))) {
                            $errors[] = "{$name} must be a number conforming to the specified constraints";
                        }
                        break;
                    case 'boolean':
                        if (! is_bool($v)) {
                            $errors[] = "{$name} must be a boolean value";
                        }
                        break;
                    case 'array':
                        if (! is_array($v) || ! array_is_list($v)) {
                            $errors[] = "{$name} must be an array";
                        }
                        break;
                    case 'date':
                        if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/', $v)) {
                            $errors[] = "{$name} must be a valid ISO 8601 date string";
                        }
                        break;
                    case 'enum':
                        if (! in_array($v, $arg, true)) {
                            $errors[] = "{$name} must be one of the following values: ".implode(', ', $arg);
                        }
                        break;
                    case 'min':
                        if (! (is_int($v) || is_float($v)) || $v < $arg) {
                            $errors[] = "{$name} must not be less than {$arg}";
                        }
                        break;
                    case 'nested':
                        if (is_array($v) && array_is_list($v)) {
                            foreach ($v as $i => $item) {
                                if (! is_array($item) || ($item !== [] && array_is_list($item))) {
                                    $errors[] = "nested property {$name} must be either object or array";

                                    continue;
                                }
                                $errors = array_merge($errors, self::collect($item, $arg, "{$name}.{$i}."));
                            }
                        }
                        break;
                }
            }
        }

        return $errors;
    }
}
