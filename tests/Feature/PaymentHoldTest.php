<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Lunar\Checkout\Contracts\PaymentMethodRegistry;
use Lunar\Checkout\Models\CheckoutSession;
use Lunar\Checkout\PaymentMethods\AbstractPaymentMethod;
use Lunar\Checkout\States\CheckoutSession\Cancelled;
use Lunar\Checkout\States\CheckoutSession\Completed;
use Lunar\Checkout\States\CheckoutSession\Open;
use Lunar\Checkout\States\CheckoutSession\PaymentProcessing;
use Lunar\Core\Contracts\CreatesPaymentIntents;
use Lunar\Core\Contracts\SupportsPaymentHolds;
use Lunar\Core\DataObjects\PaymentIntentDescriptor;
use Lunar\Core\DataObjects\PaymentIntentSnapshot;
use Lunar\Core\DataObjects\PaymentRefund;
use Lunar\Core\DataObjects\PriceValue;
use Lunar\Core\Enums\HoldAdjustment;
use Lunar\Core\Enums\PaymentIntentStatus;
use Lunar\Core\Exceptions\PaymentIntentException;
use Lunar\Core\Facades\CartSession;
use Lunar\Core\Facades\Payments;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Order;
use Lunar\Core\PaymentTypes\OfflinePayment;
use Lunar\Tests\Checkout\TestCase;
use Lunar\Tests\Checkout\Utils\CheckoutCart;
use Lunar\Tests\Checkout\Utils\FailingOrderCreationStep;
use Lunar\Tests\Checkout\Utils\FakeIntents;

uses(TestCase::class, RefreshDatabase::class);

/**
 * A gateway that can both create standard intents and authorise holds, the
 * way Stripe will once Task 3's flavour-keyed intents land here. Calls are
 * recorded on public static arrays, the way {@see PaymentIntentReuseTest}
 * doesn't need to (it only asserts driver behaviour) but the hold-routing
 * assertions here do.
 */
class FakeHoldGateway extends OfflinePayment implements CreatesPaymentIntents, SupportsPaymentHolds
{
    /** @var array<int, int> */
    public static array $createIntentCalls = [];

    /** @var array<int, int> */
    public static array $createHoldCalls = [];

    /** @var array<int, string> */
    public static array $voidedReferences = [];

    /** @var array<int, array{cart: int, reference: string, amount: int, currency: string}> */
    public static array $adjustCalls = [];

    /** @var array<int, array{cart: int, reference: string, amount: int, currency: string, unplaced_orders: array<int, int>}> */
    public static array $captureCalls = [];

    /** @var array<int, array{reference: string, amount: int, currency: string}> */
    public static array $refundCalls = [];

    public static int $holdSequence = 0;

    public static HoldAdjustment $adjustOutcome = HoldAdjustment::Ok;

    public static PaymentIntentStatus $fetchStatus = PaymentIntentStatus::RequiresCapture;

    public static bool $throwOnCapture = false;

    public static bool $throwOnVoid = false;

    public static bool $throwOnAdjust = false;

    /**
     * Answers for successive fetches, taken ahead of `$fetchStatus`. Null is
     * a reference the gateway did not create for the cart.
     *
     * @var array<int, ?PaymentIntentStatus>
     */
    public static array $fetchScript = [];

    /** What the hold authorised; null is "whatever the session pinned". */
    public static ?int $holdAmount = null;

    public static ?string $walletLabel = null;

    /** Runs inside adjustHold(), after the gateway took the amount. */
    public static ?Closure $afterAdjust = null;

    public function createIntent(Cart $cart): PaymentIntentDescriptor
    {
        static::$createIntentCalls[] = $cart->id;

        return new PaymentIntentDescriptor('pi_fake_'.$cart->id);
    }

    public function createHold(Cart $cart): PaymentIntentDescriptor
    {
        static::$createHoldCalls[] = $cart->id;

        return new PaymentIntentDescriptor('hold_fake_'.$cart->id.'_'.(++static::$holdSequence));
    }

    public function adjustHold(Cart $cart, string $reference, PriceValue $amount): HoldAdjustment
    {
        if (static::$throwOnAdjust) {
            throw new PaymentIntentException('fake gateway refused to adjust the hold');
        }

        static::$adjustCalls[] = [
            'cart' => $cart->id,
            'reference' => $reference,
            'amount' => $amount->value,
            'currency' => $amount->resolveCurrency()->code,
        ];

        $outcome = static::$adjustOutcome;

        if (static::$afterAdjust !== null) {
            (static::$afterAdjust)();
        }

        return $outcome;
    }

    public function captureHold(Cart $cart, string $reference, PriceValue $amount): void
    {
        if (static::$throwOnCapture) {
            throw new PaymentIntentException('fake gateway capture failed');
        }

        static::$captureCalls[] = [
            'cart' => $cart->id,
            'reference' => $reference,
            'amount' => $amount->value,
            'currency' => $amount->resolveCurrency()->code,
            'unplaced_orders' => Order::query()->whereNull('placed_at')->pluck('id')->all(),
        ];
    }

    public function fetchIntent(Cart $cart, string $reference): ?PaymentIntentSnapshot
    {
        $status = static::$fetchScript === [] ? static::$fetchStatus : array_shift(static::$fetchScript);

        return $status ? FakeIntents::snapshot($cart, $status, static::$holdAmount, static::$walletLabel) : null;
    }

    public function voidIntent(Cart $cart, string $reference): void
    {
        if (static::$throwOnVoid) {
            throw new PaymentIntentException('fake gateway void failed');
        }

        static::$voidedReferences[] = $reference;
    }

    public function refundIntent(Cart $cart, string $reference, PriceValue $amount, string $idempotencyKey): PaymentRefund
    {
        static::$refundCalls[] = ['reference' => $reference, 'amount' => $amount->value, 'currency' => $amount->resolveCurrency()->code];

        return new PaymentRefund(success: true, reference: 'refund_fake_'.$reference);
    }
}

/**
 * A gateway that can only create standard intents, no hold capability, the
 * way most drivers will stay. Its fetch/void/refund double as the "hold mode flagged on a session
 * whose driver never actually supports holds" misconfiguration fixture: a
 * hold-mode session pinned against this gateway reaches completeOrRefund()
 * with an intent-capable-but-not-hold-capable driver, exercising the flavour
 * branch that must void rather than refund an uncaptured hold.
 */
class IntentOnlyGateway extends OfflinePayment implements CreatesPaymentIntents
{
    /** @var array<int, string> */
    public static array $voidedReferences = [];

    /** @var array<int, array{reference: string, amount: int, currency: string}> */
    public static array $refundCalls = [];

    public static PaymentIntentStatus $fetchStatus = PaymentIntentStatus::RequiresCapture;

    public function createIntent(Cart $cart): PaymentIntentDescriptor
    {
        return new PaymentIntentDescriptor('pi_intent_only_'.$cart->id);
    }

    public function fetchIntent(Cart $cart, string $reference): ?PaymentIntentSnapshot
    {
        return FakeIntents::snapshot($cart, static::$fetchStatus);
    }

    public function voidIntent(Cart $cart, string $reference): void
    {
        static::$voidedReferences[] = $reference;
    }

    public function refundIntent(Cart $cart, string $reference, PriceValue $amount, string $idempotencyKey): PaymentRefund
    {
        static::$refundCalls[] = ['reference' => $reference, 'amount' => $amount->value, 'currency' => $amount->resolveCurrency()->code];

        return new PaymentRefund(success: true, reference: 'refund_intent_only_'.$reference);
    }
}

class FakeHoldMethod extends AbstractPaymentMethod
{
    public function handle(): string
    {
        return 'fake';
    }

    public function label(): string
    {
        return 'Fake wallet';
    }

    public function driver(): string
    {
        return 'fake-hold';
    }

    public function requiresIntent(): bool
    {
        return true;
    }

    public function component(): string
    {
        return 'fake-wallet';
    }
}

class IntentOnlyMethod extends AbstractPaymentMethod
{
    public function handle(): string
    {
        return 'intent-only';
    }

    public function label(): string
    {
        return 'Card';
    }

    public function driver(): string
    {
        return 'intent-only';
    }

    public function requiresIntent(): bool
    {
        return true;
    }

    public function component(): string
    {
        return 'stripe-card';
    }
}

function registerFakeHoldGateway(): void
{
    Payments::extend('fake-hold', fn () => app(FakeHoldGateway::class));
    app(PaymentMethodRegistry::class)->add(FakeHoldMethod::class);
}

function registerIntentOnlyGateway(): void
{
    Payments::extend('intent-only', fn () => app(IntentOnlyGateway::class));
    app(PaymentMethodRegistry::class)->add(IntentOnlyMethod::class);
}

function mintOpenSessionWithMethod(): CheckoutSession
{
    registerFakeHoldGateway();

    $cart = CheckoutCart::orderable();
    CartSession::use($cart);

    return CheckoutCart::session($cart);
}

function mintOpenSessionWithIntentOnlyMethod(): CheckoutSession
{
    registerIntentOnlyGateway();

    $cart = CheckoutCart::orderable();
    CartSession::use($cart);

    return CheckoutCart::session($cart);
}

/**
 * An Open session already carrying a live hold, the way Task 4's
 * payment-intent endpoint leaves it (`meta.payment_intent_mode === 'hold'`,
 * `payment_intent_ref` set to the gateway's hold reference).
 */
function mintHoldSession(): CheckoutSession
{
    $session = mintOpenSessionWithMethod();

    test()->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'fake',
        'mode' => 'hold',
    ])->assertOk();

    return $session->refresh();
}

/**
 * A `PaymentProcessing` session pinned against {@see FakeHoldGateway}'s
 * standard (non-hold) intent: the pre-existing manual-capture policy path,
 * which reconcile must keep completing without ever calling captureHold.
 */
function mintPinnedStandardSession(): CheckoutSession
{
    registerFakeHoldGateway();

    $cart = CheckoutCart::orderable();
    CartSession::use($cart);
    $session = CheckoutCart::session($cart);

    $session->forceFill([
        'status' => PaymentProcessing::$name,
        'payment_intent_ref' => 'pi_fake_pinned',
        'payment_processing_at' => now(),
        'meta' => ['payment_method' => 'fake-hold'],
    ])->save();

    return $session->refresh();
}

/**
 * A `PaymentProcessing` session pinned against a hold (`payment_intent_mode`
 * === 'hold'), the state reconcile/release act on after the pay boundary has
 * already pinned a hold-mode session.
 */
function mintPinnedHoldSession(): CheckoutSession
{
    registerFakeHoldGateway();

    $cart = CheckoutCart::orderable();
    CartSession::use($cart);
    $session = CheckoutCart::session($cart);

    $session->forceFill([
        'status' => PaymentProcessing::$name,
        'payment_intent_ref' => 'hold_fake_pinned',
        'payment_processing_at' => now(),
        'meta' => ['payment_method' => 'fake-hold', 'payment_intent_mode' => 'hold'],
    ])->save();

    return $session->refresh();
}

/**
 * Adds a line to the session's live cart so its fingerprint diverges from the
 * one pinned at the pay boundary, forcing `driver->complete()` to throw
 * `PaymentConfirmationException('fingerprint_mismatch')`: the same
 * cart-changed-after-pin condition the existing refund-path behaviour guards.
 */
function breakCartSoCompletionFails(CheckoutSession $session): void
{
    CheckoutCart::addLine(Cart::query()->findOrFail((int) $session->cart_reference));
}

/**
 * A `PaymentProcessing` session flagged hold mode (`payment_intent_mode`
 * === 'hold') but pinned against {@see IntentOnlyGateway}, which never
 * implements `SupportsPaymentHolds`: the misconfiguration completeOrRefund()
 * defends against (capture is skipped entirely, so a completion failure must
 * still void, not refund, since nothing was ever captured).
 */
function mintPinnedHoldSessionWithoutHoldSupport(): CheckoutSession
{
    registerIntentOnlyGateway();

    $cart = CheckoutCart::orderable();
    CartSession::use($cart);
    $session = CheckoutCart::session($cart);

    $session->forceFill([
        'status' => PaymentProcessing::$name,
        'payment_intent_ref' => 'pi_intent_only_pinned',
        'payment_processing_at' => now(),
        'meta' => ['payment_method' => 'intent-only', 'payment_intent_mode' => 'hold'],
    ])->save();

    return $session->refresh();
}

beforeEach(function () {
    FakeHoldGateway::$createIntentCalls = [];
    FakeHoldGateway::$createHoldCalls = [];
    FakeHoldGateway::$voidedReferences = [];
    FakeHoldGateway::$adjustCalls = [];
    FakeHoldGateway::$captureCalls = [];
    FakeHoldGateway::$refundCalls = [];
    FakeHoldGateway::$holdSequence = 0;
    FakeHoldGateway::$adjustOutcome = HoldAdjustment::Ok;
    FakeHoldGateway::$fetchStatus = PaymentIntentStatus::RequiresCapture;
    FakeHoldGateway::$throwOnCapture = false;
    FakeHoldGateway::$throwOnVoid = false;
    FakeHoldGateway::$throwOnAdjust = false;
    FakeHoldGateway::$fetchScript = [];
    FakeHoldGateway::$holdAmount = null;
    FakeHoldGateway::$walletLabel = null;
    FakeHoldGateway::$afterAdjust = null;
    IntentOnlyGateway::$voidedReferences = [];
    IntentOnlyGateway::$refundCalls = [];
    IntentOnlyGateway::$fetchStatus = PaymentIntentStatus::RequiresCapture;
});

it('routes mode hold to createHold and records the mode on the session', function () {
    $session = mintOpenSessionWithMethod();

    $response = $this->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'fake',
        'mode' => 'hold',
    ]);

    $response->assertOk();
    expect(FakeHoldGateway::$createHoldCalls)->toHaveCount(1)
        ->and(FakeHoldGateway::$createIntentCalls)->toBeEmpty();

    $session->refresh();
    expect($session->meta['payment_intent_mode'] ?? null)->toBe('hold');
});

it('refuses mode hold for a driver without the capability', function () {
    $session = mintOpenSessionWithIntentOnlyMethod();

    $this->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'intent-only',
        'mode' => 'hold',
    ])->assertUnprocessable();
});

it('renew voids the existing hold before minting a fresh one', function () {
    $session = mintOpenSessionWithMethod();

    $this->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'fake', 'mode' => 'hold',
    ])->assertOk();

    $this->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'fake', 'mode' => 'hold', 'renew' => true,
    ])->assertOk();

    expect(FakeHoldGateway::$voidedReferences)->toHaveCount(1)
        ->and(FakeHoldGateway::$createHoldCalls)->toHaveCount(2);
});

it('a standard intent request clears a stale hold mode and voids the old hold', function () {
    $session = mintOpenSessionWithMethod();

    $this->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'fake', 'mode' => 'hold',
    ])->assertOk();

    $oldHoldReference = $session->refresh()->payment_intent_ref;

    $this->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'fake',
    ])->assertOk();

    expect($session->refresh()->meta['payment_intent_mode'] ?? null)->toBeNull()
        ->and(FakeHoldGateway::$voidedReferences)->toBe([$oldHoldReference])
        ->and($session->payment_intent_ref)->not->toBe($oldHoldReference);
});

it('switching to a different payment method voids the old hold via its own driver, not the new one', function () {
    $session = mintOpenSessionWithMethod();
    registerIntentOnlyGateway();

    $this->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'fake', 'mode' => 'hold',
    ])->assertOk();

    $oldHoldReference = $session->refresh()->payment_intent_ref;

    $this->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'intent-only',
    ])->assertOk();

    expect(FakeHoldGateway::$voidedReferences)->toBe([$oldHoldReference])
        ->and(IntentOnlyGateway::$voidedReferences)->toBeEmpty();

    $session->refresh();
    expect($session->meta['payment_intent_mode'] ?? null)->toBeNull()
        ->and($session->meta['payment_method'] ?? null)->toBe('intent-only')
        ->and($session->payment_intent_ref)->not->toBe($oldHoldReference);
});

it('aborts a hold-to-standard switch when the old hold cannot be voided, leaving ref and mode untouched', function () {
    $session = mintOpenSessionWithMethod();

    $this->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'fake', 'mode' => 'hold',
    ])->assertOk();

    $session->refresh();
    $oldHoldReference = $session->payment_intent_ref;
    FakeHoldGateway::$throwOnVoid = true;

    $this->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'fake',
    ])->assertUnprocessable();

    expect(FakeHoldGateway::$createIntentCalls)->toBeEmpty();

    $session->refresh();
    expect($session->payment_intent_ref)->toBe($oldHoldReference)
        ->and($session->meta['payment_intent_mode'] ?? null)->toBe('hold');
});

it('adjusts the hold before pinning and rejects with NeedsReauthorization while still Open', function () {
    $session = mintHoldSession();
    FakeHoldGateway::$adjustOutcome = HoldAdjustment::NeedsReauthorization;

    // Raise the live total past what the hold was authorised for.
    CheckoutCart::addLine(Cart::query()->findOrFail((int) $session->cart_reference), 5000);

    $response = $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'fake',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ]);

    $response->assertUnprocessable();
    expect($session->refresh()->status)->toBeInstanceOf(Open::class);
});

it('adjusts the hold once when the pinned total is the one it was adjusted to', function () {
    $session = mintHoldSession();

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'fake',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])->assertOk();

    expect($session->refresh()->status)->toBeInstanceOf(PaymentProcessing::class)
        ->and(FakeHoldGateway::$adjustCalls)->toHaveCount(1)
        ->and(FakeHoldGateway::$adjustCalls[0]['amount'])->toBe((int) $session->amount_total);
});

it('brings the hold to the pinned total when the cart grows between the adjustment and the pin', function () {
    $session = mintHoldSession();
    $cart = Cart::query()->findOrFail((int) $session->cart_reference);
    $cart->lines()->update(['quantity' => 5]);
    $confirmed = CheckoutCart::fingerprint($session);

    // Small when Pay is pressed; a concurrent storefront request grows it
    // back to what the customer confirmed while the gateway answers.
    $cart->lines()->update(['quantity' => 1]);
    FakeHoldGateway::$afterAdjust = function () use ($cart) {
        FakeHoldGateway::$afterAdjust = null;
        $cart->lines()->update(['quantity' => 5]);
    };

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'fake',
        'fingerprint' => $confirmed,
    ])->assertOk();

    expect($session->refresh()->status)->toBeInstanceOf(PaymentProcessing::class)
        ->and(FakeHoldGateway::$adjustCalls)->toHaveCount(2)
        ->and(end(FakeHoldGateway::$adjustCalls)['amount'])->toBe((int) $session->amount_total);
});

it('unpins and asks for a fresh authorisation when the hold will not stretch to the pinned total', function () {
    $session = mintHoldSession();
    $reference = $session->payment_intent_ref;
    $cart = Cart::query()->findOrFail((int) $session->cart_reference);
    $cart->lines()->update(['quantity' => 5]);
    $confirmed = CheckoutCart::fingerprint($session);

    $cart->lines()->update(['quantity' => 1]);
    FakeHoldGateway::$afterAdjust = function () use ($cart) {
        FakeHoldGateway::$afterAdjust = null;
        FakeHoldGateway::$adjustOutcome = HoldAdjustment::NeedsReauthorization;
        $cart->lines()->update(['quantity' => 5]);
    };

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'fake',
        'fingerprint' => $confirmed,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.hold.0', 'hold_reauthorization_required');

    expect($session->refresh()->status)->toBeInstanceOf(Open::class)
        ->and($session->payment_intent_ref)->toBe($reference)
        ->and(FakeHoldGateway::$captureCalls)->toBeEmpty();
});

it('asks for a fresh authorisation when the gateway refuses to adjust the hold', function () {
    Exceptions::fake();
    $session = mintHoldSession();
    FakeHoldGateway::$throwOnAdjust = true;

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'fake',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.hold.0', 'hold_reauthorization_required');

    expect($session->refresh()->status)->toBeInstanceOf(Open::class)
        ->and($session->meta['payment_handle'] ?? null)->toBeNull();

    Exceptions::assertReported(PaymentIntentException::class);
});

it('cancels a hold session whose cart changed currency instead of asking the gateway to adjust the hold', function () {
    Exceptions::fake();
    $session = mintHoldSession();
    $hold = $session->payment_intent_ref;
    FakeHoldGateway::$throwOnAdjust = true;

    CheckoutCart::changeCurrency(Cart::query()->findOrFail((int) $session->cart_reference), 'EUR');

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'fake',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrorFor('fingerprint');

    $session->refresh();

    expect($session->status)->toBeInstanceOf(Cancelled::class)
        ->and($session->meta['invalidation_reason'] ?? null)->toBe('context_diverged')
        ->and(FakeHoldGateway::$voidedReferences)->toBe([$hold]);
});

it('pins a hold session and reconcile captures then completes', function () {
    $session = mintHoldSession();
    FakeHoldGateway::$fetchStatus = PaymentIntentStatus::RequiresCapture;

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'fake',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])->assertOk()
        ->assertJsonPath('pinned', true)
        ->assertJsonPath('processing', route('lunar.checkout.processing', $session->uuid));

    expect($session->refresh()->status)->toBeInstanceOf(PaymentProcessing::class);

    $this->get(route('lunar.checkout.processing', $session->uuid));

    $session->refresh();

    $expected = [
        'cart' => (int) $session->cart_reference,
        'reference' => $session->payment_intent_ref,
        'amount' => $session->amount_total,
        'currency' => $session->currency_code,
    ];

    expect(FakeHoldGateway::$adjustCalls)->toBe([$expected])
        ->and(FakeHoldGateway::$captureCalls)->toHaveCount(1)
        ->and(Arr::except(FakeHoldGateway::$captureCalls[0], 'unplaced_orders'))->toBe($expected)
        ->and($session->status)->toBeInstanceOf(Completed::class);
});

it('has the order drafted before the hold is captured, then places that same order', function () {
    $session = mintHoldSession();

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'fake',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])->assertOk();

    $draftId = Order::query()->sole()->id;

    $this->get(route('lunar.checkout.processing', $session->uuid));

    expect(FakeHoldGateway::$captureCalls)->toHaveCount(1)
        ->and(FakeHoldGateway::$captureCalls[0]['unplaced_orders'])->toBe([$draftId])
        ->and((string) $session->refresh()->order_reference)->toBe((string) $draftId)
        ->and(Order::query()->sole()->placed_at)->not->toBeNull();
});

it('does not capture policy-mode requires_capture sessions (pre-existing manual policy)', function () {
    $session = mintPinnedStandardSession();
    FakeHoldGateway::$fetchStatus = PaymentIntentStatus::RequiresCapture;

    $this->get(route('lunar.checkout.processing', $session->uuid));

    expect(FakeHoldGateway::$captureCalls)->toBeEmpty()
        ->and($session->refresh()->status)->toBeInstanceOf(Completed::class);
});

it('voids, never captures, a hold that authorised less than the pinned total', function () {
    $session = mintPinnedHoldSession();
    FakeHoldGateway::$fetchStatus = PaymentIntentStatus::RequiresCapture;
    FakeHoldGateway::$holdAmount = $session->amount_total - 1;

    $this->get(route('lunar.checkout.processing', $session->uuid));

    expect(FakeHoldGateway::$captureCalls)->toBeEmpty()
        ->and(FakeHoldGateway::$voidedReferences)->toBe(['hold_fake_pinned'])
        ->and(FakeHoldGateway::$refundCalls)->toBeEmpty()
        ->and($session->refresh()->status)->toBeInstanceOf(Open::class)
        ->and(Order::query()->whereNotNull('placed_at')->count())->toBe(0);
});

it('captures the pinned total from a hold that authorised more', function () {
    $session = mintPinnedHoldSession();
    FakeHoldGateway::$fetchStatus = PaymentIntentStatus::RequiresCapture;
    FakeHoldGateway::$holdAmount = $session->amount_total + 500;

    $this->get(route('lunar.checkout.processing', $session->uuid));

    expect(FakeHoldGateway::$captureCalls)->toHaveCount(1)
        ->and(FakeHoldGateway::$captureCalls[0]['amount'])->toBe($session->amount_total)
        ->and($session->refresh()->status)->toBeInstanceOf(Completed::class);
});

it('reopens without void or refund when the hold capture itself fails, keeping the hold intact', function () {
    $session = mintPinnedHoldSession();
    FakeHoldGateway::$fetchStatus = PaymentIntentStatus::RequiresCapture;
    FakeHoldGateway::$throwOnCapture = true;

    $this->get(route('lunar.checkout.processing', $session->uuid));

    expect(FakeHoldGateway::$captureCalls)->toBeEmpty()
        ->and(FakeHoldGateway::$voidedReferences)->toBeEmpty()
        ->and(FakeHoldGateway::$refundCalls)->toBeEmpty();

    $session->refresh();
    expect($session->status)->toBeInstanceOf(Open::class)
        ->and($session->payment_intent_ref)->toBe('hold_fake_pinned');
});

it('refunds, never voids, when completion fails after the hold was already captured', function () {
    $session = mintPinnedHoldSession();
    FakeHoldGateway::$fetchStatus = PaymentIntentStatus::RequiresCapture;

    breakCartSoCompletionFails($session);

    $this->get(route('lunar.checkout.processing', $session->uuid));

    expect(FakeHoldGateway::$captureCalls)->toHaveCount(1)
        ->and(FakeHoldGateway::$refundCalls)->toHaveCount(1)
        ->and(FakeHoldGateway::$voidedReferences)->toBeEmpty();

    expect($session->refresh()->status)->toBeInstanceOf(Open::class);
});

it('captures and refunds a hold in the currency the session was pinned in after the cart changed currency', function () {
    $session = mintPinnedHoldSession();
    FakeHoldGateway::$fetchStatus = PaymentIntentStatus::RequiresCapture;

    CheckoutCart::changeCurrency(Cart::query()->findOrFail((int) $session->cart_reference), 'EUR');

    $this->get(route('lunar.checkout.processing', $session->uuid));

    expect(Arr::only(FakeHoldGateway::$captureCalls[0] ?? [], ['reference', 'amount', 'currency']))
        ->toBe(['reference' => 'hold_fake_pinned', 'amount' => $session->amount_total, 'currency' => 'GBP'])
        ->and(FakeHoldGateway::$refundCalls)
        ->toBe([['reference' => 'hold_fake_pinned', 'amount' => $session->amount_total, 'currency' => 'GBP']]);
});

it('refunds the captured hold when completion throws for any reason', function () {
    Exceptions::fake();
    $session = mintPinnedHoldSession();
    FakeHoldGateway::$fetchStatus = PaymentIntentStatus::RequiresCapture;

    FailingOrderCreationStep::register();

    $this->get(route('lunar.checkout.processing', $session->uuid));

    expect(FakeHoldGateway::$captureCalls)->toHaveCount(1)
        ->and(FakeHoldGateway::$refundCalls)->toHaveCount(1)
        ->and(FakeHoldGateway::$voidedReferences)->toBeEmpty()
        ->and($session->refresh()->status)->toBeInstanceOf(Open::class);
});

it('voids, never refunds, a policy-mode authorisation whose completion throws', function () {
    Exceptions::fake();
    $session = mintPinnedStandardSession();
    FakeHoldGateway::$fetchStatus = PaymentIntentStatus::RequiresCapture;

    FailingOrderCreationStep::register();

    $this->get(route('lunar.checkout.processing', $session->uuid));

    expect(FakeHoldGateway::$voidedReferences)->toBe(['pi_fake_pinned'])
        ->and(FakeHoldGateway::$refundCalls)->toBeEmpty()
        ->and(FakeHoldGateway::$captureCalls)->toBeEmpty()
        ->and($session->refresh()->status)->toBeInstanceOf(Open::class);
});

it('release reopens a pinned hold session keeping the hold intact', function () {
    $session = mintPinnedHoldSession();
    FakeHoldGateway::$fetchStatus = PaymentIntentStatus::RequiresCapture;

    $this->postJson(route('lunar.checkout.payment-release', $session->uuid))
        ->assertOk()
        ->assertJsonPath('outcome', 'released');

    $session->refresh();
    expect($session->status)->toBeInstanceOf(Open::class)
        ->and($session->payment_intent_ref)->not->toBeNull();
    expect(FakeHoldGateway::$captureCalls)->toBeEmpty();
});

it('voids the hold when an expired session is invalidated', function () {
    $session = mintHoldSession();
    $reference = $session->payment_intent_ref;

    $session->forceFill(['expires_at' => now()->subMinute()])->save();

    Artisan::call('lunar:checkout:expire-sessions');

    expect(FakeHoldGateway::$voidedReferences)->toContain($reference);

    // Void-first invalidation (spec 0010 §F) terminalizes to Cancelled, not
    // Expired: a session carrying an advisory intent always goes through
    // InvalidateCheckoutSession rather than the plain expiry transition.
    expect($session->refresh()->status)->toBeInstanceOf(Cancelled::class);
});

it('voids the hold of an expired session whose cart was pruned', function () {
    $session = mintHoldSession();
    $reference = $session->payment_intent_ref;

    Cart::query()->findOrFail((int) $session->cart_reference)->delete();
    $session->forceFill(['expires_at' => now()->subMinute()])->save();

    Artisan::call('lunar:checkout:expire-sessions');

    expect(FakeHoldGateway::$voidedReferences)->toBe([$reference])
        ->and($session->refresh()->status)->toBeInstanceOf(Cancelled::class)
        ->and($session->active_cart_reference)->toBeNull();
});

it('voids, never refunds, a stray hold when the driver never supported holds and completion fails', function () {
    $session = mintPinnedHoldSessionWithoutHoldSupport();

    breakCartSoCompletionFails($session);

    $this->get(route('lunar.checkout.processing', $session->uuid));

    expect(IntentOnlyGateway::$voidedReferences)->toBe(['pi_intent_only_pinned'])
        ->and(IntentOnlyGateway::$refundCalls)->toBeEmpty();

    expect($session->refresh()->status)->toBeInstanceOf(Open::class);
});

it('leaves the draft unplaced when completion voids a stray hold, and the retry reuses it', function () {
    $session = mintOpenSessionWithIntentOnlyMethod();
    $session->forceFill([
        'payment_intent_ref' => 'pi_intent_only_live',
        'meta' => ['payment_method' => 'intent-only', 'payment_intent_mode' => 'hold'],
    ])->save();

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'intent-only',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])->assertOk();

    $draftId = Order::query()->sole()->id;

    // Rebuilding a draft whose line quantity changed lazy-loads inside core's
    // OrderLineQuantity validator, which this suite's strict mode rejects.
    Model::preventLazyLoading(false);
    Cart::query()->findOrFail((int) $session->cart_reference)->lines()->firstOrFail()->update(['quantity' => 2]);

    $this->get(route('lunar.checkout.processing', $session->uuid));

    expect(IntentOnlyGateway::$voidedReferences)->toBe(['pi_intent_only_live'])
        ->and($session->refresh()->status)->toBeInstanceOf(Open::class)
        ->and(Order::query()->sole()->id)->toBe($draftId)
        ->and(Order::query()->sole()->placed_at)->toBeNull();

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'intent-only',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])->assertOk();

    expect(Order::query()->sole()->id)->toBe($draftId)
        ->and(Order::query()->sole()->placed_at)->toBeNull();
});

it('completes synchronously and voids the hold when a discount drops a hold session to zero', function () {
    registerFakeHoldGateway();

    $cart = CheckoutCart::orderable(unitPrice: 0);
    CartSession::use($cart);
    $session = CheckoutCart::session($cart);

    $this->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'fake', 'mode' => 'hold',
    ])->assertOk();

    $holdReference = $session->refresh()->payment_intent_ref;

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'fake',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])->assertOk()
        ->assertJsonPath('completed', true);

    expect($session->refresh()->status)->toBeInstanceOf(Completed::class)
        ->and(FakeHoldGateway::$voidedReferences)->toBe([$holdReference]);
});

it('completes a zero-total hold session even when the best-effort void fails', function () {
    registerFakeHoldGateway();

    $cart = CheckoutCart::orderable(unitPrice: 0);
    CartSession::use($cart);
    $session = CheckoutCart::session($cart);

    $this->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => 'fake', 'mode' => 'hold',
    ])->assertOk();

    FakeHoldGateway::$throwOnVoid = true;

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'fake',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])->assertOk()
        ->assertJsonPath('completed', true);

    expect($session->refresh()->status)->toBeInstanceOf(Completed::class);
});

it('processing routes a reopened hold session to confirm, keeping the payment=failed flag', function () {
    $session = mintPinnedHoldSession();
    FakeHoldGateway::$throwOnCapture = true;
    FakeHoldGateway::$holdAmount = $session->amount_total;
    FakeHoldGateway::$walletLabel = 'Apple Pay';

    $this->get(route('lunar.checkout.processing', $session->uuid))
        ->assertRedirect(route('lunar.checkout.confirm', $session->uuid).'?payment=failed');

    expect($session->refresh()->status)->toBeInstanceOf(Open::class)
        ->and($session->payment_intent_ref)->toBe('hold_fake_pinned');
});

it('voids a hold that waited on the customer too long and sends the customer back to the checkout', function () {
    $session = mintPinnedHoldSession();
    $session->forceFill(['payment_processing_at' => now()->subMinutes(31)])->save();
    FakeHoldGateway::$fetchStatus = PaymentIntentStatus::RequiresAction;

    $this->get(route('lunar.checkout.processing', $session->uuid), ['X-Inertia' => 'true'])
        ->assertRedirect(route('lunar.checkout.show', $session->uuid).'?payment=failed');

    $session->refresh();

    expect($session->status)->toBeInstanceOf(Open::class)
        ->and(FakeHoldGateway::$voidedReferences)->toBe(['hold_fake_pinned'])
        ->and($session->payment_intent_ref)->toBeNull()
        ->and(FakeHoldGateway::$captureCalls)->toBeEmpty();
});

it('processing falls back to show when a reopened hold no longer verifies', function () {
    $session = mintPinnedHoldSession();
    FakeHoldGateway::$throwOnCapture = true;
    FakeHoldGateway::$fetchScript = [PaymentIntentStatus::RequiresCapture, null];

    $this->get(route('lunar.checkout.processing', $session->uuid))
        ->assertRedirect(route('lunar.checkout.show', $session->uuid).'?payment=failed');

    expect($session->refresh()->status)->toBeInstanceOf(Open::class);
});
