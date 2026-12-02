{{-- The ARCS email layout, plain-text part (B13c). Same header and footer as html/message.blade.php. --}}
@props(['arcsMailAudience' => 'staff'])
<x-mail::layout>
    {{-- Header --}}
    <x-slot:header>
        ARCS · Airline Reservation & Check-in System
    </x-slot:header>

    {{-- Body --}}
    {{ $slot }}

    {{-- Subcopy --}}
    @isset($subcopy)
        <x-slot:subcopy>
            <x-mail::subcopy>
                {{ $subcopy }}
            </x-mail::subcopy>
        </x-slot:subcopy>
    @endisset

    {{-- Footer --}}
    <x-slot:footer>
@if ($arcsMailAudience === 'passenger')
{{ config('arcs.airline.name') }} · Sent by ARCS. Please do not reply to this email.
@else
Sent by ARCS to airline staff. Please do not reply to this email.
@endif
    </x-slot:footer>
</x-mail::layout>
