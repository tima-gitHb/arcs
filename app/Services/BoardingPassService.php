<?php

namespace App\Services;

use App\Enums\PassengerStatus;
use App\Enums\SegmentDirection;
use App\Exceptions\BoardingPassNotAllowed;
use App\Exceptions\EntryReasonRequired;
use App\Exceptions\ExcessBaggageUnpaid;
use App\Mail\CheckInCompleteMail;
use App\Models\AuditEntry;
use App\Models\BoardingPass;
use App\Models\Flight;
use App\Models\Passenger;
use App\Models\User;
use App\Support\Barcode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Completing check-in and boarding passes (C5 / C10: SR-8, SR-21, SR-32, SR-42, SR-59).
 * Status still changes only in StatusService.
 */
class BoardingPassService
{
    /**
     * Boarding starts this many minutes before departure (shown on the pass).
     */
    public const BOARDING_MINUTES_BEFORE_DEPARTURE = 40;

    public function __construct(
        private StatusService $statuses,
        private EntryRequirementChecker $entryCheck,
        private BagService $bags,
        private JourneyService $journeys,
    ) {}

    /**
     * "Confirm check-in": StatusService::checkIn() checks every rule, then a pass is issued for every
     * flight of the leg (SR-66 / C23). One transaction: no check-in without passes, no pass without a
     * check-in. Returns the first flight's pass. Direction/leg: null = the leg at the agent's station.
     */
    public function completeCheckIn(Passenger $passenger, User $by, ?string $entryReason = null, ?SegmentDirection $direction = null, ?int $leg = null): BoardingPass
    {
        $passenger->loadMissing([
            'reservation.segments.flight',
            'reservation.flight',
            'coupons.segment',
            'coupons.flight',
        ]);
        $leg ??= $this->journeys->legFor($passenger, $by, $direction);
        $direction ??= $this->journeys->segmentsOfLeg($passenger->reservation, $leg)->first()?->direction
            ?? $this->journeys->directionFor($passenger, $by);

        $pass = DB::transaction(function () use ($passenger, $by, $entryReason, $direction, $leg) {
            $this->statuses->checkIn($passenger, $by, $direction, $leg);
            $this->assertExcessPaid($passenger, $direction, $leg);
            $this->acknowledgeEntryCheck($passenger, $by, $entryReason, $direction, $leg);

            return $this->issueLeg($passenger, $by, $leg);
        });

        // After a successful check-in only (not reprints). Failure must not undo the check-in (SR-79).
        $passenger->loadMissing([
            'reservation.segments.flight',
            'reservation.flight',
            'coupons.segment',
            'coupons.flight',
            'accompanyingAdult',
        ]);
        $this->sendCheckInEmail($passenger, $direction, $by, $leg);

        return $pass;
    }

    /**
     * Resend the check-in complete mail (Done step). Same address order and failure handling as
     * the first send; writes a checkin_email_resent audit when an address exists.
     *
     * @return string|null Address used, or null when there is no email to send to.
     */
    public function resendCheckInEmail(Passenger $passenger, User $by, ?SegmentDirection $direction = null, ?int $leg = null): ?string
    {
        $leg ??= $this->journeys->legFor($passenger, $by, $direction);
        $direction ??= $this->journeys->segmentsOfLeg($passenger->reservation, $leg)->first()?->direction
            ?? $this->journeys->directionFor($passenger, $by);

        $email = app(PassengerService::class)->noticeEmail($passenger);
        if ($email === null) {
            return null;
        }

        AuditEntry::create([
            'passenger_id' => $passenger->id,
            'field' => 'checkin_email_resent',
            'old_value' => null,
            'new_value' => mb_substr($email, 0, 255),
            'user_id' => $by->id,
            'changed_at' => now(),
        ]);

        $this->sendCheckInEmail($passenger, $direction, $by, $leg);

        return $email;
    }

    /**
     * Email boarding-pass and bag-tag PDFs to the passenger email, else the reservation contact.
     * No address → skip. Send failure → log + audit_log, check-in already committed.
     */
    private function sendCheckInEmail(Passenger $passenger, SegmentDirection $direction, User $by, ?int $leg = null): void
    {
        $passenger->loadMissing('reservation');
        // passengers.email first, then reservations.contact_email (CR-12).
        $email = app(PassengerService::class)->noticeEmail($passenger);

        if ($email === null) {
            return;
        }

        try {
            Mail::to($email)->send(new CheckInCompleteMail($passenger, $direction, $leg));
        } catch (Throwable $e) {
            Log::error('Check-in email could not be sent.', [
                'passenger_id' => $passenger->id,
                'pnr' => $passenger->reservation->pnr,
                'exception' => $e->getMessage(),
            ]);

            AuditEntry::create([
                'passenger_id' => $passenger->id,
                'field' => 'checkin_email_failed',
                'old_value' => null,
                'new_value' => mb_substr($e->getMessage(), 0, 255),
                'user_id' => $by->id,
                'changed_at' => now(),
            ]);
        }
    }

    /**
     * Same for a late check-in at the gate, approved by a Manager (SR-29).
     */
    public function completeLateCheckIn(Passenger $passenger, User $gateUser, User $manager, string $reason, ?string $entryReason = null, ?SegmentDirection $direction = null, ?int $leg = null): BoardingPass
    {
        return DB::transaction(function () use ($passenger, $gateUser, $manager, $reason, $entryReason, $direction, $leg) {
            $leg ??= $this->journeys->legFor($passenger, $gateUser, $direction);
            $direction ??= $this->journeys->segmentsOfLeg($passenger->reservation, $leg)->first()?->direction
                ?? $this->journeys->directionFor($passenger, $gateUser);

            $this->statuses->lateCheckIn($passenger, $gateUser, $manager, $reason, $direction, $leg);
            $this->assertExcessPaid($passenger, $direction, $leg);
            $this->acknowledgeEntryCheck($passenger, $gateUser, $entryReason, $direction, $leg);

            return $this->issueLeg($passenger, $gateUser, $leg);
        });
    }

    /**
     * The active passes of one direction, one per flight, in journey order.
     *
     * @return Collection<int, BoardingPass>
     */
    public function passesFor(Passenger $passenger, SegmentDirection $direction, ?int $leg = null): Collection
    {
        $couponIds = $leg !== null
            ? $this->journeys->couponsOfLeg($passenger, $leg)->modelKeys()
            : $this->journeys->couponsOf($passenger, $direction)->modelKeys();

        return BoardingPass::query()
            ->whereIn('coupon_id', $couponIds)
            ->whereNull('voided_at')
            ->orderBy('coupon_id')
            ->get();
    }

    /**
     * A pass for every coupon of the leg; returns the first flight's.
     */
    private function issueLeg(Passenger $passenger, User $by, int $leg): BoardingPass
    {
        $passenger->newQuery()->lockForUpdate()->findOrFail($passenger->id);
        $existing = BoardingPass::query()
            ->where('passenger_id', $passenger->id)
            ->count();

        $first = null;
        foreach ($this->journeys->couponsOfLeg($passenger, $leg) as $coupon) {
            if ($coupon->status !== PassengerStatus::CheckedIn) {
                throw new BoardingPassNotAllowed('A boarding pass is only issued to a checked-in passenger.');
            }

            $coupon->boardingPasses()->whereNull('voided_at')->update(['voided_at' => now()]);

            $existing++;
            $pass = $passenger->boardingPasses()->create([
                'coupon_id' => $coupon->id,
                'barcode' => $passenger->reservation->pnr.'-'.$passenger->id.'-'.$existing,
                'issued_at' => now(),
            ]);

            AuditEntry::create([
                'passenger_id' => $passenger->id,
                'field' => 'boarding_pass_issued',
                'old_value' => null,
                'new_value' => $pass->barcode,
                'user_id' => $by->id,
                'changed_at' => now(),
            ]);

            $first ??= $pass;
        }

        return $first;
    }

    /**
     * Pooled excess must be fully paid before the pass is issued (SR-59 / SR-60).
     * Due is quote − succeeded ExcessBaggage payments (C11). Missing fees still block.
     * Runs after status rules.
     */
    private function assertExcessPaid(Passenger $passenger, SegmentDirection $direction, ?int $leg = null): void
    {
        $passenger->loadMissing([
            'reservation.segments.flight',
            'coupons.segment',
            'coupons.flight',
            'bags',
            'seatAssignment.seat',
        ]);
        $excess = $this->bags->excess($passenger, $direction, $leg);

        if (! $excess->hasExcess()) {
            return;
        }

        if (! $excess->priceIsSet() || $this->bags->excessDueCents($passenger, $direction, $leg) > 0) {
            throw new ExcessBaggageUnpaid;
        }
    }

    /**
     * The entry check is advisory (SR-49): it never refuses a check-in, but on a missing or
     * refused result the agent must write a reason, kept in audit_log (field entry_override).
     * Runs after the status rules, so their refusals keep their order and messages; the
     * exception rolls the check-in back.
     */
    private function acknowledgeEntryCheck(Passenger $passenger, User $by, ?string $reason, SegmentDirection $direction, ?int $leg = null): void
    {
        $passenger->loadMissing([
            'reservation.segments.flight',
            'coupons.segment',
            'coupons.flight',
            'travelDocuments',
        ]);
        $result = $this->entryCheck->check($passenger, $direction, $leg);

        if (! $result->needsAcknowledgement()) {
            return;
        }

        if (trim((string) $reason) === '') {
            throw new EntryReasonRequired;
        }

        AuditEntry::create([
            'passenger_id' => $passenger->id,
            'field' => 'entry_override',
            'old_value' => $result->message,
            'new_value' => trim($reason),
            'user_id' => $by->id,
            'changed_at' => now(),
        ]);
    }

    /**
     * Issue a pass; any active pass is voided first, so a passenger has one active pass (SR-32).
     * Used for the first pass and for reprints.
     */
    public function issue(Passenger $passenger, User $by, ?Flight $flight = null): BoardingPass
    {
        return DB::transaction(function () use ($passenger, $by, $flight) {
            $passenger = Passenger::query()
                ->with(['reservation', 'coupons', 'boardingPasses'])
                ->lockForUpdate()
                ->findOrFail($passenger->id);
            // One pass per flight (B13b): the coupon of $flight, else the reservation's first flight.
            $flightId = $flight?->id ?? $passenger->reservation->flight_id;
            $coupon = $passenger->coupons->firstWhere('flight_id', $flightId);

            if ($coupon?->status !== PassengerStatus::CheckedIn) {
                throw new BoardingPassNotAllowed('A boarding pass is only issued to a checked-in passenger.');
            }

            $coupon->boardingPasses()->whereNull('voided_at')->update(['voided_at' => now()]);

            // PNR first (SR-21), then passenger and pass number, so every pass is unique.
            $number = $passenger->boardingPasses->count() + 1;
            $pass = $passenger->boardingPasses()->create([
                'coupon_id' => $coupon->id,
                'barcode' => $passenger->reservation->pnr.'-'.$passenger->id.'-'.$number,
                'issued_at' => now(),
            ]);

            AuditEntry::create([
                'passenger_id' => $passenger->id,
                'field' => 'boarding_pass_issued',
                'old_value' => null,
                'new_value' => $pass->barcode,
                'user_id' => $by->id,
                'changed_at' => now(),
            ]);

            return $pass;
        });
    }

    /**
     * Everything the printable pass page needs (checkin/boarding-pass.blade.php).
     * Shared by the check-in and gate routes, so both show the same pass.
     *
     * @return array<string, mixed>
     */
    public function printData(Passenger $passenger, BoardingPass $pass): array
    {
        // The pass's own flight and seat (one pass per flight since B13b).
        $pass->loadMissing('coupon.flight');
        $passenger->load([
            'reservation.flight',
            'accompanyingAdult',
            'seatAssignment' => fn ($query) => $query->where('coupon_id', $pass->coupon_id),
            'seatAssignment.seat',
        ]);
        $flight = $pass->coupon?->flight ?? $passenger->reservation->flight;

        return [
            'passenger' => $passenger,
            'pass' => $pass,
            'flight' => $flight,
            'boardingTime' => $this->boardingTime($flight),
            'barcodeSvg' => $this->barcodeSvg($pass),
            // PNG for the PDF view: dompdf does not draw Picqer SVG bars (BUG-042).
            'barcodePng' => $this->barcodePng($pass),
        ];
    }

    public function boardingTime(Flight $flight): Carbon
    {
        return $flight->departure_at->copy()->subMinutes(self::BOARDING_MINUTES_BEFORE_DEPARTURE);
    }

    /**
     * The pass's barcode as an SVG image: Code 128 of the barcode value (PNR-passenger-number).
     */
    public function barcodeSvg(BoardingPass $pass): string
    {
        return Barcode::svg($pass->barcode, 320, 60);
    }

    /**
     * Code 128 PNG data URI for the boarding-pass PDF (~8 cm wide).
     */
    public function barcodePng(BoardingPass $pass): string
    {
        return Barcode::pngDataUri($pass->barcode, 302, 60);
    }
}
