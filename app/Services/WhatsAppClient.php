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
