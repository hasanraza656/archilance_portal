<?php

namespace App\Support;

/**
 * The columns of the hiring board, left to right. The key is what is stored; label/hint/color are for the screen.
 * `lane` marks the two side lanes (not part of the main flow).
 */
class HiringStages
{
    /** @return array<int, array{key:string,label:string,hint:string,color:string,lane:bool}> */
    public static function all(): array
    {
        return [
            ['key' => 'to_contact', 'label' => 'To contact', 'hint' => 'New people we still need to reach', 'color' => 'slate', 'lane' => false],
            ['key' => 'contacted', 'label' => 'Contacted', 'hint' => 'We reached out, waiting for a reply', 'color' => 'sky', 'lane' => false],
            ['key' => 'interview_scheduled', 'label' => 'Interview scheduled', 'hint' => 'A date and time is fixed', 'color' => 'violet', 'lane' => false],
            ['key' => 'interview_done', 'label' => 'Interview done', 'hint' => 'Waiting for a decision', 'color' => 'amber', 'lane' => false],
            ['key' => 'test_task', 'label' => 'Test task', 'hint' => 'Given a task to complete', 'color' => 'orange', 'lane' => false],
            ['key' => 'passed', 'label' => 'Passed', 'hint' => 'Approved, ready for an offer', 'color' => 'emerald', 'lane' => false],
            ['key' => 'offer_sent', 'label' => 'Offer sent', 'hint' => 'Waiting for their answer', 'color' => 'teal', 'lane' => false],
            ['key' => 'hired', 'label' => 'Hired', 'hint' => 'Said yes. Add to the team when ready', 'color' => 'green', 'lane' => false],
            ['key' => 'talent_pool', 'label' => 'Good, not now', 'hint' => 'Great people to call again later', 'color' => 'indigo', 'lane' => true],
            ['key' => 'rejected', 'label' => 'Rejected', 'hint' => 'Not moving forward', 'color' => 'rose', 'lane' => true],
        ];
    }

    /** @return string[] */
    public static function keys(): array
    {
        return array_column(self::all(), 'key');
    }

    public static function valid(?string $key): bool
    {
        return $key !== null && in_array($key, self::keys(), true);
    }

    public static function label(?string $key): string
    {
        foreach (self::all() as $s) {
            if ($s['key'] === $key) {
                return $s['label'];
            }
        }

        return (string) $key;
    }
}
