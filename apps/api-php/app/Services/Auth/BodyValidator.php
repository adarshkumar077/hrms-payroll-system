<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use Illuminate\Http\Request;

/**
 * Port of the auth DTOs' class-validator rules under Nest's global
 * ValidationPipe({ whitelist, forbidNonWhitelisted }): unknown keys give "property X should not
 * exist" (reported first, as class-validator does), then every declared property in order,
 * messages worded like class-validator, all joined with ", " into one 400.
 *
 * Spec per field: ['optional' => bool, 'string' => bool, 'length' => [min, max] (@Length),
 *                  'minLength' => n (@MinLength), 'in' => [...] (@IsIn)].
 */
final class BodyValidator
{
    /** @return array<string, mixed> */
    public static function body(Request $request): array
    {
        // Raw JSON, not $request->json(): Laravel's global TrimStrings / ConvertEmptyStringsToNull
        // would otherwise alter values (e.g. passwords with spaces) that Nest receives untouched.
        if ($request->isJson()) {
            $raw = $request->getContent();
            $body = $raw === '' ? [] : json_decode($raw, true);
        } else {
            $body = $request->request->all();
        }

        return is_array($body) ? $body : [];
    }

    /**
     * @param  array<string, array<string, mixed>>  $spec
     * @return array<string, mixed> the declared keys that were sent
     */
    public static function validate(Request $request, array $spec): array
    {
        $body = self::body($request);
        $errors = [];
        foreach (array_keys($body) as $key) {
            if (! array_key_exists($key, $spec)) {
                $errors[] = "property {$key} should not exist";
            }
        }
        $out = [];
        foreach ($spec as $prop => $rules) {
            $exists = array_key_exists($prop, $body);
            $value = $exists ? $body[$prop] : null;
            // @IsOptional skips every other rule for null/undefined.
            if (($rules['optional'] ?? false) && $value === null) {
                continue;
            }
            // class-validator reports constraints bottom-up (last decorator first); the DTOs put
            // @IsString() above the length rule, so the length message comes first.
            if (isset($rules['in']) && ! in_array($value, $rules['in'], true)) {
                $errors[] = "{$prop} must be one of the following values: ".implode(', ', $rules['in']);
            }
            if (isset($rules['minLength'])) {
                $n = $rules['minLength'];
                if (! is_string($value) || mb_strlen($value) < $n) {
                    $errors[] = "{$prop} must be longer than or equal to {$n} characters";
                }
            }
            if (isset($rules['length'])) {
                [$min, $max] = $rules['length'];
                $len = is_string($value) ? mb_strlen($value) : null;
                if ($len === null || $len < $min || $len > $max) {
                    if (($len === null && ! $value) || ($len !== null && $len < $min)) {
                        $errors[] = "{$prop} must be longer than or equal to {$min} characters";
                    } elseif ($len !== null && $len > $max) {
                        $errors[] = "{$prop} must be shorter than or equal to {$max} characters";
                    } else {
                        $errors[] = "{$prop} must be longer than or equal to {$min} and shorter than or equal to {$max} characters";
                    }
                }
            }
            if (($rules['string'] ?? false) && ! is_string($value)) {
                $errors[] = "{$prop} must be a string";
            }
            if ($exists) {
                $out[$prop] = $value;
            }
        }
        if ($errors) {
            throw new ApiException(400, implode(', ', $errors));
        }

        return $out;
    }
}
