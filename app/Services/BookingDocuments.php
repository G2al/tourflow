<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Setting;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Http\Response;

/**
 * PDF della pratica: documento di stato (preventivo / opzione / conferma),
 * prefattura con istruzioni per il bonifico e voucher per l'hotel.
 */
class BookingDocuments
{
    /** Documento della pratica: preventivo, opzione o conferma, secondo lo stato. */
    public function quote(Booking $booking): Response
    {
        return $this->make('pdf.quote', $booking)->stream(str_replace(' ', '-', $booking->documentTitle())."-{$booking->code}.pdf");
    }

    /**
     * Contenuto binario del preventivo (allegato email).
     */
    public function quoteOutput(Booking $booking): string
    {
        return $this->make('pdf.quote', $booking)->output();
    }

    /** Prefattura con i dati per il bonifico. */
    public function proforma(Booking $booking): Response
    {
        return $this->make('pdf.proforma', $booking)->stream("Prefattura-{$booking->code}.pdf");
    }

    /** Voucher da presentare all'hotel (pratica saldata). */
    public function voucher(Booking $booking): Response
    {
        return $this->make('pdf.voucher', $booking)->stream("Voucher-{$booking->code}.pdf");
    }

    private function make(string $view, Booking $booking): DomPdf
    {
        $booking->loadMissing(['passengers', 'items.rooms.roomType', 'items.flight', 'items.hotel.destination', 'items.package', 'insurances', 'agency']);
        $logo = public_path('images/logo-queen-travel.png');

        return Pdf::loadView($view, [
            'booking' => $booking,
            'company' => Setting::values(),
            'logo' => is_file($logo) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logo)) : null,
        ])
            ->setPaper('a4')
            ->setOption(['isFontSubsettingEnabled' => true, 'isRemoteEnabled' => false]);
    }
}
