<?php

namespace App\Services;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Minimal Instagram / Facebook Messenger Graph API client (direct messages and comment replies).
 */
class MetaClient
{
    public function __construct(
        private readonly string $pageAccessToken,
        private readonly string $baseUrl = 'https://graph.facebook.com/v21.0',
    ) {
    }

    /** Send a direct message. Past the 24-hour window only the Human Agent tag (up to 7 days) is allowed. */
    public function sendDirect(string $assetId, string $recipientId, string $text, bool $humanAgent = false): string
    {
        $payload = ['recipient' => ['id' => $recipientId], 'message' => ['text' => $text], 'messaging_type' => $humanAgent ? 'MESSAGE_TAG' : 'RESPONSE'];
        if ($humanAgent) {
            $payload['tag'] = 'HUMAN_AGENT';
        }

        return $this->post('/'.$assetId.'/messages', $payload, ['message_id', 'id']);
    }

    /** Reply publicly under a comment. $platform is "instagram" or "facebook". */
    public function replyToComment(string $commentId, string $text, string $platform): string
    {
        $path = $platform === 'instagram' ? '/'.$commentId.'/replies' : '/'.$commentId.'/comments';

        return $this->post($path, ['message' => $text], ['id']);
    }

    /** Private Reply: one direct message to the author of a comment. */
    public function privateReply(string $assetId, string $commentId, string $text): string
    {
        return $this->post('/'.$assetId.'/messages', ['recipient' => ['comment_id' => $commentId], 'message' => ['text' => $text]], ['message_id', 'id']);
    }

    /** Best-effort display name for a sender id; returns null when Meta refuses. */
    public function profileName(string $senderId, string $field): ?string
    {
        try {
            $response = Http::withToken($this->pageAccessToken)->acceptJson()->timeout(10)->get($this->baseUrl.'/'.$senderId, ['fields' => $field])->throw()->json();
        } catch (RequestException) {
            return null;
        }

        return isset($response[$field]) ? (string) $response[$field] : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $idKeys
     */
    private function post(string $path, array $payload, array $idKeys): string
    {
        try {
            $response = Http::withToken($this->pageAccessToken)->acceptJson()->asJson()->timeout(15)->post($this->baseUrl.$path, $payload)->throw()->json();
        } catch (RequestException $exception) {
            throw new RuntimeException('Meta menolak pesan: '.($exception->response->json('error.message') ?? $exception->response->status()), previous: $exception);
        }
        foreach ($idKeys as $key) {
            if (! empty($response[$key])) {
                return (string) $response[$key];
            }
        }

        throw new RuntimeException('Respons Meta tidak berisi ID pesan.');
    }
}
