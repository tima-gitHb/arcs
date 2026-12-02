<?php

namespace App\Services;

use App\Enums\CabinClass;
use App\Enums\SegmentDirection;
use App\Models\BaggageAllowance;
use App\Models\Passenger;
use App\Models\SeatAssignment;
use App\Support\SettingStore;
use Illuminate\Support\Collection;

/**
 * The only place to read a passenger's baggage allowance.
 * Bound scoped (BUG-037): allowance rows and the hard-max setting are read once per request.
 */
class AllowanceService
{
    /**
     * Safety limit when the hard_max_kg_per_bag setting is missing: no bag above it, ever.
     */
    private const DEFAULT_HARD_MAX_KG = 32.0;

    /** @var Collection<string, BaggageAllowance>|null */
    private ?Collection $rows = null;

    public function __construct(private SettingStore $settings) {}

    /**
     * Pieces = the class's pieces + extra_bags; total kg = pieces x kg per bag + extra_kg.
     */
    public function for(Passenger $passenger, ?SegmentDirection $direction = null, ?int $leg = null): Allowance
    {
        $journeys = app(JourneyService::class);
        $direction ??= $leg !== null
            ? ($journeys->segmentsOfLeg($passenger->reservation, $leg)->first()?->direction ?? $journeys->directionOf($passenger))
            : $journeys->directionOf($passenger);
        $cabin = $this->cabinClassOf($passenger, $direction, $leg);
        $row = $this->rowFor($cabin);

        $pieces = (int) $row?->pieces + $passenger->extra_bags;
        $kgPerBag = (float) $row?->max_kg_per_bag;

        return new Allowance(
            cabinClass: $cabin,
            pieces: $pieces,
            kgPerBag: $kgPerBag,
            totalKg: $pieces * $kgPerBag + $passenger->extra_kg,
            hardMaxKg: (float) ($this->settings->get('hard_max_kg_per_bag') ?? self::DEFAULT_HARD_MAX_KG),
            isSet: $row !== null,
        );
    }

    /**
     * One flight in the leg/direction: the cabin of the passenger's seat on it, else the booked class.
     * A connection (several flights, maybe in different cabins): the booked class (SR-67).
     * Else Economy. An infant travels in the cabin of the accompanying adult.
     */
    private function cabinClassOf(Passenger $passenger, SegmentDirection $direction, ?int $leg = null): CabinClass
    {
        $passenger->loadMissing('accompanyingAdult');
        $traveller = $passenger->accompanyingAdult ?? $passenger;
        $journeys = app(JourneyService::class);

        $isConnection = $leg !== null
            ? $journeys->isConnectionLeg($traveller->reservation, $leg)
            : $journeys->isConnection($traveller->reservation, $direction);

        if ($isConnection) {
            return $traveller->cabin_class ?? CabinClass::Economy;
        }

        $coupon = $leg !== null
            ? $journeys->couponsOfLeg($traveller, $leg)->first()
            : $journeys->couponsOf($traveller, $direction)->first();
        $traveller->loadMissing('seatAssignment.seat');
        $seat = $coupon === null || $traveller->seatAssignment?->coupon_id === $coupon->id
            ? $traveller->seatAssignment?->seat
            : SeatAssignment::query()->where('coupon_id', $coupon->id)->with('seat')->first()?->seat;

        return $seat?->cabin_class
            ?? $traveller->cabin_class
            ?? CabinClass::Economy;
    }

    private function rowFor(CabinClass $cabin): ?BaggageAllowance
    {
        $this->rows ??= BaggageAllowance::query()->get()->keyBy(
            fn (BaggageAllowance $row) => $row->cabin_class->value,
        );

        return $this->rows->get($cabin->value);
    }
}
