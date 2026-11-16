<?php

namespace App\Services;

use App\Support\HiringSeed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hiring settings (who is on the HR team, who is notified) and the first-time starter content. Nothing here throws
 * when the `hiring_core` database update has not been applied yet: callers check ready() first.
 */
class HiringSetup
{
    /** Defaults the owner asked for: Laraib (206), Amna (225) and Ali (243). */
    public const DEFAULT_HR = [206, 225, 243];

    public static function ready(): bool
    {
        try {
            return Schema::hasTable('hiring_candidates') && Schema::hasTable('hiring_settings');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return mixed */
    public static function get(string $name, $default = null)
    {
        if (!self::ready()) {
            return $default;
        }
        $row = DB::table('hiring_settings')->where('name', $name)->first();
        if (!$row || $row->value === null) {
            return $default;
        }
        $v = json_decode($row->value, true);

        return json_last_error() === JSON_ERROR_NONE ? $v : $default;
    }

    public static function put(string $name, $value): void
    {
        $json = json_encode($value);
        $exists = DB::table('hiring_settings')->where('name', $name)->exists();
        if ($exists) {
            DB::table('hiring_settings')->where('name', $name)->update(['value' => $json, 'updated_at' => now()]);
        } else {
            DB::table('hiring_settings')->insert(['name' => $name, 'value' => $json, 'created_at' => now(), 'updated_at' => now()]);
        }
        Cache::forget('hiring.hr_team');
    }

    /** @return int[] people who run the board */
    public static function hrTeam(): array
    {
        if (!self::ready()) {
            return self::DEFAULT_HR;
        }

        return Cache::remember('hiring.hr_team', 60, function () {
            $v = self::get('hr_team', null);

            return is_array($v) ? array_values(array_unique(array_map('intval', $v))) : self::DEFAULT_HR;
        });
    }

    /** @return int[] people who get every hiring notification (on top of the interviewer) */
    public static function notifyUsers(): array
    {
        $v = self::get('notify_users', null);

        return is_array($v) ? array_values(array_unique(array_map('intval', $v))) : self::DEFAULT_HR;
    }

    /**
     * The people one person last chose to tell about an interview (remembered per person, so the next interview
     * starts with the same ticks). Only people who still exist in $valid are returned.
     *
     * @param int[] $valid
     * @return int[]
     */
    public static function lastNotify(int $userId, array $valid): array
    {
        $v = self::get('last_notify.' . $userId, []);

        return is_array($v) ? array_values(array_intersect(array_unique(array_map('intval', $v)), $valid)) : [];
    }

    /** @param int[] $ids */
    public static function rememberNotify(int $userId, array $ids): void
    {
        if (!self::ready()) {
            return;
        }
        try {
            self::put('last_notify.' . $userId, array_values(array_unique(array_map('intval', $ids))));
        } catch (\Throwable $e) {
            \Log::warning('Could not remember the hiring recipients: ' . $e->getMessage());
        }
    }

    public static function reminderMinutes(): int
    {
        $m = (int) self::get('reminder_minutes', 30);

        return max(5, min(1440, $m ?: 30));
    }

    /** Fills categories, criteria and questions once. Safe to call on every request; it does nothing after the first time. */
    public static function ensureSeeded(): void
    {
        if (!self::ready() || self::get('seeded_v1', false)) {
            return;
        }
        $lock = Cache::lock('hiring.seed', 20);
        if (!$lock->get()) {
            return;
        }
        try {
            if (self::get('seeded_v1', false)) {
                return;
            }
            DB::transaction(function () {
                $ids = [];
                $i = 0;
                foreach (HiringSeed::categories() as $slug => $name) {
                    $row = DB::table('hiring_categories')->where('slug', $slug)->first();
                    $ids[$slug] = $row ? (int) $row->id : (int) DB::table('hiring_categories')->insertGetId([
                        'name' => $name, 'slug' => $slug, 'active' => 1, 'sort_order' => $i, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $i++;
                }
                if (!DB::table('hiring_criteria')->exists()) {
                    foreach (HiringSeed::criteria() as $n => [$name, $hint, $weight]) {
                        DB::table('hiring_criteria')->insert([
                            'category_id' => null, 'name' => $name, 'hint' => $hint, 'weight' => $weight, 'active' => 1,
                            'sort_order' => $n, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
                if (!DB::table('hiring_questions')->exists()) {
                    $n = 0;
                    foreach (HiringSeed::questions() as $slug => $list) {
                        $cat = $slug === '*' ? null : ($ids[$slug] ?? null);
                        foreach ($list as [$topic, $level, $q, $a]) {
                            DB::table('hiring_questions')->insert([
                                'category_id' => $cat, 'topic' => $topic, 'question' => $q, 'answer' => $a, 'level' => $level,
                                'active' => 1, 'sort_order' => $n++, 'created_at' => now(), 'updated_at' => now(),
                            ]);
                        }
                    }
                }
            });
            self::put('seeded_v1', true);
        } finally {
            $lock->release();
        }
    }
}
