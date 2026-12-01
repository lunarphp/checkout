<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Lunar\Checkout\Contracts\Actions\SetsFulfilment;
use Lunar\Checkout\Contracts\CheckoutDriver;
use Lunar\Core\Facades\CartSession;
use Lunar\Core\Models\Order;
use Lunar\Tests\Checkout\TestCase;
use Lunar\Tests\Checkout\Utils\CheckoutCart;

uses(TestCase::class, RefreshDatabase::class);

it('places a pickup order collected from the chosen location, with no pickup meta of its own', function () {
    CheckoutCart::pickupLocation('London', ['default' => true]);
    $dartford = CheckoutCart::pickupLocation('Dartford');
    $cart = app(SetsFulfilment::class)->execute(CheckoutCart::orderable(pickup: true), 'pickup', $dartford);
    CartSession::use($cart);

    $driver = app(CheckoutDriver::class);
    $session = $driver->resolveOrCreateSession($cart);
    $driver->complete($session, $session->cart_fingerprint);

    $order = Order::query()->firstOrFail();

    expect($order->isPickup())->toBeTrue()
        ->and($order->pickup_location_id)->toBe($dartford->id)
        ->and($order->pickupLocation->name)->toBe('Dartford')
        ->and($order->meta['fulfilment'] ?? null)->toBeNull()
        ->and($order->meta['pickup_point'] ?? null)->toBeNull()
        ->and($order->shippingLines()->firstOrFail()->meta['pickup_point'] ?? null)->toBeNull();
});
