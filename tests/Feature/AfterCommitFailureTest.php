<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Lunar\Checkout\Contracts\CheckoutDriver;
use Lunar\Checkout\Contracts\PaymentMethodRegistry;
use Lunar\Checkout\Events\OrderPlacing;
use Lunar\Checkout\Models\CheckoutSession;
use Lunar\Checkout\PaymentMethods\OnAccount;
use Lunar\Checkout\States\CheckoutSession\Completed;
use Lunar\Checkout\States\CheckoutSession\Open;
use Lunar\Checkout\States\CheckoutSession\PaymentProcessing;
use Lunar\Core\Enums\PaymentTerms;
use Lunar\Core\Facades\CartSession;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Customer;
use Lunar\Core\Models\Order;
use Lunar\Tests\Checkout\Stubs\User;
use Lunar\Tests\Checkout\TestCase;
use Lunar\Tests\Checkout\Utils\CheckoutCart;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Stands in for Scout's ModelObserver with `scout.after_commit` on: it runs
 * once the order's transaction has committed, and its search engine refuses
 * the write (QA: Typesense "Parameter `fields` is required").
 */
class FailingAfterCommitOrderObserver
{
    public bool $afterCommit = true;

    public static bool $armed = false;

    public function saved(Order $order): void
    {
        if (static::$armed) {
            throw new RuntimeException('Parameter `fields` is required.');
        }
    }
}

beforeEach(function () {
    OnAccount::reset();
    FailingAfterCommitOrderObserver::$armed = false;

    Order::observe(FailingAfterCommitOrderObserver::class);
});

afterEach(function () {
    OnAccount::reset();
    FailingAfterCommitOrderObserver::$armed = false;
});

it('completes an on-account order whose after-commit observer throws, and sends the customer to the confirmation', function () {
    Exceptions::fake();
    app(PaymentMethodRegistry::class)->add(OnAccount::class);
    OnAccount::eligibleWhen(fn (Cart $cart): bool => true);
    FailingAfterCommitOrderObserver::$armed = true;

    // An account customer, signed in, as in QA: their sign-in keeps them
    // the session's owner once placing the order has released the cart.
    $user = User::factory()->create();
    $customer = Customer::factory()->create(['account_ref' => 'ACC-1234']);
    $user->customers()->attach($customer);
    $this->actingAs($user);

    $cart = CheckoutCart::orderable();
    $cart->forceFill(['customer_id' => $customer->id])->save();
    CartSession::use($cart);

    $session = CheckoutCart::session($cart->refresh());
    $fingerprint = CheckoutCart::fingerprint($session);

    expect($session->customer_reference)->toBe((string) $customer->id);

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'fingerprint' => $fingerprint,
        'payment_method' => 'on-account',
    ])->assertSuccessful()
        ->assertJsonPath('completed', true)
        ->assertJsonPath('order', (string) Order::query()->sole()->id);

    $order = Order::query()->sole();
    $session->refresh();

    expect($session->status)->toBeInstanceOf(Completed::class)
        ->and($session->order_reference)->toBe((string) $order->id)
        ->and($session->completed_at)->not->toBeNull()
        ->and($order->placed_at)->not->toBeNull()
        ->and($order->payment_terms)->toBe(PaymentTerms::OnAccount);

    // Not swallowed: the failed side effect is still reported.
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Parameter `fields` is required.');

    // Where the client goes on `completed`.
    $this->get(route('lunar.checkout.processing', $session->uuid))
        ->assertRedirect($session->success_url ?: (config('lunar.checkout.urls.success') ?: '/'))
        ->assertSessionHas('lunar.checkout.completed.order_reference', $order->id);

    // A retried Pay (a double submit, a second tab) is idempotent on the
    // completed session: it answers with the same order and places no other.
    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'fingerprint' => $fingerprint,
        'payment_method' => 'on-account',
    ])->assertSuccessful()
        ->assertJsonPath('completed', true)
        ->assertJsonPath('order', (string) $order->id);

    expect(Order::query()->count())->toBe(1)
        ->and($session->refresh()->order_reference)->toBe((string) $order->id);
});

it('completes a paid session whose after-commit observer throws on the async path', function () {
    Exceptions::fake();

    $session = CheckoutCart::session(CheckoutCart::orderable());

    $session->forceFill([
        'status' => PaymentProcessing::$name,
        'payment_processing_at' => now(),
        'cart_fingerprint' => CheckoutCart::fingerprint($session),
    ])->save();

    FailingAfterCommitOrderObserver::$armed = true;

    // The webhook listener and reconciliation both complete through here.
    $order = app(CheckoutDriver::class)->complete($session->refresh());

    $session->refresh();

    expect($order)->toBeInstanceOf(Order::class)
        ->and($order->isPlaced())->toBeTrue()
        ->and($session->status)->toBeInstanceOf(Completed::class)
        ->and($session->order_reference)->toBe((string) $order->id);

    Exceptions::assertReported(RuntimeException::class);
});

it('still fails and rolls back when something throws before the commit', function () {
    Exceptions::fake();
    app(PaymentMethodRegistry::class)->add(OnAccount::class);
    OnAccount::eligibleWhen(fn (Cart $cart): bool => true);

    app('events')->listen(OrderPlacing::class, function (): void {
        throw new RuntimeException('listener refused the order');
    });

    $session = CheckoutCart::session(CheckoutCart::orderable());

    expect(fn () => app(CheckoutDriver::class)->complete($session, CheckoutCart::fingerprint($session)))
        ->toThrow(RuntimeException::class, 'listener refused the order');

    expect(CheckoutSession::query()->findOrFail($session->id)->status)->toBeInstanceOf(Open::class)
        ->and(Order::query()->count())->toBe(0);

    Exceptions::assertNothingReported();
});
