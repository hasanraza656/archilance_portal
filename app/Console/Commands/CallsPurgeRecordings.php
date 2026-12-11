<?php

namespace App\Console\Commands;

use App\Models\Call;
use App\Services\CallRecordings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Recordings kept on the call server live for a limited time (30 days by default). This removes the ones that are due:
 * the recorder deletes the video and its picture, and the meeting's recording is marked "expired" (the meeting itself,
 * its date and who was in it stay in the list). A recording that cannot be removed right now is simply tried again
 * tomorrow. Runs once a day.
 */
class CallsPurgeRecordings extends Command
{
    protected $signature = 'calls:purge-recordings {--dry-run}';
    protected $description = 'Delete meeting recordings kept on the call server once they are older than the retention period';

    public function handle(): int
    {
        if (!Schema::hasTable('calls') || !Schema::hasColumn('calls', 'recording_expires_at')) {
            return self::SUCCESS;
        }
        $due = Call::where('recording_store', 'vps')->where('recording_state', 'ready')
            ->whereNotNull('recording_expires_at')->where('recording_expires_at', '<=', now())->limit(200)->get();

        $removed = 0;
        $failed = 0;
        foreach ($due as $call) {
            if ($this->option('dry-run')) {
                $this->line("would remove {$call->code} ({$call->recording_path})");
                continue;
            }
            if (!CallRecordings::erase($call->recording_path)) {
                $failed++;
                continue;
            }
            if (Schema::hasColumn('calls', 'recording_thumb') && $call->recording_thumb) {
                CallRecordings::erase($call->recording_thumb);
            }
            $call->update(array_merge(
                ['recording_state' => 'expired', 'recording_path' => null, 'recording_size' => null],
                Schema::hasColumn('calls', 'recording_thumb') ? ['recording_thumb' => null] : []
            ));
            $removed++;
        }
        $this->info("Recordings removed: {$removed}" . ($failed ? ", will retry: {$failed}" : ''));

        return self::SUCCESS;
    }
}
