<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Talks to Google Calendar and Outlook (Microsoft Graph): sign-in (OAuth), keeping the access fresh, and adding,
 * changing and removing one event. Events come in as a plain array so the rest of the portal never needs to know which
 * calendar it is writing to.
 *
 * Event array: title, description, url?, location?, reminder? (minutes), and either
 *   start + end (Carbon, UTC)      for a meeting
 *   date + end_date (YYYY-MM-DD)   for an all-day entry (end_date is the last day, inclusive)
 */
class CalendarProviders
{
    public const PROVIDERS = ['google' => 'Google Calendar', 'outlook' => 'Outlook'];

    public static function configured(string $provider): bool
    {
        if (!config('calendars.enabled')) {
            return false;
        }

        return (bool) (config("calendars.$provider.client_id") && config("calendars.$provider.client_secret"));
    }

    public static function redirectUri(string $provider): string
    {
        $base = rtrim((string) (config('calendars.redirect_base') ?: config('app.url')), '/');

        return $base . '/api/calendar/callback/' . $provider;
    }

    /* ------------------------------------------------------------------ sign-in */

    public static function authUrl(string $provider, string $state): string
    {
        if ($provider === 'google') {
            return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
                'client_id' => config('calendars.google.client_id'),
                'redirect_uri' => self::redirectUri('google'),
                'response_type' => 'code',
                'scope' => 'openid email https://www.googleapis.com/auth/calendar.events',
                'access_type' => 'offline',
                'prompt' => 'consent',
                'include_granted_scopes' => 'true',
                'state' => $state,
            ]);
        }

        return 'https://login.microsoftonline.com/' . rawurlencode((string) config('calendars.outlook.tenant', 'common')) . '/oauth2/v2.0/authorize?' . http_build_query([
            'client_id' => config('calendars.outlook.client_id'),
            'redirect_uri' => self::redirectUri('outlook'),
            'response_type' => 'code',
            'response_mode' => 'query',
            'scope' => 'offline_access openid email User.Read Calendars.ReadWrite',
            'prompt' => 'select_account',
            'state' => $state,
        ]);
    }

    private static function tokenUrl(string $provider): string
    {
        return $provider === 'google'
            ? 'https://oauth2.googleapis.com/token'
            : 'https://login.microsoftonline.com/' . rawurlencode((string) config('calendars.outlook.tenant', 'common')) . '/oauth2/v2.0/token';
    }

    /** The email address inside the sign-in answer (no extra request needed). */
    private static function emailFromIdToken(?string $idToken): ?string
    {
        if (!$idToken || substr_count($idToken, '.') !== 2) {
            return null;
        }
        $payload = json_decode((string) base64_decode(strtr(explode('.', $idToken)[1], '-_', '+/')), true);

        return is_array($payload) ? ($payload['email'] ?? $payload['preferred_username'] ?? null) : null;
    }

    /** @return array{access_token:string, refresh_token:?string, expires_in:int, email:?string}|null */
    public static function exchange(string $provider, string $code): ?array
    {
        $res = Http::asForm()->timeout(20)->post(self::tokenUrl($provider), [
            'client_id' => config("calendars.$provider.client_id"),
            'client_secret' => config("calendars.$provider.client_secret"),
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => self::redirectUri($provider),
        ]);
        if (!$res->ok() || !$res->json('access_token')) {
            \Log::info("Calendar $provider sign-in refused: " . mb_substr((string) $res->body(), 0, 200));

            return null;
        }

        return [
            'access_token' => (string) $res->json('access_token'),
            'refresh_token' => $res->json('refresh_token'),
            'expires_in' => (int) ($res->json('expires_in') ?: 3600),
            'email' => self::emailFromIdToken($res->json('id_token')),
        ];
    }

    /** A fresh access token for this connection (refreshes when about to expire). Null when access was taken away. */
    public static function accessToken(object $conn): ?string
    {
        $expires = $conn->expires_at ? Carbon::parse($conn->expires_at) : null;
        if ($conn->access_token && $expires && $expires->gt(now()->addMinute())) {
            return \Illuminate\Support\Facades\Crypt::decryptString($conn->access_token);
        }
        if (!$conn->refresh_token) {
            return null;
        }
        $res = Http::asForm()->timeout(20)->post(self::tokenUrl($conn->provider), [
            'client_id' => config("calendars.{$conn->provider}.client_id"),
            'client_secret' => config("calendars.{$conn->provider}.client_secret"),
            'refresh_token' => \Illuminate\Support\Facades\Crypt::decryptString($conn->refresh_token),
            'grant_type' => 'refresh_token',
        ]);
        if (!$res->ok() || !$res->json('access_token')) {
            $revoked = in_array($res->json('error'), ['invalid_grant', 'unauthorized_client', 'interaction_required'], true);
            DB::table('calendar_connections')->where('id', $conn->id)->update([
                'status' => $revoked ? 'revoked' : 'error',
                'last_error' => $revoked ? 'Access was removed. Connect the calendar again.' : 'Could not refresh the connection: ' . mb_substr((string) ($res->json('error_description') ?: $res->status()), 0, 200),
                'updated_at' => now(),
            ]);

            return null;
        }
        $fields = [
            'access_token' => \Illuminate\Support\Facades\Crypt::encryptString((string) $res->json('access_token')),
            'expires_at' => now()->addSeconds((int) ($res->json('expires_in') ?: 3600)),
            'updated_at' => now(),
        ];
        // Microsoft hands out a new refresh token each time; keep the latest one.
        if ($res->json('refresh_token')) {
            $fields['refresh_token'] = \Illuminate\Support\Facades\Crypt::encryptString((string) $res->json('refresh_token'));
        }
        DB::table('calendar_connections')->where('id', $conn->id)->update($fields);

        return (string) $res->json('access_token');
    }

    /* ------------------------------------------------------------------ events */

    private static function googleBody(array $e): array
    {
        $body = ['summary' => $e['title'], 'description' => $e['description'] ?? ''];
        if (!empty($e['location'])) {
            $body['location'] = $e['location'];
        }
        if (!empty($e['url'])) {
            $body['source'] = ['title' => 'Archilance', 'url' => $e['url']];
        }
        if (isset($e['date'])) {
            $body['start'] = ['date' => $e['date']];
            $body['end'] = ['date' => Carbon::parse($e['end_date'] ?? $e['date'])->addDay()->format('Y-m-d')];
        } else {
            $body['start'] = ['dateTime' => $e['start']->copy()->utc()->format('Y-m-d\TH:i:s\Z'), 'timeZone' => 'UTC'];
            $body['end'] = ['dateTime' => $e['end']->copy()->utc()->format('Y-m-d\TH:i:s\Z'), 'timeZone' => 'UTC'];
        }
        if (isset($e['reminder'])) {
            $body['reminders'] = ['useDefault' => false, 'overrides' => [['method' => 'popup', 'minutes' => (int) $e['reminder']]]];
        }

        return $body;
    }

    private static function graphBody(array $e): array
    {
        $body = ['subject' => $e['title'], 'body' => ['contentType' => 'text', 'content' => trim(($e['description'] ?? '') . (!empty($e['url']) ? "\n" . $e['url'] : ''))]];
        if (!empty($e['location'])) {
            $body['location'] = ['displayName' => $e['location']];
        }
        if (isset($e['date'])) {
            $body['isAllDay'] = true;
            $body['start'] = ['dateTime' => $e['date'] . 'T00:00:00', 'timeZone' => 'UTC'];
            $body['end'] = ['dateTime' => Carbon::parse($e['end_date'] ?? $e['date'])->addDay()->format('Y-m-d') . 'T00:00:00', 'timeZone' => 'UTC'];
        } else {
            $body['start'] = ['dateTime' => $e['start']->copy()->utc()->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'];
            $body['end'] = ['dateTime' => $e['end']->copy()->utc()->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'];
        }
        if (isset($e['reminder'])) {
            $body['isReminderOn'] = true;
            $body['reminderMinutesBeforeStart'] = (int) $e['reminder'];
        }

        return $body;
    }

    private static function base(string $provider): string
    {
        return $provider === 'google' ? 'https://www.googleapis.com/calendar/v3/calendars/primary/events' : 'https://graph.microsoft.com/v1.0/me/events';
    }

    /**
     * @return string|null the id of the new event; null when it could not be created
     */
    public static function create(object $conn, string $token, array $event): ?string
    {
        $res = Http::withToken($token)->timeout(20)->post(self::base($conn->provider), $conn->provider === 'google' ? self::googleBody($event) : self::graphBody($event));

        return $res->successful() ? (string) $res->json('id') : self::fail($conn, $res);
    }

    /** @return string 'ok' | 'gone' (the event was deleted on their side) | 'error' */
    public static function update(object $conn, string $token, string $remoteId, array $event): string
    {
        $url = self::base($conn->provider) . '/' . rawurlencode($remoteId);
        $body = $conn->provider === 'google' ? self::googleBody($event) : self::graphBody($event);
        $res = Http::withToken($token)->timeout(20)->patch($url, $body);
        if ($res->successful()) {
            return 'ok';
        }
        if (in_array($res->status(), [404, 410], true)) {
            return 'gone';
        }
        self::fail($conn, $res);

        return 'error';
    }

    public static function delete(object $conn, string $token, string $remoteId): bool
    {
        $res = Http::withToken($token)->timeout(20)->delete(self::base($conn->provider) . '/' . rawurlencode($remoteId));

        return $res->successful() || in_array($res->status(), [404, 410], true);
    }

    private static function fail(object $conn, $res): ?string
    {
        $msg = mb_substr((string) ($res->json('error.message') ?: $res->json('error_description') ?: $res->status()), 0, 200);
        DB::table('calendar_connections')->where('id', $conn->id)->update([
            'status' => in_array($res->status(), [401, 403], true) ? 'error' : 'active',
            'last_error' => 'The calendar refused a change: ' . $msg,
            'updated_at' => now(),
        ]);
        \Log::info("Calendar {$conn->provider} write failed: " . $res->status() . ' ' . $msg);

        return null;
    }
}
