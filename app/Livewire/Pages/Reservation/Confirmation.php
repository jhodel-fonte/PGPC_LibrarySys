<?php

namespace App\Livewire\Pages\Reservation;

use App\Models\BookReservation;
use App\Queries\ReservationConfirmationQuery;
use App\Services\QrCodeServices;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('livewire.layouts.admin', [
    'title' => 'Reservation Confirmation',
    'subpage' => 'Reservation Slip',
    'activepageRoute' => 'student.reservations',
])]
class Confirmation extends Component
{
    #[Locked]
    public string $reference = '';

    public function mount(): void
    {
        $reference = request()->query('reservation');
        $this->reference = is_string($reference) ? $reference : '';
    }

    #[Computed]
    public function reservation(): ?BookReservation
    {
        return app(ReservationConfirmationQuery::class)->forActor(auth()->user(), $this->reference);
    }

    #[Computed]
    public function qrCodeSvg(): ?string
    {
        $res = $this->reservation;
        if (! $res) {
            return null;
        }

        $codeContent = 'PGPC-RES-'.str_pad($res->id, 5, '0', STR_PAD_LEFT).'-'.($res->student?->school_id_number ?? 'STUDENT');

        try {
            return QrCodeServices::svg($codeContent);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public function render()
    {
        $reservation = $this->reservation;

        if (! $reservation) {
            return view('livewire.pages.reservation.confirmation', [
                'reservation' => null,
                'qrCodeSvg' => null,
            ]);
        }

        return view('livewire.pages.reservation.confirmation', [
            'reservation' => $reservation,
            'qrCodeSvg' => $this->qrCodeSvg,
        ]);
    }
}
