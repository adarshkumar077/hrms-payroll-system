<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use App\Exceptions\ApiException;

/**
 * Base FormRequest that validates like a Nest DTO class (see NestValidator). Subclasses define
 * schema() and may override transform() for class-transformer @Transform decorators.
 * Body for POST/PUT/PATCH, query string for GET (query DTOs).
 */
abstract class NestRequest extends FormRequest
{
    /** @var array<string,mixed> */
    protected array $nestData = [];

    /** @return array<string, array> */
    abstract protected function schema(): array;

    /** @param array<string,mixed> $data  @return array<string,mixed> */
    protected function transform(array $data): array
    {
        return $data;
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }

    /** @return array<string,mixed> */
    protected function payload(): array
    {
        // Read the untouched input: Laravel's global TrimStrings / ConvertEmptyStringsToNull middleware
        // would otherwise alter values before validation (Nest does neither).
        if ($this->isMethod('GET') || $this->isMethod('DELETE')) {
            parse_str((string) $this->server->get('QUERY_STRING', ''), $raw);
        } else {
            $raw = json_decode($this->getContent(), true);
        }

        return is_array($raw) ? $raw : [];
    }

    protected function prepareForValidation(): void
    {
        $data = $this->transform($this->payload());
        $this->nestData = $data;
        $messages = NestValidator::validate($this->schema(), $data);
        if ($messages) {
            // ApiException (not ValidationException): a MessageBag would drop duplicate messages that class-validator keeps
            throw new ApiException(400, implode(', ', $messages));
        }
    }

    /** Validated, transformed DTO as an associative array (only whitelisted keys by construction). */
    public function dto(): array
    {
        return $this->nestData;
    }
}
