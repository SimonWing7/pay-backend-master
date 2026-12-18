<?php

namespace App\Mail;

use App\Models\Merchant;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class XeroReconnectMail extends Mailable
{
    use Queueable;

    public function __construct(public Merchant $merchant) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(config('mail.from.address'), 'Edfundo Pay'),
            subject: 'Action needed: reconnect Xero to Edfundo Pay',
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.xero-reconnect');
    }
}
