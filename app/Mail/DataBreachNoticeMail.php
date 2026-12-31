<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class DataBreachNoticeMail extends Mailable
{
    public function __construct(public string $title, public string $description)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Pemberitahuan insiden data R Kasir: '.$this->title);
    }

    public function content(): Content
    {
        return new Content(htmlString: '<h2>'.e($this->title).'</h2><p style="white-space:pre-line">'.e($this->description).'</p><p>Hubungi tim R Tech lewat menu Bantuan bila Anda butuh penjelasan lebih lanjut.</p>');
    }
}
