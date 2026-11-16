<?php

namespace App\Console\Commands;

use App\Services\CalendarSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Keeps every connected Google / Outlook calendar up to date (job and task due dates, approved leave, interviews that
 * were planned before someone connected). Safe to run often; it only changes what is different.
 */
class CalendarSyncRun extends Command
{
    protected $signature = 'calendar:sync {--budget=60}';
    protected $description = 'Sync connected calendars.';

    public function handle(): int
    {
        if (!CalendarSync::ready()) {
            $this->info('Calendar sync is not set up yet.');

            return self::SUCCESS;
        }
        $total = ['created' => 0, 'updated' => 0, 'deleted' => 0, 'failed' => 0];
        foreach (DB::table('calendar_connections')->where('status', '!=', 'revoked')->get() as $conn) {
            try {
                $r = CalendarSync::syncConnection($conn, (int) $this->option('budget'));
                foreach ($total as $k => $_) {
                    $total[$k] += $r[$k];
                }
            } catch (\Throwable $e) {
                \Log::info('Calendar sync failed for connection ' . $conn->id . ': ' . $e->getMessage());
            }
        }
        $this->info(json_encode($total));

        return self::SUCCESS;
    }
}
