<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Recordings kept on the call server (the "vps" store).
 *
 * The recorder agent on the call server keeps each finished recording as a file and serves it through short-lived
 * signed links, so people watch and download straight from there (the portal's web host never carries the video).
 * This class makes those links, and asks the agent to delete a file when a recording is removed or has expired.
 *
 *   link  = {base}/{file}?exp={unix}&dl={0|1}&sig={hmac_sha256("file|exp|dl", secret)}
 *   erase = DELETE {base}/{file} with the secret as a bearer token
 */
class CallRecordings
{
    /** "vps" (default) or "onedrive": where NEW recordings go. */
    public static function store(): string
    {
        return config('calls.recording.store') === 'onedrive' ? 'onedrive' : 'vps';
    }

    public static function retentionDays(): int
    {
        return max(1, (int) config('calls.recording.retention_days', 30));
    }

    public static function secret(): string
    {
        return (string) (config('calls.recording.secret') ?: config('calls.recorder_secret'));
    }

    public static function baseUrl(): ?string
    {
        $base = config('calls.recording.base_url');
        if (!$base) {
            $host = parse_url((string) config('calls.livekit.url'), PHP_URL_HOST);
            $base = $host ? 'https://' . $host . '/rec' : null;
        }

        return $base ? rtrim((string) $base, '/') : null;
    }

    public static function configured(): bool
    {
        return self::baseUrl() !== null && self::secret() !== '';
    }

    /** A file name the recorder could have produced: letters, digits, dot, dash, underscore; never a path. */
    public static function validFile(?string $file): bool
    {
        return is_string($file) && $file !== '' && strlen($file) <= 160 && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $file) === 1 && !str_contains($file, '..');
    }

    private static function signature(string $file, int $exp, int $download): string
    {
        return hash_hmac('sha256', "{$file}|{$exp}|{$download}", self::secret());
    }

    /** A link that works for a short time. $download = true makes the browser save the file instead of playing it. */
    public static function link(string $file, bool $download = false, ?int $minutes = null): ?string
    {
        if (!self::configured() || !self::validFile($file)) {
            return null;
        }
        $exp = time() + 60 * max(5, $minutes ?? (int) config('calls.recording.link_minutes', 120));
        $dl = $download ? 1 : 0;

        return self::baseUrl() . '/' . rawurlencode($file) . '?' . http_build_query(['exp' => $exp, 'dl' => $dl, 'sig' => self::signature($file, $exp, $dl)]);
    }

    /** Checks a link the way the recorder agent does (used by tests and by anything that must verify one). */
    public static function verify(string $file, int $exp, int $download, string $sig): bool
    {
        return $exp >= time() && hash_equals(self::signature($file, $exp, $download), $sig);
    }

    /** Ask the recorder to delete a file. A file that is already gone counts as deleted. False = could not reach / refused. */
    public static function erase(?string $file): bool
    {
        if ($file === null || $file === '') {
            return true;
        }
        if (!self::configured() || !self::validFile($file)) {
            return false;
        }
        try {
            $res = Http::withToken(self::secret())->timeout(12)->delete(self::baseUrl() . '/' . rawurlencode($file));

            return $res->successful() || $res->status() === 404;
        } catch (\Throwable $e) {
            \Log::warning('Recording erase failed: ' . $e->getMessage());

            return false;
        }
    }
}
