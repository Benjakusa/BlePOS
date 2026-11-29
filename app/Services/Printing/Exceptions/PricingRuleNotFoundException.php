<?php

namespace App\Services\Printing\Exceptions;

use RuntimeException;

class PricingRuleNotFoundException extends RuntimeException
{
    public function __construct(public readonly string $itemType)
    {
        parent::__construct("No pricing rule configured for item type '{$itemType}'.");
    }
}
