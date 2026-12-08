<?php

namespace Lunar\Checkout\Support;

/**
 * How a customer reaches the store when the checkout cannot finish for them
 * (config lunar.checkout.support). Unset ones are left out rather than shown
 * blank.
 */
final class SupportContact
{
    /**
     * @return array<string, string>
     */
    public static function configured(): array
    {
        $support = (array) config('lunar.checkout.support', []);

        return array_filter(
            ['phone' => $support['phone'] ?? null, 'email' => $support['email'] ?? null],
            fn ($value): bool => is_string($value) && trim($value) !== '',
        );
    }
}
