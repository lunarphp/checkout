<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Lunar\Checkout\Contracts\LocatesCustomer;
use Lunar\Checkout\Contracts\PickupLocationHours;
use Lunar\Checkout\DataTypes\Coordinates;
use Lunar\Checkout\DataTypes\PickupLocation;
use Lunar\Checkout\Support\PickupLocations;
use Lunar\Core\Facades\CartSession;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Location;
use Lunar\Tests\Checkout\TestCase;
use Lunar\Tests\Checkout\Utils\CheckoutCart;

uses(TestCase::class, RefreshDatabase::class);

it('projects a location by its public id with its address as display lines', function () {
    $location = CheckoutCart::pickupLocation('Dartford', [
        'line_one' => 'Unit 4',
        'line_two' => 'Trade Park',
        'city' => 'Dartford',
        'state' => '',
        'postcode' => 'DA2 6EP',
    ]);

    expect(PickupLocation::fromModel($location)->toArray())->toBe([
        'id' => $location->public_id,
        'name' => 'Dartford',
        'lines' => ['Unit 4', 'Trade Park', 'Dartford', 'DA2 6EP'],
        'location' => null,
        'hours' => null,
    ]);
});

it('reads coordinates from the location meta only when both are numbers', function (?array $meta, ?array $expected) {
    $location = CheckoutCart::pickupLocation('Dartford', ['meta' => $meta]);

    expect(PickupLocation::fromModel($location)->toArray()['location'])->toBe($expected);
})->with([
    'both numeric' => [['latitude' => 51.4425, 'longitude' => 0.2301], ['latitude' => 51.4425, 'longitude' => 0.2301]],
    'numeric strings' => [['latitude' => '51.4425', 'longitude' => '0.2301'], ['latitude' => 51.4425, 'longitude' => 0.2301]],
    'longitude missing' => [['latitude' => 51.4425], null],
    'not a number' => [['latitude' => 'north', 'longitude' => 0.2301], null],
    'no meta' => [null, null],
]);

it('projects location coordinates and the host origin when the host can locate the customer', function () {
    CheckoutCart::pickupLocation('Dartford');
    CheckoutCart::pickupLocation('London', ['meta' => ['latitude' => 51.4131, 'longitude' => -0.0554]]);

    app()->instance(LocatesCustomer::class, new class implements LocatesCustomer
    {
        public function originFor(Cart $cart): ?Coordinates
        {
            return new Coordinates(51.5, -0.1);
        }
    });

    $session = CheckoutCart::session(CheckoutCart::orderable(pickup: true));

    $this->get(route('lunar.checkout.show', $session->uuid), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.checkout.pickupLocations.0.name', 'Dartford')
        ->assertJsonPath('props.checkout.pickupLocations.0.location', null)
        ->assertJsonPath('props.checkout.pickupLocations.1.location', ['latitude' => 51.4131, 'longitude' => -0.0554])
        ->assertJsonPath('props.checkout.pickupOrigin', ['latitude' => 51.5, 'longitude' => -0.1])
        ->assertJsonPath('props.checkout.distanceUnit', null);
});

it('projects each location\'s opening hours from the host, live on every render', function () {
    $dartford = CheckoutCart::pickupLocation('Dartford');
    CheckoutCart::pickupLocation('London');
    $hours = ['Dartford' => 'Mon–Fri 7:30am–5pm', 'London' => ''];

    app()->instance(PickupLocationHours::class, new class($hours) implements PickupLocationHours
    {
        /** @param  array<string, string>  $hours */
        public function __construct(public array $hours) {}

        public function hoursFor(Location $location): ?string
        {
            return $this->hours[$location->name] ?? null;
        }
    });

    $cart = CheckoutCart::orderable(pickup: true);
    $session = CheckoutCart::session($cart);

    $this->get(route('lunar.checkout.show', $session->uuid), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.checkout.pickupLocations.0.id', $dartford->public_id)
        ->assertJsonPath('props.checkout.pickupLocations.0.hours', 'Mon–Fri 7:30am–5pm')
        // A blank answer reads as no hours, not an empty line.
        ->assertJsonPath('props.checkout.pickupLocations.1.hours', null);

    // The express start reads them again, so a change in between shows.
    app(PickupLocationHours::class)->hours['Dartford'] = 'Closed today';
    CartSession::use($cart);

    $this->postJson(route('lunar.checkout.start'))
        ->assertOk()
        ->assertJsonPath('pickupLocations.0.hours', 'Closed today');
});

it('projects no hours when the host binds none', function () {
    CheckoutCart::pickupLocation('Dartford');
    $session = CheckoutCart::session(CheckoutCart::orderable(pickup: true));

    $this->get(route('lunar.checkout.show', $session->uuid), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.checkout.pickupLocations.0.hours', null);
});

it('projects no origin when the host binds no way to locate the customer', function () {
    $session = CheckoutCart::session(CheckoutCart::orderable(pickup: true));

    config()->set('lunar.checkout.pickup.distance_unit', 'km');

    $this->get(route('lunar.checkout.show', $session->uuid), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.checkout.pickupOrigin', null)
        ->assertJsonPath('props.checkout.distanceUnit', 'km');
});

it('offers nothing when no location accepts pickup', function () {
    Location::factory()->create(['name' => 'Warehouse']);
    $cart = CheckoutCart::orderable();

    expect(PickupLocations::offered())->toBeEmpty()
        ->and(PickupLocations::missing($cart))->toBeFalse();
});

it('offers the locations that accept pickup, default first, and finds one by its public id', function () {
    $warehouse = Location::factory()->create(['name' => 'Warehouse']);
    $dartford = CheckoutCart::pickupLocation('Dartford');
    CheckoutCart::pickupLocation('London', ['default' => true]);

    expect(PickupLocations::offered()->pluck('name')->all())->toBe(['London', 'Dartford'])
        ->and(PickupLocations::find($dartford->public_id)?->name)->toBe('Dartford')
        ->and(PickupLocations::find($warehouse->public_id))->toBeNull()
        ->and(PickupLocations::find('nowhere'))->toBeNull();
});

it('reads the fulfilment method from the cart and falls back to the stored option', function () {
    $cart = CheckoutCart::orderable(pickup: true);
    expect($cart->fulfilment_method)->toBeNull()
        ->and(PickupLocations::method($cart))->toBe('pickup');

    $cart->setFulfilmentMethod('shipping');
    expect(PickupLocations::method($cart->refresh()))->toBe('shipping');

    expect(PickupLocations::method(CheckoutCart::orderable()))->toBe('shipping');
});

it('does not report a missing location for a delivered cart', function () {
    CheckoutCart::pickupLocation('London');
    CheckoutCart::pickupLocation('Dartford');

    expect(PickupLocations::missing(CheckoutCart::orderable()))->toBeFalse();
});

it('does not report a missing location when there is only one to collect from', function () {
    $cart = CheckoutCart::orderable(pickup: true);

    expect(PickupLocations::offered())->toHaveCount(1)
        ->and(PickupLocations::missing($cart))->toBeFalse();
});

it('reports a missing location only when collecting with several on offer and none chosen', function () {
    CheckoutCart::pickupLocation('London');
    $dartford = CheckoutCart::pickupLocation('Dartford');

    $cart = CheckoutCart::orderable(pickup: true);
    expect(PickupLocations::missing($cart))->toBeTrue();

    $cart->setPickupLocation($dartford);
    expect(PickupLocations::missing($cart->refresh()))->toBeFalse()
        ->and(PickupLocations::chosen($cart)?->is($dartford))->toBeTrue();

    // A stored location that stopped accepting pickup is no longer a choice.
    $dartford->update(['accepts_pickup' => false]);
    CheckoutCart::pickupLocation('Maidstone');

    expect(PickupLocations::chosen($cart->refresh()))->toBeNull()
        ->and(PickupLocations::missing($cart))->toBeTrue();
});
