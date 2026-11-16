<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\OneDriveService;
use Illuminate\Http\Request;

/**
 * OneDrive gateway for the ArchX live classes (a separate app: forum/classroom).
 * It only holds the OneDrive login on behalf of ArchX: the class recorder on the call server asks for a one-time
 * upload address, and the ArchX backend asks for a short-lived download address when a student presses play.
 * Nothing here touches the Archilance meetings. Every call must carry the shared secret (CLASSES_SHARED_SECRET).
 */
class ClassStorageController extends Controller
{
    private const ROOT = 'Archilance/Classes';

    private function allowed(Request $request): bool
    {
        $secret = (string) config('services.classes.secret');

        return $secret !== '' && hash_equals($secret, (string) $request->bearerToken());
    }

    /** Only files inside the classes folder may be read or removed through this gateway. */
    private function safePath(string $path): bool
    {
        return str_starts_with($path, self::ROOT.'/') && ! str_contains($path, '..') && preg_match('#^[A-Za-z0-9._/-]+$#', $path) === 1;
    }

    /** POST /api/internal/classes/upload-session {filename, size, month?} -> {upload_url, path} */
    public function uploadSession(Request $request)
    {
        if (! $this->allowed($request)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $data = $request->validate([
            'filename' => 'required|string|max:160',
            'size'     => 'required|integer|min:1',
            'month'    => 'nullable|string|regex:/^\d{4}-\d{2}$/',
        ]);

        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $data['filename']);
        $path = self::ROOT.'/'.($data['month'] ?? now()->format('Y-m')).'/'.$name;

        try {
            $url = (new OneDriveService())->createUploadSession($path);
        } catch (\Throwable $e) {
            \Log::error('Class recording upload session failed: '.$e->getMessage());

            return response()->json(['message' => 'OneDrive is not available right now.'], 502);
        }

        return response()->json(['upload_url' => $url, 'path' => $path]);
    }

    /** POST /api/internal/classes/url {path} -> {url} (a private download address that expires in about an hour) */
    public function url(Request $request)
    {
        if (! $this->allowed($request)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $path = (string) $request->validate(['path' => 'required|string|max:300'])['path'];
        if (! $this->safePath($path)) {
            return response()->json(['message' => 'Invalid path.'], 422);
        }

        try {
            return response()->json(['url' => (new OneDriveService())->getDirectFileUrl($path)]);
        } catch (\Throwable $e) {
            \Log::warning('Class recording link failed: '.$e->getMessage());

            return response()->json(['message' => 'The recording is not available right now.'], 502);
        }
    }

    /** POST /api/internal/classes/delete {path} */
    public function delete(Request $request)
    {
        if (! $this->allowed($request)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $path = (string) $request->validate(['path' => 'required|string|max:300'])['path'];
        if (! $this->safePath($path)) {
            return response()->json(['message' => 'Invalid path.'], 422);
        }
        try {
            (new OneDriveService())->delete($path);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Could not delete it.'], 502);
        }

        return response()->json(['ok' => true]);
    }
}
