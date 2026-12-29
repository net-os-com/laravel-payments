<?php

namespace NetOS\Payments\Exceptions;

use RuntimeException;

class DiscountCodeExistsException extends RuntimeException
{
    public function __construct(string $code)
    {
        parent::__construct("The account already has an active discount code {$code}.");
    }
}
