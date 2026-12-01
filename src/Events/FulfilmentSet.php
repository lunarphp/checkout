<?php

namespace Lunar\Checkout\Events;

use Lunar\Checkout\Models\CheckoutSession;

class FulfilmentSet extends CheckoutSessionEvent
{
    /**
     * @param  'shipping'|'pickup'  $method  A Lunar fulfilment method key.
     */
    public function __construct(
        CheckoutSession $session,
        public string $method,
    ) {
        parent::__construct($session);
    }
}
