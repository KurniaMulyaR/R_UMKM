<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class AiSummaryMail extends Mailable
{
    public function __construct(public string $businessName, public string $title, public string $period, public string $body, public string $url)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->title.' '.$this->businessName.': '.$this->period);
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>'.e($this->title).' <b>'.e($this->businessName).'</b>, '.e($this->period).':</p><p>'.nl2br(e($this->body)).'</p>'
            .'<p><a href="'.e($this->url).'">Lihat rincian dan sumber angka</a></p>');
    }
}
