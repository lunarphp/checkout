<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Lunar\Checkout\Contracts\PaymentMethodRegistry;
use Lunar\Checkout\Exceptions\PaymentMethodMisconfiguredException;
use Lunar\Checkout\PaymentMethods\AbstractPaymentMethod;
use Lunar\Checkout\PaymentMethods\Offline;
use Lunar\Tests\Checkout\TestCase;
use Lunar\Tests\Checkout\Utils\CheckoutCart;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Takes an intent against a driver nothing registered: the registry refuses
 * it, and the checkout must say it is unavailable rather than 500.
 */
class UnavailableCheckoutMisconfiguredMethod extends AbstractPaymentMethod
{
    public function handle(): string
    {
        return 'misconfigured-card';
    }

    public function label(): string
    {
        return 'Card';
    }

    public function driver(): string
    {
        return 'not-registered';
    }

    public function component(): string
    {
        return 'stripe-card';
    }
}

beforeEach(function () {
    config([
        'lunar.checkout.support.phone' => '0100 000 000',
        'lunar.checkout.support.email' => 'help@example.test',
        'lunar.checkout.urls.cancel' => '/basket',
    ]);
});

it('renders the checkout as unavailable with a 503 when a payment method is misconfigured', function () {
    Exceptions::fake();
    app(PaymentMethodRegistry::class)->add(UnavailableCheckoutMisconfiguredMethod::class);

    $session = CheckoutCart::session(CheckoutCart::orderable());

    $this->get(route('lunar.checkout.show', $session->uuid), ['X-Inertia' => 'true'])
        ->assertStatus(503)
        ->assertJsonPath('component', 'Unavailable')
        ->assertJsonPath('props.support', ['phone' => '0100 000 000', 'email' => 'help@example.test'])
        ->assertJsonPath('props.backUrl', '/basket');

    Exceptions::assertReported(PaymentMethodMisconfiguredException::class);
});

it('leaves unset support contacts out of the unavailable page', function () {
    config(['lunar.checkout.support.phone' => null]);
    app(PaymentMethodRegistry::class)->add(UnavailableCheckoutMisconfiguredMethod::class);

    $session = CheckoutCart::session(CheckoutCart::orderable());

    $this->get(route('lunar.checkout.show', $session->uuid), ['X-Inertia' => 'true'])
        ->assertStatus(503)
        ->assertJsonPath('props.support', ['email' => 'help@example.test']);
});

it('answers a JSON checkout route with a 503 message when a payment method is misconfigured', function () {
    Exceptions::fake();
    app(PaymentMethodRegistry::class)->add(UnavailableCheckoutMisconfiguredMethod::class);

    $session = CheckoutCart::session(CheckoutCart::orderable());

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'fingerprint' => CheckoutCart::fingerprint($session),
        'payment_method' => 'misconfigured-card',
    ])
        ->assertStatus(503)
        ->assertJsonPath('message', 'Checkout is temporarily unavailable. Your basket has been saved, so please try again shortly or contact the store.');

    $this->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'misconfigured-card',
    ])->assertStatus(503);

    Exceptions::assertReported(PaymentMethodMisconfiguredException::class);
});

it('renders the checkout normally when every payment method is configured', function () {
    Exceptions::fake();
    app(PaymentMethodRegistry::class)->add(Offline::class);

    $session = CheckoutCart::session(CheckoutCart::orderable());

    $this->get(route('lunar.checkout.show', $session->uuid), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('component', 'Show');

    Exceptions::assertNothingReported();
});

it('leaves a host route that hits the misconfiguration to the host error handling', function () {
    Route::get('host-page', fn () => app(PaymentMethodRegistry::class)->all());
    app(PaymentMethodRegistry::class)->add(UnavailableCheckoutMisconfiguredMethod::class);

    $this->get('host-page')->assertStatus(500);
});
