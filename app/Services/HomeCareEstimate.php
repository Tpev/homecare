<?php

namespace App\Services;

/**
 * LoLo planning model. The activity points and visit scenarios are independent.
 * A score alone cannot tell us whether anyone is available to provide the help.
 */
final class HomeCareEstimate
{
    // Labels and calculation inputs share a single definition. Count visits, not tasks.
    private const VISITS = [
        'one' => ['Once a week', 1, 1],
        'few' => ['2–3 times a week', 2, 3],
        'most' => ['4–6 times a week', 4, 6],
        'daily' => ['Once a day', 7, 7],
        'twice' => ['Twice a day', 14, 14],
    ];

    private const LENGTHS = [
        'short' => ['A quick check-in', 'Conversation or a reminder', 0.5, 1],
        'routine' => ['One regular activity', 'Getting ready or preparing a meal', 1, 2],
        'combined' => ['Several activities together', 'Shopping, lunch and light cleaning', 2, 3],
        'extended' => ['A longer stretch of company', 'An outing or a break for a helper', 3, 5],
    ];

    public static function questions(): array
    {
        $coverage = [['value' => 'covered', 'label' => 'No gaps right now']];
        foreach (self::VISITS as $id => [$label]) {
            $coverage[] = ['value' => $id, 'label' => $label];
        }
        $coverage[] = ['value' => 'unknown', 'label' => 'It varies or I’m unsure'];

        $duration = [];
        foreach (self::LENGTHS as $id => [$label, $example, $low, $high]) {
            $duration[] = [
                'value' => $id, 'label' => $label, 'example' => $example,
                'time' => self::durationLabel($low, $high),
            ];
        }
        $duration[] = ['value' => 'unknown', 'label' => 'It varies or I’m unsure'];

        return [
            [
                'id' => 'coverage', 'icon' => 'calendar',
                'title' => 'How often is help missing?',
                'hint' => 'Think about a typical week for {person}. Count only times when help or company would be welcome and nobody can reliably be there.',
                'when' => ['id' => 'supervision', 'values' => ['steady', 'support']],
                'options' => $coverage,
            ],
            [
                'id' => 'duration', 'icon' => 'clock',
                'title' => 'What would a typical visit involve?',
                'hint' => 'Pick the closest example for each gap. Count things done together as one visit. The times are planning examples.',
                'when' => ['id' => 'coverage', 'values' => array_keys(self::VISITS)],
                'options' => $duration,
            ],
        ];
    }

    public static function score(array $answers): array
    {
        $counts = array_count_values(array_intersect_key($answers, HomeCareActivities::TASKS));
        $some = $counts['support'] ?? 0;
        $extensive = $counts['priority'] ?? 0;
        $unknown = $counts['unknown'] ?? 0;
        $total = count(HomeCareActivities::TASKS);
        $known = $total - $unknown;
        $max = 2 * $total;
        $low = $some + 2 * $extensive;
        $high = $low + 2 * $unknown;
        $display = match (true) {
            $known === 0 => 'Incomplete',
            $unknown > 0 => "{$low}–{$high}",
            default => (string) $low,
        };
        $explanation = match (true) {
            $known === 0 => 'No activities could be rated. Review a typical day together before scoring.',
            $unknown > 0 => "$known of $total activities rated. Each unsure answer adds 0–2 possible points.",
            $low === 0 => 'All 12 activities are managed independently, including with usual aids.',
            $some === 0 => "Extensive help with $extensive of $total activities.",
            $extensive === 0 => "Some help with $some of $total activities. No extensive help reported.",
            default => 'Help with '.($some + $extensive)." of $total activities, including extensive help with $extensive.",
        };
        if ($known === $total && $low > 0) {
            $personal = array_intersect_key($answers, array_flip(HomeCareActivities::PERSONAL_CARE));
            $explanation .= match (true) {
                ! array_diff($personal, ['steady']) => ' Personal care is independent.',
                in_array('priority', $personal, true) => ' This includes hands-on personal care.',
                default => ' This includes some personal care.',
            };
        }

        return compact('low', 'high', 'max', 'known', 'unknown', 'some', 'extensive', 'display', 'explanation');
    }

    // A report of no gaps is hard to interpret when essential daily help has no identified provider.
    public static function needsCoverageReview(array $answers): bool
    {
        return ($answers['coverage'] ?? null) === 'covered'
            && $answers['living'] === 'alone'
            && $answers['visits'] === 'never'
            && in_array('priority', [$answers['transfer'], $answers['toileting'], $answers['eating']], true);
    }

    public static function hours(array $answers): array
    {
        $coverage = $answers['coverage'] ?? 'unknown';
        $duration = $answers['duration'] ?? 'unknown';
        $review = ['low' => null, 'high' => null, 'display' => 'Review needed'];
        if (in_array($answers['supervision'], ['priority', 'unknown'], true)) {
            return $review + [
                'basis' => $answers['supervision'] === 'priority'
                    ? 'Unpredictable or continuous needs can fall between visits.'
                    : 'It’s unclear whether scheduled visits would be enough.',
                'note' => 'Ask a care professional to review daytime and overnight needs before setting hours.',
            ];
        }
        if (self::needsCoverageReview($answers)) {
            return $review + [
                'basis' => 'No gaps were reported, but daily hands-on help is unconfirmed.',
                'note' => 'Map out who helps at each meal, bathroom trip and move between bed and chair.',
            ];
        }
        if ($coverage === 'covered') {
            return [
                'low' => 0, 'high' => 0, 'display' => '0 hrs',
                'basis' => 'No gaps reported in a typical week.',
                'note' => 'This assumes current help continues. Check that the arrangement still works for everyone.',
            ];
        }
        if ($coverage === 'unknown' || $duration === 'unknown') {
            return $review + [
                'basis' => $coverage === 'unknown'
                    ? 'The number of uncovered visits is unclear.'
                    : 'The length of a typical visit is unclear.',
                'note' => 'For a week, record when someone needs help, how long it takes and who is available.',
            ];
        }

        [, $fewest, $most] = self::VISITS[$coverage];
        [, , $shortest, $longest] = self::LENGTHS[$duration];
        $low = $fewest * $shortest;
        $high = $most * $longest;
        $visits = $fewest === $most ? (string) $fewest : "{$fewest}–{$most}";
        $basis = $visits.($most === 1 ? ' visit' : ' visits').' × '.self::durationLabel($shortest, $longest).' each.';

        return [
            'low' => $low, 'high' => $high, 'display' => "{$low}–{$high} hrs", 'basis' => $basis,
            'shortVisits' => $duration === 'short',
            'note' => 'Only uncovered time is included. This can be shared by willing family, friends or qualified paid help.',
        ];
    }

    private static function durationLabel(float $low, float $high): string
    {
        return $high === 1.0 ? '30–60 min' : "{$low}–{$high} hrs";
    }
}
