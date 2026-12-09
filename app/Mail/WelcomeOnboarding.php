<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The one-time "Welcome to BRIX Convert" onboarding email, sent to stores
 * that installed the app (see the welcome:send command).
 */
class WelcomeOnboarding extends Mailable
{
    public const SUBJECT = 'Get Started with BRIX – We’ll Handle the Setup!';

    public const BOOKING_URL = 'https://calendly.com/d/dwc2-mqv-ynv/brix-try-on-product-demo';

    public function envelope(): Envelope
    {
        $support = config('support.address');

        return new Envelope(
            replyTo: $support ? [new Address($support, 'Team BRIX')] : [],
            subject: self::SUBJECT,
        );
    }

    public function content(): Content
    {
        return new Content(text: 'emails.welcome-onboarding', with: ['bookingUrl' => self::BOOKING_URL]);
    }
}
