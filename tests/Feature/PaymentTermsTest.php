<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Lunar\Checkout\Contracts\PaymentMethodRegistry;
use Lunar\Checkout\Models\CheckoutSession;
use Lunar\Checkout\PaymentMethods\AbstractPaymentMethod;
use Lunar\Checkout\PaymentMethods\Offline;
use Lunar\Checkout\PaymentMethods\OnAccount;
use Lunar\Checkout\States\CheckoutSession\Completed;
use Lunar\Checkout\States\CheckoutSession\Open;
use Lunar\Checkout\States\CheckoutSession\PaymentProcessing;
use Lunar\Core\Contracts\CreatesPaymentIntents;
use Lunar\Core\DataObjects\PaymentAuthorize;
use Lunar\Core\DataObjects\PaymentIntentDescriptor;
use Lunar\Core\DataObjects\PaymentIntentSnapshot;
use Lunar\Core\DataObjects\PaymentRefund;
use Lunar\Core\DataObjects\PriceValue;
use Lunar\Core\Enums\PaymentIntentStatus;
use Lunar\Core\Enums\PaymentTerms;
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
 * A card gateway whose intent outcome the test scripts, recording captured
 * money on the order it authorises against.
 */
class TermsTestGateway extends OfflinePayment implements CreatesPaymentIntents
{
    public static PaymentIntentStatus $status = PaymentIntentStatus::Captured;

    public function createIntent(Cart $cart): PaymentIntentDescriptor
    {
        return new PaymentIntentDescriptor('pi_terms_'.$cart->id);
    }

    public function fetchIntent(Cart $cart, string $reference): ?PaymentIntentSnapshot
    {
        return FakeIntents::snapshot($cart, static::$status);
    }

    public function voidIntent(Cart $cart, string $reference): void {}

    public function refundIntent(Cart $cart, string $reference, PriceValue $amount, string $idempotencyKey): PaymentRefund
    {
        return new PaymentRefund(success: true, reference: 'refund_'.$reference);
    }

    public function authorize(): ?PaymentAuthorize
    {
        if (! $this->order) {
            $this->order = $this->cart->draftOrder()->first() ?: $this->cart->createOrder();
        }

        $this->order->transactions()->create([
            'success' => true,
            'type' => 'capture',
            'driver' => 'terms-test',
            'amount' => (int) $this->order->total,
            'reference' => $this->data['payment_intent'],
            'status' => 'succeeded',
        ]);

        return parent::authorize();
    }
}

/** Card: paid at the checkout, the default terms. */
class TermsTestCardMethod extends AbstractPaymentMethod
{
    public function handle(): string
    {
        return 'terms-card';
    }

    public function label(): string
    {
        return 'Card';
    }

    public function driver(): string
    {
        return 'terms-test';
    }

    public function component(): string
    {
        return 'stripe-card';
    }
}

/** A card authorised now and taken when the goods arrive. */
class TermsTestCardOnDeliveryMethod extends TermsTestCardMethod
{
    public function handle(): string
    {
        return 'terms-card-on-delivery';
    }

    public function paymentTerms(): ?PaymentTerms
    {
        return PaymentTerms::OnDelivery;
    }
}

/**
 * Offline's docblock example, deliberately not gated on the basket so a
 * delivery cart reaches core's order-creation validation.
 */
class TermsTestPayOnCollection extends Offline
{
    public function handle(): string
    {
        return 'on-collection';
    }

    public function paymentTerms(): ?PaymentTerms
    {
        return PaymentTerms::OnPickup;
    }
}

beforeEach(function () {
    OnAccount::reset();
    TermsTestGateway::$status = PaymentIntentStatus::Captured;

    Payments::extend('terms-test', fn () => app(TermsTestGateway::class));
});

afterEach(fn () => OnAccount::reset());

function payWith(CheckoutSession $session, string $method): TestResponse
{
    return test()->postJson(route('lunar.checkout.pay', $session->uuid), [
        'fingerprint' => CheckoutCart::fingerprint($session),
        'payment_method' => $method,
    ]);
}

function pinWith(CheckoutSession $session, string $method): void
{
    test()->postJson(route('lunar.checkout.payment-intent.store', $session->uuid), [
        'payment_method' => $method,
    ])->assertSuccessful();

    payWith($session->refresh(), $method)->assertSuccessful()->assertJsonPath('pinned', true);
}

function termsSessionCart(CheckoutSession $session): Cart
{
    return Cart::query()->findOrFail((int) $session->cart_reference);
}

it('places an on-account order on account terms through the pay route', function () {
    app(PaymentMethodRegistry::class)->add(OnAccount::class);
    OnAccount::eligibleWhen(fn (Cart $cart): bool => true);

    $session = CheckoutCart::session(CheckoutCart::orderable());

    payWith($session, 'on-account')->assertSuccessful()->assertJsonPath('completed', true);

    $order = Order::query()->sole();

    expect($session->refresh()->status)->toBeInstanceOf(Completed::class)
        ->and($order->payment_terms)->toBe(PaymentTerms::OnAccount)
        ->and($order->isAwaitingPaymentByTerms())->toBeTrue()
        ->and($order->placed_at)->not->toBeNull();
});

it('places a pay-on-collection order for a pickup cart on pickup terms', function () {
    app(PaymentMethodRegistry::class)->add(TermsTestPayOnCollection::class);

    $session = CheckoutCart::session(CheckoutCart::orderable(pickup: true));

    payWith($session, 'on-collection')->assertSuccessful()->assertJsonPath('completed', true);

    $order = Order::query()->sole();

    expect($order->isPickup())->toBeTrue()
        ->and($order->payment_terms)->toBe(PaymentTerms::OnPickup)
        ->and($order->isAwaitingPaymentByTerms())->toBeTrue();
});

it('refuses pickup terms for a delivery cart with the cannot-be-placed message and changes nothing', function () {
    app(PaymentMethodRegistry::class)->add(TermsTestPayOnCollection::class);

    $session = CheckoutCart::session(CheckoutCart::orderable());

    payWith($session, 'on-collection')
        ->assertUnprocessable()
        ->assertJsonPath('errors.fingerprint.0', 'Your order cannot be placed right now. Check the details above and try again.');

    expect($session->refresh()->status)->toBeInstanceOf(Open::class)
        ->and(Order::query()->count())->toBe(0)
        // Set inside complete()'s transaction, so the refusal rolled them back.
        ->and(termsSessionCart($session)->payment_terms)->toBeNull();
});

it('places a checkout-terms order when the cart still carries an earlier attempt\'s terms', function () {
    app(PaymentMethodRegistry::class)->add(Offline::class);

    $cart = CheckoutCart::orderable();
    // Left by an earlier attempt or another writer (an OrderPlacing listener,
    // core's offline type with configured terms).
    $cart->setPaymentTerms(PaymentTerms::OnAccount);

    $session = CheckoutCart::session($cart);

    payWith($session, 'offline')->assertSuccessful()->assertJsonPath('completed', true);

    expect(Order::query()->sole()->payment_terms)->toBe(PaymentTerms::Checkout)
        ->and(termsSessionCart($session)->payment_terms)->toBeNull();
});

it('drafts and places a card order on checkout terms, webhook first, over an earlier attempt\'s terms', function () {
    app(PaymentMethodRegistry::class)->add(TermsTestCardMethod::class);

    $cart = CheckoutCart::orderable();
    $cart->setPaymentTerms(PaymentTerms::OnAccount);

    $session = CheckoutCart::session($cart);

    pinWith($session, 'terms-card');

    expect(Order::query()->sole()->payment_terms)->toBe(PaymentTerms::Checkout);

    Payments::driver('terms-test')
        ->cart(termsSessionCart($session)->calculate())
        ->withData(['payment_intent' => $session->refresh()->payment_intent_ref])
        ->authorize();

    $order = Order::query()->sole();

    expect($session->refresh()->status)->toBeInstanceOf(Completed::class)
        ->and($order->placed_at)->not->toBeNull()
        ->and($order->payment_terms)->toBe(PaymentTerms::Checkout)
        ->and($order->isAwaitingPaymentByTerms())->toBeFalse();
});

it('drafts on the method\'s terms at the pay gate and keeps them when the draft is adopted', function () {
    app(PaymentMethodRegistry::class)->add(TermsTestCardOnDeliveryMethod::class);

    $session = CheckoutCart::session(CheckoutCart::orderable());

    pinWith($session, 'terms-card-on-delivery');

    $draft = Order::query()->sole();

    expect($session->refresh()->status)->toBeInstanceOf(PaymentProcessing::class)
        ->and($draft->placed_at)->toBeNull()
        ->and($draft->payment_terms)->toBe(PaymentTerms::OnDelivery);

    // Completion must adopt the draft as built, never rebuild it.
    FailingOrderCreationStep::register();

    $this->get(route('lunar.checkout.processing', $session->uuid));

    $order = Order::query()->sole();

    expect($session->refresh()->status)->toBeInstanceOf(Completed::class)
        ->and($order->id)->toBe($draft->id)
        ->and($order->placed_at)->not->toBeNull()
        ->and($order->payment_terms)->toBe(PaymentTerms::OnDelivery);
});

it('rebuilds a card draft onto account terms when the retry pays on account', function () {
    app(PaymentMethodRegistry::class)->add(TermsTestCardMethod::class)->add(OnAccount::class);

    $session = CheckoutCart::session(CheckoutCart::orderable());

    pinWith($session, 'terms-card');
    $draft = Order::query()->sole();

    expect($draft->payment_terms)->toBe(PaymentTerms::Checkout);

    // The card confirmation is abandoned and released; the same basket, with
    // the same fingerprint, then qualifies for an account.
    TermsTestGateway::$status = PaymentIntentStatus::RequiresAction;
    $this->postJson(route('lunar.checkout.payment-release', $session->uuid))
        ->assertOk()
        ->assertJsonPath('released', true);

    OnAccount::eligibleWhen(fn (Cart $cart): bool => true);

    payWith($session->refresh(), 'on-account')->assertSuccessful()->assertJsonPath('completed', true);

    $order = Order::query()->sole();

    expect($order->id)->toBe($draft->id)
        ->and($order->placed_at)->not->toBeNull()
        ->and($order->payment_terms)->toBe(PaymentTerms::OnAccount)
        ->and($order->isAwaitingPaymentByTerms())->toBeTrue();
});
