<?php

namespace App\Services;

/**
 * Plain-language summary lines for the HR feedback results ("You need improvement in ..."), built from the
 * averages by fixed rules. No AI: many pre-written sentence variants per situation, picked deterministically
 * from the numbers themselves (so the text is stable between page loads, but reads differently as the scores change).
 */
class HrFeedbackInsights
{
    /** What each question is about, used inside the sentences. */
    private const FOCUS = [
        'overall' => 'the overall experience people have with HR',
        'satisfaction' => 'how supportive HR feels when someone brings a question or concern',
        'communication' => 'the clarity of announcements, policies and updates',
        'response' => 'how quickly people get a reply from HR',
        'resolution' => 'closing out leave, document and query requests on time',
    ];

    /** One practical suggestion per area (a couple of variants each). */
    private const ACTIONS = [
        'overall' => ['Check in with a few people from different teams and ask what one thing would make HR easier to work with.'],
        'satisfaction' => ['Make it clear who to approach for what, and follow up personally after a concern is raised.', 'A friendly follow-up after each conversation goes a long way here.'],
        'communication' => ['Send short, plain updates and repeat important policy changes in more than one place.', 'Shorter announcements with a clear "what changes for me" line tend to land better.'],
        'response' => ['Agree on a reply time (for example, the same working day) and acknowledge requests quickly even if the answer takes longer.', 'A quick "received, working on it" message already improves how fast HR feels.'],
        'resolution' => ['Keep a simple list of open requests and review it every day so nothing stays pending.', 'Close the loop with the person once a request is done, so they are never left guessing.'],
    ];

    /** Deterministic pick: same input, same sentence. */
    private static function pick(array $options, int $seed): string
    {
        return $options[abs($seed) % count($options)];
    }

    /**
     * @param  array<int, array>  $questions  rows with key, label, average (1-5 or null)
     * @param  int  $submitted  how many people answered
     * @param  int  $comments  how many written comments
     * @return array<int, array{tone: string, text: string}>  tone: good | warn | info
     */
    public static function lines(array $questions, int $submitted, int $comments = 0): array
    {
        $rated = array_values(array_filter($questions, fn ($q) => ($q['average'] ?? null) !== null));
        if (empty($rated) || $submitted <= 0) {
            return [['tone' => 'info', 'text' => 'There is no feedback to summarise yet. A summary will appear here as soon as people start answering.']];
        }

        $seed = $submitted;
        foreach ($rated as $q) {
            $seed += (int) round($q['average'] * 10);
        }
        $avg = array_sum(array_column($rated, 'average')) / count($rated);
        $out = [];

        // 1) Overall verdict
        if ($avg >= 4.5) {
            $out[] = ['tone' => 'good', 'text' => self::pick([
                'People are really happy with HR. This is excellent feedback, so keep doing what you are doing.',
                'The overall picture is excellent. The team clearly feels well looked after by HR.',
                'Outstanding results: almost every area is rated very highly.',
            ], $seed)];
        } elseif ($avg >= 4.0) {
            $out[] = ['tone' => 'good', 'text' => self::pick([
                'Feedback is positive overall. People are happy with HR, with a few areas that can still get better.',
                'A good result: the team is generally satisfied with how HR is doing.',
                'Things look healthy. Most people feel HR is doing a good job.',
            ], $seed)];
        } elseif ($avg >= 3.3) {
            $out[] = ['tone' => 'info', 'text' => self::pick([
                'The feedback is mixed. Some things work well, and some clearly need attention.',
                'Overall the result is decent, but there is clear room to do better.',
                'People are fairly satisfied, though not yet impressed. A few focused improvements can change that.',
            ], $seed)];
        } elseif ($avg >= 2.5) {
            $out[] = ['tone' => 'warn', 'text' => self::pick([
                'Many people feel HR is falling short. The areas below deserve prompt attention.',
                'The overall result is below where it should be, and improvements are needed in several places.',
                'People are telling you things need to improve. Treat the points below as the priority list.',
            ], $seed)];
        } else {
            $out[] = ['tone' => 'warn', 'text' => self::pick([
                'The feedback is quite critical. There is a real need for improvement across most areas, starting now.',
                'Scores are low across the board. This is a strong signal to change how HR works with the team.',
            ], $seed)];
        }

        $sorted = $rated;
        usort($sorted, fn ($a, $b) => $b['average'] <=> $a['average']);
        $label = fn ($q) => self::FOCUS[$q['key']] ?? strtolower($q['label']);

        // 2) Strengths
        $strong = array_values(array_filter($sorted, fn ($q) => $q['average'] >= 4.0));
        if (!empty($strong)) {
            $joined = implode(' and ', array_map($label, array_slice($strong, 0, 2)));
            $out[] = ['tone' => 'good', 'text' => self::pick([
                "Strong point: {$joined}. People clearly value this.",
                "You are doing well on {$joined}.",
                "Best rated: {$joined}. Keep this standard up.",
            ], $seed + 1)];
        }

        // 3) Needs improvement (lowest first) + 4) one practical tip
        $weak = array_values(array_filter(array_reverse($sorted), fn ($q) => $q['average'] < 3.5));
        if (!empty($weak)) {
            $names = array_map($label, array_slice($weak, 0, 3));
            $joined = count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names) : $names[0];
            $out[] = ['tone' => 'warn', 'text' => self::pick([
                "You need improvement in {$joined}.",
                "Improvement is needed in {$joined}.",
                "The team is asking for better {$joined}.",
                "Work on {$joined}: these are the lowest rated areas right now.",
            ], $seed + 2)];

            $tips = self::ACTIONS[$weak[0]['key']] ?? null;
            if ($tips) {
                $out[] = ['tone' => 'info', 'text' => 'Where to start: ' . self::pick($tips, $seed + 3)];
            }
        } elseif ($avg < 4.5) {
            $lowest = end($sorted);
            $out[] = ['tone' => 'info', 'text' => self::pick([
                'Nothing is rated poorly. The area with the most room to grow is ' . $label($lowest) . '.',
                'To get from good to great, look at ' . $label($lowest) . ', the lowest of your scores.',
            ], $seed + 2)];
        }

        // 5) Spread between best and worst
        if (count($sorted) > 1 && ($sorted[0]['average'] - end($sorted)['average']) >= 1.2) {
            $out[] = ['tone' => 'info', 'text' => self::pick([
                'There is a noticeable gap between your best and weakest areas, so levelling up the weak ones will lift the whole score.',
                'Scores vary quite a lot from one area to another. Bring the lowest up to the level of the best.',
            ], $seed + 4)];
        }

        // 6) Comments
        if ($comments > 0) {
            $out[] = ['tone' => 'info', 'text' => $comments === 1
                ? 'One person also wrote a comment. It is worth reading for specifics.'
                : "{$comments} people also wrote comments. Read them for specifics on what to change."];
        }

        return $out;
    }
}
