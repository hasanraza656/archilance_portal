<?php

namespace App\Console\Commands;

use App\Services\HiringInterviews;
use Illuminate\Console\Command;

/**
 * Reminds the candidate, the interviewer and the HR team shortly before an interview starts (30 minutes by default,
 * changeable in the Hiring settings). Safe to run every few minutes: each interview is reminded once.
 */
class HiringInterviewReminders extends Command
{
    protected $signature = 'hiring:interview-reminders';
    protected $description = 'Send the "interview starts soon" reminders.';

    public function handle(): int
    {
        $n = HiringInterviews::remindDue();
        $this->info($n . ' reminder' . ($n === 1 ? '' : 's') . ' sent.');

        return self::SUCCESS;
    }
}
