<?php

namespace App\Http\Resources;

use App\Models\ParkingSetting;
use App\Models\ParkingTransaction;
use App\Services\PrintService;
use App\Services\TicketService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TicketDetailResource extends JsonResource
{
    private const DEFAULT_FOOTER = 'Simpan karcis ini. Karcis hilang dapat dikenakan denda sesuai ketentuan.';

    /**
     * Isi QR hanya dikirim sebagai "qr_payload" (BS7:<token>), tidak pernah
     * sebagai field "qr_token" terpisah.
     */
    public function toArray(Request $request): array
    {
        /** @var ParkingTransaction $ticket */
        $ticket = $this->resource;
        $ticket->loadMissing(['location:id,name,address,phone', 'employee:id,name']);

        return [
            'id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'qr_payload' => app(TicketService::class)->qrPayload($ticket->qr_token),
            'plate_number' => $ticket->plate_number,
            'vehicle_type' => $ticket->vehicle_type,
            'vehicle_type_label' => $ticket->vehicle_type_label,
            'vehicle_note' => $ticket->vehicle_note,
            'entry_at' => $ticket->entry_at?->toIso8601String(),
            'exit_at' => $ticket->exit_at?->toIso8601String(),
            'ticket_status' => $ticket->ticket_status,
            'payment_status' => $ticket->payment_status,
            'employee_name' => $ticket->employee?->name,
            'location' => $ticket->location ? [
                'name' => $ticket->location->name,
                'address' => $ticket->location->address,
                'phone' => $ticket->location->phone,
            ] : null,
            'rate' => [
                'per_hour' => $ticket->rate_per_hour,
                'minimum_fee' => $ticket->minimum_fee,
                'grace_period_minutes' => $ticket->grace_period_minutes,
                'rounding_minutes' => $ticket->rounding_minutes,
            ],
            'footer_note' => (string) ParkingSetting::getValue('receipt_footer_note', self::DEFAULT_FOOTER),
            // Berapa kali karcis ini sudah dicetak (untuk penanda "cetak ulang").
            'print_count' => app(PrintService::class)->count(PrintService::TYPE_TICKET, $ticket),
        ];
    }
}
