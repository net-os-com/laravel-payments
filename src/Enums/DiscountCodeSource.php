<?php

namespace NetOS\Payments\Enums;

enum DiscountCodeSource: string
{
    case APP = 'app';

    /**
     * Created at the provider, e.g. in its dashboard. The application only shows it.
     */
    case PROVIDER = 'provider';
}
