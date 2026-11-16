<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The call server's small signalling service: rings people (the portal and the time tracker), and knows who is
 * online through either of them. Every method is best effort: if the service is down nothing here throws, calls
 * still work (people can join with the link) and the portal falls back to its normal "last seen" presence.
 */
class CallSignal
{
    public static function configured(): bool
    {
        // Never assume the config exists: on a server where config/calls.php is not uploaded (or the config is
        // cached from before it was) this must simply say "not configured", never break the chat inbox.
        return (bool) (config('calls.enabled') && config('calls.signal.url') && config('calls.signal.api_url')
            && config('calls.signal.jwt_secret') && config('calls.signal.internal_secret'));
    }

    private static function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** Short-lived pass for a browser tab or the tracker to connect to the signalling service. */
    public static function token(int $userId, string $kind = 'portal', int $ttl = 3600): string
    {
        $head = self::b64u(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = self::b64u(json_encode(['sub' => (string) $userId, 'kind' => $kind === 'tracker' ? 'tracker' : 'portal', 'exp' => time() + $ttl]));
        $sig = self::b64u(hash_hmac('sha256', "$head.$body", (string) config('calls.signal.jwt_secret'), true));

        return "$head.$body.$sig";
    }

    private static function call(string $method, string $path, array $body = []): ?array
    {
        if (!self::configured()) {
            return null;
        }
        try {
            $req = Http::withHeaders(['X-Internal-Secret' => config('calls.signal.internal_secret')])->acceptJson()->timeout(3);
            $url = rtrim((string) config('calls.signal.api_url'), '/') . $path;
            $res = $method === 'GET' ? $req->get($url) : $req->post($url, $body);

            return $res->successful() ? ($res->json() ?? []) : null;
        } catch (\Throwable $e) {
            \Log::info('Call signalling unreachable: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Ring people. Returns the ids that were reached live; everyone else gets a push notification instead.
     *
     * @param  array<int, int>  $userIds
     * @return array{delivered: array<int, int>, offline: array<int, int>}
     */
    public static function ring(string $code, array $call, array $userIds): array
    {
        $res = self::call('POST', '/internal/ring', [
            'code' => $code,
            'call' => $call,
            'targets' => array_values(array_map('intval', $userIds)),
            'ttl' => (int) config('calls.ring_seconds', 45) * 1000,
        ]);

        return $res ? ['delivered' => $res['delivered'] ?? [], 'offline' => $res['offline'] ?? []] : ['delivered' => [], 'offline' => array_values($userIds)];
    }

    public static function cancel(string $code, string $reason = 'cancelled', array $userIds = []): void
    {
        self::call('POST', '/internal/cancel', ['code' => $code, 'reason' => $reason, 'targets' => array_values(array_map('intval', $userIds))]);
    }

    /** Someone joined from the portal: their other devices (the tracker) stop ringing. */
    public static function answered(string $code, int $userId): void
    {
        self::call('POST', '/internal/answered', ['code' => $code, 'user' => $userId]);
    }

    /**
     * Ids of everyone with the portal or the tracker connected right now. Cached for a few seconds so a busy
     * chat list does not call the service on every request.
     *
     * @return array<int, int>
     */
    public static function onlineIds(): array
    {
        if (!self::configured()) {
            return [];
        }

        try {
            return Cache::remember('calls_online_ids', 8, function () {
                $res = self::call('GET', '/internal/presence');

                return array_values(array_map('intval', array_keys($res['online'] ?? [])));
            });
        } catch (\Throwable $e) {
            return [];
        }
    }
}
