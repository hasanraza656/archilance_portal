<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * A second email address for notifications.
 *
 * Why it exists: many people use a work address (@archilance.net) whose mailbox is not receiving mail right now, so
 * they miss every notification. With a second address on their account, every email the portal sends to their main
 * address is also sent to the second one (as a hidden copy). Nothing changes for people who do not add one.
 *
 * Everything here is inert until the "users_secondary_email" database update has been applied.
 */
class SecondaryEmail
{
    private static ?bool $has = null;

    public static function enabled(): bool
    {
        if (self::$has === null) {
            try {
                self::$has = Schema::hasColumn('users', 'secondary_email');
            } catch (\Throwable $e) {
                self::$has = false;
            }
        }

        return self::$has;
    }

    /** Tests (and the DB updater) can make the service look at the schema again. */
    public static function forget(): void
    {
        self::$has = null;
    }

    /** Customers and their team members never get these emails, so they are never asked. */
    public static function appliesTo(?User $u): bool
    {
        return $u && !in_array((int) $u->user_role, [4, 5], true);
    }

    /** @return string[] */
    public static function blockedDomains(): array
    {
        $raw = (string) env('SECONDARY_EMAIL_BLOCKED_DOMAINS', 'archilance.net');

        return array_values(array_filter(array_map(fn ($d) => strtolower(trim($d)), explode(',', $raw))));
    }

    /**
     * Check what was typed. Returns [clean address or null, plain-words problem or null]. Empty input clears the field.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function clean(?string $raw, ?User $user = null): array
    {
        $v = strtolower(trim((string) $raw));
        if ($v === '') {
            return [null, null];
        }
        if (strlen($v) > 190 || !filter_var($v, FILTER_VALIDATE_EMAIL)) {
            return [null, 'That does not look like an email address. It should look like name@gmail.com.'];
        }
        $domain = substr(strrchr($v, '@'), 1);
        if (in_array($domain, self::blockedDomains(), true)) {
            return [null, 'Please use a different email than your @' . $domain . ' one, such as your Gmail or Outlook.com address. That is the one that is not receiving mail.'];
        }
        if ($user && strtolower((string) $user->email) === $v) {
            return [null, 'This is already your main email. Please add a different one.'];
        }
        $taken = User::where('email', $v)->when($user, fn ($q) => $q->where('id', '!=', $user->id))->exists();
        if ($taken) {
            return [null, 'This address belongs to another account. Please use your own personal email.'];
        }

        return [$v, null];
    }

    /**
     * For the employee / profile edit forms: the columns to write when the form sent a second email.
     * A form that does not mention the field (an older portal) never changes it.
     *
     * @return array{fields: array<string, mixed>, problem: ?JsonResponse}
     */
    public static function fromRequest(Request $request, User $user): array
    {
        if (!self::enabled() || !$request->has('secondary_email')) {
            return ['fields' => [], 'problem' => null];
        }
        [$clean, $error] = self::clean($request->input('secondary_email'), $user);
        if ($error) {
            return ['fields' => [], 'problem' => response()->json(['message' => $error, 'errors' => ['secondary_email' => [$error]]], 422)];
        }

        return ['fields' => ['secondary_email' => $clean] + ($clean ? ['secondary_email_skipped_on' => null] : []), 'problem' => null];
    }

    /** The day the person's own clock shows (sent by the browser), so "tomorrow" means tomorrow for them. */
    public static function dayOf(?string $client): string
    {
        $server = Carbon::now();
        if ($client && preg_match('/^\d{4}-\d{2}-\d{2}$/', $client)) {
            try {
                $c = Carbon::createFromFormat('Y-m-d', $client)->startOfDay();
                if (abs($c->diffInDays($server->copy()->startOfDay(), false)) <= 1) {
                    return $c->toDateString();
                }
            } catch (\Throwable $e) {
                // fall through
            }
        }

        return $server->toDateString();
    }

    /** Show the reminder: no second email yet, and not skipped today. */
    public static function needsPrompt(User $u, ?string $today = null): bool
    {
        if (!self::enabled() || !self::appliesTo($u) || !empty($u->secondary_email)) {
            return false;
        }
        $skipped = $u->secondary_email_skipped_on ? Carbon::parse($u->secondary_email_skipped_on)->toDateString() : null;

        return $skipped !== self::dayOf($today);
    }

    /**
     * Mail hook: add each recipient's second address as a hidden copy. Never throws (a lookup problem must not stop an email).
     */
    public static function addCopies(Email $message): void
    {
        try {
            if (!self::enabled()) {
                return;
            }
            $have = [];
            foreach (['getTo', 'getCc', 'getBcc'] as $m) {
                foreach ($message->{$m}() as $a) {
                    $have[strtolower($a->getAddress())] = true;
                }
            }
            if (!$have) {
                return;
            }
            $rows = User::whereIn('email', array_keys($have))->whereNotNull('secondary_email')->where('secondary_email', '!=', '')
                ->whereNotIn('user_role', [4, 5])->get(['email', 'secondary_email']);
            $extra = [];
            foreach ($rows as $r) {
                $copy = strtolower(trim($r->secondary_email));
                if ($copy !== '' && !isset($have[$copy]) && filter_var($copy, FILTER_VALIDATE_EMAIL)) {
                    $extra[$copy] = new Address($copy);
                }
            }
            if ($extra) {
                $message->addBcc(...array_values($extra));
            }
        } catch (\Throwable $e) {
            // leave the email as it is
        }
    }
}
