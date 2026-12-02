<?php

namespace Tests\Feature;

use App\Enums\FlightStatus;
use App\Enums\PaymentKind;
use App\Enums\Role;
use App\Mail\CheckInCompleteMail;
use App\Mail\ETicketMail;
use App\Models\Flight;
use App\Models\Passenger;
use App\Models\Reservation;
use App\Models\TravelDocument;
use App\Models\User;
use App\Notifications\WelcomeAccount;
use App\Services\BoardingPassService;
use App\Services\Payments\CardDetails;
use App\Services\PaymentService;
use App\Support\Pdf;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * BUG-041 — passenger mail footer (not "airline staff") and boarding-pass PDF under 300 KB.
 */
class Bug041MailFooterAndPdfSizeTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF_FOOTER = 'Sent by ARCS to airline staff. Please do not reply to this email.';

    private const PASSENGER_FOOTER = 'Arcs Air · Sent by ARCS. Please do not reply to this email.';

    public function test_a_passenger_email_does_not_say_to_airline_staff(): void
    {
        $this->seedBookingPrices();
        $flight = Flight::factory()->create(['flight_no' => $this->flightNo('201')]);
        $reservation = Reservation::factory()->for($flight)->create(['pnr' => 'K7M2NP']);
        Passenger::factory()->for($reservation)->create();
        $agent = User::factory()->create(['role' => Role::Reservation]);
        $payment = app(PaymentService::class)->charge(
            new CardDetails('4242 4242 4242 4242', '12/30', '123'),
            1000,
            PaymentKind::Fee,
            $agent,
            reservation: $reservation,
        );

        $html = (new ETicketMail($reservation->fresh(), $payment))->render();

        $this->assertStringContainsString(self::PASSENGER_FOOTER, $html);
        $this->assertStringNotContainsString('to airline staff', $html);
        $this->assertStringContainsString('data-arcs-mail="footer"', $html);
    }

    public function test_a_staff_email_still_says_to_airline_staff(): void
    {
        $user = User::factory()->create(['name' => 'Joe Saliba', 'role' => Role::Gate]);

        $welcome = (string) (new WelcomeAccount('TempPass1'))->toMail($user)->render();
        $reset = (string) (new ResetPassword('token-123'))->toMail($user)->render();

        $this->assertStringContainsString(self::STAFF_FOOTER, $welcome);
        $this->assertStringContainsString(self::STAFF_FOOTER, $reset);
        $this->assertStringNotContainsString(self::PASSENGER_FOOTER, $welcome);
        $this->assertStringNotContainsString(self::PASSENGER_FOOTER, $reset);
    }

    public function test_the_boarding_pass_pdf_is_under_300_kb(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 10:00'));
        $this->actingAsRole(Role::Checkin);
        $flight = $this->flightWithStatus(FlightStatus::CheckinOpen, [
            'flight_no' => $this->flightNo('201'),
            'gate' => 'A3',
        ]);
        $passenger = Passenger::factory()
            ->for(Reservation::factory()->for($flight)->create(['pnr' => 'XQAQS6']))
            ->create();
        TravelDocument::factory()->for($passenger)->create();
        $this->seatPassenger($passenger);
        $this->post(route('checkin.passengers.confirm', $passenger))->assertSessionHas('success');
        $passenger->refresh();

        $pass = $passenger->activeBoardingPass;
        $this->assertNotNull($pass);

        $bytes = Pdf::raw(
            'checkin.pdf.boarding-pass',
            app(BoardingPassService::class)->printData($passenger, $pass),
        );

        $this->assertStringStartsWith('%PDF', $bytes);
        $this->assertLessThan(
            300 * 1024,
            strlen($bytes),
            'Boarding-pass PDF is '.round(strlen($bytes) / 1024, 1).' KB; expected under 300 KB',
        );
    }

    public function test_check_in_complete_mail_uses_the_passenger_footer(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 10:00'));
        $this->actingAsRole(Role::Checkin);
        $flight = $this->flightWithStatus(FlightStatus::CheckinOpen, [
            'flight_no' => $this->flightNo('201'),
            'gate' => 'A3',
        ]);
        $passenger = Passenger::factory()
            ->for(Reservation::factory()->for($flight)->create(['pnr' => 'XQAQS6']))
            ->create();
        TravelDocument::factory()->for($passenger)->create();
        $this->seatPassenger($passenger);
        $this->post(route('checkin.passengers.confirm', $passenger))->assertSessionHas('success');
        $passenger->refresh();

        $html = (new CheckInCompleteMail(
            $passenger,
            $passenger->reservation->segments->first()->direction,
        ))->render();

        $this->assertStringContainsString(self::PASSENGER_FOOTER, $html);
        $this->assertStringNotContainsString('to airline staff', $html);
    }
}
