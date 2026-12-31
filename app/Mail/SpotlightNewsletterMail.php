<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class SpotlightNewsletterMail extends Mailable
{
    public function __construct(public string $title, public string $body, public string $url, public string $settingsUrl)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->title);
    }

    public function content(): Content
    {
        return new Content(htmlString: '<h2>'.e($this->title).'</h2><p style="white-space:pre-line">'.e($this->body).'</p><p><a href="'.e($this->url).'">Lihat di Sorotan UMKM</a></p>'
            .'<p style="color:#666;font-size:12px">Matikan email dari R Kasir di <a href="'.e($this->settingsUrl).'">halaman notifikasi komunitas</a>.</p>');
    }
}
