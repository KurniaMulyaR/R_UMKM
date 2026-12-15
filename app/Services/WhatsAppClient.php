<?php

namespace App\Services;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Minimal WhatsApp Cloud API (Meta Graph) client: free-form text and approved templates.
 */
class WhatsAppClient
{
    public function __construct(
        private readonly string $phoneNumberId,
        private readonly string $accessToken,
        private readonly string $baseUrl = 'https://graph.facebook.com/v21.0',
    ) {
    }

    /** Send a free-form text message (only allowed inside the 24-hour customer service window). */
    public function sendText(string $to, string $body): string
    {
        return $this->send(['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'text', 'text' => ['preview_url' => true, 'body' => $body]]);
    }

    /**
     * Send an approved template message (allowed outside the 24-hour window).
     *
     * @param  array<int, string>  $bodyParameters
     */
    public function sendTemplate(string $to, string $name, string $language, array $bodyParameters = []): string
    {
        $template = ['name' => $name, 'language' => ['code' => $language]];
        if ($bodyParameters !== []) {
            $template['components'] = [[
                'type' => 'body',
                'parameters' => array_map(fn (string $value) => ['type' => 'text', 'text' => $value], array_values($bodyParameters)),
            ]];
        }

        return $this->send(['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => $template]);
    }

    /** Upload a file to WhatsApp and return its media id. */
    public function uploadMedia(string $contents, string $mime, string $filename): string
    {
        try {
            $response = Http::withToken($this->accessToken)->acceptJson()->timeout(30)->attach('file', $contents, $filename, ['Content-Type' => $mime])
                ->post($this->baseUrl.'/'.$this->phoneNumberId.'/media', ['messaging_product' => 'whatsapp', 'type' => $mime])->throw()->json();
        } catch (RequestException $exception) {
            throw new RuntimeException('WhatsApp menolak berkas: '.($exception->response->json('error.message') ?? $exception->response->status()), previous: $exception);
        }
        if (empty($response['id'])) {
            throw new RuntimeException('Respons WhatsApp tidak berisi ID media.');
        }

        return (string) $response['id'];
    }

    /** Send an uploaded image or document ($kind is "image" or "document"). */
    public function sendMedia(string $to, string $kind, string $mediaId, ?string $caption, ?string $filename = null): string
    {
        $media = ['id' => $mediaId];
        if ($caption) {
            $media['caption'] = $caption;
        }
        if ($kind === 'document' && $filename) {
            $media['filename'] = $filename;
        }

        return $this->send(['messaging_product' => 'whatsapp', 'to' => $to, 'type' => $kind, $kind => $media]);
    }

    /**
     * Download an inbound media file by id.
     *
     * @return array{body: string, mime: string}
     */
    public function downloadMedia(string $mediaId): array
    {
        try {
            $meta = Http::withToken($this->accessToken)->acceptJson()->timeout(15)->get($this->baseUrl.'/'.$mediaId)->throw()->json();
            $file = Http::withToken($this->accessToken)->timeout(30)->get((string) ($meta['url'] ?? ''))->throw();
        } catch (RequestException $exception) {
            throw new RuntimeException('Media tidak bisa diambil dari WhatsApp.', previous: $exception);
        }

        return ['body' => $file->body(), 'mime' => (string) ($meta['mime_type'] ?? $file->header('Content-Type') ?: 'application/octet-stream')];
    }

    /** @param  array<string, mixed>  $payload */
    private function send(array $payload): string
    {
        try {
            $response = Http::withToken($this->accessToken)->acceptJson()->asJson()->timeout(15)
                ->post($this->baseUrl.'/'.$this->phoneNumberId.'/messages', $payload)->throw()->json();
        } catch (RequestException $exception) {
            throw new RuntimeException('WhatsApp menolak pesan: '.($exception->response->json('error.message') ?? $exception->response->status()), previous: $exception);
        }
        $messageId = $response['messages'][0]['id'] ?? null;
        if (! $messageId) {
            throw new RuntimeException('Respons WhatsApp tidak berisi ID pesan.');
        }

        return (string) $messageId;
    }
}
