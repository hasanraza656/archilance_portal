<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Archilens (Revit add-in) back end: who may use it, add-in logins (device flow), the monthly family allowance,
 * AI usage and the admin settings. Plain DB::table so it needs no models, and nothing here throws when the
 * "archilens_addin" database update has not been applied yet (callers check ready()).
 */
class Archilens
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Schema::hasTable('archilens_tokens') && Schema::hasTable('archilens_runs') && Schema::hasTable('archilens_settings');
            } catch (\Throwable $e) {
                self::$ready = false;
            }
        }

        return self::$ready;
    }

    public static function forget(): void
    {
        self::$ready = null;
    }

    /** The add-in endpoints exist only when switched on in .env AND by the admin switch. */
    public static function enabled(): bool
    {
        return (bool) config('archilens.enabled') && self::ready() && (bool) self::setting('enabled');
    }

    // ── who may use it ──────────────────────────────────────────────────────

    /** Archilance team only: admins and employees (executives and managers are employees). Never customers or members. */
    public static function eligible(?User $u): bool
    {
        if (!$u || $u->deleted_at !== null) {
            return false;
        }
        $role = (int) $u->user_role;
        if ($role === 2) {
            return true;
        }
        if ($role === 3) {
            return (int) ($u->contract_status ?? 1) !== 0;   // same contract gate as the portal login
        }

        return false;
    }

    // ── settings ────────────────────────────────────────────────────────────

    public static function setting(string $name)
    {
        $defaults = (array) config('archilens.defaults', []);
        $default = $defaults[$name] ?? null;
        if (!self::ready()) {
            return $default;
        }
        $row = DB::table('archilens_settings')->where('name', $name)->first();
        if (!$row || $row->value === null) {
            return $default;
        }
        $v = json_decode($row->value, true);

        return json_last_error() === JSON_ERROR_NONE ? $v : $default;
    }

    public static function allSettings(): array
    {
        $out = [];
        foreach (array_keys((array) config('archilens.defaults', [])) as $k) {
            $out[$k] = self::setting($k);
        }

        return $out;
    }

    public static function putSetting(string $name, $value): void
    {
        DB::table('archilens_settings')->updateOrInsert(
            ['name' => $name],
            ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()]
        );
    }

    // ── audit ───────────────────────────────────────────────────────────────

    public static function audit(string $event, ?int $userId = null, ?int $actorId = null, array $meta = [], ?string $ip = null): void
    {
        if (!self::ready() || !Schema::hasTable('archilens_audit')) {
            return;
        }
        try {
            DB::table('archilens_audit')->insert([
                'user_id' => $userId,
                'actor_id' => $actorId,
                'event' => $event,
                'ip' => $ip,
                'meta' => $meta ? json_encode($meta) : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('archilens audit failed: ' . $e->getMessage());
        }
    }

    // ── the monthly allowance ───────────────────────────────────────────────

    public static function monthKey(?Carbon $at = null): string
    {
        return ($at ?: Carbon::now(config('app.timezone')))->setTimezone(config('app.timezone'))->format('Y-m');
    }

    public static function resetsAt(): string
    {
        return Carbon::now(config('app.timezone'))->startOfMonth()->addMonth()->toIso8601String();
    }

    /** @return array{limit:int,custom:bool,note:?string} */
    public static function limitFor(int $userId): array
    {
        $default = max(0, (int) self::setting('default_monthly_families'));
        $row = DB::table('archilens_limits')->where('user_id', $userId)->first();
        if ($row && $row->monthly_families !== null) {
            return ['limit' => (int) $row->monthly_families, 'custom' => true, 'note' => $row->note];
        }

        return ['limit' => $default, 'custom' => false, 'note' => $row->note ?? null];
    }

    public static function usedFamilies(int $userId, ?string $month = null): int
    {
        return (int) DB::table('archilens_runs')
            ->where('user_id', $userId)->where('month', $month ?: self::monthKey())
            ->whereIn('status', ['reserved', 'done'])->count();
    }

    /** What the add-in is told about the person's allowance. */
    public static function quota(int $userId): array
    {
        $l = self::limitFor($userId);
        $used = self::usedFamilies($userId);

        return [
            'month' => self::monthKey(),
            'families_limit' => $l['limit'],
            'families_used' => $used,
            'families_remaining' => max(0, $l['limit'] - $used),
            'custom_limit' => $l['custom'],
            'resets_at' => self::resetsAt(),
        ];
    }

    /**
     * Take one family from the month's allowance for this run. Safe to call again with the same run id (counts once).
     * Returns [ok, errorCode, status, message].
     */
    public static function reserveRun(int $userId, string $runId, ?int $tokenId = null, ?string $name = null): array
    {
        $existing = DB::table('archilens_runs')->where('user_id', $userId)->where('run_id', $runId)->first();
        if ($existing) {
            if ($existing->status === 'failed') {
                // A retry of a failed run: it needs its place in the allowance again.
                $q = self::quota($userId);
                if ($q['families_remaining'] < 1) {
                    return [false, 'limit_reached', 402, 'You have used all your families for this month.'];
                }
                DB::table('archilens_runs')->where('id', $existing->id)->update(['status' => 'reserved', 'month' => self::monthKey(), 'finished_at' => null, 'updated_at' => now()]);
            }

            return [true, null, 200, null];
        }

        return DB::transaction(function () use ($userId, $runId, $tokenId, $name) {
            // Serialise two builds started at the same moment by the same person.
            DB::table('users')->where('id', $userId)->lockForUpdate()->value('id');
            $q = self::quota($userId);
            if ($q['families_limit'] < 1) {
                return [false, 'not_allowed', 403, 'Your account is not allowed to build families right now. Please ask an admin.'];
            }
            if ($q['families_remaining'] < 1) {
                return [false, 'limit_reached', 402, 'You have used all ' . $q['families_limit'] . ' families for this month. It resets on ' . Carbon::parse($q['resets_at'])->format('j M') . ', or ask an admin for more.'];
            }
            DB::table('archilens_runs')->insert([
                'user_id' => $userId, 'run_id' => $runId, 'month' => self::monthKey(), 'status' => 'reserved',
                'family_name' => $name ? Str::limit($name, 180, '') : null, 'token_id' => $tokenId,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return [true, null, 201, null];
        });
    }

    /** success keeps the family counted; failed gives it back. Returns false when the run is unknown. */
    public static function finishRun(int $userId, string $runId, bool $success, ?string $name = null): bool
    {
        $row = DB::table('archilens_runs')->where('user_id', $userId)->where('run_id', $runId)->first();
        if (!$row) {
            return false;
        }
        DB::table('archilens_runs')->where('id', $row->id)->update([
            'status' => $success ? 'done' : 'failed',
            'family_name' => $name ? Str::limit($name, 180, '') : $row->family_name,
            'finished_at' => now(),
            'updated_at' => now(),
        ]);

        return true;
    }

    // ── add-in logins ───────────────────────────────────────────────────────

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** Create the access + refresh pair for a person. @return array{access_token:string,refresh_token:string,expires_in:int,token_id:int} */
    public static function issueTokens(int $userId, array $device = []): array
    {
        $access = 'alat_' . Str::random(56);
        $refresh = 'alrt_' . Str::random(64);
        $ttl = (int) config('archilens.access_ttl', 3600);
        $id = DB::table('archilens_tokens')->insertGetId([
            'user_id' => $userId,
            'access_hash' => self::hash($access),
            'refresh_hash' => self::hash($refresh),
            'device_name' => isset($device['device_name']) ? Str::limit((string) $device['device_name'], 118, '') : null,
            'revit_version' => $device['revit_version'] ?? null,
            'client_version' => $device['client_version'] ?? null,
            'access_expires_at' => now()->addSeconds($ttl),
            'refresh_expires_at' => now()->addDays((int) config('archilens.refresh_ttl_days', 30)),
            'last_used_at' => now(),
            'last_ip' => $device['ip'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => $ttl, 'token_id' => $id];
    }

    /** The login row for a Bearer access token, or null when unknown, expired or revoked. */
    public static function authenticate(?string $bearer): ?object
    {
        if (!$bearer || !str_starts_with($bearer, 'alat_') || !self::ready()) {
            return null;
        }
        $row = DB::table('archilens_tokens')->where('access_hash', self::hash($bearer))->first();
        if (!$row || $row->revoked_at !== null || Carbon::parse($row->access_expires_at)->isPast()) {
            return null;
        }
        if (!$row->last_used_at || Carbon::parse($row->last_used_at)->lt(now()->subMinute())) {
            DB::table('archilens_tokens')->where('id', $row->id)->update(['last_used_at' => now()]);
        }

        return $row;
    }

    /**
     * Swap a refresh token for a new pair. The old refresh token stops working; if it is ever used AGAIN the whole
     * login is revoked (it means two copies exist). Returns [pair|null, errorCode|null].
     */
    public static function refresh(string $refreshToken, ?string $ip = null): array
    {
        $hash = self::hash($refreshToken);
        $row = DB::table('archilens_tokens')->where('refresh_hash', $hash)->first();
        if (!$row) {
            $stolen = DB::table('archilens_tokens')->where('prev_refresh_hash', $hash)->first();
            if ($stolen && $stolen->revoked_at === null) {
                DB::table('archilens_tokens')->where('id', $stolen->id)->update(['revoked_at' => now(), 'revoked_reason' => 'refresh_reuse', 'updated_at' => now()]);
                self::audit('refresh_reuse', (int) $stolen->user_id, null, ['token_id' => $stolen->id], $ip);
            }

            return [null, 'invalid_grant'];
        }
        if ($row->revoked_at !== null || Carbon::parse($row->refresh_expires_at)->isPast()) {
            return [null, 'invalid_grant'];
        }
        $user = User::find($row->user_id);
        if (!self::eligible($user)) {
            return [null, 'access_denied'];
        }

        $access = 'alat_' . Str::random(56);
        $refresh = 'alrt_' . Str::random(64);
        $ttl = (int) config('archilens.access_ttl', 3600);
        DB::table('archilens_tokens')->where('id', $row->id)->update([
            'access_hash' => self::hash($access),
            'refresh_hash' => self::hash($refresh),
            'prev_refresh_hash' => $hash,
            'access_expires_at' => now()->addSeconds($ttl),
            'refresh_expires_at' => now()->addDays((int) config('archilens.refresh_ttl_days', 30)),
            'last_used_at' => now(),
            'last_ip' => $ip,
            'updated_at' => now(),
        ]);

        return [['access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => $ttl, 'token_id' => (int) $row->id], null];
    }

    public static function revokeToken(int $tokenId, string $reason): void
    {
        DB::table('archilens_tokens')->where('id', $tokenId)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_reason' => $reason, 'updated_at' => now()]);
    }

    // ── money ───────────────────────────────────────────────────────────────

    public static function cost(string $provider, ?string $model, int $in, int $out): float
    {
        $table = (array) config("archilens.prices.$provider", []);
        $p = $table[$model] ?? $table['default'] ?? [0, 0];

        return round(($in * (float) $p[0] + $out * (float) $p[1]) / 1_000_000, 6);
    }

    public static function clientIp(Request $r): ?string
    {
        return $r->ip();
    }
}
