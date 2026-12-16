<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class HomeCareAssessment
{
    private const PEOPLE = [
        'self' => 'you',
        'mother' => 'your mother',
        'father' => 'your father',
        'partner' => 'your partner',
        'other' => 'your loved one',
    ];

    private const STATUS = [
        'steady' => 'On track',
        'support' => 'Some support',
        'priority' => 'Priority',
        'unknown' => 'To explore',
    ];

    private const LEVELS = [
        'steady' => 'Independent',
        'support' => 'Some help',
        'priority' => 'Extensive help',
        'unknown' => 'Unsure',
    ];

    private const CONTEXT = [
        'company' => [
            'name' => 'Time together', 'icon' => 'users',
            'title' => 'Would {person} like more company?',
            'hint' => 'Think about meaningful time together, even if people already visit often.',
            'choices' => [
                'steady' => ['No, the balance feels right', 'The amount of company feels right.', 'Keep the balance of quiet time and conversation that feels comfortable.'],
                'support' => ['A little more would be nice', 'More time together would be welcome.', 'Try a recurring coffee date or a call with a favorite person.'],
                'priority' => ['Yes, loneliness is a frequent concern', 'Loneliness is a frequent concern.', 'Make regular time for a shared interest, a local group or a companion visit.'],
                'unknown' => ['I’m not sure', 'The preferred amount of company is unclear.', 'Talk about which kinds of company feel most enjoyable.'],
            ],
        ],
        'helpers' => [
            'name' => 'Support network', 'icon' => 'heart-handshake',
            'title' => 'How is the current support working?',
            'hint' => 'Think about how easy it is for friends, family or caregivers to keep up.',
            'when' => ['id' => 'visits', 'values' => ['daily', 'often', 'weekly', 'rarely', 'unknown']],
            'choices' => [
                'steady' => ['It works well for everyone', 'The current arrangement feels sustainable.', 'Agree on a backup in case someone needs time off.'],
                'support' => ['It’s a stretch some weeks', 'The people helping have little room to spare.', 'Ask someone else to take over one predictable errand each week.'],
                'priority' => ['It’s too much to manage', 'There are gaps in support or too much rests on the people helping.', 'Arrange backup for essential tasks and a break for anyone who needs one.'],
                'unknown' => ['I’m not sure', 'The workload for people helping is unclear.', 'Ask each person which commitments still feel realistic.'],
            ],
        ],
        'supervision' => [
            'name' => 'Time alone', 'icon' => 'house',
            'title' => 'Can {person} safely spend time alone?',
            'hint' => 'Think about calling for help, using appliances, finding the way home and any needs overnight.',
            'choices' => [
                'steady' => ['Yes, without someone checking in', 'Time alone feels manageable.', 'Keep a reliable way to reach someone nearby.'],
                'support' => ['Yes, with check-ins at planned times', 'Planned check-ins are part of the routine.', 'Agree who will check in and what to do if a call goes unanswered.'],
                'priority' => ['Help can’t wait for a scheduled visit', 'Help may be needed at unpredictable times or around the clock.', 'Arrange reliable coverage and ask a professional to review the plan.'],
                'unknown' => ['I’m not sure', 'Safety between visits is unclear.', 'Check who can be there while you review day and night needs.'],
            ],
        ],
        'safety' => [
            'name' => 'Home safety', 'icon' => 'shield',
            'title' => 'Any falls or close calls recently?',
            'hint' => 'Think about the past three months. If someone is in immediate danger, call 911 in the U.S. now.',
            'choices' => [
                'steady' => ['No falls or close calls', 'No recent falls or close calls were reported.', 'Keep a light within reach at night and clear clutter from walkways.'],
                'support' => ['A close call or feeling unsteady', 'Staying steady has been a concern.', 'Note when and where it happened and share that with a health professional.'],
                'priority' => ['One or more falls', 'You reported a recent fall.', 'Tell a health professional about the fall and ask for help reviewing safety at home.'],
                'unknown' => ['I’m not sure', 'Recent falls or close calls are unconfirmed.', 'Ask specifically about slips, trips and moments of feeling unsteady.'],
            ],
        ],
        'changes' => [
            'name' => 'Recent changes', 'icon' => 'trending-up',
            'title' => 'Has daily life changed for {person}?',
            'hint' => 'Compare an ordinary day now with one a few months ago.',
            'choices' => [
                'steady' => ['About the same or easier', 'Everyday tasks feel similar or easier than before.', 'Keep track of what’s working so it’s easier to spot a change.'],
                'support' => ['Some things are getting harder', 'A few routines are becoming more difficult.', 'Choose one recent change and ask what would make it easier.'],
                'priority' => ['Much more help is needed now', 'The need for help has grown considerably.', 'Write down what changed and when, then discuss it promptly with a health professional.'],
                'unknown' => ['I’m not sure', 'There isn’t enough information to compare routines over time.', 'Ask what feels different now compared with a few months ago.'],
            ],
        ],
    ];

    private const VISITS = [
        'daily' => ['Every day', 'There’s company every day.'],
        'often' => ['Several times a week', 'There’s company several times a week.'],
        'weekly' => ['About once a week', 'There’s usually one visit a week.'],
        'rarely' => ['Less than once a week', 'Visits are less frequent than weekly.'],
        'never' => ['No regular visits', 'There are no regular visits.'],
        'unknown' => ['I’m not sure', 'Visit frequency is unclear.'],
    ];

    // A personal goal guides the follow-up conversation. It carries no points.
    private const GOALS = [
        'independence' => ['Doing as much as possible independently', 'Which routines still feel comfortable to do independently? Where would a little help be welcome?'],
        'safety' => ['Feeling safer at home', 'Which moments still feel unsafe, including at night? Discuss those with a care professional.'],
        'routine' => ['Keeping up with meals and everyday tasks', 'Which meals, errands or other tasks still get missed? Adjust timing around the hardest part of the day.'],
        'company' => ['Having more time with others', 'Did visits leave enough time for conversation or a favorite activity? Set a date for the next one.'],
        'relief' => ['Giving family caregivers a break', 'Did the usual helper get a real break? Agree on one responsibility someone else can cover regularly.'],
        'unknown' => ['I’m not sure yet', 'Talk through a typical day together. What would make the biggest difference at home?'],
    ];

    public static function sampleAnswers(): array
    {
        return [
            'subject' => 'mother', 'living' => 'alone',
            'meals' => 'support', 'household' => 'priority', 'travel' => 'priority', 'medication' => 'support',
            'visits' => 'weekly', 'company' => 'support', 'helpers' => 'support',
            'supervision' => 'steady', 'safety' => 'steady', 'changes' => 'steady',
            'goal' => 'relief', 'coverage' => 'few', 'duration' => 'combined',
        ] + array_fill_keys(array_keys(HomeCareActivities::TASKS), 'steady');
    }

    public function questions(): array
    {
        $questions = [
            [
                'id' => 'subject', 'icon' => 'heart',
                'title' => 'Who is this assessment for?',
                'hint' => 'We’ll tailor the questions and report to the person you have in mind.',
                'options' => [
                    ['value' => 'self', 'label' => 'Myself', 'icon' => 'self'],
                    ['value' => 'mother', 'label' => 'My mother', 'icon' => 'mother'],
                    ['value' => 'father', 'label' => 'My father', 'icon' => 'father'],
                    ['value' => 'partner', 'label' => 'My partner', 'icon' => 'partner'],
                    ['value' => 'other', 'label' => 'Someone else', 'icon' => 'other'],
                ],
            ],
            [
                'id' => 'living', 'icon' => 'house',
                'title' => 'Who lives with {person}?',
                'hint' => 'Choose the arrangement that fits most nights of the week.',
                'options' => [
                    ['value' => 'alone', 'label' => 'No one else'],
                    ['value' => 'shared', 'label' => 'A partner, family or housemate'],
                    ['value' => 'caregiver', 'label' => 'A live-in caregiver'],
                    ['value' => 'varies', 'label' => 'It varies'],
                    ['value' => 'unknown', 'label' => 'I’m not sure'],
                ],
            ],
        ];

        $levels = [];
        foreach (self::LEVELS as $value => $label) {
            $levels[] = compact('value', 'label');
        }
        foreach (HomeCareActivities::GROUPS as $group => $definition) {
            foreach ($definition['ids'] as $id) {
                $task = HomeCareActivities::TASKS[$id];
                $questions[] = [
                    'id' => $id, 'title' => $task['name'], 'hint' => $task['hint'],
                    'group' => $group, 'icon' => $task['icon'], 'options' => $levels,
                ];
            }
        }

        $questions[] = [
            'id' => 'visits', 'icon' => 'users',
            'title' => 'How often does someone visit {person}?',
            'hint' => 'Count time together in person with friends, family or a caregiver, including people who live there.',
            'options' => $this->options(self::VISITS),
        ];
        foreach (self::CONTEXT as $id => $topic) {
            $question = ['id' => $id] + array_intersect_key($topic, array_flip(['icon', 'title', 'hint', 'when']));
            $question['options'] = $this->options($topic['choices']);
            $questions[] = $question;
        }

        $questions[] = [
            'id' => 'goal', 'icon' => 'heart',
            'title' => 'What matters most to {person} right now?',
            'hint' => 'Choose one priority to guide the plan. If you’re answering for someone else, ask what they would like to keep doing or change.',
            'options' => $this->options(self::GOALS),
        ];

        return array_merge($questions, HomeCareEstimate::questions());
    }

    /** Keep each activity individually answerable, with three related activities per screen. */
    public function steps(): array
    {
        $steps = [];
        foreach ($this->questions() as $question) {
            if (! isset($question['group'])) {
                $steps[$question['id']] = $question;

                continue;
            }

            $group = $question['group'];
            $steps[$group] ??= ['id' => $group] + HomeCareActivities::GROUPS[$group];
            $steps[$group]['activities'][] = $question;
        }

        return array_values($steps);
    }

    private function options(array $choices): array
    {
        $options = [];
        foreach ($choices as $value => [$label]) {
            $options[] = compact('value', 'label');
        }

        return $options;
    }

    public function validateAnswers(array $answers): array
    {
        $validated = [];
        foreach ($this->questions() as $question) {
            $id = $question['id'];
            $when = $question['when'] ?? null;
            if ($when && ! in_array($validated[$when['id']] ?? null, $when['values'], true)) {
                continue;
            }
            if (! in_array($answers[$id] ?? null, array_column($question['options'], 'value'), true)) {
                throw ValidationException::withMessages(['answers.'.$id => 'Choose one of the available answers.']);
            }
            $validated[$id] = $answers[$id];
        }

        if (array_diff_key($answers, $validated)) {
            throw ValidationException::withMessages(['answers' => 'Please review your answers and try again.']);
        }

        return $validated;
    }

    public function report(array $answers): array
    {
        $person = self::PEOPLE[$answers['subject']];
        $areas = [];
        $tasks = [];
        foreach (HomeCareActivities::GROUPS as $group => $definition) {
            $section = in_array($group, ['moving', 'care'], true) ? 'Personal care' : 'Independent living';
            foreach ($definition['ids'] as $id) {
                $task = HomeCareActivities::TASKS[$id];
                $level = $answers[$id];
                $tasks[$id] = $level;
                [$description, $action] = $task['choices'][$level];
                $areas[$id] = [
                    'section' => $section, 'name' => $task['name'], 'icon' => $task['icon'],
                    'level' => $level, 'status' => self::LEVELS[$level],
                    'description' => $description, 'action' => $action,
                ];
            }
        }
        foreach (self::CONTEXT as $id => $topic) {
            if (! isset($answers[$id])) {
                continue;
            }
            $level = $answers[$id];
            [, $description, $action] = $topic['choices'][$level];
            if ($id === 'company') {
                $description = self::VISITS[$answers['visits']][1].' '.$description;
            }
            $areas[$id] = [
                'section' => 'Support and safety', 'name' => $topic['name'], 'icon' => $topic['icon'],
                'level' => $level, 'status' => self::STATUS[$level],
                'description' => $description, 'action' => $action,
            ];
        }

        $score = HomeCareEstimate::score($answers);
        $hours = HomeCareEstimate::hours($answers);
        $safety = $this->safety($answers);

        // Start with extensive help, then partial help. One critical need matters even at a low total.
        $needs = array_merge(array_keys($tasks, 'priority', true), array_keys($tasks, 'support', true));
        $focus = implode(' and ', array_map(
            fn (string $id) => match ($id) {
                'household' => 'chores',
                'travel' => 'errands',
                'transfer' => 'getting up from bed or a chair',
                'phone' => 'calling for help',
                'finances' => 'bills',
                'medication' => 'medication routines',
                default => strtolower($areas[$id]['name']),
            },
            array_slice($needs, 0, 2)
        ));
        [$headline, $summary] = $this->recommendation($answers, $hours, $score, $person, $focus);
        $steps = $this->week($answers, $areas, $needs, $hours, $safety);
        $concerns = array_diff(array_column($areas, 'level'), ['steady']);
        $revisit = ($concerns || $hours['high'] !== 0
            ? 'Check in after one week. '
            : 'Check in again in a few months, or sooner if things change. ')
            .self::GOALS[$answers['goal']][1];

        return compact('person', 'headline', 'summary', 'score', 'hours', 'steps', 'revisit', 'safety')
            + ['areas' => array_values($areas)];
    }

    private function safety(array $answers): ?string
    {
        $messages = [];
        if ($answers['supervision'] === 'priority') {
            $messages[] = 'Arrange reliable supervision now and seek a professional assessment promptly.';
        } elseif ($answers['supervision'] === 'unknown') {
            $messages[] = 'Check safety between visits with a care professional before relying on time alone.';
        } elseif (HomeCareEstimate::needsCoverageReview($answers)) {
            $messages[] = 'Confirm who can provide hands-on help throughout the day. Review gaps with a care professional promptly.';
        }
        if (in_array($answers['safety'], ['priority', 'support'], true)) {
            $messages[] = 'Tell a health professional about recent falls or unsteadiness.';
        }
        if ($answers['changes'] === 'priority') {
            $messages[] = 'Discuss the loss of daily abilities with a clinician promptly.';
        }
        if (! $messages) {
            return null;
        }

        return implode(' ', $messages).' In immediate danger, call 911 in the U.S.';
    }

    private function recommendation(array $answers, array $hours, array $score, string $person, string $focus): array
    {
        $help = $focus ? 'Focus first on '.$focus.'. ' : '';
        $strain = in_array($answers['helpers'] ?? null, ['priority', 'support'], true);
        $company = in_array($answers['company'], ['priority', 'support'], true);
        if ($answers['supervision'] === 'priority') {
            return ['Plan for help between visits', "Scheduled visits alone may leave gaps for $person. Ask a clinician or care manager to assess when someone needs to be present, including overnight."];
        }
        if (HomeCareEstimate::needsCoverageReview($answers)) {
            return ['Confirm daily hands-on help', $help."You described extensive personal care for $person, living alone with no regular visits. Check who is there when these tasks come up."];
        }
        if (in_array($answers['safety'], ['priority', 'support'], true) || $answers['changes'] === 'priority') {
            return ['Review safety before setting a schedule', $help."Recheck the help available for $person with a clinician. Recent changes or falls can matter even when daily activities are going well."];
        }
        if ($hours['low'] === null) {
            return ['Check the gaps before setting hours', $help."Review a typical day and night for $person, including what happens if a helper cannot come. A professional can help assess the times still in question."];
        }
        if ($hours['high'] === 0) {
            return match (true) {
                $strain => ['Make a backup plan for caregivers', "Help is currently covered for $person, but the arrangement sounds stretched. Discuss a regular break before taking on more commitments."],
                $score['unknown'] > 0 || in_array('unknown', array_diff_key($answers, ['goal' => true]), true) => ['Check the unanswered areas', "You reported no gaps for $person. Clarify uncertain activities and who helps before deciding whether the current plan is enough."],
                $company => ['Make more room for company', "The current help covers the week for $person. Set aside time for a shared interest or a call if more company would be welcome."],
                $answers['supervision'] === 'support' => ['Keep regular check-ins in place', $help."Current check-ins help make time alone manageable for $person. Agree on a backup if a visit or call falls through."],
                $answers['changes'] === 'support' => ['Keep an eye on changing needs', $help."You reported no gaps, but some activities are getting harder for $person. Check whether the current plan still works next week."],
                $focus !== '' => ['Keep the support already in place', "Current help for $person appears to cover the week. Confirm who can step in for $focus if the usual plan changes."],
                default => ['Extra home care may not be needed', "Day-to-day activities appear manageable for $person. Keep the routines that work and identify someone to call if things change."],
            };
        }

        $personalCare = in_array('priority', array_intersect_key($answers, array_flip(HomeCareActivities::PERSONAL_CARE)), true);
        $headline = match (true) {
            $personalCare => 'Consider hands-on home care',
            $answers['coverage'] === 'twice' => 'Plan for two visits a day',
            $answers['coverage'] === 'daily' => 'Daily support could help',
            $answers['coverage'] === 'most' => 'Consider support most days',
            $answers['coverage'] === 'one' => 'A weekly visit could help',
            default => 'A few weekly visits could help',
        };
        $summary = match (true) {
            $personalCare => $help."Ask a professional to review personal care for $person. The estimate covers only the gaps you identified.",
            $focus && $strain => $help."Regular home care could give $person dependable support and current helpers a break.",
            $focus => $help."Check which parts of the week are hardest for $person. Home care is worth exploring if those gaps remain.",
            $company => "More time with others would be welcome for $person. Consider a friend, a local group or a companion visit before deciding on paid care.",
            $strain => "Planned relief for the people helping $person could make the week more manageable. Discuss which responsibilities to share.",
            default => "You identified times when extra help would be welcome for $person. Agree on the purpose of each visit before arranging paid care.",
        };

        return [$headline, $summary];
    }

    private function week(array $answers, array $areas, array $needs, array $hours, ?string $safety): array
    {
        $company = in_array($answers['company'], ['priority', 'support'], true);
        $today = match (true) {
            $answers['supervision'] === 'priority' => 'Confirm who can stay until a professional reviews the plan. Include any overnight gaps.',
            $safety !== null => 'Call a health professional and describe what has happened and which routines have changed.',
            isset($needs[0]) => $areas[$needs[0]]['action'],
            $company => $areas['company']['action'],
            $answers['subject'] === 'self' => 'Think about your usual day. What would you like to keep doing yourself, and where would you welcome help?',
            default => 'Ask '.self::PEOPLE[$answers['subject']].', “What do you most enjoy doing yourself, and what would you like help with?”',
        };
        $next = match ($answers['living']) {
            'alone' => 'Choose a nearby contact and agree on a time to call or stop by, with a plan for a missed check-in.',
            'shared' => 'Compare schedules with the people at home. Mark times when nobody else is around and check whether help is needed.',
            'caregiver' => 'Review the week with the live-in caregiver and decide who can cover breaks or time off.',
            'varies' => 'Make a calendar showing where each night will be spent and who is available at each home.',
            'unknown' => 'Confirm where most nights are spent and who is usually close by if help is needed.',
        };
        $later = match (true) {
            $hours['low'] === null => 'Bring a week of notes on when help was needed, who was there and any periods without support to the care review.',
            in_array($answers['helpers'] ?? null, ['priority', 'support'], true) => 'Choose one task to hand off and put a break on the calendar for the person carrying the most responsibility.',
            $company => in_array($answers['visits'], ['daily', 'often'], true)
                ? 'Reserve part of an existing visit for a shared activity, away from chores or errands.'
                : 'Set a date for a shared coffee, a phone call or an outing.',
            $hours['high'] > 0 => 'Try the proposed visit pattern. Note what fits, what gets missed and how long each visit actually takes.',
            default => 'Save the names and numbers of two trusted people who could help if plans change.',
        };

        return [
            ['title' => 'Today', 'description' => $today],
            ['title' => 'In the next few days', 'description' => $next],
            ['title' => 'By week’s end', 'description' => $later],
        ];
    }
}
