<?php

namespace Lunar\Checkout\Events;

use Lunar\Checkout\Models\CheckoutSession;

class PickupLocationSet extends CheckoutSessionEvent
{
    /**
     * @param  string  $locationId  The Lunar location's public id.
     */
    public function __construct(
        CheckoutSession $session,
        public string $locationId,
    ) {
        parent::__construct($session);
    }
}
