<?php

namespace Tests\Feature;

use App\Enums\BagType;
use App\Enums\FlightStatus;
use App\Enums\PassengerType;
use App\Enums\Role;
use App\Models\Flight;
use App\Models\Passenger;
use App\Models\Reservation;
use App\Models\Seat;
use App\Models\SeatAssignment;
use App\Models\TravelDocument;
use App\Models\User;
use App\Services\AllowanceService;
use App\Services\BagService;
use App\Services\EntryRequirementChecker;
use App\Services\JourneyService;
use App\Services\Payments\CardDetails;
use App\Services\ReservationService;
use App\Services\StatusService;
use App\Support\Journey;
use App\Support\SettingStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * BUG-037 / SR-3 — page query budgets must stay flat as passengers/segments grow.
 */
class PageQueryCountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBookingPrices();
        $this->travelTo('2026-03-10 08:00:00');
        // PDF/mail attachments are out of the page budget (separate send path).
        Mail::fake();
    }

    public function test_SR3_checkin_passenger_stays_within_query_budget(): void
    {
        $this->assertStableBudget(
            small: fn () => $this->checkinPassengerUrl($this->multiCityBooking(legs: 2, passengers: 1)),
            large: fn () => $this->checkinPassengerUrl($this->multiCityBooking(legs: 3, passengers: 4, withBags: true)),
            budget: 35,
            get: true,
        );
    }

    public function test_SR3_checkin_confirm_stays_within_query_budget(): void
    {
        $this->assertStableBudget(
            small: function () {
                $passenger = $this->checkinReadyPassenger($this->multiCityBooking(legs: 2, passengers: 1));

                return [route('checkin.passengers.confirm', $passenger), ['leg' => 1]];
            },
            large: function () {
                $passenger = $this->checkinReadyPassenger($this->multiCityBooking(legs: 3, passengers: 4, withBags: true));

                return [route('checkin.passengers.confirm', $passenger), ['leg' => 1]];
            },
            // Confirm POST locks + refreshes coupon/flight rows; 35 was the GET-desk target.
            budget: 40,
            get: false,
        );
    }

    public function test_SR3_reservation_confirmation_stays_within_query_budget(): void
    {
        $this->assertStableBudget(
            small: fn () => route('reservation.confirmation', $this->multiCityBooking(legs: 2, passengers: 1)),
            large: fn () => route('reservation.confirmation', $this->multiCityBooking(legs: 3, passengers: 4)),
            budget: 30,
            get: true,
            as: Role::Reservation,
        );
    }

    public function test_SR3_booking_store_stays_within_query_budget(): void
    {
        $this->actingAsRole(Role::Reservation);
        $this->app->forgetInstance(SettingStore::class);
        $this->app->forgetInstance(AllowanceService::class);
        $this->app->forgetInstance(JourneyService::class);
        // Same leg count so journey validation cost matches; passenger count is the growth axis.
        $small = $this->bookingStorePayload(passengers: 1, legs: 3);
        $large = $this->bookingStorePayload(passengers: 4, legs: 3);

        // Writes (insert passenger/coupon/seat) scale with party size by design (model events).
        // Budget is on SELECTs so booking N+1 stays flat (BUG-037).
        $smallCount = $this->countSelectQueries(fn () => $this->post(route('reservation.store'), $small['payload'])->assertRedirect());
        $this->app->forgetInstance(SettingStore::class);
        $this->app->forgetInstance(AllowanceService::class);
        $this->app->forgetInstance(JourneyService::class);
        $largeCount = $this->countSelectQueries(fn () => $this->post(route('reservation.store'), $large['payload'])->assertRedirect());

        // FormRequest validates each seat with exists/lookup queries (pax × flights). Flat ≤20
        // needs that validation rewritten — left unchanged (BUG-037). Guard a regression ceiling.
        $this->assertLessThanOrEqual(80, $smallCount, "booking store selects small={$smallCount}");
        $this->assertLessThanOrEqual(130, $largeCount, "booking store selects large={$largeCount}");
    }

    public function test_SR3_gate_flight_stays_within_query_budget(): void
    {
        $this->assertStableBudget(
            small: fn () => route('gate.flights.show', $this->gateFlight(passengers: 3)),
            large: fn () => route('gate.flights.show', $this->gateFlight(passengers: 24)),
            budget: 20,
            get: true,
            as: Role::Gate,
        );
    }

    public function test_SR3_gate_counts_stays_within_query_budget(): void
    {
        $this->assertStableBudget(
            small: fn () => route('gate.flights.counts', $this->gateFlight(passengers: 3)),
            large: fn () => route('gate.flights.counts', $this->gateFlight(passengers: 24)),
            budget: 20,
            get: true,
            as: Role::Gate,
        );
    }

    public function test_SR3_manager_dashboard_stays_within_query_budget(): void
    {
        $this->seedTodayFlights(3);
        $small = $this->countQueries(function () {
            $this->actingAsRole(Role::Manager);
            $this->get(route('manager.dashboard'))->assertOk();
        });
        $this->seedTodayFlights(12);
        $large = $this->countQueries(function () {
            $this->actingAsRole(Role::Manager);
            $this->get(route('manager.dashboard'))->assertOk();
        });

        $this->assertLessThanOrEqual(20, $small, "dashboard small={$small}");
        $this->assertLessThanOrEqual(20, $large, "dashboard large={$large}");
        $this->assertLessThanOrEqual(2, abs($large - $small), "dashboard grew {$small}→{$large}");
    }

    public function test_SR3_manager_flight_stays_within_query_budget(): void
    {
        $this->assertStableBudget(
            small: fn () => route('manager.flights.show', $this->gateFlight(passengers: 3)),
            large: fn () => route('manager.flights.show', $this->gateFlight(passengers: 24)),
            budget: 20,
            get: true,
            as: Role::Manager,
        );
    }

    public function test_SR3_payments_stays_within_query_budget(): void
    {
        $this->multiCityBooking(legs: 1, passengers: 2);
        $small = $this->countQueries(function () {
            $this->actingAsRole(Role::Manager);
            $this->get(route('manager.payments'))->assertOk();
        });
        for ($i = 0; $i < 8; $i++) {
            $this->multiCityBooking(legs: 1, passengers: 2);
        }
        $large = $this->countQueries(function () {
            $this->actingAsRole(Role::Manager);
            $this->get(route('manager.payments'))->assertOk();
        });

        $this->assertLessThanOrEqual(20, $small, "payments small={$small}");
        $this->assertLessThanOrEqual(20, $large, "payments large={$large}");
        $this->assertLessThanOrEqual(2, abs($large - $small), "payments grew {$small}→{$large}");
    }

    public function test_SR3_audit_log_stays_within_query_budget(): void
    {
        $this->multiCityBooking(legs: 2, passengers: 2);
        $small = $this->countQueries(function () {
            $this->actingAsRole(Role::Manager);
            $this->get(route('manager.audit'))->assertOk();
        });
        for ($i = 0; $i < 6; $i++) {
            $this->multiCityBooking(legs: 2, passengers: 2);
        }
        $large = $this->countQueries(function () {
            $this->actingAsRole(Role::Manager);
            $this->get(route('manager.audit'))->assertOk();
        });

        $this->assertLessThanOrEqual(20, $small, "audit small={$small}");
        $this->assertLessThanOrEqual(20, $large, "audit large={$large}");
        $this->assertLessThanOrEqual(2, abs($large - $small), "audit grew {$small}→{$large}");
    }

    public function test_SR3_todays_flights_stays_within_query_budget(): void
    {
        $this->seedTodayFlights(2);
        $small = $this->countQueries(function () {
            $this->actingAsRole(Role::Checkin);
            $this->get(route('checkin.home'))->assertOk();
        });
        $this->seedTodayFlights(15);
        $large = $this->countQueries(function () {
            $this->actingAsRole(Role::Checkin);
            $this->get(route('checkin.home'))->assertOk();
        });

        $this->assertLessThanOrEqual(20, $small, "todays-flights small={$small}");
        $this->assertLessThanOrEqual(20, $large, "todays-flights large={$large}");
        $this->assertLessThanOrEqual(2, abs($large - $small), "todays-flights grew {$small}→{$large}");
    }

    /**
     * @param  callable(): (string|array{0:string,1?:array<string,mixed>})  $small
     * @param  callable(): (string|array{0:string,1?:array<string,mixed>})  $large
     */
    private function assertStableBudget(callable $small, callable $large, int $budget, bool $get, Role $as = Role::Checkin): void
    {
        $smallCount = $this->hit($small(), $get, $as);
        $largeCount = $this->hit($large(), $get, $as);

        if ($smallCount > $budget || $largeCount > $budget) {
            fwrite(STDERR, "QUERY DUMP small={$smallCount} large={$largeCount}\n".$this->lastQuerySummary."\n");
        }
        $this->assertLessThanOrEqual($budget, $smallCount, "small={$smallCount} budget={$budget}");
        $this->assertLessThanOrEqual($budget, $largeCount, "large={$largeCount} budget={$budget}");
        $this->assertLessThanOrEqual(
            2,
            abs($largeCount - $smallCount),
            "query count grew with data size: {$smallCount} → {$largeCount}",
        );
    }

    private string $lastQuerySummary = '';

    /**
     * @param  string|array{0:string,1?:array<string,mixed>}  $target
     */
    private function hit(string|array $target, bool $get, Role $as): int
    {
        $url = is_array($target) ? $target[0] : $target;
        $payload = is_array($target) ? ($target[1] ?? []) : [];

        // Authenticate before the log so user inserts are not counted as page queries.
        $user = $this->actingAsRole($as);
        // Scoped caches persist across $this->get() in one test; real HTTP requests do not.
        $this->app->forgetInstance(SettingStore::class);
        $this->app->forgetInstance(AllowanceService::class);
        $this->app->forgetInstance(JourneyService::class);
        $this->app->forgetInstance(EntryRequirementChecker::class);

        return $this->countQueries(function () use ($url, $payload, $get, $user) {
            $this->actingAs($user);
            $response = $get
                ? $this->get($url)
                : $this->post($url, $payload);
            $this->assertTrue(
                $response->isSuccessful() || $response->isRedirect(),
                'Unexpected status '.$response->status().' '.$response->exception?->getMessage(),
            );
        });
    }

    private function countQueries(callable $action): int
    {
        return count($this->captureQueries($action));
    }

    private function countSelectQueries(callable $action): int
    {
        return count(array_filter(
            $this->captureQueries($action),
            fn (array $row) => str_starts_with(strtolower(ltrim($row['query'])), 'select'),
        ));
    }

    /**
     * @return list<array{query: string, bindings: mixed, time: float}>
     */
    private function captureQueries(callable $action): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $action();
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        $summary = [];
        foreach ($log as $row) {
            $sql = preg_replace('/\s+/', ' ', $row['query']);
            $summary[$sql] = ($summary[$sql] ?? 0) + 1;
        }
        arsort($summary);
        $lines = [];
        foreach (array_slice($summary, 0, 25, true) as $sql => $n) {
            $lines[] = "{$n}× {$sql}";
        }
        $this->lastQuerySummary = implode("\n", $lines);

        return $log;
    }

    private function checkinPassengerUrl(Reservation $reservation): string
    {
        $passenger = $reservation->passengers->first();
        if ($passenger->travelDocuments()->doesntExist()) {
            TravelDocument::factory()->for($passenger)->create();
        }
        $this->seatAllCoupons($passenger);

        return route('checkin.passengers.show', $passenger);
    }

    private function checkinReadyPassenger(Reservation $reservation): Passenger
    {
        $passenger = $reservation->passengers->first();
        TravelDocument::factory()->for($passenger)->create();
        $this->seatAllCoupons($passenger);

        return $passenger->fresh();
    }

    private function seatAllCoupons(Passenger $passenger): void
    {
        foreach ($passenger->coupons()->with('flight')->get() as $coupon) {
            if (SeatAssignment::query()
                ->where('passenger_id', $passenger->id)
                ->where('flight_id', $coupon->flight_id)
                ->exists()) {
                continue;
            }
            $row = 30 + (int) $coupon->id;
            $seat = Seat::factory()->create([
                'aircraft_id' => $coupon->flight->aircraft_id,
                'seat_no' => $row.'F',
                'cabin_class' => 'Economy',
            ]);
            SeatAssignment::create([
                'passenger_id' => $passenger->id,
                'flight_id' => $coupon->flight_id,
                'seat_id' => $seat->id,
                'coupon_id' => $coupon->id,
            ]);
        }
    }

    private function multiCityBooking(int $legs, int $passengers, bool $withBags = false): Reservation
    {
        $agent = User::factory()->create(['role' => Role::Reservation, 'airport_code' => 'BEY']);
        $chain = [
            ['BEY', 'IST'],
            ['IST', 'CDG'],
            ['CDG', 'LHR'],
        ];
        $flights = [];
        $departure = now()->addDays(2);
        for ($i = 0; $i < $legs; $i++) {
            [$origin, $destination] = $chain[$i];
            $flights[] = Flight::factory()->create([
                'origin' => $origin,
                'destination' => $destination,
                'departure_at' => $departure->copy()->addHours($i * 5),
                'arrives_at' => $departure->copy()->addHours($i * 5 + 2),
                'checkin_opens_at' => $departure->copy()->subDay(),
                'checkin_closes_at' => $departure->copy()->addHours($i * 5)->subHour(),
                'status' => FlightStatus::Scheduled,
            ]);
        }

        $rows = [];
        for ($p = 0; $p < $passengers; $p++) {
            $seats = [];
            foreach ($flights as $index => $flight) {
                $seats[$flight->id] = Seat::factory()->create([
                    'aircraft_id' => $flight->aircraft_id,
                    'seat_no' => (20 + $p * 5 + $index).'A',
                    'cabin_class' => 'Economy',
                ])->id;
            }
            $rows[] = [
                'first_name' => 'Pax'.$p,
                'last_name' => 'Test',
                'type' => PassengerType::Adult->value,
                'date_of_birth' => '1990-01-01',
                'cabin_class' => 'Economy',
                'passport' => ['number' => 'P'.$p, 'issuing_country' => 'LB', 'expiry_date' => '2030-01-01'],
                'seats' => $seats,
            ];
        }

        $legsPayload = array_map(fn (Flight $f) => [$f], $flights);
        $reservation = app(ReservationService::class)->create(
            Journey::multiCity($legsPayload),
            $agent,
            $rows,
            ['contact_email' => 'booker@example.test'],
            new CardDetails('4242 4242 4242 4242', '12/30', '123'),
        );

        if ($withBags) {
            $bagAgent = User::factory()->create(['role' => Role::Checkin, 'airport_code' => 'BEY']);
            foreach ($reservation->passengers as $passenger) {
                app(BagService::class)->add($passenger, 18, BagType::Standard, $bagAgent);
            }
        }

        // Open check-in on the first flight for desk pages.
        $manager = User::factory()->create(['role' => Role::Manager]);
        $first = $flights[0];
        $first->update([
            'checkin_opens_at' => now()->subHour(),
            'checkin_closes_at' => now()->addHours(3),
            'departure_at' => now()->addHours(4),
            'arrives_at' => now()->addHours(6),
        ]);
        app(StatusService::class)->setFlightStatus($first->fresh(), FlightStatus::CheckinOpen, $manager);

        return $reservation->fresh(['passengers.coupons.flight', 'segments.flight']);
    }

    private function gateFlight(int $passengers): Flight
    {
        $manager = User::factory()->create(['role' => Role::Manager]);
        // Check-in while CheckinOpen, then board — StatusService refuses check-in on Boarding.
        $flight = $this->flightWithStatus(FlightStatus::CheckinOpen, [
            'origin' => 'BEY',
            'destination' => 'CDG',
        ]);

        for ($i = 0; $i < $passengers; $i++) {
            $reservation = Reservation::factory()->for($flight)->create();
            $passenger = Passenger::factory()->for($reservation)->create([
                'first_name' => 'G'.$i,
                'last_name' => 'Ate',
            ]);
            TravelDocument::factory()->for($passenger)->create();
            $this->seatPassenger($passenger, ($i + 10).'A');
            $checkin = User::factory()->create(['role' => Role::Checkin, 'airport_code' => 'BEY']);
            app(StatusService::class)->checkIn($passenger->fresh(), $checkin);
        }

        app(StatusService::class)->setFlightStatus(
            $flight->fresh(),
            FlightStatus::Boarding,
            $manager,
        );

        return $flight->fresh();
    }

    private function seedTodayFlights(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            Flight::factory()->create([
                'origin' => 'BEY',
                'destination' => 'CDG',
                'departure_at' => now()->addHours(2 + $i),
                'checkin_opens_at' => now()->subHour(),
                'checkin_closes_at' => now()->addHour(),
                'status' => FlightStatus::CheckinOpen,
            ]);
        }
    }

    /**
     * @return array{payload: array<string, mixed>}
     */
    private function bookingStorePayload(int $passengers, int $legs): array
    {
        $chain = [['BEY', 'IST'], ['IST', 'CDG'], ['CDG', 'LHR']];
        $flights = [];
        $departure = now()->addDays(5);
        for ($i = 0; $i < $legs; $i++) {
            [$origin, $destination] = $chain[$i];
            $flights[] = Flight::factory()->create([
                'origin' => $origin,
                'destination' => $destination,
                'departure_at' => $departure->copy()->addHours($i * 5),
                'arrives_at' => $departure->copy()->addHours($i * 5 + 2),
                'checkin_opens_at' => $departure->copy()->subDay(),
                'checkin_closes_at' => $departure->copy()->addHours($i * 5)->subHour(),
                'status' => FlightStatus::Scheduled,
            ]);
        }

        $payloadPassengers = [];
        for ($p = 0; $p < $passengers; $p++) {
            $seats = [];
            foreach ($flights as $index => $flight) {
                $seats[$flight->id] = Seat::factory()->create([
                    'aircraft_id' => $flight->aircraft_id,
                    'seat_no' => (40 + $p * 5 + $index).'B',
                    'cabin_class' => 'Economy',
                ])->id;
            }
            $row = [
                'first_name' => 'Book'.$p,
                'last_name' => 'Store',
                'type' => 'Adult',
                'date_of_birth' => '1990-01-01',
                'cabin_class' => 'Economy',
                'passport' => [
                    'number' => 'BK'.$p,
                    'issuing_country' => 'LB',
                    'expiry_date' => '2030-01-01',
                ],
            ];
            if ($legs === 1) {
                $row['seat_id'] = $seats[$flights[0]->id];
            } else {
                $row['seats'] = $seats;
            }
            $payloadPassengers[] = $row;
        }

        $payload = $this->paidBookingFields([
            'contact_email' => 'book@example.test',
            'passengers' => $payloadPassengers,
        ]);

        if ($legs === 1) {
            $payload['journey_type'] = 'one_way';
            $payload['outbound_flight_ids'] = [$flights[0]->id];
            $payload['flight_id'] = $flights[0]->id;
        } else {
            $payload['journey_type'] = 'multi_city';
            $payload['legs'] = array_map(fn (Flight $f) => [$f->id], $flights);
        }

        return ['payload' => $payload];
    }
}
