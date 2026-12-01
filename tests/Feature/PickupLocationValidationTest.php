<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Lunar\Checkout\Contracts\Actions\SetsFulfilment;
use Lunar\Checkout\Contracts\CheckoutDriver;
use Lunar\Checkout\Exceptions\PaymentConfirmationException;
use Lunar\Checkout\Validation\Cart\PickupLocationRequired;
use Lunar\Core\Exceptions\Carts\CartException;
use Lunar\Core\Facades\CartSession;
use Lunar\Core\Validation\Cart\ValidateCartForOrderCreation;
use Lunar\Tests\Checkout\TestCase;
use Lunar\Tests\Checkout\Utils\CheckoutCart;

uses(TestCase::class, RefreshDatabase::class);

it('blocks order creation while several locations are on offer and none is chosen', function () {
    $london = CheckoutCart::pickupLocation('London');
    CheckoutCart::pickupLocation('Dartford');
    $cart = app(SetsFulfilment::class)->execute(CheckoutCart::orderable(pickup: true), 'pickup');

    expect($cart->canCreateOrder())->toBeFalse();

    expect(fn () => app(PickupLocationRequired::class)->using(cart: $cart)->validate())
        ->toThrow(fn (CartException $e) => expect($e->errors()->keys())->toBe(['pickup_location']));

    $cart = app(SetsFulfilment::class)->execute($cart, 'pickup', $london);

    expect($cart->canCreateOrder())->toBeTrue();
});

it('does not ask for a choice when only one location accepts pickup', function () {
    $cart = app(SetsFulfilment::class)->execute(CheckoutCart::orderable(pickup: true), 'pickup');

    expect($cart->canCreateOrder())->toBeTrue();
});

it('leaves a method and option mismatch to core, which refuses both directions', function (string $method, bool $pickupOption) {
    CheckoutCart::pickupLocation('London');
    $cart = CheckoutCart::orderable(pickup: $pickupOption)->setFulfilmentMethod($method);

    expect(fn () => app(ValidateCartForOrderCreation::class)->using(cart: $cart)->validate())
        ->toThrow(fn (CartException $e) => expect($e->errors()->keys())->toBe(['cart']))
        ->and($cart->canCreateOrder())->toBeFalse()
        ->and(app(PickupLocationRequired::class)->using(cart: $cart)->validate())->toBeTrue();
})->with([
    'shipping cart holding a pickup option' => ['shipping', true],
    'pickup cart holding a courier option' => ['pickup', false],
]);

it('refuses payment as not orderable when the method and the stored option disagree', function () {
    $cart = CheckoutCart::orderable(pickup: true)->setFulfilmentMethod('shipping');
    CartSession::use($cart);

    $driver = app(CheckoutDriver::class);
    $session = $driver->resolveOrCreateSession($cart);

    try {
        $driver->assertReadyForPayment($session, $session->cart_fingerprint);
        $this->fail('expected a PaymentConfirmationException');
    } catch (PaymentConfirmationException $e) {
        expect($e->reason)->toBe('cart_not_orderable');
    }
});

it('refuses payment with a specific reason when the location is missing', function () {
    CheckoutCart::pickupLocation('London');
    CheckoutCart::pickupLocation('Dartford');
    $cart = app(SetsFulfilment::class)->execute(CheckoutCart::orderable(pickup: true), 'pickup');
    CartSession::use($cart);

    $driver = app(CheckoutDriver::class);
    $session = $driver->resolveOrCreateSession($cart);

    try {
        $driver->assertReadyForPayment($session, $session->cart_fingerprint);
        $this->fail('expected a PaymentConfirmationException');
    } catch (PaymentConfirmationException $e) {
        expect($e->reason)->toBe('pickup_location_required');
    }

    try {
        $driver->complete($session, $session->cart_fingerprint);
        $this->fail('expected a PaymentConfirmationException');
    } catch (PaymentConfirmationException $e) {
        expect($e->reason)->toBe('pickup_location_required');
    }
});

it('changes the fingerprint when the method or the location changes', function () {
    $london = CheckoutCart::pickupLocation('London');
    $dartford = CheckoutCart::pickupLocation('Dartford');
    $cart = CheckoutCart::deliverableWithPickup();
    CartSession::use($cart);
    $driver = app(CheckoutDriver::class);
    $session = $driver->resolveOrCreateSession($cart);

    $shipping = $driver->fingerprint($session);
    app(SetsFulfilment::class)->execute($cart, 'pickup');
    $pickup = $driver->fingerprint($session);
    app(SetsFulfilment::class)->execute($cart->refresh(), 'pickup', $london);
    $withLondon = $driver->fingerprint($session);
    app(SetsFulfilment::class)->execute($cart->refresh(), 'pickup', $dartford);
    $withDartford = $driver->fingerprint($session);

    expect($pickup)->not->toBe($shipping)
        ->and($withLondon)->not->toBe($pickup)
        ->and($withDartford)->not->toBe($withLondon);
});
