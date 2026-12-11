<?php

namespace App\Console\Commands;

use App\Services\UpworkWidget;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Checks each connected phone's Upwork inbox (read-only) and pushes a silent "refresh" when what the widget shows has
 * changed: a new message arrived, or one was read. Runs from the scheduler every minute. Does nothing until
 * UPWORK_WIDGET_ENABLED=true and the database update is applied.
 */
class UpworkWidgetPoll extends Command
{
    protected $signature = 'upwork-widget:poll {--budget=50}';
    protected $description = 'Check connected Upwork inboxes and push widget refreshes.';

    public function handle(): int
    {
        if (!UpworkWidget::ready()) {
            return self::SUCCESS;
        }

        // One run at a time, even if a run takes longer than a minute.
        $lock = null;
        try {
            $lock = Cache::lock('upwork-widget-poll', 55);
            if (!$lock->get()) {
                return self::SUCCESS;
            }
        } catch (\Throwable $e) {
            $lock = null; // cache locks unavailable: still safe, runs are short and idempotent
        }

        $started = time();
        $budget = max(10, (int) $this->option('budget'));
        $polled = $changed = 0;

        $cfg = config('upwork_widget');
        $devices = DB::table(UpworkWidget::TABLE)->where('enabled', 1)->orderBy('last_polled_at')->get();
        foreach ($devices as $dev) {
            if (time() - $started >= $budget) {
                break;
            }
            $every = in_array($dev->status, ['auth_failed', 'scope_blocked'], true)
                ? $cfg['blocked_poll_seconds']
                : (($dev->last_seen_at && strtotime($dev->last_seen_at) < time() - 3 * 86400) ? $cfg['idle_poll_seconds'] : $cfg['poll_seconds']);
            // 5 s of slack so a minute-by-minute schedule does not skip a round
            if ($dev->last_polled_at && strtotime($dev->last_polled_at) > time() - ($every - 5)) {
                continue;
            }
            try {
                $polled++;
                if (UpworkWidget::poll($dev)) {
                    $changed++;
                }
            } catch (\Throwable $e) {
                \Log::warning('Upwork widget poll error: ' . $e->getMessage());
            }
        }

        $this->info("polled {$polled}, changed {$changed}");
        optional($lock)->release();

        return self::SUCCESS;
    }
}
