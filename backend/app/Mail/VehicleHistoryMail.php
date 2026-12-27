<?php

namespace App\Mail;

use App\Models\Vehicle;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class VehicleHistoryMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Vehicle $vehicle,
        public readonly string $pdf,
        public readonly string $filename,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Hoja de vida - '.$this->vehicle->plate.' | VeyraLife Auto',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.vehicle-history',
            with: [
                'vehicle' => $this->vehicle,
                'ownerName' => $this->vehicle->user?->name ?? 'Propietario',
                'appName' => (string) config('app.name', 'VeyraLife'),
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn (): string => $this->pdf, $this->filename)
                ->withMime('application/pdf'),
        ];
    }
}
