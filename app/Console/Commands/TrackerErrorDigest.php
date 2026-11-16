<?php

namespace App\Console\Commands;

use App\Models\TrackerErrorReport;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/**
 * One email per day to the support addresses with every problem the desktop tracker noticed on staff computers.
 * Nothing is sent when nobody had a problem. A person's day is emailed once; if the tracker later uploads more for
 * the same day it is included again in the next digest (marked "updated").
 *
 * Options:
 *   --to=EMAIL   send only to this address (testing) and do not mark anything as emailed
 *   --dry        print what would be sent, send nothing
 *   --resend     include reports that were already emailed (use with --to)
 */
class TrackerErrorDigest extends Command
{
    protected $signature = 'tracker:error-digest {--to=} {--dry} {--resend}';
    protected $description = 'Email the daily tracker problem report (only when there is something to report).';

    /** category key => [label, plain-language hint for whoever reads the report] */
    public const CATEGORIES = [
        'crash' => ['App crash / freeze', 'The tracker (or one of its windows) crashed, froze or hit an unexpected error.'],
        'session' => ['Work session', 'A session could not start, stop or sync, ended on its own, or the server stopped it.'],
        'idle' => ['Idle / activity time', 'Idle or activity time could not be measured or sent, so worked time may look wrong.'],
        'usage' => ['App usage / window tracking', 'The active window or app usage could not be read or uploaded (App Usage may have gaps).'],
        'screenshot' => ['Screenshots', 'A screenshot could not be captured, saved, uploaded or previewed.'],
        'sync' => ['Offline queue / sync', 'Data waiting to be sent could not be uploaded or was dropped.'],
        'network' => ['Network / server', 'Requests to the portal failed or timed out.'],
        'report' => ['Reports / PDF', 'Exporting the local work report failed.'],
        'update' => ['App update', 'Checking or installing an update failed.'],
        'other' => ['Other', 'Anything that did not fit the groups above.'],
    ];

    public function handle()
    {
        if (!Schema::hasTable('tracker_error_reports')) {
            return 0;
        }

        $to = trim((string) $this->option('to'));
        $recipients = $to !== '' ? [$to] : (array) config('tracker_errors.recipients', []);
        if (!$this->option('dry') && $to === '' && !config('tracker_errors.enabled', true)) {
            $this->housekeeping();

            return 0;
        }

        $query = TrackerErrorReport::query()->where('events_count', '>', 0)->where('log_date', '>=', now()->subDays(40)->toDateString());
        if (!$this->option('resend')) {
            $query->where(function ($q) {
                $q->whereNull('emailed_at')->orWhereColumn('updated_at', '>', 'emailed_at');
            });
        }
        $reports = $query->orderBy('log_date')->orderBy('user_name')->get();

        if ($reports->isEmpty()) {
            $this->info('No tracker problems to report.');
            $this->housekeeping();

            return 0;
        }

        $data = self::summarise($reports);
        $subject = sprintf(
            'Tracker problems: %d %s affected, %d %s (%s)',
            $data['users'],
            $data['users'] === 1 ? 'person' : 'people',
            $data['problems'],
            $data['problems'] === 1 ? 'problem' : 'problems',
            $data['range']
        );

        if ($this->option('dry')) {
            $this->info($subject);
            $this->line('To: ' . implode(', ', $recipients));

            return 0;
        }
        if (!$recipients) {
            $this->warn('No recipients configured (TRACKER_ERROR_REPORT_EMAILS).');

            return 0;
        }

        $attachment = view('mails.tracker_errors_full', $data)->render();
        $sent = 0;
        foreach ($recipients as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            try {
                Mail::send('mails.tracker_errors', $data, function ($m) use ($address, $subject, $attachment, $data) {
                    $m->from('info@archilance.net', 'Archilance LLC')->to($address)->subject($subject);
                    $m->attachData($attachment, 'tracker-problems-' . $data['file_date'] . '.html', ['mime' => 'text/html; charset=UTF-8']);
                });
                $sent++;
            } catch (\Throwable $e) {
                \Log::warning('Tracker problem report to ' . $address . ' failed: ' . $e->getMessage());
                $this->warn('Could not send to ' . $address . ': ' . $e->getMessage());
            }
        }

        if ($sent > 0 && $to === '') {
            TrackerErrorReport::whereIn('id', $reports->pluck('id'))->update(['emailed_at' => now()]);
        }
        $this->info("Sent to {$sent} recipient(s).");
        $this->housekeeping();

        return 0;
    }

    /** Removes old stored reports so the table cannot grow forever. */
    private function housekeeping(): void
    {
        try {
            TrackerErrorReport::where('log_date', '<', now()->subDays((int) config('tracker_errors.keep_days', 60))->toDateString())->delete();
        } catch (\Throwable $e) {
            // best effort
        }
    }

    /**
     * Shapes the reports for the email views: totals, a count per category, and for every person their problems
     * (worst first).
     */
    public static function summarise($reports): array
    {
        $people = [];
        $byCat = [];
        $problems = 0;
        $occurrences = 0;
        $dates = [];

        foreach ($reports as $r) {
            $events = $r->eventList();
            usort($events, fn ($a, $b) => [($a['level'] ?? '') === 'error' ? 0 : 1, -($a['count'] ?? 1)] <=> [($b['level'] ?? '') === 'error' ? 0 : 1, -($b['count'] ?? 1)]);
            $dates[] = $r->log_date->toDateString();
            $problems += count($events);
            $occurrences += (int) $r->occurrences;
            foreach ($events as $e) {
                $c = isset(self::CATEGORIES[$e['cat'] ?? '']) ? $e['cat'] : 'other';
                $byCat[$c] = ($byCat[$c] ?? 0) + (int) ($e['count'] ?? 1);
            }
            $people[] = [
                'name' => $r->user_name ?: 'Unknown',
                'email' => $r->user_email,
                'user_id' => $r->user_id,
                'date' => $r->log_date->format('D, d M Y'),
                'version' => $r->app_version,
                'os' => $r->os,
                'updated' => $r->emailed_at !== null,
                'occurrences' => (int) $r->occurrences,
                'events' => $events,
            ];
        }
        arsort($byCat);
        sort($dates);
        $first = $dates[0] ?? now()->toDateString();
        $last = end($dates) ?: $first;

        return [
            'people' => $people,
            'users' => collect($people)->pluck('user_id')->unique()->count(),
            'problems' => $problems,
            'occurrences' => $occurrences,
            'byCat' => $byCat,
            'categories' => self::CATEGORIES,
            'range' => $first === $last ? Carbon::parse($first)->format('d M Y') : Carbon::parse($first)->format('d M') . ' – ' . Carbon::parse($last)->format('d M Y'),
            'file_date' => $last,
            'heading' => 'Tracker problems report',
            'preheader' => $problems . ' problem(s) noticed on staff computers.',
        ];
    }
}
