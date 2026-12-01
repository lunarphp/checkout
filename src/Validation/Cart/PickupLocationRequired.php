<?php

namespace Lunar\Checkout\Validation\Cart;

use Lunar\Checkout\Support\PickupLocations;
use Lunar\Core\Drivers\FulfilmentMethods\Pickup;
use Lunar\Core\Drivers\FulfilmentMethods\Shipping;
use Lunar\Core\Models\Cart;
use Lunar\Core\Validation\BaseValidator;

/**
 * Lunar's order-creation validator for collected carts (spec 0015 §D). Core
 * falls back to its default pickup location when the cart names none, so
 * with several to choose from the customer must choose; and the cart's
 * fulfilment method must agree with the stored shipping option. Runs after
 * core's ValidateCartForOrderCreation.
 */
class PickupLocationRequired extends BaseValidator
{
    public function validate(): bool
    {
        /** @var Cart|null $cart */
        $cart = $this->parameters['cart'] ?? null;

        if (! $cart instanceof Cart) {
            return $this->pass();
        }

        $method = $cart->fulfilment_method;

        if (in_array($method, [Shipping::KEY, Pickup::KEY], true)
            && ($method === Pickup::KEY) !== PickupLocations::storedOptionIsPickup($cart)) {
            return $this->fail('fulfilment', 'The fulfilment method and the shipping option disagree.');
        }

        if (PickupLocations::missing($cart)) {
            return $this->fail('pickup_location', 'Choose where you would like to collect your order.');
        }

        return $this->pass();
    }
}
