<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Talks to the call server (LiveKit): signs the tokens people use to join a room, and runs the admin actions
 * (mute a microphone, switch a camera off, remove someone, close a room). No extra composer package: a LiveKit
 * token is a plain HS256 JWT and the admin API is JSON over HTTPS.
 */
class LiveKit
{
    public static function configured(): bool
    {
        return (bool) (config('calls.livekit.url') && config('calls.livekit.key') && config('calls.livekit.secret'));
    }

    public static function url(): string
    {
        return (string) config('calls.livekit.url');
    }

    private static function apiBase(): string
    {
        $api = config('calls.livekit.api_url') ?: preg_replace('#^wss?://#', 'https://', (string) config('calls.livekit.url'));

        return rtrim((string) $api, '/');
    }

    private static function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function jwt(array $claims, int $ttl): string
    {
        $now = time();
        $payload = array_merge([
            'iss' => config('calls.livekit.key'),
            'nbf' => $now - 5,
            'exp' => $now + $ttl,
        ], $claims);
        $head = self::b64u(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = self::b64u(json_encode($payload, JSON_UNESCAPED_SLASHES));
        $sig = self::b64u(hash_hmac('sha256', "$head.$body", (string) config('calls.livekit.secret'), true));

        return "$head.$body.$sig";
    }

    /**
     * A person's pass into one room.
     *
     * @param  array<string, mixed>  $meta  shown to other participants (avatar, role)
     */
    public static function joinToken(string $room, string $identity, string $name, array $meta = [], int $ttl = 6 * 3600): string
    {
        return self::jwt([
            'sub' => $identity,
            'name' => $name,
            'metadata' => json_encode($meta, JSON_UNESCAPED_SLASHES),
            'video' => [
                'room' => $room,
                'roomJoin' => true,
                'canPublish' => true,
                'canSubscribe' => true,
                'canPublishData' => true,
                'canUpdateOwnMetadata' => true, // raise / lower hand
            ],
        ], $ttl);
    }

    /** Validates a webhook from the call server (signed token carrying the SHA-256 of the body). */
    public static function verifyWebhook(?string $authorization, string $body): bool
    {
        $token = trim(preg_replace('/^Bearer\s+/i', '', (string) $authorization));
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return false;
        }
        $expect = self::b64u(hash_hmac('sha256', "$parts[0].$parts[1]", (string) config('calls.livekit.secret'), true));
        if (!hash_equals($expect, $parts[2])) {
            return false;
        }
        $claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        if (!is_array($claims) || ($claims['iss'] ?? null) !== config('calls.livekit.key')) {
            return false;
        }
        if (isset($claims['exp']) && $claims['exp'] < time()) {
            return false;
        }

        return hash_equals(base64_encode(hash('sha256', $body, true)), (string) ($claims['sha256'] ?? ''));
    }

    /** One RoomService call. Returns the decoded JSON, or null when the server could not be reached / refused. */
    public static function rpc(string $room, string $method, array $body = []): ?array
    {
        if (!self::configured()) {
            return null;
        }
        try {
            $token = self::jwt(['video' => ['room' => $room, 'roomAdmin' => true, 'roomCreate' => true, 'roomList' => true]], 60);
            $response = Http::withToken($token)->acceptJson()->timeout(6)
                ->post(self::apiBase() . '/twirp/livekit.RoomService/' . $method, $body);

            return $response->successful() ? ($response->json() ?? []) : null;
        } catch (\Throwable $e) {
            \Log::warning("LiveKit {$method} failed: " . $e->getMessage());

            return null;
        }
    }

    /** Opens the room up front with a cap on people and a short idle timeout. */
    public static function createRoom(string $room, int $max): bool
    {
        return self::rpc($room, 'CreateRoom', [
            'name' => $room,
            'max_participants' => $max,
            'empty_timeout' => 300,
            'departure_timeout' => 20,
        ]) !== null;
    }

    public static function deleteRoom(string $room): bool
    {
        return self::rpc($room, 'DeleteRoom', ['room' => $room]) !== null;
    }

    public static function removeParticipant(string $room, string $identity): bool
    {
        return self::rpc($room, 'RemoveParticipant', ['room' => $room, 'identity' => $identity]) !== null;
    }

    /** @return array<int, array<string, mixed>> the people currently in the room (empty when unreachable) */
    public static function participants(string $room): array
    {
        return self::rpc($room, 'ListParticipants', ['room' => $room])['participants'] ?? [];
    }

    /**
     * Switch someone's microphone or camera off. Returns how many tracks were muted.
     *
     * @param  'mic'|'camera'|'screen'  $what
     */
    public static function muteTracks(string $room, string $identity, string $what): int
    {
        $wanted = ['mic' => ['MICROPHONE', 2], 'camera' => ['CAMERA', 1], 'screen' => ['SCREEN_SHARE', 3]][$what] ?? null;
        if (!$wanted) {
            return 0;
        }
        $count = 0;
        foreach (self::participants($room) as $p) {
            if (($p['identity'] ?? null) !== $identity) {
                continue;
            }
            foreach ($p['tracks'] ?? [] as $track) {
                $source = $track['source'] ?? null;
                if (($source === $wanted[0] || $source === $wanted[1]) && !($track['muted'] ?? false)) {
                    $ok = self::rpc($room, 'MutePublishedTrack', ['room' => $room, 'identity' => $identity, 'track_sid' => $track['sid'], 'muted' => true]);
                    $count += $ok !== null ? 1 : 0;
                }
            }
        }

        return $count;
    }
}
