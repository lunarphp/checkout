<?php

namespace Lunar\Checkout\Support;

use Illuminate\Support\Collection;
use Lunar\Checkout\Contracts\LocatesCustomer;
use Lunar\Checkout\Contracts\PickupLocationHours;
use Lunar\Checkout\DataTypes\Coordinates;
use Lunar\Core\Drivers\FulfilmentMethods\Pickup;
use Lunar\Core\Drivers\FulfilmentMethods\Shipping;
use Lunar\Core\Facades\ShippingManifest;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Location;

/**
 * Reads the pickup state a cart carries (spec 0015 §B). The state is Lunar's
 * own: `carts.fulfilment_method` and `carts.pickup_location_id`.
 * `Actions\SetFulfilment` is the checkout's only writer.
 */
final class PickupLocations
{
    /**
     * The locations a customer can collect from, in the order core picks its
     * default pickup location: the default location first, then by name.
     *
     * @return Collection<int, Location>
     */
    public static function offered(): Collection
    {
        return Location::query()
            ->acceptsPickup()
            ->orderByDesc('default')
            ->orderBy('name')
            ->get();
    }

    public static function find(string $publicId): ?Location
    {
        return Location::query()->acceptsPickup()->where('public_id', $publicId)->first();
    }

    /**
     * Where the customer is, if the host bound a way to say.
     */
    public static function origin(Cart $cart): ?Coordinates
    {
        return app()->bound(LocatesCustomer::class)
            ? app(LocatesCustomer::class)->originFor($cart)
            : null;
    }

    /**
     * When the location is open, if the host bound a way to say.
     */
    public static function hours(Location $location): ?string
    {
        return app()->bound(PickupLocationHours::class)
            ? app(PickupLocationHours::class)->hoursFor($location)
            : null;
    }

    /**
     * The cart's own location, or null when none is stored or the stored one
     * stopped accepting pickup (core skips it the same way).
     */
    public static function chosen(Cart $cart): ?Location
    {
        $location = $cart->pickupLocation;

        return $location instanceof Location && $location->accepts_pickup ? $location : null;
    }

    /**
     * The cart-wide fulfilment method key the checkout toggles between. Reads
     * the cart's own method and, like core's resolver, falls back to the
     * stored shipping option for a cart that never chose one.
     *
     * @return 'shipping'|'pickup'
     */
    public static function method(Cart $cart): string
    {
        return match ($cart->fulfilment_method) {
            Pickup::KEY => Pickup::KEY,
            Shipping::KEY => Shipping::KEY,
            default => self::storedOptionIsPickup($cart) ? Pickup::KEY : Shipping::KEY,
        };
    }

    /**
     * True when the cart is collected, there is more than one place to
     * collect from, and none is chosen. Core would fall back to its default
     * pickup location here; the checkout asks the customer instead. The
     * validator and the pay boundary share this.
     */
    public static function missing(Cart $cart): bool
    {
        return self::method($cart) === Pickup::KEY
            && self::chosen($cart) === null
            && Location::query()->acceptsPickup()->count() > 1;
    }

    public static function storedOptionIsPickup(Cart $cart): bool
    {
        $identifier = $cart->shippingAddress?->shipping_option;

        if ($identifier === null) {
            return false;
        }

        return (bool) ShippingManifest::getOption($cart, $identifier)?->isPickup();
    }
}
