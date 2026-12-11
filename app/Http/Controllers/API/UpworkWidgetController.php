<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\UpworkWidget;
use App\Services\UpworkWidgetException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phone-facing API of the Inbox Glance widget. There is no portal login here: the phone proves who it is with a long
 * random device key (kept in its secure storage); only a hash of it is stored. Closed (404) until
 * UPWORK_WIDGET_ENABLED=true and the "upwork_widget" database update is applied. Read-only towards Upwork.
 */
class UpworkWidgetController extends Controller
{
    private function closed(): ?JsonResponse
    {
        return UpworkWidget::ready() ? null : response()->json(['error' => 'Not found'], 404);
    }

    private function device(Request $request): ?object
    {
        $key = (string) $request->header('X-Glance-Key', '');
        if (!preg_match('/^[a-f0-9]{48}$/', $key)) {
            return null;
        }

        return DB::table(UpworkWidget::TABLE)->where('device_hash', hash('sha256', $key))->first();
    }

    private function fresh(int $id): object
    {
        return DB::table(UpworkWidget::TABLE)->where('id', $id)->first();
    }

    /** Sign-in finished on the phone: swap the one-time code for tokens and start watching this inbox. */
    public function connect(Request $request): JsonResponse
    {
        if ($c = $this->closed()) {
            return $c;
        }
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Za-z0-9._~\-]{1,4096}$/'],
            'fcm_token' => ['nullable', 'string', 'max:4096'],
        ]);

        try {
            $tokens = UpworkWidget::exchangeCode($data['code']);
        } catch (UpworkWidgetException $e) {
            return response()->json(['error' => $e->getMessage()], $e->kind === 'auth' ? 400 : 502);
        }

        $key = bin2hex(random_bytes(24)); // 48 hex characters
        $id = DB::table(UpworkWidget::TABLE)->insertGetId([
            'device_hash' => hash('sha256', $key),
            'status' => 'active',
            'enabled' => true,
            'fcm_token' => $data['fcm_token'] ?? null,
            'access_token' => Crypt::encryptString($tokens['access_token']),
            'refresh_token' => $tokens['refresh_token'] ? Crypt::encryptString($tokens['refresh_token']) : null,
            'token_expires_at' => now()->addSeconds($tokens['expires_in']),
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // First look right away, so the widget has something to show on its first draw.
        UpworkWidget::poll($this->fresh($id));

        return response()->json(['device_key' => $key] + UpworkWidget::present($this->fresh($id)));
    }

    /** The list. `?fresh=1` (the manual refresh button) checks Upwork now, but never more than every 20 seconds. */
    public function unread(Request $request): JsonResponse
    {
        if ($c = $this->closed()) {
            return $c;
        }
        $dev = $this->device($request);
        if (!$dev) {
            return response()->json(['error' => 'Unknown device'], 401);
        }
        DB::table(UpworkWidget::TABLE)->where('id', $dev->id)->update(['last_seen_at' => now()]);

        $stale = !$dev->last_polled_at || strtotime($dev->last_polled_at) < time() - 20;
        if ($dev->enabled && $stale && ($request->boolean('fresh') || !$dev->last_polled_at)) {
            UpworkWidget::poll($dev);
        }

        return response()->json(UpworkWidget::present($this->fresh($dev->id)));
    }

    /** Update the push address, the widget's on/off switch and/or which inboxes (personal / agency / hidden) it shows. */
    public function update(Request $request): JsonResponse
    {
        if ($c = $this->closed()) {
            return $c;
        }
        $dev = $this->device($request);
        if (!$dev) {
            return response()->json(['error' => 'Unknown device'], 401);
        }
        $data = $request->validate([
            'fcm_token' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'enabled' => ['sometimes', 'boolean'],
            'orgs' => ['sometimes', 'array', 'max:20'],
            'orgs.*' => ['string', 'in:auto,personal,agency,hidden'],
        ]);
        $set = array_intersect_key($data, array_flip(['fcm_token', 'enabled'])) + ['updated_at' => now()];
        DB::table(UpworkWidget::TABLE)->where('id', $dev->id)->update($set);

        if (isset($data['orgs'])) {
            $choices = [];
            foreach ($data['orgs'] as $id => $mode) {
                if (preg_match('/^[A-Za-z0-9_\-]{1,64}$/', (string) $id)) {
                    $choices[(string) $id] = $mode;
                }
            }
            UpworkWidget::setOrgModes($this->fresh($dev->id), $choices);
            // Re-read right away so the widget shows the new choice at once (this also pushes the change to the phone).
            $current = $this->fresh($dev->id);
            if ($current->enabled) {
                UpworkWidget::poll($current);
            }
        }

        return response()->json(UpworkWidget::present($this->fresh($dev->id)));
    }

    /**
     * "Check connection": send one real silent push to this phone and say how it went (and why not, if it failed).
     * The app then waits a few seconds to see whether the push actually arrived.
     */
    public function pushTest(Request $request): JsonResponse
    {
        if ($c = $this->closed()) {
            return $c;
        }
        $dev = $this->device($request);
        if (!$dev) {
            return response()->json(['error' => 'Unknown device'], 401);
        }

        $result = UpworkWidget::pushRefresh($dev, ['test' => '1']);

        return response()->json(['push_test' => ['ok' => $result['ok'], 'error' => $result['error']]] + UpworkWidget::present($this->fresh($dev->id)));
    }

    /** Disconnect: forget the sign-in and every cached message. */
    public function disconnect(Request $request): JsonResponse
    {
        if ($c = $this->closed()) {
            return $c;
        }
        $dev = $this->device($request);
        if ($dev) {
            DB::table(UpworkWidget::TABLE)->where('id', $dev->id)->delete();
        }

        return response()->json(['ok' => true]);
    }
}
