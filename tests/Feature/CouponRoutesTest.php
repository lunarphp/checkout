<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Lunar\Core\Facades\CartSession;
use Lunar\Core\Models\Discount;
use Lunar\Tests\Checkout\TestCase;
use Lunar\Tests\Checkout\Utils\CheckoutCart;

uses(TestCase::class, RefreshDatabase::class);

it('applies a valid code through the route and projects it with its url', function () {
    Discount::factory()->coupon('SAVE10')->create();
    $session = CheckoutCart::session(CheckoutCart::orderable());

    // Typed in lower case with stray spaces, as a customer would.
    $this->post(route('lunar.checkout.coupon.store', $session->uuid), ['coupon_code' => ' save10 '])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $response = $this->get(route('lunar.checkout.show', $session->uuid), ['X-Inertia' => 'true'])->assertOk();

    expect($response->json('props.checkout.coupon'))->toBe('SAVE10');
    expect($response->json('props.checkout.urls.coupon'))->toBe(route('lunar.checkout.coupon.store', $session->uuid));
});

it('refuses an unknown code and leaves the cart without one', function () {
    $session = CheckoutCart::session(CheckoutCart::orderable());

    $this->postJson(route('lunar.checkout.coupon.store', $session->uuid), ['coupon_code' => 'NOPE'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('coupon_code');

    $response = $this->get(route('lunar.checkout.show', $session->uuid), ['X-Inertia' => 'true'])->assertOk();

    expect($response->json('props.checkout.coupon'))->toBeNull();
});

it('removes an applied code', function () {
    Discount::factory()->coupon('SAVE10')->create();
    $session = CheckoutCart::session(CheckoutCart::orderable());

    $this->post(route('lunar.checkout.coupon.store', $session->uuid), ['coupon_code' => 'SAVE10'])->assertRedirect();
    $this->delete(route('lunar.checkout.coupon.destroy', $session->uuid))->assertRedirect();

    $response = $this->get(route('lunar.checkout.show', $session->uuid), ['X-Inertia' => 'true'])->assertOk();

    expect($response->json('props.checkout.coupon'))->toBeNull();
});

it('forbids applying or removing a code on a checkout the requester does not own', function () {
    Discount::factory()->coupon('SAVE10')->create();
    $session = CheckoutCart::session(CheckoutCart::orderable());

    CartSession::use(CheckoutCart::orderable());

    $this->post(route('lunar.checkout.coupon.store', $session->uuid), ['coupon_code' => 'SAVE10'])->assertForbidden();
    $this->delete(route('lunar.checkout.coupon.destroy', $session->uuid))->assertForbidden();
});

it('throttles code guesses', function () {
    $session = CheckoutCart::session(CheckoutCart::orderable());

    foreach (range(1, 10) as $attempt) {
        $this->postJson(route('lunar.checkout.coupon.store', $session->uuid), ['coupon_code' => "GUESS{$attempt}"])
            ->assertStatus(422);
    }

    $this->postJson(route('lunar.checkout.coupon.store', $session->uuid), ['coupon_code' => 'GUESS11'])
        ->assertStatus(429);
});
