<?php

namespace App\Mail;

use App\Filament\Resources\PermitRequestResource;
use App\Models\PermitRequest;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PermitNotificationMail extends Mailable
{
    // Nama $message dihindari: itu variabel yang dipakai Laravel di view email.
    public function __construct(
        public PermitRequest $permit,
        public string $subjectLine,
        public string $messageLine,
        public ?string $note = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "[Izin Kerja] {$this->subjectLine} - {$this->permit->vendor_name}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.permit-notification',
            with: ['url' => PermitRequestResource::getUrl('index')],
        );
    }
}