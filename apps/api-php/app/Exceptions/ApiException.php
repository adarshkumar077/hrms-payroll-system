<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Throw for any deliberate HTTP error (the equivalent of Nest's BadRequestException,
 * ConflictException, ...). `code` is the optional machine code Nest services attach.
 *
 *   throw new ApiException(409, 'Payroll already approved.', 'PAYROLL_LOCKED');
 */
class ApiException extends HttpException
{
    public function __construct(int $status, string $message = '', public readonly ?string $errorCode = null)
    {
        parent::__construct($status, $message);
    }
}
