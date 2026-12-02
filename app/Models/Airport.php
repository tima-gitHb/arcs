<?php

namespace App\Models;

use App\Services\CountryList;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Once;

/**
 * An airport of the network (B13a). Flights fly between airports; each staff member
 * works at one (users.airport_code, their station). The rows are created by the migration.
 */
class Airport extends Model
{
    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'city',
        'country',
        'timezone',
        'min_connection_minutes',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'min_connection_minutes' => 60,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'min_connection_minutes' => 'integer',
        ];
    }

    /**
     * Where timezoneOf() / countryOf() keep airport maps, on the current request.
     */
    private const MAP_KEY = 'arcs.airport_map';

    protected static function booted(): void
    {
        // A new or changed airport is seen by timezoneOf() / countryOf() straight away.
        static::saved(fn () => request()->attributes->remove(self::MAP_KEY));
        static::deleted(fn () => request()->attributes->remove(self::MAP_KEY));
    }

    /**
     * The IANA time zone of an airport, or UTC for no airport. One query per request,
     * however many times it is asked (pages show many flights). Kept on the request, not
     * in once(): a request always costs the same number of queries, whatever ran before it.
     */
    public static function timezoneOf(?string $code): string
    {
        return self::map()[$code]['timezone'] ?? 'UTC';
    }

    /**
     * ISO-2 country of an airport, or null. Same one-query-per-request map as timezoneOf (BUG-037).
     */
    public static function countryOf(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        return self::map()[$code]['country'] ?? null;
    }

    /**
     * City name of an airport, or null. Same one-query-per-request map as timezoneOf (BUG-037).
     */
    public static function cityOf(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        return self::map()[$code]['city'] ?? null;
    }

    /**
     * Minimum connection minutes at an airport, or 60 when unknown (BUG-037).
     */
    public static function minConnectionMinutesOf(?string $code): int
    {
        if ($code === null || $code === '') {
            return 60;
        }

        return (int) (self::map()[$code]['min_connection_minutes'] ?? 60);
    }

    /**
     * @return array<string, array{timezone: string, country: string, city: string, min_connection_minutes: int}>
     */
    private static function map(): array
    {
        $attributes = request()->attributes;

        if (! $attributes->has(self::MAP_KEY)) {
            $attributes->set(
                self::MAP_KEY,
                static::query()->get(['code', 'timezone', 'country', 'city', 'min_connection_minutes'])
                    ->mapWithKeys(fn (self $airport) => [
                        $airport->code => [
                            'timezone' => $airport->timezone,
                            'country' => $airport->country,
                            'city' => $airport->city,
                            'min_connection_minutes' => (int) $airport->min_connection_minutes,
                        ],
                    ])
                    ->all(),
            );
        }

        return $attributes->get(self::MAP_KEY);
    }

    public function countryName(): string
    {
        return app(CountryList::class)->name($this->country);
    }
}
