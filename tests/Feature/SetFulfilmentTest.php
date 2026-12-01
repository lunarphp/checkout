<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Lunar\Checkout\Contracts\Actions\SetsFulfilment;
use Lunar\Core\Models\Location;
use Lunar\Tests\Checkout\TestCase;
use Lunar\Tests\Checkout\Utils\CheckoutCart;

uses(TestCase::class, RefreshDatabase::class);

it('records pickup without an option when the cart has no shipping address', function () {
    $cart = CheckoutCart::deliverableWithPickup();
    $cart->addresses()->where('type', 'shipping')->delete();
    $cart = $cart->refresh();

    $cart = app(SetsFulfilment::class)->execute($cart, 'pickup');

    expect($cart->fulfilment_method)->toBe('pickup')
        ->and($cart->shippingAddress)->toBeNull();
});

it('stores the pickup option when a shipping address exists', function () {
    $cart = app(SetsFulfilment::class)->execute(CheckoutCart::deliverableWithPickup(), 'pickup');

    expect($cart->shippingAddress->shipping_option)->toBe('collection');
});

it('chooses the only pickup location', function () {
    $dartford = CheckoutCart::pickupLocation('Dartford');

    $cart = app(SetsFulfilment::class)->execute(CheckoutCart::deliverableWithPickup(), 'pickup');

    expect($cart->pickup_location_id)->toBe($dartford->id);
});

it('leaves several pickup locations unchosen until one is named', function () {
    CheckoutCart::pickupLocation('London');
    $dartford = CheckoutCart::pickupLocation('Dartford');

    $cart = app(SetsFulfilment::class)->execute(CheckoutCart::deliverableWithPickup(), 'pickup');
    expect($cart->pickup_location_id)->toBeNull();

    $cart = app(SetsFulfilment::class)->execute($cart, 'pickup', $dartford);
    expect($cart->pickup_location_id)->toBe($dartford->id);
});

it('keeps the chosen location when pickup is set again without one', function () {
    CheckoutCart::pickupLocation('London');
    $dartford = CheckoutCart::pickupLocation('Dartford');
    $cart = app(SetsFulfilment::class)->execute(CheckoutCart::deliverableWithPickup(), 'pickup', $dartford);

    $cart = app(SetsFulfilment::class)->execute($cart, 'pickup');

    expect($cart->pickup_location_id)->toBe($dartford->id);
});

it('forgets a chosen location that stopped accepting pickup', function () {
    CheckoutCart::pickupLocation('London');
    CheckoutCart::pickupLocation('Maidstone');
    $dartford = CheckoutCart::pickupLocation('Dartford');
    $cart = app(SetsFulfilment::class)->execute(CheckoutCart::deliverableWithPickup(), 'pickup', $dartford);

    $dartford->update(['accepts_pickup' => false]);
    $cart = app(SetsFulfilment::class)->execute($cart->refresh(), 'pickup');

    expect($cart->pickup_location_id)->toBeNull();
});

it('rejects a location that does not accept pickup', function () {
    $warehouse = Location::factory()->create(['name' => 'Warehouse']);

    app(SetsFulfilment::class)->execute(CheckoutCart::deliverableWithPickup(), 'pickup', $warehouse);
})->throws(ValidationException::class);

it('rejects a method that is neither shipping nor pickup', function () {
    app(SetsFulfilment::class)->execute(CheckoutCart::deliverableWithPickup(), 'teleport');
})->throws(ValidationException::class);

it('returns to shipping: clears the location and hands the option to the first courier', function () {
    $cart = app(SetsFulfilment::class)->execute(CheckoutCart::deliverableWithPickup(), 'pickup');
    expect($cart->shippingAddress->shipping_option)->toBe('collection')
        ->and($cart->pickup_location_id)->not->toBeNull();

    $cart = app(SetsFulfilment::class)->execute($cart, 'shipping');

    expect($cart->fulfilment_method)->toBe('shipping')
        ->and($cart->pickup_location_id)->toBeNull()
        ->and($cart->shippingAddress->shipping_option)->toBe('standard');
});

it('clears the stored option when shipping is chosen and no courier option exists', function () {
    $cart = app(SetsFulfilment::class)->execute(CheckoutCart::orderable(pickup: true), 'pickup');
    expect($cart->shippingAddress->shipping_option)->toBe('collection');

    $cart = app(SetsFulfilment::class)->execute($cart, 'shipping');

    expect($cart->shippingAddress->shipping_option)->toBeNull();
});

it('clears the stored option when pickup is chosen and no pickup option exists', function () {
    CheckoutCart::pickupLocation('Dartford');
    $cart = CheckoutCart::orderable();
    expect($cart->shippingAddress->shipping_option)->toBe('standard');

    $cart = app(SetsFulfilment::class)->execute($cart, 'pickup');

    expect($cart->fulfilment_method)->toBe('pickup')
        ->and($cart->shippingAddress->shipping_option)->toBeNull();
});

it('keeps its state on the cart columns and leaves cart meta alone', function () {
    $cart = CheckoutCart::deliverableWithPickup();
    $cart->meta = ['gift_note' => 'Happy birthday'];
    $cart->save();

    $cart = app(SetsFulfilment::class)->execute($cart->refresh(), 'pickup');

    expect($cart->meta->getArrayCopy())->toBe(['gift_note' => 'Happy birthday']);
});

it('leaves the cart untouched when the named location is rejected', function () {
    CheckoutCart::pickupLocation('London');
    $warehouse = Location::factory()->create(['name' => 'Warehouse']);
    $cart = CheckoutCart::deliverableWithPickup();

    try {
        app(SetsFulfilment::class)->execute($cart, 'pickup', $warehouse);
        $this->fail('The location should have been rejected.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('pickup_location');
    }

    $cart = $cart->refresh();

    expect($cart->fulfilment_method)->toBeNull()
        ->and($cart->pickup_location_id)->toBeNull()
        ->and($cart->shippingAddress->shipping_option)->toBe('standard');
});
