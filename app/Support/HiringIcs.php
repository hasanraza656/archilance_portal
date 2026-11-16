<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * A calendar invitation (.ics) that opens in Google Calendar, Outlook and Apple Calendar with "Add to calendar".
 * Times are written in UTC, so every calendar shows them correctly in the reader's own time zone.
 */
class HiringIcs
{
    private static function esc(string $s): string
    {
        return str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\\;", "\\,", "\\n", "\\n", "\\n"], $s);
    }

    /** RFC 5545 asks for lines of at most 75 bytes, continued with a leading space. */
    private static function fold(string $line): string
    {
        $out = '';
        while (strlen($line) > 74) {
            $cut = 74;
            // do not cut inside a multi-byte character
            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                $cut--;
            }
            $out .= substr($line, 0, $cut) . "\r\n ";
            $line = substr($line, $cut);
        }

        return $out . $line;
    }

    /**
     * @param string $method REQUEST (new / changed) or CANCEL
     */
    public static function make(int $id, Carbon $startsAtUtc, int $minutes, string $title, string $description, string $url, string $method = 'REQUEST', int $sequence = 0, ?string $organizerEmail = null): string
    {
        $start = $startsAtUtc->copy()->utc();
        $end = $start->copy()->addMinutes(max(5, $minutes));
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Archilance//Hiring//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:' . $method,
            'BEGIN:VEVENT',
            'UID:hiring-interview-' . $id . '@archilance',
            'SEQUENCE:' . $sequence,
            'DTSTAMP:' . Carbon::now('UTC')->format('Ymd\THis\Z'),
            'DTSTART:' . $start->format('Ymd\THis\Z'),
            'DTEND:' . $end->format('Ymd\THis\Z'),
            'SUMMARY:' . self::esc($title),
            'DESCRIPTION:' . self::esc($description),
            'URL:' . $url,
            'LOCATION:' . self::esc('Online (video link in the invitation)'),
            'STATUS:' . ($method === 'CANCEL' ? 'CANCELLED' : 'CONFIRMED'),
        ];
        if ($organizerEmail) {
            $lines[] = 'ORGANIZER;CN=Archilance:mailto:' . $organizerEmail;
        }
        if ($method !== 'CANCEL') {
            // a reminder 15 minutes before, in the person's own calendar
            array_push($lines, 'BEGIN:VALARM', 'TRIGGER:-PT15M', 'ACTION:DISPLAY', 'DESCRIPTION:Interview starts soon', 'END:VALARM');
        }
        array_push($lines, 'END:VEVENT', 'END:VCALENDAR');

        return implode("\r\n", array_map([self::class, 'fold'], $lines)) . "\r\n";
    }
}
