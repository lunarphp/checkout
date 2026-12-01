<?php

namespace Lunar\Checkout\Contracts;

use Lunar\Checkout\DataTypes\Coordinates;
use Lunar\Core\Models\Cart;

/**
 * Optional host contract (spec 0015 §A): where the customer is, as far as the
 * host can tell, so the pickup location list can lead with the nearest. A
 * host typically geocodes the cart's shipping postcode; how is its own
 * concern. The package never binds a default. Unbound or null means
 * "unknown", and the checkout then offers the browser's location instead.
 */
interface LocatesCustomer
{
    public function originFor(Cart $cart): ?Coordinates;
}
