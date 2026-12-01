<?php

namespace Lunar\Checkout\Contracts\Actions;

use Illuminate\Validation\ValidationException;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Location;

/**
 * The checkout's only writer of a cart's fulfilment method and pickup
 * location (spec 0015 §C). Takes a cart, not a session, so a host's basket
 * page can call it before any checkout session exists.
 */
interface SetsFulfilment
{
    /**
     * @param  'shipping'|'pickup'  $method  A Lunar fulfilment method key.
     *
     * @throws ValidationException on a method the checkout does not toggle
     *                             (`fulfilment_method`) or a location that does not
     *                             accept pickup (`pickup_location`)
     */
    public function execute(Cart $cart, string $method, ?Location $pickupLocation = null): Cart;
}
