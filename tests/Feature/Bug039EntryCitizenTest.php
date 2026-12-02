<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Enums\EntryStatus;
use App\Enums\FlightStatus;
use App\Enums\Role;
use App\Exceptions\InvalidStatusChange;
use App\Models\Airport;
use App\Models\EntryRule;
use App\Models\Flight;
use App\Models\Passenger;
use App\Models\Reservation;
use App\Models\TravelDocument;
use App\Services\EntryRequirementChecker;
use App\Services\StatusService;
use Database\Seeders\EntryRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * BUG-039 — citizens going home (passport or national ID) are never "Visa required";
 * missing dataset pairs stay advisory; check-in window refusals name the closing time.
 */
class Bug039EntryCitizenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-10 10:00'));
        $this->actingAsRole(Role::Checkin);
        $this->seed(EntryRuleSeeder::class);
    }

    public function test_citizens_going_home_with_id_or_passport_are_ok_for_several_countries(): void
    {
        $cases = [
            ['airport' => 'JED', 'type' => DocumentType::IdCard, 'country' => 'SA'],
            ['airport' => 'BEY', 'type' => DocumentType::Passport, 'country' => 'LB'],
            ['airport' => 'CDG', 'type' => DocumentType::Passport, 'country' => 'FR'],
            ['airport' => 'IST', 'type' => DocumentType::IdCard, 'country' => 'TR'],
        ];

        foreach ($cases as $case) {
            $passenger = $this->passengerWithDocument($case['airport'], $case['type'], $case['country']);
            $result = $this->check($passenger);

            $this->assertSame(EntryStatus::Ok, $result->status, $case['airport']);
            $this->assertSame('Citizen: no visa needed', $result->message, $case['airport']);
            $this->assertStringNotContainsString('Visa required', $result->message);
        }
    }

    public function test_every_airport_country_with_a_home_passport_is_never_visa_required(): void
    {
        $byCountry = Airport::query()
            ->orderBy('code')
            ->get()
            ->unique('country');

        $this->assertGreaterThan(5, $byCountry->count());

        foreach ($byCountry as $airport) {
            $passenger = $this->passengerWithDocument($airport->code, DocumentType::Passport, $airport->country);
            $result = $this->check($passenger);

            $this->assertSame(EntryStatus::Ok, $result->status, $airport->code);
            $this->assertSame('Citizen: no visa needed', $result->message, $airport->code);
            $this->assertStringNotContainsString('Visa required', $result->message);
        }
    }

    public function test_lebanese_passport_to_france_still_shows_visa_required(): void
    {
        $passenger = $this->passengerWithDocument('CDG', DocumentType::Passport, 'LB');

        $result = $this->check($passenger);

        $this->assertSame(EntryStatus::Missing, $result->status);
        $this->assertSame('Visa required for France', $result->message);
    }

    public function test_a_pair_missing_from_the_dataset_is_no_rule_found_not_visa_required(): void
    {
        EntryRule::query()->where('passport_country', 'LB')->where('destination_country', 'IT')->delete();

        $passenger = $this->passengerWithDocument('FCO', DocumentType::Passport, 'LB');
        $result = $this->check($passenger);

        $this->assertSame(EntryStatus::Unknown, $result->status);
        $this->assertSame('No rule found: the agent decides', $result->message);
        $this->assertStringNotContainsString('Visa required', $result->message);
    }

    public function test_check_in_after_the_window_closed_names_the_closing_time(): void
    {
        $flight = $this->flightWithStatus(FlightStatus::CheckinOpen);
        $passenger = $this->passengerWithDocument($flight->destination, DocumentType::Passport, 'LB', $flight);
        $this->seatPassenger($passenger);

        $this->travelTo($flight->checkin_closes_at->copy()->addMinutes(10));

        $closesLocal = $flight->atOrigin($flight->checkin_closes_at)->format('H:i');
        $minutes = (int) $flight->checkin_closes_at->diffInMinutes($flight->departure_at);
        $expected = "Check-in closed: it closes {$minutes} min before departure ({$closesLocal})";

        try {
            app(StatusService::class)->checkIn($passenger, auth()->user());
            $this->fail('Expected check-in to be refused.');
        } catch (InvalidStatusChange $e) {
            $this->assertSame($expected, $e->getMessage());
            $this->assertStringContainsString($closesLocal, $e->getMessage());
        }
    }

    private function check(Passenger $passenger)
    {
        return app(EntryRequirementChecker::class)->check($passenger->fresh(['travelDocuments']));
    }

    private function passengerWithDocument(
        string $airport,
        DocumentType $type,
        string $country,
        ?Flight $flight = null,
    ): Passenger {
        $flight ??= $this->flightWithStatus(FlightStatus::CheckinOpen, ['destination' => $airport]);
        $passenger = Passenger::factory()->for(Reservation::factory()->for($flight))->create();
        TravelDocument::factory()->for($passenger)->create([
            'type' => $type,
            'issuing_country' => $country,
            'expiry_date' => '2030-01-01',
        ]);

        return $passenger;
    }
}
