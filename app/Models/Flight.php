<?php

namespace App\Models;

use App\Enums\FlightStatus;
use App\Models\Concerns\StoresTimesInUtc;
use App\Services\FlightScheduleService;
use App\Support\Limits;
use App\Support\LocalTime;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Flight extends Model
{
    use HasFactory, StoresTimesInUtc;

    protected static function booted(): void
    {
        // Validation #28: cannot move onto a smaller cabin than seats already sold.
        static::updating(function (Flight $flight) {
            if (! $flight->isDirty('aircraft_id')) {
                return;
            }

            $aircraft = Aircraft::query()->find($flight->aircraft_id);
            if ($aircraft === null) {
                return;
            }

            app(FlightScheduleService::class)->assertAircraftFitsSold($flight, $aircraft);
        });
    }

    /**
     * 'status' and 'boarding_closed_at' are deliberately not fillable:
     * they only change through StatusService.
     *
     * @var list<string>
     */
    protected $fillable = [
        'flight_no',
        'origin',
        'destination',
        'aircraft_id',
        'flight_schedule_id',
        'departure_at',
        'arrives_at',
        'gate',
        'checkin_opens_at',
        'checkin_closes_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => FlightStatus::class,
            'departure_at' => 'datetime',
            'arrives_at' => 'datetime',
            'checkin_opens_at' => 'datetime',
            'checkin_closes_at' => 'datetime',
            'boarding_closed_at' => 'datetime',
        ];
    }

    public function aircraft(): BelongsTo
    {
        return $this->belongsTo(Aircraft::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(FlightSchedule::class, 'flight_schedule_id');
    }

    public function originAirport(): BelongsTo
    {
        return $this->belongsTo(Airport::class, 'origin', 'code');
    }

    public function destinationAirport(): BelongsTo
    {
        return $this->belongsTo(Airport::class, 'destination', 'code');
    }

    /**
     * Flights leaving this airport (B13a). Check-in and gate staff only work their station's
     * departures; the Manager's station filter (M17) builds on this.
     */
    public function scopeDepartingFrom(Builder $query, string $airportCode): void
    {
        $query->where('flights.origin', $airportCode);
    }

    /**
     * Flights on the staff board for "today" (SR-41 / BUG-013): depart on the calendar day at the
     * user's station, or have a check-in window open right now, or are Boarding — even when the
     * departure is after local midnight. Add departingFrom() for the station's own flights.
     */
    public function scopeDepartingToday(Builder $query, User $user): void
    {
        [$dayStart, $dayEnd] = $user->stationDay();

        $query->where(function (Builder $board) use ($dayStart, $dayEnd) {
            $board->whereBetween('flights.departure_at', [$dayStart, $dayEnd])
                ->orWhere(function (Builder $window) {
                    $window->where('flights.checkin_opens_at', '<=', now())
                        ->where('flights.checkin_closes_at', '>=', now());
                })
                ->orWhere('flights.status', FlightStatus::Boarding);
        });
    }

    /**
     * Departure in the origin airport's local time, for display (B13a). Comparisons use departure_at (UTC).
     */
    public function departureLocal(): Carbon
    {
        return LocalTime::at($this->departure_at, $this->origin);
    }

    /**
     * The calendar date of departure at the origin airport, as a date (midnight UTC, like the
     * 'date' casts), to compare with document expiry dates (SR-23). Not the UTC date: a 01:00
     * Beirut departure is still the day before in UTC.
     */
    public function departureDate(): Carbon
    {
        return Carbon::parse($this->departureLocal()->toDateString(), 'UTC');
    }

    /**
     * Arrival in the destination airport's local time, for display (B13b); null when not set.
     */
    public function arrivalLocal(): ?Carbon
    {
        return LocalTime::at($this->arrives_at, $this->destination);
    }

    /**
     * Any time of this flight (check-in window, boarding) in the origin airport's local time, for display.
     */
    public function atOrigin(?DateTimeInterface $time): ?Carbon
    {
        return LocalTime::at($time, $this->origin);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function seatAssignments(): HasMany
    {
        return $this->hasMany(SeatAssignment::class);
    }

    /**
     * Everyone with a coupon on this flight (B13b): the passengers of its reservations and those
     * connecting onto it from another flight.
     */
    public function passengers(): BelongsToMany
    {
        return $this->belongsToMany(Passenger::class, 'coupons');
    }

    public function coupons(): HasMany
    {
        return $this->hasMany(Coupon::class);
    }

    /**
     * Is now() inside the stored check-in window (both ends included)? Time only.
     * Prefer isCheckInOpen() for whether agents may check passengers in (CR-20).
     */
    public function isCheckinWindowOpen(): bool
    {
        return now()->between($this->checkin_opens_at, $this->checkin_closes_at);
    }

    /**
     * Instant when check-in closes: 45 min before departure (SR-30 / CR-20).
     */
    public function checkInClosesAt(): Carbon
    {
        return $this->departure_at->copy()->subMinutes(Limits::checkInClosesMinutesBefore());
    }

    /**
     * Instant when a Scheduled flight opens check-in automatically: 3 h before departure (CR-20).
     */
    public function checkInAutoOpensAt(): Carbon
    {
        return $this->departure_at->copy()->subMinutes(Limits::checkInOpensMinutesBefore());
    }

    /**
     * Check-in is open now (CR-20): more than 45 min to departure, and either the Manager
     * set Check-in open, or the flight is still Scheduled and within 3 h of departure.
     * Closed / Cancelled / Delayed / Boarding / Departed are never open.
     */
    public function isCheckInOpen(): bool
    {
        if (! $this->departure_at->gt(now()->addMinutes(Limits::checkInClosesMinutesBefore()))) {
            return false;
        }

        return match ($this->status) {
            FlightStatus::CheckinOpen => true,
            FlightStatus::Scheduled => $this->departure_at->lte(now()->addMinutes(Limits::checkInOpensMinutesBefore())),
            default => false,
        };
    }

    /**
     * Status shown to staff (CR-20): a Scheduled flight that is auto-open looks like Check-in open.
     * The stored status is unchanged.
     */
    public function displayedStatus(): FlightStatus
    {
        if ($this->status === FlightStatus::Scheduled && $this->isCheckInOpen()) {
            return FlightStatus::CheckinOpen;
        }

        return $this->status;
    }

    /**
     * Why check-in is refused right now (CR-20).
     */
    public function checkInNotOpenMessage(): string
    {
        if (in_array($this->status, [
            FlightStatus::Cancelled,
            FlightStatus::Closed,
            FlightStatus::Delayed,
            FlightStatus::Boarding,
            FlightStatus::Departed,
        ], true)) {
            return "Check-in not open: {$this->flight_no} is {$this->status->label()}";
        }

        if (! $this->departure_at->gt(now()->addMinutes(Limits::checkInClosesMinutesBefore()))) {
            $closedLocal = $this->atOrigin($this->checkInClosesAt())?->format('H:i')
                ?? $this->checkInClosesAt()->format('H:i');
            $minutes = Limits::checkInClosesMinutesBefore();

            return "Check-in closed: it closed at {$closedLocal} ({$minutes} min before departure)";
        }

        $opensLocal = $this->atOrigin($this->checkInAutoOpensAt())?->format('H:i')
            ?? $this->checkInAutoOpensAt()->format('H:i');

        return "Check-in not open yet: it opens automatically at {$opensLocal}";
    }

    /**
     * Has boarding been closed (SR-12)? After this, seats can no longer change (SR-20).
     */
    public function isBoardingClosed(): bool
    {
        return in_array($this->status, [FlightStatus::Closed, FlightStatus::Departed], true);
    }

    /**
     * Can a passenger still be checked in late at the gate (SR-29)? Normal check-in is over
     * (flight Boarding, or the window has passed) and boarding is not closed.
     */
    public function isLateCheckInOpen(): bool
    {
        if ($this->isBoardingClosed() || $this->status === FlightStatus::Cancelled) {
            return false;
        }

        return $this->status === FlightStatus::Boarding || now()->gt($this->checkin_closes_at);
    }
}
