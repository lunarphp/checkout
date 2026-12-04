<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Lunar\Checkout\Contracts\CheckoutDriver;
use Lunar\Checkout\Events\FulfilmentSet;
use Lunar\Checkout\Events\PickupLocationSet;
use Lunar\Core\Facades\CartSession;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Location;
use Lunar\Tests\Checkout\TestCase;
use Lunar\Tests\Checkout\Utils\CheckoutCart;
use Spatie\LaravelBlink\BlinkFacade as Blink;

uses(TestCase::class, RefreshDatabase::class);

function driverCart(): Cart
{
    $cart = CheckoutCart::deliverableWithPickup();

    CartSession::use($cart);

    return $cart;
}

it('sets the method and the location through the driver and fires events', function () {
    Event::fake([FulfilmentSet::class, PickupLocationSet::class]);
    $dartford = CheckoutCart::pickupLocation('Dartford');
    $london = CheckoutCart::pickupLocation('London', ['postcode' => 'SE20 8RA']);

    $cart = driverCart();
    $driver = app(CheckoutDriver::class);
    $session = $driver->resolveOrCreateSession($cart);

    $driver->setFulfilment($session, 'pickup');
    expect($driver->getFulfilment($session))->toBe('pickup')
        ->and($driver->getSelectedShippingOption($session))->toBe('collection')
        ->and($driver->getSelectedPickupLocation($session))->toBeNull()
        ->and($driver->getPickupLocations($session))->toBe([
            ['id' => $dartford->public_id, 'name' => 'Dartford', 'lines' => [], 'location' => null, 'hours' => null],
            ['id' => $london->public_id, 'name' => 'London', 'lines' => ['SE20 8RA'], 'location' => null, 'hours' => null],
        ]);

    $driver->setPickupLocation($session, $dartford->public_id);
    expect($driver->getSelectedPickupLocation($session))->toBe($dartford->public_id);

    Event::assertDispatched(FulfilmentSet::class, fn (FulfilmentSet $e): bool => $e->method === 'pickup');
    Event::assertDispatched(PickupLocationSet::class, fn (PickupLocationSet $e): bool => $e->locationId === $dartford->public_id);
});

it('rejects a location id that is unknown or does not accept pickup', function (Closure $locationId) {
    CheckoutCart::pickupLocation('London');
    $cart = driverCart();
    $driver = app(CheckoutDriver::class);
    $session = $driver->resolveOrCreateSession($cart);

    expect(fn () => $driver->setPickupLocation($session, $locationId()))
        ->toThrow(ValidationException::class)
        ->and($cart->refresh()->fulfilment_method)->toBeNull();
})->with([
    'unknown' => [fn () => 'mars'],
    'not a pickup location' => [fn () => Location::factory()->create(['name' => 'Warehouse'])->public_id],
]);

it('returns to shipping when a courier option is stored directly while collecting', function () {
    $cart = driverCart();
    $driver = app(CheckoutDriver::class);
    $session = $driver->resolveOrCreateSession($cart);

    $driver->setFulfilment($session, 'pickup');
    expect($driver->getSelectedPickupLocation($session))->not->toBeNull();

    $driver->setShippingOption($session, 'standard');

    expect($driver->getFulfilment($session))->toBe('shipping')
        ->and($driver->getSelectedPickupLocation($session))->toBeNull();
});

it('records pickup and the only location when the pickup option is stored directly', function () {
    $cart = driverCart();
    $driver = app(CheckoutDriver::class);
    $session = $driver->resolveOrCreateSession($cart);

    $driver->setShippingOption($session, 'collection');

    expect($cart->refresh()->fulfilment_method)->toBe('pickup')
        ->and($driver->getSelectedPickupLocation($session))->toBe(Location::defaultPickup()->public_id);
});

it('stores the pickup option once the address arrives for a cart that chose pickup first', function () {
    $cart = driverCart();
    $cart->addresses()->where('type', 'shipping')->delete();
    $cart = $cart->refresh();
    $driver = app(CheckoutDriver::class);
    $session = $driver->resolveOrCreateSession($cart);

    $driver->setFulfilment($session, 'pickup');
    expect($driver->getSelectedShippingOption($session))->toBeNull();

    $driver->storeShippingAddress($session, [
        'first_name' => 'Terry', 'last_name' => 'Sparks', 'line1' => '1 Trade Counter Way',
        'city' => 'London', 'postcode' => 'SE1 1AA', 'country_code' => 'GB',
    ]);

    expect($driver->getSelectedShippingOption($session))->toBe('collection')
        ->and($driver->getFulfilment($session))->toBe('pickup');
});

it('mirrors a billing address onto the shipping row for a collected cart and stores the option', function () {
    $cart = driverCart();
    $cart->addresses()->delete();
    $cart = $cart->refresh();
    $driver = app(CheckoutDriver::class);
    $session = $driver->resolveOrCreateSession($cart);

    $driver->setFulfilment($session, 'pickup');
    expect($driver->getSelectedShippingOption($session))->toBeNull();

    $driver->storeBillingAddress($session, [
        'first_name' => 'Terry', 'last_name' => 'Sparks', 'line1' => '4 Wallet Road',
        'city' => 'London', 'postcode' => 'SE1 1AA', 'country_code' => 'GB',
    ]);

    $cart = $cart->refresh();

    expect($cart->shippingAddress)->not->toBeNull()
        ->and($cart->shippingAddress->line_one)->toBe('4 Wallet Road')
        ->and($driver->getSelectedShippingOption($session))->toBe('collection')
        ->and($driver->getFulfilment($session))->toBe('pickup')
        ->and($driver->getSelectedPickupLocation($session))->toBe(Location::defaultPickup()->public_id)
        ->and($cart->canCreateOrder())->toBeTrue();
});

it('leaves the shipping row alone when a billing address arrives for a delivered cart', function () {
    $cart = driverCart();
    $cart->addresses()->delete();
    $cart = $cart->refresh();
    $driver = app(CheckoutDriver::class);
    $session = $driver->resolveOrCreateSession($cart);

    $driver->storeBillingAddress($session, [
        'first_name' => 'Terry', 'last_name' => 'Sparks', 'line1' => '4 Wallet Road',
        'city' => 'London', 'postcode' => 'SE1 1AA', 'country_code' => 'GB',
    ]);

    expect($cart->refresh()->shippingAddress)->toBeNull();
});

it('stores the pickup option on a multi-line cart without lazy loading its purchasables', function () {
    $cart = driverCart();
    CheckoutCart::addLine($cart, 2500);
    $driver = app(CheckoutDriver::class);
    $session = $driver->resolveOrCreateSession($cart->refresh());
    Blink::flush();

    $driver->setShippingOption($session, 'collection');

    expect($driver->getFulfilment($session))->toBe('pickup')
        ->and($driver->getSelectedShippingOption($session))->toBe('collection')
        ->and($driver->getLines($session))->toHaveCount(2);
});

it('stores the pickup option when an address arrives for a collected multi-line cart', function () {
    $cart = driverCart();
    CheckoutCart::addLine($cart, 2500);
    $cart->addresses()->where('type', 'shipping')->delete();
    $driver = app(CheckoutDriver::class);
    $session = $driver->resolveOrCreateSession($cart->refresh());

    $driver->setFulfilment($session, 'pickup');
    Blink::flush();

    $driver->storeShippingAddress($session, [
        'first_name' => 'Terry', 'last_name' => 'Sparks', 'line1' => '1 Trade Counter Way',
        'city' => 'London', 'postcode' => 'SE1 1AA', 'country_code' => 'GB',
    ]);

    expect($driver->getSelectedShippingOption($session))->toBe('collection')
        ->and($driver->getFulfilment($session))->toBe('pickup');
});
