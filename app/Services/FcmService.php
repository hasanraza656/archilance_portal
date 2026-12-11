<?php

namespace App\Services;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Cache;

/**
 * Push notifications through Firebase Cloud Messaging.
 *
 * Same message format the existing chat push uses (so the Android app handles it unchanged), but the OAuth
 * access token is cached for ~50 minutes instead of being requested for every single push - which matters
 * for group messages that notify many people at once. Never throws: a failed push must not fail a message.
 */
class FcmService
{
    public function send(?string $token, string $title, string $body, array $data = []): bool
    {
        if (!$token) {
            return false;
        }

        try {
            $key = $this->serviceAccount();
            if (!$key) {
                return false;
            }
            $client = new Client(['timeout' => 15]);
            $access = $this->accessToken($client, $key);

            $client->post("https://fcm.googleapis.com/v1/projects/{$key['project_id']}/messages:send", [
                'headers' => ['Authorization' => 'Bearer ' . $access, 'Content-Type' => 'application/json'],
                'json' => [
                    'message' => [
                        'token' => $token,
                        'notification' => ['title' => $title, 'body' => $body],
                        'android' => ['notification' => ['channel_id' => 'archilance_notification_channel', 'sound' => 'notification_sound']],
                        'apns' => ['payload' => ['aps' => ['sound' => 'notification_sound.wav']]],
                        'data' => array_merge(
                            ['type' => 'normal', 'notify_type' => 'chat', 'chat_type' => 'user', 'message' => $body],
                            collect($data)->map(fn ($v) => (string) $v)->all()
                        ),
                    ],
                ],
            ]);

            return true;
        } catch (\Throwable $e) {
            \Log::warning('FCM push failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * A silent, data-only high-priority push (no title, no sound, nothing shown). It wakes the app for a moment so a
     * home-screen widget can redraw. Used by the Upwork unread widget. Never throws.
     */
    public function sendData(?string $token, array $data, ?string $keyFile = null): bool
    {
        return $this->sendDataDetailed($token, $data, $keyFile)['ok'];
    }

    /**
     * Same push, but says WHY when it fails, so a broken Firebase setup can be seen instead of guessed at.
     * Never throws. `unregistered` = Firebase says this phone address no longer exists (app removed / token rotated).
     *
     * @return array{ok:bool,error:?string,unregistered:bool}
     */
    public function sendDataDetailed(?string $token, array $data, ?string $keyFile = null): array
    {
        if (!$token) {
            return ['ok' => false, 'error' => 'This phone has not registered for push yet.', 'unregistered' => false];
        }

        try {
            // $keyFile lets an app that lives in a different Firebase project use its own key file.
            $key = $this->serviceAccount($keyFile);
            if (!$key) {
                return ['ok' => false, 'error' => 'The Firebase key file was not found on the server.', 'unregistered' => false];
            }
            $client = new Client(['timeout' => 15]);
            $access = $this->accessToken($client, $key, $keyFile ? 'fcm_access_token_' . md5($key['project_id']) : 'fcm_access_token');

            $client->post("https://fcm.googleapis.com/v1/projects/{$key['project_id']}/messages:send", [
                'headers' => ['Authorization' => 'Bearer ' . $access, 'Content-Type' => 'application/json'],
                'json' => [
                    'message' => [
                        'token' => $token,
                        'data' => collect($data)->map(fn ($v) => (string) $v)->all(),
                        'android' => ['priority' => 'HIGH'],
                    ],
                ],
            ]);

            return ['ok' => true, 'error' => null, 'unregistered' => false];
        } catch (\Throwable $e) {
            \Log::warning('FCM data push failed: ' . $e->getMessage());

            $status = null;
            $message = $e->getMessage();
            if ($e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse()) {
                $j = json_decode((string) $e->getResponse()->getBody(), true);
                $status = $j['error']['status'] ?? null;
                $message = ($status ? $status . ': ' : '') . ($j['error']['message'] ?? $e->getMessage());
            }
            $message = mb_substr(preg_replace('/\s+/', ' ', (string) $message), 0, 220);

            return [
                'ok' => false,
                'error' => $message,
                'unregistered' => in_array($status, ['UNREGISTERED', 'NOT_FOUND'], true),
            ];
        }
    }

    private function serviceAccount(?string $keyFile = null): ?array
    {
        $path = $keyFile ?: storage_path('firebase/firebase-key.json');
        if (!is_file($path)) {
            return null;
        }

        return json_decode((string) file_get_contents($path), true) ?: null;
    }

    private function accessToken(Client $client, array $key, string $cacheKey = 'fcm_access_token'): string
    {
        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($client, $key) {
            $now = time();
            $b64 = fn ($v) => rtrim(strtr(base64_encode(json_encode($v)), '+/', '-_'), '=');
            $unsigned = $b64(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . $b64([
                'iss' => $key['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'exp' => $now + 3600,
                'iat' => $now,
            ]);
            openssl_sign($unsigned, $signature, $key['private_key'], 'sha256');
            $jwt = $unsigned . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');

            $res = $client->post('https://oauth2.googleapis.com/token', [
                'form_params' => ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt],
            ]);

            return json_decode((string) $res->getBody(), true)['access_token'];
        });
    }
}
