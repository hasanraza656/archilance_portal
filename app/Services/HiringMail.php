<?php

namespace App\Services;

/**
 * Sends a hiring email to someone who may not have a portal account (a candidate, an outside interviewer) or to a
 * staff member, with an optional calendar invitation attached. Uses the same professional template as every other
 * portal email. Never throws: a mail problem must not stop an interview from being scheduled.
 *
 * If the mail server refuses the message while the calendar file is attached, it is sent again without that file
 * (the email itself, with the join link, matters more than the calendar attachment).
 */
class HiringMail
{
    /** Why the last send failed (short, for the warning shown to HR). Null after a success. */
    public static ?string $lastError = null;

    /** @param array<int, array{data:string, name:string, mime:string}> $files extra attachments (for example the welcome guide) */
    public static function send(?string $toEmail, ?string $toName, string $subject, array $data, ?string $ics = null, string $icsMethod = 'REQUEST', array $files = []): bool
    {
        self::$lastError = null;
        $toEmail = trim((string) $toEmail);
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            self::$lastError = 'the email address does not look valid';

            return false;
        }
        if (empty($data['greetingName'])) {
            $first = trim((string) $toName);
            $data['greetingName'] = $first !== '' ? explode(' ', $first)[0] : 'there';
        }

        try {
            self::deliver($toEmail, $toName, $subject, $data, $ics, $icsMethod, $files);

            return true;
        } catch (\Throwable $e) {
            \Log::warning('Hiring email to ' . $toEmail . ' failed' . ($ics ? ' (with calendar file)' : '') . ': ' . $e->getMessage());
            self::$lastError = self::short($e->getMessage());
        }

        if ($ics) {
            try {
                self::deliver($toEmail, $toName, $subject, $data, null, $icsMethod, $files);
                \Log::info('Hiring email to ' . $toEmail . ' was sent without the calendar file after the first try failed.');
                self::$lastError = null;

                return true;
            } catch (\Throwable $e) {
                \Log::warning('Hiring email to ' . $toEmail . ' failed again (without calendar file): ' . $e->getMessage());
                self::$lastError = self::short($e->getMessage());
            }
        }

        return false;
    }

    private static function deliver(string $toEmail, ?string $toName, string $subject, array $data, ?string $ics, string $icsMethod, array $files): void
    {
        \Mail::send('mails.notification', $data, function ($m) use ($toEmail, $toName, $subject, $ics, $icsMethod, $files) {
            $m->from('info@archilance.net', 'Archilance LLC')->to($toEmail, $toName ?: null)->subject($subject);
            if ($ics) {
                $m->attachData($ics, 'interview.ics', ['mime' => 'text/calendar; charset=UTF-8; method=' . $icsMethod]);
            }
            foreach ($files as $f) {
                $m->attachData($f['data'], $f['name'], ['mime' => $f['mime']]);
            }
        });
    }

    private static function short(string $message): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $message));

        return mb_substr($message, 0, 160);
    }
}
