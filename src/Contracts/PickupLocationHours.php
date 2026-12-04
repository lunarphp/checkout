<?php

namespace Lunar\Checkout\Contracts;

use Lunar\Core\Models\Location;

/**
 * Optional host contract (spec 0015 §A): when a pickup location is open, as
 * one line the customer reads under its address, such as "Mon–Fri 8am–5pm ·
 * Sat 9am–12pm". Lunar keeps no opening hours on a location, and a host that
 * has them (an opening hours add-on, say) usually changes them on its own
 * screens, so they are read through here on every projection rather than
 * copied onto the location. The package never binds a default. Unbound or
 * null shows no hours.
 */
interface PickupLocationHours
{
    public function hoursFor(Location $location): ?string;
}
