<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Lunar\Checkout\Contracts\Actions\ReconcilesCheckoutSession;
use Lunar\Checkout\Contracts\PaymentMethodRegistry;
use Lunar\Checkout\Events\CheckoutCompletionFailed;
use Lunar\Checkout\Models\CheckoutSession;
use Lunar\Checkout\PaymentMethods\AbstractPaymentMethod;
use Lunar\Checkout\States\CheckoutSession\Completed;
use Lunar\Checkout\States\CheckoutSession\Open;
use Lunar\Checkout\States\CheckoutSession\PaymentProcessing;
use Lunar\Core\Contracts\CreatesPaymentIntents;
use Lunar\Core\Contracts\SyncsPaymentIntents;
use Lunar\Core\DataObjects\PaymentAuthorize;
use Lunar\Core\DataObjects\PaymentIntentDescriptor;
use Lunar\Core\DataObjects\PaymentIntentSnapshot;
use Lunar\Core\DataObjects\PaymentRefund;
use Lunar\Core\DataObjects\PriceValue;
use Lunar\Core\Enums\PaymentIntentStatus;
use Lunar\Core\Facades\CartSession;
use Lunar\Core\Facades\Payments;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Order;
use Lunar\Core\PaymentTypes\OfflinePayment;
use Lunar\Tests\Checkout\TestCase;
use Lunar\Tests\Checkout\Utils\CheckoutCart;
use Lunar\Tests\Checkout\Utils\FakeIntents;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Behaves like Stripe where it matters here: the intent's amount follows
 * syncIntent() to the live cart total, fetchIntent() reports what the intent
 * actually holds, and authorize() refuses (without throwing) an order whose
 * total the intent does not match.
 */
class AmountTrackingGateway extends OfflinePayment implements CreatesPaymentIntents, SyncsPaymentIntents
{
    /** What the intent holds; null is "whatever the session pinned". */
    public static ?int $intentAmount = null;

    public static ?string $intentCurrency = null;

    public static PaymentIntentStatus $status = PaymentIntentStatus::Captured;

    public static int $syncCalls = 0;

    /** Runs inside syncIntent(), after the gateway took the amount. */
    public static ?Closure $afterSync = null;

    /** Thrown by fetchIntent() instead of reporting the intent. */
    public static ?Throwable $fetchFails = null;

    /** @var array<int, array{amount: int, currency: string}> */
    public static array $refunds = [];

    /** @var array<int, string> */
    public static array $voids = [];

    public function createIntent(Cart $cart): PaymentIntentDescriptor
    {
        static::$intentAmount = $cart->recalculate()->total->value;

        return new PaymentIntentDescriptor('pi_amount_'.$cart->id);
    }

    public function syncIntent(Cart $cart): void
    {
        static::$syncCalls++;
        static::$intentAmount = $cart->recalculate()->total->value;

        if (static::$afterSync !== null) {
            (static::$afterSync)();
        }
    }

    public function fetchIntent(Cart $cart, string $reference): ?PaymentIntentSnapshot
    {
        if (static::$fetchFails !== null) {
            throw static::$fetchFails;
        }

        if (static::$intentCurrency === null) {
            return FakeIntents::snapshot($cart, static::$status, static::$intentAmount);
        }

        $currency = Currency::factory()->createQuietly(['code' => static::$intentCurrency, 'default' => false, 'decimal_places' => 2]);
        $price = fn (int $value) => new PriceValue($value, $currency);

        return new PaymentIntentSnapshot(
            status: static::$status,
            amount: $price((int) static::$intentAmount),
            captured: $price(static::$status === PaymentIntentStatus::Captured ? (int) static::$intentAmount : 0),
            refunded: $price(0),
        );
    }

    public function voidIntent(Cart $cart, string $reference): void
    {
        static::$voids[] = $reference;
    }

    public function refundIntent(Cart $cart, string $reference, PriceValue $amount, string $idempotencyKey): PaymentRefund
    {
        static::$refunds[] = ['amount' => $amount->value, 'currency' => $amount->resolveCurrency()->code];

        return new PaymentRefund(success: true, reference: 'refund_'.$reference);
    }

    public function authorize(): ?PaymentAuthorize
    {
        if (static::$intentAmount !== null && $this->order && (int) $this->order->total !== static::$intentAmount) {
            return new PaymentAuthorize(
                success: false,
                message: 'Payment intent amount does not match order total',
                orderId: $this->order->id,
                paymentType: 'amount-tracking',
            );
        }

        return parent::authorize();
    }
}

class AmountTrackingMethod extends AbstractPaymentMethod
{
    public function handle(): string
    {
        return 'amount-card';
    }

    public function label(): string
    {
        return 'Card';
    }

    public function driver(): string
    {
        return 'amount-tracking';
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

beforeEach(function () {
    AmountTrackingGateway::$intentAmount = null;
    AmountTrackingGateway::$intentCurrency = null;
    AmountTrackingGateway::$status = PaymentIntentStatus::Captured;
    AmountTrackingGateway::$syncCalls = 0;
    AmountTrackingGateway::$afterSync = null;
    AmountTrackingGateway::$fetchFails = null;
    AmountTrackingGateway::$refunds = [];
    AmountTrackingGateway::$voids = [];

    Payments::extend('amount-tracking', fn () => app(AmountTrackingGateway::class));
    app(PaymentMethodRegistry::class)->add(AmountTrackingMethod::class);
});

/**
 * A session pinned at the pay boundary against an intent, the state
 * reconciliation settles.
 */
function amountPinnedSession(): CheckoutSession
{
    $cart = CheckoutCart::orderable();
    CartSession::use($cart);
    $session = CheckoutCart::session($cart);

    $session->forceFill([
        'status' => PaymentProcessing::$name,
        'payment_intent_ref' => 'pi_amount_pinned',
        'payment_processing_at' => now(),
        'cart_fingerprint' => CheckoutCart::fingerprint($session),
        'meta' => ['payment_method' => 'amount-tracking', 'payment_handle' => 'amount-card'],
    ])->save();

    return $session->refresh();
}

/**
 * A cart of 50 lines at 10.00 with the contact step done and an intent
 * minted, the way the payment form leaves it.
 *
 * @return array{0: Cart, 1: CheckoutSession}
 */
function amountTrackedCheckout(): array
{
    $cart = CheckoutCart::orderable(unitPrice: 1000);
    $cart->lines()->update(['quantity' => 50]);
    CartSession::use($cart->refresh());
    $session = CheckoutCart::session($cart);

    test()->post(route('lunar.checkout.contact.store', $session->uuid), ['email' => 'a@example.com']);
    test()->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), ['payment_method' => 'amount-card'])->assertOk();

    return [$cart, $session->refresh()];
}

it('refunds instead of completing when the captured amount differs from the pinned total', function (int $difference) {
    Event::fake([CheckoutCompletionFailed::class]);
    $session = amountPinnedSession();
    AmountTrackingGateway::$intentAmount = $session->amount_total + $difference;

    $outcome = app(ReconcilesCheckoutSession::class)->execute($session);

    expect($outcome)->toBe('refunded')
        ->and($session->refresh()->status)->toBeInstanceOf(Open::class)
        ->and(AmountTrackingGateway::$refunds)->toBe([['amount' => AmountTrackingGateway::$intentAmount, 'currency' => 'GBP']])
        ->and(Order::query()->whereNotNull('placed_at')->count())->toBe(0);

    Event::assertDispatched(CheckoutCompletionFailed::class, fn (CheckoutCompletionFailed $e) => $e->reason === 'amount-mismatch');
    Event::assertDispatched(CheckoutCompletionFailed::class, fn (CheckoutCompletionFailed $e) => $e->reason === 'refunded');
})->with([
    'under-captured' => -1,
    'over-captured' => 1,
]);

it('refunds instead of completing when the intent was captured in another currency', function () {
    Event::fake([CheckoutCompletionFailed::class]);
    $session = amountPinnedSession();
    AmountTrackingGateway::$intentAmount = $session->amount_total;
    AmountTrackingGateway::$intentCurrency = 'EUR';

    $outcome = app(ReconcilesCheckoutSession::class)->execute($session);

    expect($outcome)->toBe('refunded')
        ->and($session->refresh()->status)->toBeInstanceOf(Open::class)
        ->and(AmountTrackingGateway::$refunds)->toBe([['amount' => $session->amount_total, 'currency' => 'EUR']])
        ->and(Order::query()->whereNotNull('placed_at')->count())->toBe(0);

    Event::assertDispatched(CheckoutCompletionFailed::class, fn (CheckoutCompletionFailed $e) => $e->reason === 'amount-mismatch');
});

it('voids instead of completing a policy-mode authorisation for another amount', function () {
    Event::fake([CheckoutCompletionFailed::class]);
    $session = amountPinnedSession();
    AmountTrackingGateway::$status = PaymentIntentStatus::RequiresCapture;
    AmountTrackingGateway::$intentAmount = $session->amount_total - 1;

    $outcome = app(ReconcilesCheckoutSession::class)->execute($session);

    expect($outcome)->toBe('voided')
        ->and($session->refresh()->status)->toBeInstanceOf(Open::class)
        ->and(AmountTrackingGateway::$voids)->toBe(['pi_amount_pinned'])
        ->and(AmountTrackingGateway::$refunds)->toBeEmpty()
        ->and(Order::query()->whereNotNull('placed_at')->count())->toBe(0);

    Event::assertDispatched(CheckoutCompletionFailed::class, fn (CheckoutCompletionFailed $e) => $e->reason === 'amount-mismatch');
});

it('completes when the captured amount matches the pinned total', function () {
    $session = amountPinnedSession();
    AmountTrackingGateway::$intentAmount = $session->amount_total;

    expect(app(ReconcilesCheckoutSession::class)->execute($session))->toBe('completed')
        ->and($session->refresh()->status)->toBeInstanceOf(Completed::class)
        ->and(AmountTrackingGateway::$refunds)->toBeEmpty();
});

it('does not let a gateway success event complete a session whose intent holds another amount', function () {
    $session = amountPinnedSession();
    $cart = Cart::query()->findOrFail((int) $session->cart_reference);
    AmountTrackingGateway::$intentAmount = $session->amount_total;

    // The webhook path: the gateway's own authorize() places the order and
    // announces it, but the intent behind the session holds less.
    $order = $cart->createOrder();
    $session->forceFill(['amount_total' => $session->amount_total + 500])->save();
    Payments::driver('amount-tracking')->cart($cart)->order($order)->withData(['payment_intent' => 'pi_amount_pinned'])->authorize();

    expect($session->refresh()->status)->toBeInstanceOf(PaymentProcessing::class)
        ->and($session->order_reference)->toBeNull();
});

it('refuses a pay request for a session already pinned, before touching the gateway intent', function () {
    [, $session] = amountTrackedCheckout();
    $fingerprint = CheckoutCart::fingerprint($session);

    $this->postJson(route('lunar.checkout.pay', $session->uuid), ['payment_method' => 'amount-card', 'fingerprint' => $fingerprint])->assertOk();
    $syncs = AmountTrackingGateway::$syncCalls;
    $meta = (array) $session->refresh()->meta;

    $this->postJson(route('lunar.checkout.pay', $session->uuid), ['payment_method' => 'amount-card', 'fingerprint' => $fingerprint])
        ->assertStatus(409);

    expect(AmountTrackingGateway::$syncCalls)->toBe($syncs)
        ->and((array) $session->refresh()->meta)->toBe($meta)
        ->and($session->status)->toBeInstanceOf(PaymentProcessing::class);
});

it('never places an underpaid order when a pinned session is re-paid against a shrunken cart', function () {
    [$cart, $session] = amountTrackedCheckout();

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'amount-card',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])->assertOk();
    $pinnedTotal = $session->refresh()->amount_total;

    // The storefront cart (not frozen) shrinks; a re-entered Pay must not
    // shrink the intent behind the pinned session.
    $cart->lines()->update(['quantity' => 1]);
    $this->postJson(route('lunar.checkout.pay', $session->uuid), ['payment_method' => 'amount-card', 'fingerprint' => 'stale']);

    // The cart is restored, so its fingerprint matches the pin again, and
    // the customer confirms whatever the intent now holds.
    $cart->lines()->update(['quantity' => 50]);
    $this->get(route('lunar.checkout.processing', $session->uuid));

    $session->refresh();
    $order = Order::query()->find((int) $session->order_reference);

    expect(AmountTrackingGateway::$intentAmount)->toBe($pinnedTotal)
        ->and($session->status)->toBeInstanceOf(Completed::class)
        ->and((int) $order->total)->toBe(AmountTrackingGateway::$intentAmount);
});

it('syncs the intent once and pins its exact amount on an honest pay', function () {
    [, $session] = amountTrackedCheckout();

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'amount-card',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])->assertOk()->assertJsonPath('pinned', true);

    expect($session->refresh()->status)->toBeInstanceOf(PaymentProcessing::class)
        ->and(AmountTrackingGateway::$syncCalls)->toBe(1)
        ->and(AmountTrackingGateway::$intentAmount)->toBe((int) $session->amount_total);
});

it('unpins with a stale-basket refusal when the cart grows between the intent sync and the pin', function () {
    [$cart, $session] = amountTrackedCheckout();
    $expensive = CheckoutCart::fingerprint($session);
    AmountTrackingGateway::$status = PaymentIntentStatus::RequiresAction;

    // The cart is small when Pay is pressed; a concurrent storefront request
    // grows it back while the gateway answers the sync.
    $cart->lines()->update(['quantity' => 1]);
    AmountTrackingGateway::$afterSync = fn () => $cart->lines()->update(['quantity' => 50]);

    $this->postJson(route('lunar.checkout.pay', $session->uuid), ['payment_method' => 'amount-card', 'fingerprint' => $expensive])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('fingerprint');
    AmountTrackingGateway::$afterSync = null;

    // Nothing confirmable is left behind a pinned total it does not match.
    expect($session->refresh()->status)->toBeInstanceOf(Open::class)
        ->and($session->payment_intent_ref)->not->toBeNull();

    // The customer re-confirms the totals they now see, and the intent
    // carries exactly what is pinned.
    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'amount-card',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])->assertOk();

    expect($session->refresh()->status)->toBeInstanceOf(PaymentProcessing::class)
        ->and(AmountTrackingGateway::$intentAmount)->toBe((int) $session->amount_total);

    AmountTrackingGateway::$status = PaymentIntentStatus::Captured;
    $this->get(route('lunar.checkout.processing', $session->uuid));

    expect($session->refresh()->status)->toBeInstanceOf(Completed::class)
        ->and(AmountTrackingGateway::$refunds)->toBeEmpty();
});

it('reports and lets a pay through when the gateway cannot report on the intent after the pin', function () {
    Exceptions::fake();
    [, $session] = amountTrackedCheckout();
    AmountTrackingGateway::$fetchFails = new RuntimeException('Could not connect to the gateway.');

    $this->postJson(route('lunar.checkout.pay', $session->uuid), [
        'payment_method' => 'amount-card',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])->assertOk()->assertJsonPath('pinned', true);

    expect($session->refresh()->status)->toBeInstanceOf(PaymentProcessing::class);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Could not connect to the gateway.');
});
