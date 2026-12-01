<?php

use Lunar\Checkout\CheckoutServiceProvider;
use Lunar\Checkout\Validation\Cart\PickupLocationRequired;
use Lunar\Core\Enums\StepList;
use Lunar\Core\Facades\Steps;
use Lunar\Core\Validation\Cart\ValidateCartForOrderCreation;
use Lunar\Tests\Checkout\TestCase;

uses(TestCase::class);

it('registers the pickup location validator after core\'s own', function () {
    $validators = Steps::for(StepList::OrderCreateValidation)->all();

    expect($validators)->toContain(ValidateCartForOrderCreation::class)
        ->and(end($validators))->toBe(PickupLocationRequired::class);
});

it('registers through the step registry and leaves the removed config key unset', function () {
    expect(config()->has('lunar.cart.validators'))->toBeFalse();
});

it('registers the validator once when the provider boots again', function () {
    app()->getProvider(CheckoutServiceProvider::class)->boot();

    expect(array_count_values(Steps::for(StepList::OrderCreateValidation)->all())[PickupLocationRequired::class])->toBe(1);
});
