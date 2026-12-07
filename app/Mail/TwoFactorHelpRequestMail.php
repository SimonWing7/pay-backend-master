<?php

namespace App\Mail;

use App\Models\Merchant;
use App\Models\MerchantUser;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** To Edfundo: someone can't get their sign-in code. */
class TwoFactorHelpRequestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Merchant $merchant,
        public Merchant|MerchantUser $person,
        public ?string $phone = null,
        public ?string $note = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(config('mail.from.address'), 'Edfundo Pay'),
            replyTo: [new Address($this->person->email, $this->person->name)],
            subject: '2FA help needed: ' . ($this->merchant->merchant_trading_name ?: $this->merchant->name),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.two-factor-help');
    }
}
