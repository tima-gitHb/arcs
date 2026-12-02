<?php

namespace Tests\Feature;

use App\Enums\BagType;
use App\Enums\FlightStatus;
use App\Enums\PassengerStatus;
use App\Enums\Role;
use App\Models\Bag;
use App\Models\Flight;
use App\Models\Passenger;
use App\Models\Reservation;
use App\Models\TravelDocument;
use App\Services\BagTagService;
use App\Services\BoardingPassService;
use App\Services\StatusService;
use App\Support\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * BUG-042 — boarding-pass and bag-tag PDFs embed a real Code 128 barcode (not plain text twice).
 */
class Bug042BarcodePdfTest extends TestCase
{
    use RefreshDatabase;

    private Flight $flight;

    private Passenger $passenger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-10 10:00'));
        $this->actingAsRole(Role::Checkin);
        $this->flight = $this->flightWithStatus(FlightStatus::CheckinOpen, [
            'flight_no' => $this->flightNo('201'),
            'gate' => 'A3',
        ]);

        $this->passenger = Passenger::factory()
            ->for(Reservation::factory()->for($this->flight)->create(['pnr' => 'XQAQS6']))
            ->create(['first_name' => 'Rami', 'last_name' => 'Haddad']);
        TravelDocument::factory()->for($this->passenger)->create();
        $this->seatPassenger($this->passenger);
        $this->post(route('checkin.passengers.confirm', $this->passenger))->assertSessionHas('success');
        $this->passenger->refresh();
    }

    public function test_boarding_pass_pdf_html_embeds_one_barcode_image_and_the_value_once(): void
    {
        $pass = $this->passenger->activeBoardingPass;
        $this->assertNotNull($pass);

        $html = view('checkin.pdf.boarding-pass', app(BoardingPassService::class)->printData($this->passenger, $pass))->render();

        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertSame(1, substr_count($html, $pass->barcode));
        $this->assertStringNotContainsString('<svg', strtolower($html));
    }

    public function test_bag_tag_pdf_html_embeds_one_barcode_image_and_the_tag_once(): void
    {
        $this->post(route('checkin.bags.store', $this->passenger), [
            'weight_kg' => 18,
            'type' => BagType::Standard->value,
        ])->assertSessionHas('success');

        $bag = $this->passenger->bags()->sole();
        $html = view('checkin.pdf.bag-tag', [
            'tags' => collect([app(BagTagService::class)->tagData($bag)]),
        ])->render();

        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringNotContainsString('<svg', strtolower($html));
        // Number once under the barcode (the passenger stub may still show the tag).
        $this->assertSame(1, preg_match_all(
            '/class="barcode">.*?class="num">'.preg_quote($bag->tag_no, '/').'/s',
            $html,
        ));
    }

    public function test_the_encoded_boarding_pass_value_is_accepted_by_the_gate_scan(): void
    {
        $pass = $this->passenger->activeBoardingPass;
        $this->assertNotNull($pass);

        $gate = $this->actingAsRole(Role::Gate);
        app(StatusService::class)->setFlightStatus($this->flight, FlightStatus::Boarding, $gate);

        $this->from(route('gate.flights.show', $this->flight))
            ->post(route('gate.flights.board', $this->flight), ['pnr' => $pass->barcode])
            ->assertRedirect(route('gate.flights.show', $this->flight))
            ->assertSessionHas('success');

        $this->assertSame(PassengerStatus::Boarded, $this->passenger->fresh()->status);
    }

    public function test_boarding_pass_pdf_bytes_are_produced(): void
    {
        $pass = $this->passenger->activeBoardingPass;
        $bytes = Pdf::raw('checkin.pdf.boarding-pass', app(BoardingPassService::class)->printData($this->passenger, $pass));

        $this->assertStringStartsWith('%PDF', $bytes);
        $this->assertGreaterThan(1000, strlen($bytes));
    }
}
