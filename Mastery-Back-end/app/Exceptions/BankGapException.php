<?php

namespace App\Exceptions;

use RuntimeException;

class BankGapException extends RuntimeException
{
    public function __construct(public readonly array $details)
    {
        parent::__construct('Approved question bank cannot satisfy the blueprint.');
    }
}
