<?php

namespace App\Mail;

use App\Services\HomeCareReportPdf;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class HomeCareReportMail extends Mailable
{
    public function __construct(public array $report) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your LoLo Care report');
    }

    public function content(): Content
    {
        return new Content(
            html: 'emails.home-care-report-html',
            text: 'emails.home-care-report-text',
        );
    }

    public function attachments(): array
    {
        return [
            Attachment::fromData(
                fn () => app(HomeCareReportPdf::class)->render($this->report),
                HomeCareReportPdf::FILENAME,
            )->withMime('application/pdf'),
        ];
    }
}
