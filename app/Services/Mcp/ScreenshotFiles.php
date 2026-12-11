<?php

namespace App\Services\Mcp;

use App\Models\Screenshot;
use App\Services\OneDriveService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

/**
 * Reads a work-diary screenshot's picture from wherever it lives and shrinks it for a conversation.
 *
 * Where a picture lives depends on when it was taken (the same three eras the web portal knows about):
 *   - from 2026-09-21 07:30 UTC on: OneDrive;
 *   - before that: the portal's own disk (/storage), or, for the oldest ones, the legacy portal host.
 * Each source is tried in the likely order and the next one is used if it fails, so a picture is only reported
 * unavailable when none of them has it.
 */
final class ScreenshotFiles
{
    private const ONEDRIVE_CUTOVER = '2026-09-21 07:30:00';   // UTC, same constant as ScreenshotController
    private const LEGACY_BASE = 'https://portal.archilance.net/backend/public/storage/';
    private const MAX_SOURCE_BYTES = 15 * 1024 * 1024;
    private const MAX_WIDTH = 1280;

    /** The stored path of the requested version: 'original' (never blurred) or 'blurred' (what the employee sees). */
    public static function pathFor(Screenshot $s, string $version): ?string
    {
        $orig = $s->screenshot_file ?: null;
        $blur = $s->emp_screenshot_file ?: null;

        return $version === 'blurred' ? ($blur ?: $orig) : ($orig ?: $blur);
    }

    /** True when the employee-facing copy is a genuinely different (blurred) file. */
    public static function hasBlurredVariant(Screenshot $s): bool
    {
        return !empty($s->emp_screenshot_file) && $s->emp_screenshot_file !== $s->screenshot_file;
    }

    /**
     * @return array{ok:true,data:string,mime:string}|array{ok:false,reason:string}
     */
    public static function fetch(Screenshot $s, string $version): array
    {
        $path = self::pathFor($s, $version);
        if (!$path) {
            return ['ok' => false, 'reason' => 'no file is recorded for this screenshot'];
        }
        if (str_contains($path, '..')) {
            return ['ok' => false, 'reason' => 'invalid file path'];
        }

        $bytes = self::read($path, $s->created_at);
        if ($bytes === null) {
            return ['ok' => false, 'reason' => 'the picture file is no longer stored (it was removed or never uploaded)'];
        }
        if (strlen($bytes) > self::MAX_SOURCE_BYTES) {
            return ['ok' => false, 'reason' => 'the picture is too large to send'];
        }

        try {
            $img = (new ImageManager(new Driver()))->read($bytes);
            $img->scaleDown(width: self::MAX_WIDTH);
            $jpeg = (string) $img->toJpeg(quality: 70);
        } catch (\Throwable $e) {
            return ['ok' => false, 'reason' => 'the file is not a readable picture'];
        }

        return ['ok' => true, 'data' => base64_encode($jpeg), 'mime' => 'image/jpeg'];
    }

    private static function read(string $path, mixed $createdAt): ?string
    {
        $afterCutover = false;
        $old = false;
        try {
            $at = Carbon::parse($createdAt);
            $afterCutover = $at->greaterThanOrEqualTo(Carbon::parse(self::ONEDRIVE_CUTOVER, 'UTC'));
            $old = $at->lt(Carbon::parse('2026-06-14 00:00:00', 'UTC'));
        } catch (\Throwable $e) {
            // unknown date: just try everything
        }

        $sources = $afterCutover ? ['local', 'onedrive'] : ($old ? ['local', 'legacy', 'onedrive'] : ['local', 'onedrive', 'legacy']);
        foreach ($sources as $src) {
            try {
                $bytes = match ($src) {
                    'local' => Storage::disk('public')->exists($path) ? Storage::disk('public')->get($path) : null,
                    'onedrive' => app(OneDriveService::class)->streamFile($path),
                    'legacy' => (function () use ($path) {
                        $r = Http::timeout(15)->get(self::LEGACY_BASE . ltrim($path, '/'));

                        return $r->successful() ? $r->body() : null;
                    })(),
                };
            } catch (\Throwable $e) {
                $bytes = null;
            }
            if (is_string($bytes) && $bytes !== '') {
                return $bytes;
            }
        }

        return null;
    }
}
