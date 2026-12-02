<?php

namespace App\Support;

/**
 * Rule limits (B14, CR-15). The only place to read these settings; never hard-code the values elsewhere.
 * Values come from the scoped SettingStore (one DB hit per key per request).
 */
final class Limits
{
    public static function childAloneMinAge(): int
    {
        return self::int('child_alone_min_age', 16);
    }

    public static function umnrMinAge(): int
    {
        return self::int('umnr_min_age', 5);
    }

    public static function maxInfantsPerAdult(): int
    {
        return self::int('max_infants_per_adult', 1);
    }

    /**
     * Safety maximum passengers on one booking (not a commercial party-size limit).
     * Cabin free-seat checks enforce real capacity; 10+ passengers are shown as a Group.
     */
    public static function maxPassengersPerBooking(): int
    {
        return self::int('max_passengers_per_booking', 60);
    }

    /** Display-only: bookings with this many passengers (or more) show a Group badge. */
    public static function groupBookingMinPassengers(): int
    {
        return 10;
    }

    public static function maxBagKg(): int
    {
        return self::int('max_bag_kg', 32);
    }

    public static function maxAircraftSeats(): int
    {
        return self::int('max_aircraft_seats', 220);
    }

    public static function minTurnaroundMinutes(): int
    {
        return self::int('min_turnaround_minutes', 45);
    }

    /** Minutes before departure when check-in closes (SR-30 / CR-20). */
    public static function checkInClosesMinutesBefore(): int
    {
        return 45;
    }

    /** Minutes before departure when a Scheduled flight opens check-in automatically (CR-20). */
    public static function checkInOpensMinutesBefore(): int
    {
        return 180;
    }

    public static function maxConnectionHours(): int
    {
        return self::int('max_connection_hours', 24);
    }

    public static function maxPetsInCabin(): int
    {
        return self::int('max_pets_in_cabin', 2);
    }

    public static function maxLegs(): int
    {
        return self::int('max_legs', 6);
    }

    private static function int(string $key, int $default): int
    {
        $value = app(SettingStore::class)->get($key);

        return $value === null || $value === '' ? $default : (int) $value;
    }
}
