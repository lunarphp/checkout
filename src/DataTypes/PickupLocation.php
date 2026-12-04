<?php

namespace Lunar\Checkout\DataTypes;

use Lunar\Core\Models\Location;

/**
 * A Lunar location customers can collect from, as the checkout projects it
 * (spec 0015 §A). `lines` are the location's address as display lines.
 * Lunar keeps no coordinates on a location, so a host that wants distances
 * stores them in the location's meta under `latitude` and `longitude`;
 * anything but two numbers reads as "not located". `hours` is the host's
 * one-line opening hours (Contracts\PickupLocationHours), or null.
 */
final readonly class PickupLocation
{
    /**
     * @param  string  $id  The location's public id.
     * @param  list<string>  $lines
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $lines = [],
        public ?Coordinates $location = null,
        public ?string $hours = null,
    ) {}

    public static function fromModel(Location $location, ?string $hours = null): self
    {
        $latitude = $location->meta['latitude'] ?? null;
        $longitude = $location->meta['longitude'] ?? null;

        return new self(
            id: $location->public_id,
            name: $location->name,
            lines: array_values(array_filter([
                $location->line_one,
                $location->line_two,
                $location->line_three,
                $location->city,
                $location->state,
                $location->postcode,
            ], filled(...))),
            location: is_numeric($latitude) && is_numeric($longitude)
                ? new Coordinates((float) $latitude, (float) $longitude)
                : null,
            hours: filled($hours) ? $hours : null,
        );
    }

    /**
     * @return array{id: string, name: string, lines: list<string>, location: array{latitude: float, longitude: float}|null, hours: string|null}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'lines' => $this->lines,
            'location' => $this->location?->toArray(),
            'hours' => $this->hours,
        ];
    }
}
