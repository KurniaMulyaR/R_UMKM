<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Minimal Anthropic Messages API client used to draft chat replies that a human must approve.
 */
class ClaudeClient
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $model = 'claude-sonnet-5-5',
        private readonly string $baseUrl = 'https://api.anthropic.com',
    ) {
    }

    /**
     * Satu panggilan Messages API apa adanya (dipakai untuk tool-use); mengembalikan respons JSON.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function message(array $payload): array
    {
        try {
            return Http::withHeaders(['x-api-key' => $this->apiKey, 'anthropic-version' => '2023-06-01'])->acceptJson()->asJson()->timeout(60)
                ->post($this->baseUrl.'/v1/messages', ['model' => $this->model] + $payload)->throw()->json() ?? [];
        } catch (RequestException $exception) {
            throw new RuntimeException('Claude menolak permintaan: '.($exception->response->json('error.message') ?? $exception->response->status()), previous: $exception);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Claude tidak bisa dihubungi. Coba lagi sebentar lagi.', previous: $exception);
        }
    }

    public function draft(string $system, string $prompt): string
    {
        try {
            $response = Http::withHeaders(['x-api-key' => $this->apiKey, 'anthropic-version' => '2023-06-01'])->acceptJson()->asJson()->timeout(30)
                ->post($this->baseUrl.'/v1/messages', [
                    'model' => $this->model, 'max_tokens' => 400, 'system' => $system,
                    'messages' => [['role' => 'user', 'content' => $prompt]],
                ])->throw()->json();
        } catch (RequestException $exception) {
            throw new RuntimeException('Claude menolak permintaan: '.($exception->response->json('error.message') ?? $exception->response->status()), previous: $exception);
        }
        $text = trim((string) ($response['content'][0]['text'] ?? ''));
        if ($text === '') {
            throw new RuntimeException('Claude tidak mengembalikan saran balasan.');
        }

        return $text;
    }
}
