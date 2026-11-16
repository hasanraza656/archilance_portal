<?php

namespace App\Console\Commands;

use App\Services\ThreadDigest;
use Illuminate\Console\Command;

/** Sends one digest for job chat / task comment messages that stayed unread - see App\Services\ThreadDigest for the rules. */
class ThreadEmailDigest extends Command
{
    protected $signature = 'thread:email-digest';

    protected $description = 'Email a single digest to staff with job chat / task comment messages that stayed unread (never one email per message).';

    public function handle(ThreadDigest $digest): int
    {
        $sent = $digest->run();
        $this->info("Thread digests sent: {$sent}");

        return self::SUCCESS;
    }
}
