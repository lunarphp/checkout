<?php

namespace Lunar\Checkout\Actions;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;
use Lunar\Checkout\Contracts\Actions\SetsFulfilment;
use Lunar\Checkout\Support\PickupLocations;
use Lunar\Core\Contracts\ShippingManifest;
use Lunar\Core\DataTypes\ShippingOption;
use Lunar\Core\Drivers\FulfilmentMethods\Pickup;
use Lunar\Core\Drivers\FulfilmentMethods\Shipping;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Location;

class SetFulfilment implements SetsFulfilment
{
    public function __construct(
        private ShippingManifest $shippingManifest,
        private ConnectionInterface $db,
    ) {}

    public function execute(Cart $cart, string $method, ?Location $pickupLocation = null): Cart
    {
        if (! in_array($method, [Shipping::KEY, Pickup::KEY], true)) {
            throw ValidationException::withMessages([
                'fulfilment_method' => 'The fulfilment method must be shipping or pickup.',
            ]);
        }

        // Checked before anything is written: the basket page posts the
        // method and the location in one call, so a stale or tampered
        // location has to leave the cart exactly as it was.
        if ($pickupLocation !== null && ! $pickupLocation->accepts_pickup) {
            throw ValidationException::withMessages([
                'pickup_location' => 'The selected pickup location is not available.',
            ]);
        }

        $pickup = $method === Pickup::KEY;

        $location = $pickup
            ? ($pickupLocation ?? $this->onlyPickupLocation() ?? PickupLocations::chosen($cart))
            : null;

        $this->db->transaction(function () use ($cart, $method, $location): void {
            $cart->setFulfilmentMethod($method, refresh: false);
            $cart->setPickupLocation($location, refresh: false);
        });

        $cart = $cart->refresh()->loadMissing('lines.purchasable')->calculate();

        $this->alignShippingOption($cart, $pickup);

        return $cart->refresh()->calculate(force: true);
    }

    /**
     * With a single location to collect from there is nothing to choose.
     */
    private function onlyPickupLocation(): ?Location
    {
        $offered = PickupLocations::offered();

        return $offered->count() === 1 ? $offered->first() : null;
    }

    /**
     * Core needs the stored shipping option to agree with the method: a
     * pickup option for a collected cart, a courier option otherwise. Lunar
     * keeps the option on the shipping address row, so it can only be aligned
     * once that row exists; `storeShippingAddress` re-runs this action. With
     * no option that fits, the stored one is cleared so the order cannot be
     * created on the wrong one.
     */
    private function alignShippingOption(Cart $cart, bool $pickup): void
    {
        if ($cart->shippingAddress === null) {
            return;
        }

        $options = $this->shippingManifest->getOptions($cart);
        $stored = $options->first(
            fn (ShippingOption $option): bool => $option->getIdentifier() === $cart->shippingAddress->shipping_option
        );

        if ($stored !== null && $stored->isPickup() === $pickup) {
            return;
        }

        $option = $options->first(fn (ShippingOption $option): bool => $option->isPickup() === $pickup);

        if ($option !== null) {
            $cart->setShippingOption($option);

            return;
        }

        $cart->shippingAddress->update(['shipping_option' => null]);
    }
}
