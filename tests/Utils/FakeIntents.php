<?php

namespace Lunar\Tests\Checkout\Utils;

use Lunar\Checkout\Models\CheckoutSession;
use Lunar\Core\DataObjects\PaymentIntentSnapshot;
use Lunar\Core\DataObjects\PriceValue;
use Lunar\Core\Enums\PaymentIntentStatus;
use Lunar\Core\Exceptions\PaymentIntentException;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Currency;

final class FakeIntents
{
    /**
     * An intent holding `$amount`, or by default exactly what the cart's
     * latest checkout session pinned. Either way it is in the currency the
     * session pinned, which a later currency switch on the cart never moves:
     * the gateway took what it was asked to.
     */
    public static function snapshot(Cart $cart, PaymentIntentStatus $status, ?int $amount = null, ?string $walletLabel = null, int $refunded = 0): PaymentIntentSnapshot
    {
        $session = CheckoutSession::query()
            ->where('cart_reference', (string) $cart->id)
            ->latest('id')
            ->first();

        $amount ??= (int) $session?->amount_total;
        $currency = $session === null ? $cart->currency : Currency::query()->where('code', $session->currency_code)->first();

        // As a real gateway does, refuse to report money in a currency the
        // store no longer has rather than misstate it.
        if ($currency === null) {
            throw new PaymentIntentException("The intent is in [{$session?->currency_code}], which this store does not have.");
        }

        $price = fn (int $value) => new PriceValue($value, $currency);

        return new PaymentIntentSnapshot(
            status: $status,
            amount: $price($amount),
            captured: $price($status === PaymentIntentStatus::Captured ? $amount : 0),
            refunded: $price($refunded),
            walletLabel: $walletLabel,
        );
    }
}
