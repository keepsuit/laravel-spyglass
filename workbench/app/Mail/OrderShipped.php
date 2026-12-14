<?php

namespace Workbench\App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class OrderShipped extends Mailable
{
    public function __construct(public string $order) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Order {$this->order} shipped");
    }

    public function content(): Content
    {
        return new Content(htmlString: "<p>Order {$this->order} is on its way.</p>");
    }
}
