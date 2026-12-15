<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class InboxDigestMail extends Mailable
{
    public function __construct(public string $businessName, public int $unread, public int $overdue, public string $inboxUrl)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Ringkasan kotak masuk '.$this->businessName.': '.$this->unread.' belum dibaca');
    }

    public function content(): Content
    {
        $business = e($this->businessName);
        $overdue = $this->overdue > 0 ? '<p><b>'.$this->overdue.' chat</b> menunggu balasan lebih lama dari batas yang Anda atur.</p>' : '';

        return new Content(htmlString: '<p>Ringkasan kotak masuk <b>'.$business.'</b>:</p><p><b>'.$this->unread.' chat</b> belum dibaca.</p>'.$overdue
            .'<p><a href="'.e($this->inboxUrl).'">Buka kotak masuk</a></p>');
    }
}
