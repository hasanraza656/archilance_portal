<?php

namespace App\Services;

use App\Models\Call;
use App\Models\User;
use Carbon\Carbon;

/**
 * Invitation emails for meeting links: the same professional layout as every portal email, with the date, the
 * join button and (for scheduled meetings) a calendar file that opens in Google Calendar, Outlook and Apple Calendar.
 * People do not need an account: the link asks for a name. Never throws - a mail problem must not stop a meeting
 * from being created.
 */
class MeetingMail
{
    /** Why the last send failed (short). Null after a success. */
    public static ?string $lastError = null;

    public static function link(Call $call): string
    {
        return rtrim((string) config('calls.portal_url'), '/') . '/meet/' . $call->code;
    }

    /** "Thu 4 Dec 2026, 3:00 PM (Asia/Karachi)" in the host's time zone. */
    public static function whenText(Call $call): string
    {
        $tz = self::zone($call);

        return $call->scheduled_at->copy()->setTimezone($tz)->format('D j M Y, g:i A') . ' (' . $tz . ')';
    }

    private static function zone(Call $call): string
    {
        $tz = (string) ($call->timezone ?: config('app.timezone'));

        return in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : (string) config('app.timezone');
    }

    private static function ics(Call $call, string $method, string $hostEmail): ?string
    {
        if (!$call->scheduled_at) {
            return null;
        }

        return self::buildIcs($call, $method, $hostEmail);
    }

    /** RFC 5545 text escaping and folding (same rules as the hiring invitations). */
    private static function esc(string $s): string
    {
        return str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\\;", "\\,", "\\n", "\\n", "\\n"], $s);
    }

    private static function fold(string $line): string
    {
        $out = '';
        while (strlen($line) > 74) {
            $cut = 74;
            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                $cut--;
            }
            $out .= substr($line, 0, $cut) . "\r\n ";
            $line = substr($line, $cut);
        }

        return $out . $line;
    }

    public static function buildIcs(Call $call, string $method, ?string $organizerEmail = null): string
    {
        $start = $call->scheduled_at->copy()->utc();
        $end = $start->copy()->addMinutes(max(5, (int) ($call->duration_min ?: 60)));
        $title = $call->title ?: 'Archilance meeting';
        $url = self::link($call);
        $desc = trim(($call->description ? $call->description . "\n\n" : '') . 'Join the meeting: ' . $url . "\nNo account needed: open the link and enter your name.");
        $lines = [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Archilance//Meetings//EN', 'CALSCALE:GREGORIAN', 'METHOD:' . $method,
            'BEGIN:VEVENT',
            'UID:meeting-' . $call->code . '@archilance',
            'SEQUENCE:' . (int) $call->invite_seq,
            'DTSTAMP:' . Carbon::now('UTC')->format('Ymd\THis\Z'),
            'DTSTART:' . $start->format('Ymd\THis\Z'),
            'DTEND:' . $end->format('Ymd\THis\Z'),
            'SUMMARY:' . self::esc($title),
            'DESCRIPTION:' . self::esc($desc),
            'URL:' . $url,
            'LOCATION:' . self::esc($url),
            'STATUS:' . ($method === 'CANCEL' ? 'CANCELLED' : 'CONFIRMED'),
        ];
        if ($organizerEmail) {
            $lines[] = 'ORGANIZER;CN=Archilance:mailto:' . $organizerEmail;
        }
        if ($method !== 'CANCEL') {
            array_push($lines, 'BEGIN:VALARM', 'TRIGGER:-PT10M', 'ACTION:DISPLAY', 'DESCRIPTION:Meeting starts soon', 'END:VALARM');
        }
        array_push($lines, 'END:VEVENT', 'END:VCALENDAR');

        return implode("\r\n", array_map([self::class, 'fold'], $lines)) . "\r\n";
    }

    /**
     * @param  'invite'|'update'|'cancel'  $kind
     * @return bool delivered (or handed to the mail server)
     */
    public static function send(Call $call, User $host, string $email, string $kind = 'invite'): bool
    {
        self::$lastError = null;
        $email = trim($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            self::$lastError = 'the email address does not look valid';

            return false;
        }
        $title = $call->title ?: 'Meeting';
        $scheduled = (bool) $call->scheduled_at;
        $link = self::link($call);
        $hostName = $host->name ?: 'Archilance';

        $details = [['label' => 'Meeting', 'value' => $title]];
        if ($scheduled) {
            $details[] = ['label' => 'When', 'value' => self::whenText($call)];
            $details[] = ['label' => 'Duration', 'value' => (int) ($call->duration_min ?: 60) . ' minutes'];
        } else {
            $details[] = ['label' => 'When', 'value' => 'Now: the meeting is open'];
        }
        $details[] = ['label' => 'Host', 'value' => $hostName];

        $intro = match ($kind) {
            'cancel' => e($hostName) . ' cancelled this meeting. You do not need to do anything.',
            'update' => e($hostName) . ' changed the details of this meeting. The new details are below.',
            default => e($hostName) . ' invited you to a video meeting.' . ($call->description ? '<br><br>' . nl2br(e($call->description)) : ''),
        };
        $data = [
            'emoji' => $kind === 'cancel' ? '🚫' : '📹',
            'heading' => match ($kind) { 'cancel' => 'Meeting cancelled', 'update' => 'Meeting updated', default => $scheduled ? "You're invited: {$title}" : "Join now: {$title}" },
            'greetingName' => 'there',
            'intro' => $intro,
            'details' => $details,
            'signoff' => $kind === 'cancel' ? null : 'No account is needed. Open the link, type your name and join. It works on a computer, a tablet or a phone.',
        ];
        if ($kind !== 'cancel') {
            $data['cta'] = ['text' => $scheduled ? 'Open the meeting' : 'Join the meeting', 'url' => $link];
        }
        $subject = match ($kind) {
            'cancel' => 'Cancelled: ' . $title,
            'update' => 'Updated: ' . $title . ($scheduled ? ' - ' . self::whenText($call) : ''),
            default => ($scheduled ? 'Invitation: ' : 'Join now: ') . $title . ($scheduled ? ' - ' . self::whenText($call) : ''),
        };
        $ics = self::ics($call, $kind === 'cancel' ? 'CANCEL' : 'REQUEST', (string) config('mail.from.address', 'info@archilance.net'));

        try {
            self::deliver($email, $subject, $data, $ics, $kind === 'cancel' ? 'CANCEL' : 'REQUEST');

            return true;
        } catch (\Throwable $e) {
            \Log::warning("Meeting email to {$email} failed" . ($ics ? ' (with calendar file)' : '') . ': ' . $e->getMessage());
            self::$lastError = mb_substr(trim(preg_replace('/\s+/', ' ', $e->getMessage())), 0, 160);
        }
        if ($ics) {
            try {
                self::deliver($email, $subject, $data, null, 'REQUEST');
                self::$lastError = null;

                return true;
            } catch (\Throwable $e) {
                self::$lastError = mb_substr(trim(preg_replace('/\s+/', ' ', $e->getMessage())), 0, 160);
            }
        }

        return false;
    }

    private static function deliver(string $email, string $subject, array $data, ?string $ics, string $method): void
    {
        \Mail::send('mails.notification', $data, function ($m) use ($email, $subject, $ics, $method) {
            $m->from(config('mail.from.address', 'info@archilance.net'), config('mail.from.name', 'Archilance LLC'))->to($email)->subject($subject);
            if ($ics) {
                $m->attachData($ics, 'meeting.ics', ['mime' => 'text/calendar; charset=UTF-8; method=' . $method]);
            }
        });
    }

    /**
     * Normalise a list typed or pasted by a person: trimmed, lower-case, valid, no duplicates, at most $max.
     *
     * @return array{0: string[], 1: string[]} valid emails, rejected text
     */
    public static function cleanEmails(mixed $raw, int $max = 50): array
    {
        $list = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY);
        $ok = [];
        $bad = [];
        foreach ($list as $item) {
            $e = mb_strtolower(trim((string) $item));
            if ($e === '') {
                continue;
            }
            if (filter_var($e, FILTER_VALIDATE_EMAIL) && mb_strlen($e) <= 190) {
                $ok[$e] = $e;
            } else {
                $bad[] = mb_substr($e, 0, 60);
            }
        }

        return [array_slice(array_values($ok), 0, $max), $bad];
    }
}
