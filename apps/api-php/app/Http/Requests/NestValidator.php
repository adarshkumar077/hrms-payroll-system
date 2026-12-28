<?php

namespace App\Http\Requests;

/**
 * Emulates Nest's global `ValidationPipe({ whitelist: true, forbidNonWhitelisted: true, transform: true })`
 * with class-validator: same checks, same message texts, same ordering (unknown-property errors
 * first, then per-property in declaration order, validators of one property bottom-up), nested
 * messages prefixed with their path (`personal.city must be a string`).
 *
 * Schema: property => list of rules. A rule is a string or an array:
 *   'opt'                      @IsOptional (null / missing skips the property's other rules)
 *   'ifdef'                    @ValidateIf(o => o.prop !== undefined) (only a missing key skips)
 *   'str' 'email' 'bool' 'int' 'num' 'arr' 'obj' 'date' 'strEach' 'any' (@Allow, no check)
 *   'min:N' 'minlen:N' 'in:a|b|c'
 *   ['match' => '/re/', 'msg' => '...']
 *   ['msg' => '...', 'rule' => 'email']   custom message for one rule
 *   ['nested' => schema] / ['nestedEach' => schema]
 */
final class NestValidator
{
    /** @return string[] */
    public static function validate(array $schema, mixed $data, string $prefix = ''): array
    {
        $messages = [];
        if (! is_array($data)) {
            return $messages;
        }
        // whitelist errors first
        foreach (array_keys($data) as $key) {
            if (! array_key_exists($key, $schema)) {
                $messages[] = $prefix.'property '.$key.' should not exist';
            }
        }
        foreach ($schema as $prop => $rules) {
            $value = $data[$prop] ?? null;
            $present = array_key_exists($prop, $data) && $data[$prop] !== null;
            $optional = in_array('opt', $rules, true);
            if ($optional && ! $present) {
                continue;
            }
            // @ValidateIf(o => o.prop !== undefined): validated whenever the key was sent (even null)
            if (in_array('ifdef', $rules, true) && ! array_key_exists($prop, $data)) {
                continue;
            }
            $propMessages = [];
            $nested = null;
            foreach (array_reverse($rules) as $rule) {
                if ($rule === 'opt' || $rule === 'any' || $rule === 'ifdef') {
                    continue;
                }
                if (is_array($rule) && (isset($rule['nested']) || isset($rule['nestedEach']))) {
                    $nested = $rule;

                    continue;
                }
                $m = self::check((string) $prop, $rule, $value);
                if ($m !== null) {
                    $propMessages[] = $m;
                }
            }
            foreach ($propMessages as $m) {
                $messages[] = $prefix.$m;
            }
            if ($nested !== null && $present) {
                if (isset($nested['nested'])) {
                    if (! is_array($value)) {
                        $messages[] = $prefix.'nested property '.$prop.' must be either object or array';
                    } else {
                        array_push($messages, ...self::validate($nested['nested'], $value, $prefix.$prop.'.'));
                    }
                } elseif (is_array($value)) {
                    foreach (array_values($value) as $i => $item) {
                        if (! is_array($item)) {
                            $messages[] = $prefix.$prop.'.'.$i.'.nested property '.$i.' must be either object or array';

                            continue;
                        }
                        array_push($messages, ...self::validate($nested['nestedEach'], $item, $prefix.$prop.'.'.$i.'.'));
                    }
                }
            }
        }

        return $messages;
    }

    private static function check(string $prop, mixed $rule, mixed $v): ?string
    {
        $custom = null;
        if (is_array($rule)) {
            $custom = $rule['msg'] ?? null;
            if (isset($rule['match'])) {
                return is_string($v) && preg_match($rule['match'], $v) ? null : ($custom ?? "$prop must match {$rule['match']} regular expression");
            }
            $rule = $rule['rule'];
        }
        [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
        $ok = match ($name) {
            'str' => is_string($v),
            'email' => is_string($v) && filter_var($v, FILTER_VALIDATE_EMAIL) !== false,
            'bool' => is_bool($v),
            'int' => is_int($v) || (is_float($v) && is_finite($v) && floor($v) == $v),
            'num' => (is_int($v) || is_float($v)) && is_finite((float) $v),
            'arr' => is_array($v) && array_is_list($v),
            'obj' => is_array($v) && ($v === [] || ! array_is_list($v)),
            'date' => is_string($v) && self::isIsoDate($v),
            'min' => (is_int($v) || is_float($v)) && $v >= (float) $arg,
            'minlen' => is_string($v) && mb_strlen($v) >= (int) $arg,
            'maxlen' => is_string($v) && mb_strlen($v) <= (int) $arg,
            'in' => in_array($v, explode('|', (string) $arg), true),
            'strEach' => is_array($v) ? ! array_filter($v, fn ($i) => ! is_string($i)) : is_string($v),
            default => true,
        };
        if ($ok) {
            return null;
        }
        if ($custom !== null) {
            return $custom;
        }

        return match ($name) {
            'str' => "$prop must be a string",
            'email' => "$prop must be an email",
            'bool' => "$prop must be a boolean value",
            'int' => "$prop must be an integer number",
            'num' => "$prop must be a number conforming to the specified constraints",
            'arr' => "$prop must be an array",
            'strEach' => "each value in $prop must be a string",
            'obj' => "$prop must be an object",
            'date' => "$prop must be a valid ISO 8601 date string",
            'min' => "$prop must not be less than $arg",
            'minlen' => "$prop must be longer than or equal to $arg characters",
            'maxlen' => "$prop must be shorter than or equal to $arg characters",
            'in' => "$prop must be one of the following values: ".implode(', ', explode('|', (string) $arg)),
            default => "$prop is invalid",
        };
    }

    public static function isIsoDate(string $s): bool
    {
        if (! preg_match('/^(\d{4})-?(\d{2})-?(\d{2})(?:[T ](\d{2})(?::?(\d{2})(?::?(\d{2})(?:[.,]\d+)?)?)?(Z|[+-]\d{2}(?::?\d{2})?)?)?$/', $s, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
