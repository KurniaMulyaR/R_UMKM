<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class CommunityNotificationMail extends Mailable
{
    public function __construct(public string $text, public string $url, public string $settingsUrl)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Notifikasi komunitas R Kasir');
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>'.e($this->text).'</p><p><a href="'.e($this->url).'">Buka di komunitas</a></p>'
            .'<p style="color:#666;font-size:12px">Matikan email notifikasi komunitas di <a href="'.e($this->settingsUrl).'">halaman notifikasi</a>.</p>');
    }
}
