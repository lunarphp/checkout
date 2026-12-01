<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Lunar\Checkout\Contracts\Actions\SetsFulfilment;
use Lunar\Checkout\Contracts\PaymentMethodRegistry;
use Lunar\Checkout\Models\CheckoutSession;
use Lunar\Checkout\PaymentMethods\AbstractPaymentMethod;
use Lunar\Checkout\States\CheckoutSession\Completed;
use Lunar\Core\Contracts\CreatesPaymentIntents;
use Lunar\Core\Contracts\SupportsPaymentHolds;
use Lunar\Core\DataObjects\PaymentIntentDescriptor;
use Lunar\Core\DataObjects\PaymentIntentSnapshot;
use Lunar\Core\DataObjects\PaymentRefund;
use Lunar\Core\DataObjects\PriceValue;
use Lunar\Core\Enums\HoldAdjustment;
use Lunar\Core\Enums\PaymentIntentStatus;
use Lunar\Core\Facades\CartSession;
use Lunar\Core\Facades\Payments;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Location;
use Lunar\Core\Models\Order;
use Lunar\Core\PaymentTypes\OfflinePayment;
use Lunar\Tests\Checkout\TestCase;
use Lunar\Tests\Checkout\Utils\CheckoutCart;
use Lunar\Tests\Checkout\Utils\FakeIntents;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Host-mode express pickup (spec 0015 §F, spec 0012 §F/§G): the wallet is
 * mounted on the basket page, so the cart already carries the fulfilment
 * method and the pickup location, the sheet asks for no shipping address,
 * and the only address the cart gets is the wallet's billing address. Its
 * own gateway and method classes so nothing here collides with the other
 * express suites'.
 */
class PickupExpressGateway extends OfflinePayment implements CreatesPaymentIntents, SupportsPaymentHolds
{
    public function createHold(Cart $cart): PaymentIntentDescriptor
    {
        return new PaymentIntentDescriptor('hold_pickup_'.$cart->id);
    }

    public function createIntent(Cart $cart): PaymentIntentDescriptor
    {
        return new PaymentIntentDescriptor('pi_pickup_'.$cart->id);
    }

    public function adjustHold(Cart $cart, string $reference, PriceValue $amount): HoldAdjustment
    {
        return HoldAdjustment::Ok;
    }

    public function captureHold(Cart $cart, string $reference, PriceValue $amount): void {}

    public function fetchIntent(Cart $cart, string $reference): ?PaymentIntentSnapshot
    {
        return FakeIntents::snapshot($cart, PaymentIntentStatus::RequiresCapture);
    }

    public function voidIntent(Cart $cart, string $reference): void {}

    public function refundIntent(Cart $cart, string $reference, PriceValue $amount, string $idempotencyKey): PaymentRefund
    {
        return new PaymentRefund(success: true, reference: 'refund_'.$reference);
    }
}

class PickupExpressMethod extends AbstractPaymentMethod
{
    public function handle(): string
    {
        return 'pickup-wallet';
    }

    public function label(): string
    {
        return 'Pickup wallet';
    }

    public function driver(): string
    {
        return 'pickup-express-hold';
    }

    public function requiresIntent(): bool
    {
        return true;
    }

    public function component(): string
    {
        return 'fake-wallet';
    }

    public function supportsExpress(): bool
    {
        return true;
    }

    public function expressComponent(): ?string
    {
        return 'fake-express';
    }
}

/**
 * A guest basket that chose pickup and a location before any address
 * existed: the state the cart page's own fulfilment endpoint leaves behind.
 *
 * @return array{Cart, Location}
 */
function pickupBasket(): array
{
    Payments::extend('pickup-express-hold', fn () => app(PickupExpressGateway::class));
    app(PaymentMethodRegistry::class)->add(PickupExpressMethod::class);

    CheckoutCart::pickupLocation('London', ['city' => 'Camberwell']);
    $dartford = CheckoutCart::pickupLocation('Dartford', ['postcode' => 'DA2 6EP']);

    $cart = CheckoutCart::orderable(pickup: true);
    $cart->addresses()->delete();
    $cart = $cart->refresh();

    app(SetsFulfilment::class)->execute($cart, 'pickup', $dartford);

    $cart = $cart->refresh();
    CartSession::use($cart);

    return [$cart, $dartford];
}

it('places an express pickup order from the basket page wallet', function () {
    [$cart, $dartford] = pickupBasket();

    // 1. The sheet's first interaction mints the session; its JSON answer is
    //    what tells the wallet the cart is collected (spec 0015 §E).
    $start = $this->postJson(route('lunar.checkout.start'))->assertOk();

    expect($start->json('fulfilmentMethod'))->toBe('pickup')
        ->and($start->json('pickupLocationId'))->toBe($dartford->public_id)
        ->and($start->json('pickupLocations'))->toHaveCount(2);

    $uuid = $start->json('uuid');

    // 2. The wallet shares the payer's email first (emailRequired on the
    //    sheet), which is what lets the pay boundary reach the customer.
    $this->post($start->json('urls.contact'), ['email' => 'terry@example.com'])->assertRedirect();

    //    A collected cart writes no shipping address and no shipping rate:
    //    the wallet's billing address is the only one, mirrored server-side
    //    onto the shipping row so the pickup option can be stored.
    $this->postJson($start->json('urls.billingAddress'), [
        'first_name' => 'Terry',
        'last_name' => 'Sparks',
        'line1' => '4 Wallet Road',
        'city' => 'London',
        'postcode' => 'SE1 1AA',
        'country_code' => 'GB',
    ])->assertOk();

    // 3. The hold, minted against the cart the writes left behind.
    $this->postJson($start->json('urls.paymentIntent'), [
        'payment_method' => 'pickup-wallet',
        'mode' => 'hold',
    ])->assertOk();

    // 4. Confirm & pay. Without the mirror above the cart has no address and
    //    no pickup option, and the boundary refuses it as not orderable.
    $session = CheckoutSession::query()->where('uuid', $uuid)->firstOrFail();

    expect($session->payment_intent_ref)->toBe('hold_pickup_'.$cart->id);

    $this->postJson(route('lunar.checkout.pay', $uuid), [
        'payment_method' => 'pickup-wallet',
        'fingerprint' => CheckoutCart::fingerprint($session),
    ])->assertOk()
        ->assertJsonPath('pinned', true);

    // 5. The processing route captures the pinned hold and completes.
    $this->get(route('lunar.checkout.processing', $uuid));

    $order = Order::query()->firstOrFail();

    expect($session->refresh()->status)->toBeInstanceOf(Completed::class)
        ->and($order->isPickup())->toBeTrue()
        ->and($order->pickup_location_id)->toBe($dartford->id)
        ->and($order->shippingAddress->contact_email)->toBe('terry@example.com')
        ->and($order->billingAddress->contact_email)->toBe('terry@example.com');
});
