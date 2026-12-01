<?php

namespace Lunar\Checkout\Validation\Cart;

use Lunar\Checkout\Support\PickupLocations;
use Lunar\Core\Models\Cart;
use Lunar\Core\Validation\BaseValidator;

/**
 * Lunar's order-creation validator for collected carts (spec 0015 §D). Core
 * falls back to its default pickup location when the cart names none, so
 * with several to choose from the customer must choose. Runs after core's
 * ValidateCartForOrderCreation, which already refuses a method and stored
 * shipping option that disagree.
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

        if (PickupLocations::missing($cart)) {
            return $this->fail('pickup_location', 'Choose where you would like to collect your order.');
        }

        return $this->pass();
    }
}
