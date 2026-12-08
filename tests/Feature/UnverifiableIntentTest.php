<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Lunar\Checkout\Contracts\Actions\ReconcilesCheckoutSession;
use Lunar\Checkout\Events\CheckoutSessionReconciliationStalled;
use Lunar\Checkout\Models\CheckoutSession;
use Lunar\Checkout\States\CheckoutSession\Completed;
use Lunar\Checkout\States\CheckoutSession\PaymentProcessing;
use Lunar\Core\Contracts\ReconcilesPaymentIntents;
use Lunar\Core\DataObjects\PaymentAuthorize;
use Lunar\Core\DataObjects\PaymentIntentSnapshot;
use Lunar\Core\DataObjects\PaymentRefund;
use Lunar\Core\DataObjects\PriceValue;
use Lunar\Core\Enums\PaymentIntentStatus;
use Lunar\Core\Events\Orders\OrderPlaced;
use Lunar\Core\Events\PaymentAttemptEvent;
use Lunar\Core\Exceptions\PaymentIntentException;
use Lunar\Core\Facades\CartSession;
use Lunar\Core\Facades\Payments;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Order;
use Lunar\Core\PaymentTypes\OfflinePayment;
use Lunar\Tests\Checkout\TestCase;
use Lunar\Tests\Checkout\Utils\CheckoutCart;
use Lunar\Tests\Checkout\Utils\FakeIntents;

uses(TestCase::class, RefreshDatabase::class);

/**
 * A gateway whose report on the session's intent is scripted: unreachable,
 * a reference it does not know, or a capture of exactly the pinned total.
 */
class UnverifiableIntentGateway extends OfflinePayment implements ReconcilesPaymentIntents
{
    /** One of 'throws', 'transport', 'unknown', 'captured'. */
    public static string $report = 'throws';

    public function fetchIntent(Cart $cart, string $reference): ?PaymentIntentSnapshot
    {
        return match (static::$report) {
            'throws' => throw new PaymentIntentException('Gateway unreachable.'),
            'transport' => throw new RuntimeException('Could not connect to the gateway.'),
            'unknown' => null,
            default => FakeIntents::snapshot($cart, PaymentIntentStatus::Captured),
        };
    }

    public function voidIntent(Cart $cart, string $reference): void {}

    public function refundIntent(Cart $cart, string $reference, PriceValue $amount, string $idempotencyKey): PaymentRefund
    {
        return new PaymentRefund(success: true, reference: 'refund_'.$reference);
    }
}

/** A gateway that announces payments but cannot report on an intent. */
class NonReportingGateway extends OfflinePayment {}

beforeEach(function () {
    UnverifiableIntentGateway::$report = 'throws';

    Payments::extend('unverifiable', fn () => app(UnverifiableIntentGateway::class));
    Payments::extend('non-reporting', fn () => app(NonReportingGateway::class));
});

function unverifiablePinnedSession(string $driver = 'unverifiable'): CheckoutSession
{
    $cart = CheckoutCart::orderable();
    CartSession::use($cart);
    $session = CheckoutCart::session($cart);

    $session->forceFill([
        'status' => PaymentProcessing::$name,
        'payment_intent_ref' => 'pi_unverifiable',
        'payment_processing_at' => now(),
        'cart_fingerprint' => CheckoutCart::fingerprint($session),
        'meta' => ['payment_method' => $driver],
    ])->save();

    return $session->refresh();
}

/**
 * The gateway's own webhook path: it drafted an order for the cart and
 * announces the payment as authorised.
 */
function announceGatewaySuccess(CheckoutSession $session): void
{
    $order = Cart::query()->findOrFail((int) $session->cart_reference)->createOrder();

    PaymentAttemptEvent::dispatch(new PaymentAuthorize(success: true, orderId: $order->id, paymentType: 'card'));
}

it('leaves the session pinned when the gateway success event cannot be verified', function (string $report) {
    Event::fake([OrderPlaced::class]);
    UnverifiableIntentGateway::$report = $report;
    $session = unverifiablePinnedSession();

    announceGatewaySuccess($session);

    expect($session->refresh()->status)->toBeInstanceOf(PaymentProcessing::class)
        ->and($session->order_reference)->toBeNull()
        ->and(Order::query()->whereNotNull('placed_at')->count())->toBe(0);

    Event::assertNotDispatched(OrderPlaced::class);
})->with([
    'fetch throws' => 'throws',
    'fetch fails with a transport error' => 'transport',
    'fetch knows no such intent' => 'unknown',
]);

it('leaves the session pinned when its driver cannot report on the intent', function () {
    Event::fake([OrderPlaced::class]);
    $session = unverifiablePinnedSession('non-reporting');

    announceGatewaySuccess($session);

    expect($session->refresh()->status)->toBeInstanceOf(PaymentProcessing::class)
        ->and($session->order_reference)->toBeNull()
        ->and(Order::query()->whereNotNull('placed_at')->count())->toBe(0);

    Event::assertNotDispatched(OrderPlaced::class);
});

it('completes from the gateway success event once the intent is verified', function () {
    UnverifiableIntentGateway::$report = 'captured';
    $session = unverifiablePinnedSession();

    announceGatewaySuccess($session);

    expect($session->refresh()->status)->toBeInstanceOf(Completed::class);
});

it('retries an unverifiable session and surfaces it to the operator once attempts run out', function (string $driver, string $report) {
    Event::fake([CheckoutSessionReconciliationStalled::class, OrderPlaced::class]);
    config(['lunar.checkout.reconciliation.max_attempts' => 3]);
    UnverifiableIntentGateway::$report = $report;
    $session = unverifiablePinnedSession($driver);
    $reconcile = app(ReconcilesCheckoutSession::class);

    $outcomes = [$reconcile->execute($session), $reconcile->execute($session), $reconcile->execute($session), $reconcile->execute($session)];

    expect($outcomes)->toBe(['retry', 'retry', 'stalled', 'stalled'])
        ->and($session->refresh()->status)->toBeInstanceOf(PaymentProcessing::class)
        ->and($session->meta['reconciliation_stalled'] ?? false)->toBeTrue()
        ->and(Order::query()->whereNotNull('placed_at')->count())->toBe(0);

    Event::assertDispatchedTimes(CheckoutSessionReconciliationStalled::class, 1);
    Event::assertNotDispatched(OrderPlaced::class);
})->with([
    'fetch throws' => ['unverifiable', 'throws'],
    'fetch knows no such intent' => ['unverifiable', 'unknown'],
    'driver cannot report' => ['non-reporting', 'throws'],
]);

it('shows a stalled session the holding state with the store contact and reference', function () {
    config(['lunar.checkout.support' => ['phone' => '0123 456 789', 'email' => 'help@example.com']]);
    $session = unverifiablePinnedSession();
    $session->forceFill(['meta' => [...(array) $session->meta, 'reconciliation_stalled' => true]])->save();

    $this->get(route('lunar.checkout.processing', $session->uuid), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('component', 'Processing')
        ->assertJsonPath('props.stalled', true)
        ->assertJsonPath('props.reference', $session->uuid)
        ->assertJsonPath('props.support', ['phone' => '0123 456 789', 'email' => 'help@example.com']);

    expect($session->refresh()->status)->toBeInstanceOf(PaymentProcessing::class);
});

it('gives a still-pinned session its reference and leaves out contact lines the store has not set', function () {
    config(['lunar.checkout.support' => ['phone' => null, 'email' => 'help@example.com']]);
    $session = unverifiablePinnedSession();

    $this->get(route('lunar.checkout.processing', $session->uuid), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('component', 'Processing')
        ->assertJsonPath('props.stalled', false)
        ->assertJsonPath('props.reference', $session->uuid)
        ->assertJsonPath('props.support', ['email' => 'help@example.com']);
});

it('renders the holding state with no support contact configured', function () {
    config(['lunar.checkout.support' => null]);
    $session = unverifiablePinnedSession();
    $session->forceFill(['meta' => [...(array) $session->meta, 'reconciliation_stalled' => true]])->save();

    $this->get(route('lunar.checkout.processing', $session->uuid), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.stalled', true)
        ->assertJsonPath('props.reference', $session->uuid)
        ->assertJsonPath('props.support', []);
});
