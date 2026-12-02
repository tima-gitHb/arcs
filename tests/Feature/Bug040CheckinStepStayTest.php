<?php

namespace Tests\Feature;

use App\Enums\BagType;
use App\Enums\CabinClass;
use App\Enums\FlightStatus;
use App\Enums\Role;
use App\Enums\SpecialServiceCode;
use App\Models\Flight;
use App\Models\Passenger;
use App\Models\Reservation;
use App\Models\Seat;
use App\Models\TravelDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * BUG-040 — after saving (or refusing) on a check-in step, stay on that step.
 */
class Bug040CheckinStepStayTest extends TestCase
{
    use RefreshDatabase;

    private Flight $flight;

    private Passenger $passenger;

    private Seat $seat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-10 10:00'));
        $this->actingAsRole(Role::Checkin);

        $this->flight = $this->flightWithStatus(FlightStatus::CheckinOpen);
        $this->assertTrue($this->flight->isCheckinWindowOpen());

        $this->passenger = Passenger::factory()
            ->for(Reservation::factory()->for($this->flight))
            ->create();
        TravelDocument::factory()->for($this->passenger)->create();

        $this->seat = Seat::factory()->create([
            'aircraft_id' => $this->flight->aircraft_id,
            'seat_no' => '14C',
            'cabin_class' => CabinClass::Economy,
        ]);
    }

    public function test_adding_a_bag_opens_the_bags_step(): void
    {
        $this->from(route('checkin.passengers.show', $this->passenger))
            ->post(route('checkin.bags.store', $this->passenger), [
                'weight_kg' => 18,
                'type' => BagType::Standard->value,
            ])
            ->assertRedirect(route('checkin.passengers.show', $this->passenger))
            ->assertSessionHas('success')
            ->assertSessionHas('checkin_step', 'bags');

        $this->get(route('checkin.passengers.show', $this->passenger))
            ->assertOk()
            ->assertSee('step: 2', false)
            ->assertSee('Bag ', false);
    }

    public function test_adding_a_service_opens_the_services_step(): void
    {
        $this->seatPassenger($this->passenger);

        $this->from(route('checkin.passengers.show', $this->passenger))
            ->post(route('checkin.services.store', $this->passenger), [
                'code' => SpecialServiceCode::WCHR->value,
            ])
            ->assertRedirect(route('checkin.passengers.show', $this->passenger))
            ->assertSessionHas('success')
            ->assertSessionHas('checkin_step', 'services');

        $this->get(route('checkin.passengers.show', $this->passenger))
            ->assertOk()
            ->assertSee('step: 3', false);
    }

    public function test_a_refused_bag_stays_on_bags_with_the_error(): void
    {
        $this->from(route('checkin.passengers.show', $this->passenger))
            ->post(route('checkin.bags.store', $this->passenger), [
                'weight_kg' => 40,
                'type' => BagType::Standard->value,
            ])
            ->assertRedirect(route('checkin.passengers.show', $this->passenger))
            ->assertSessionHas('error', 'Bag over 32 kg must be repacked')
            ->assertSessionHas('checkin_step', 'bags');

        $this->get(route('checkin.passengers.show', $this->passenger))
            ->assertOk()
            ->assertSee('step: 2', false)
            ->assertSee('Bag over 32 kg must be repacked');
    }

    public function test_saving_a_seat_stays_on_the_seat_step(): void
    {
        $this->from(route('checkin.passengers.show', $this->passenger))
            ->post(route('checkin.seats.assign', $this->passenger), [
                'seat_id' => $this->seat->id,
            ])
            ->assertRedirect(route('checkin.passengers.show', $this->passenger))
            ->assertSessionHas('success')
            ->assertSessionHas('checkin_step', 'seat');

        $this->get(route('checkin.passengers.show', $this->passenger))
            ->assertOk()
            ->assertSee('step: 1', false);
    }
}
