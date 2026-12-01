<?php

use Lunar\Checkout\Validation\Cart\PickupLocationRequired;
use Lunar\Core\Enums\StepList;
use Lunar\Core\Facades\Steps;
use Lunar\Core\Validation\Cart\ValidateCartForOrderCreation;
use Lunar\Tests\Checkout\Utils\CheckoutFirstProvidersTestCase;

uses(CheckoutFirstProvidersTestCase::class);

it('registers the pickup location validator when the checkout provider is listed before core', function () {
    expect(Steps::for(StepList::OrderCreateValidation)->all())
        ->toContain(ValidateCartForOrderCreation::class, PickupLocationRequired::class);
});
