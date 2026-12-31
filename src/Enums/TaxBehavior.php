<?php

namespace NetOS\Payments\Enums;

/**
 * Whether the prices of a checkout already contain the tax, or the provider adds it.
 */
enum TaxBehavior: string
{
    case INCLUSIVE = 'inclusive';
    case EXCLUSIVE = 'exclusive';
}
