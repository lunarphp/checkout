<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Lunar\Core\Models\Location;
use Lunar\Tests\Checkout\TestCase;
use Lunar\Tests\Checkout\Utils\CheckoutCart;

uses(TestCase::class, RefreshDatabase::class);

it('projects shipping with the pickup locations and no selection by default', function () {
    $london = CheckoutCart::pickupLocation('London', ['postcode' => 'SE20 8RA']);
    $session = CheckoutCart::session(CheckoutCart::deliverableWithPickup());

    // X-Inertia makes show() return the prop payload as JSON, so the
    // projection is asserted without needing the built app manifest (see
    // CheckoutRouteTest's merchant-projection tests for the same pattern:
    // assertInertia() needs the Blade-rendered view, which needs the
    // published Vite manifest that isn't built in this test environment).
    $response = $this->get(route('lunar.checkout.show', $session->uuid), ['X-Inertia' => 'true'])
        ->assertOk();

    expect($response->json('props.checkout.fulfilmentMethod'))->toBe('shipping');
    expect($response->json('props.checkout.pickupLocations.0.id'))->toBe($london->public_id);
    expect($response->json('props.checkout.pickupLocations.0.lines.0'))->toBe('SE20 8RA');
    expect($response->json('props.checkout.pickupLocationId'))->toBeNull();
    expect($response->json('props.checkout.shippingMethods.*.pickup'))->toBe([false, true]);
    expect($response->json('props.checkout.urls.fulfilment'))->not->toBeNull();
    expect($response->json('props.checkout.urls.pickupLocation'))->not->toBeNull();
});

it('stores the method and the location through their routes and re-projects them', function () {
    CheckoutCart::pickupLocation('London');
    $dartford = CheckoutCart::pickupLocation('Dartford');
    $session = CheckoutCart::session(CheckoutCart::deliverableWithPickup());

    $this->post(route('lunar.checkout.fulfilment.store', $session->uuid), ['fulfilment_method' => 'pickup'])
        ->assertRedirect();
    $this->post(route('lunar.checkout.pickup-location.store', $session->uuid), ['pickup_location' => $dartford->public_id])
        ->assertRedirect();

    $response = $this->get(route('lunar.checkout.show', $session->uuid), ['X-Inertia' => 'true'])
        ->assertOk();

    expect($response->json('props.checkout.fulfilmentMethod'))->toBe('pickup');
    expect($response->json('props.checkout.shippingId'))->toBe('collection');
    expect($response->json('props.checkout.pickupLocationId'))->toBe($dartford->public_id);
});

it('rejects an unknown location, one that does not accept pickup, and an unknown method', function () {
    CheckoutCart::pickupLocation('London');
    $warehouse = Location::factory()->create(['name' => 'Warehouse']);
    $session = CheckoutCart::session(CheckoutCart::deliverableWithPickup());

    $this->postJson(route('lunar.checkout.pickup-location.store', $session->uuid), ['pickup_location' => 'mars'])
        ->assertStatus(422)->assertJsonValidationErrors('pickup_location');
    $this->postJson(route('lunar.checkout.pickup-location.store', $session->uuid), ['pickup_location' => $warehouse->public_id])
        ->assertStatus(422)->assertJsonValidationErrors('pickup_location');
    $this->postJson(route('lunar.checkout.fulfilment.store', $session->uuid), ['fulfilment_method' => 'teleport'])
        ->assertStatus(422)->assertJsonValidationErrors('fulfilment_method');
    $this->postJson(route('lunar.checkout.fulfilment.store', $session->uuid), ['fulfilment_method' => 'collect'])
        ->assertStatus(422)->assertJsonValidationErrors('fulfilment_method');
});

it('hydrates pickup on reload from the stored option alone', function () {
    $session = CheckoutCart::session(CheckoutCart::orderable(pickup: true));

    $response = $this->get(route('lunar.checkout.show', $session->uuid), ['X-Inertia' => 'true'])
        ->assertOk();

    expect($response->json('props.checkout.fulfilmentMethod'))->toBe('pickup');
});

it('returns the pickup keys from the JSON start response', function () {
    CheckoutCart::pickupLocation('London');
    CheckoutCart::deliverableWithPickup();

    $this->postJson(route('lunar.checkout.start'))
        ->assertOk()
        ->assertJsonStructure(['uuid', 'fulfilmentMethod', 'pickupLocations' => [['id', 'name']], 'pickupLocationId', 'urls' => ['fulfilment', 'pickupLocation']])
        ->assertJsonPath('fulfilmentMethod', 'shipping');
});
