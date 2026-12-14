<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class OrderShipped extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your order shipped');
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>Secret body</p>');
    }
}
