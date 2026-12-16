<?php

namespace App\Services;

final class HomeCareActivities
{
    public const SOURCES = [
        'katz' => 'https://hign.org/consultgeri/try-this-series/katz-index-independence-activities-daily-living-adl',
        'lawton' => 'https://hign.org/consultgeri/try-this-series/lawton-instrumental-activities-daily-living-iadl-scale',
        'cms' => 'https://www.medicaid.gov/medicaid/home-community-based-services/home-community-based-services-quality/functional-assessments-quality-improvement',
        'nc' => 'https://medicaid.ncdhhs.gov/3l-state-plan-personal-care-services-pcs/download?attachment=#page=46',
    ];

    public const PERSONAL_CARE = [...self::GROUPS['moving']['ids'], ...self::GROUPS['care']['ids']];

    public const GROUPS = [
        'moving' => [
            'title' => 'How well can {person} get around and bathe?',
            'hint' => 'Choose the usual level of help. Using a cane, walker or wheelchair alone counts as independent.',
            'ids' => ['mobility', 'transfer', 'bathing'],
        ],
        'care' => [
            'title' => 'How well can {person} manage personal care?',
            'hint' => 'Choose “Some help” if someone sets things up, gives reminders or helps with one part.',
            'ids' => ['dressing', 'toileting', 'eating'],
        ],
        'home' => [
            'title' => 'How well can {person} handle chores and errands?',
            'hint' => 'Think of a typical week. Extensive help means someone else does most or all of a task.',
            'ids' => ['meals', 'household', 'travel'],
        ],
        'managing' => [
            'title' => 'How well can {person} manage everyday details?',
            'hint' => 'Choose the usual level of help. Pick “Unsure” if you don’t know how a task goes.',
            'ids' => ['medication', 'finances', 'phone'],
        ],
    ];

    // Each answer pairs a description of the usual routine with a suggested next step.
    public const TASKS = [
        'mobility' => [
            'name' => 'Getting around', 'icon' => 'footsteps',
            'hint' => 'Moving from room to room with any usual aids',
            'choices' => [
                'steady' => ['Moving around the home takes no help from others.', 'Keep familiar paths clear and well lit.'],
                'support' => ['Some help is useful when moving around.', 'Note which rooms or times of day call for extra support.'],
                'priority' => ['Getting around takes substantial help from another person.', 'Ask a physical therapist about safe ways to move at home.'],
                'unknown' => ['It’s unclear how much help moving around takes.', 'Talk through a typical trip from the bedroom to the kitchen.'],
            ],
        ],
        'transfer' => [
            'name' => 'Bed and chair', 'icon' => 'bed',
            'hint' => 'Getting in and out of bed or a chair',
            'choices' => [
                'steady' => ['Getting in and out of bed or a chair takes no help.', 'Keep usual aids within easy reach.'],
                'support' => ['Some help is needed with a bed or chair.', 'Ask a physical therapist about the part that takes help.'],
                'priority' => ['Moving between bed and chair takes substantial help.', 'Ask a clinician to review equipment and arrange trained assistance.'],
                'unknown' => ['The amount of help getting up is unclear.', 'Ask how getting out of bed usually goes in the morning.'],
            ],
        ],
        'bathing' => [
            'name' => 'Bathing', 'icon' => 'bath',
            'hint' => 'Getting in, washing and getting out of the bath or shower',
            'choices' => [
                'steady' => ['Bathing is manageable without another person.', 'Keep soap and towels easy to reach.'],
                'support' => ['Part of the bathing routine takes help.', 'Ask privately which step is difficult and what help feels comfortable.'],
                'priority' => ['Another person helps with most of bathing.', 'Plan trained support at a preferred time and discuss privacy first.'],
                'unknown' => ['The bathing routine is unclear.', 'Ask privately whether getting in, washing or getting out takes help.'],
            ],
        ],
        'dressing' => [
            'name' => 'Dressing', 'icon' => 'shirt',
            'hint' => 'Choosing clothes, getting dressed and undressing',
            'choices' => [
                'steady' => ['Getting dressed is an independent routine.', 'Keep favorite outfits easy to find and reach.'],
                'support' => ['Some help makes dressing easier.', 'Check whether laying out clothes or simpler fasteners would help.'],
                'priority' => ['Another person handles most of dressing.', 'Plan enough time for privacy and a choice of what to wear.'],
                'unknown' => ['It’s unclear how much help dressing takes.', 'Ask how putting on shoes and fastening clothes usually goes.'],
            ],
        ],
        'toileting' => [
            'name' => 'Bathroom use', 'icon' => 'toilet',
            'hint' => 'Using the toilet, cleaning up and changing any pads or briefs',
            'choices' => [
                'steady' => ['Bathroom routines are manageable alone.', 'Keep any supplies in a familiar, easy-to-reach place.'],
                'support' => ['Part of the bathroom routine takes help.', 'Discuss privacy and which steps need support, including at night.'],
                'priority' => ['Bathroom care takes extensive help.', 'Ask a care professional about trained, discreet support when needed.'],
                'unknown' => ['The need for bathroom assistance is unclear.', 'Ask privately whether any part of the routine takes help.'],
            ],
        ],
        'eating' => [
            'name' => 'Eating', 'icon' => 'utensils',
            'hint' => 'Eating and drinking once food is ready',
            'choices' => [
                'steady' => ['No help is needed once food is ready.', 'Keep familiar cups and utensils at hand.'],
                'support' => ['Eating takes some setup or assistance.', 'Check which part of the meal needs support and allow plenty of time.'],
                'priority' => ['Eating and drinking take extensive help.', 'Ask a clinician what assistance is safe and who can provide it at each meal.'],
                'unknown' => ['The need for help once food is ready is unclear.', 'Ask how a recent meal went after it was served.'],
            ],
        ],
        'meals' => [
            'name' => 'Meal preparation', 'icon' => 'cooking',
            'hint' => 'Planning meals and preparing food',
            'choices' => [
                'steady' => ['Meal planning and cooking are manageable alone.', 'Keep ingredients for a few easy favorites on hand.'],
                'support' => ['Planning or cooking takes some help.', 'Pick a favorite meal and divide the preparation into shared tasks.'],
                'priority' => ['Someone else prepares most meals.', 'Plan the week’s meals and agree on a backup if the usual cook is away.'],
                'unknown' => ['It’s unclear who plans and prepares meals.', 'Talk through how yesterday’s meals got to the table.'],
            ],
        ],
        'household' => [
            'name' => 'Household tasks', 'icon' => 'brush',
            'hint' => 'Light cleaning, dishes and laundry',
            'choices' => [
                'steady' => ['Light chores are manageable without help.', 'Keep the household routine at a comfortable pace.'],
                'support' => ['Some chores take extra help.', 'Choose one recurring task to share, such as changing the sheets.'],
                'priority' => ['Someone else handles most household tasks.', 'Set a regular time for essentials like laundry and dishes.'],
                'unknown' => ['The amount of help with chores is unclear.', 'Ask who took care of laundry and dishes last week.'],
            ],
        ],
        'travel' => [
            'name' => 'Errands and rides', 'icon' => 'cart',
            'hint' => 'Shopping and arranging transportation',
            'choices' => [
                'steady' => ['Shopping and getting around town are manageable alone.', 'Keep a backup ride option handy for changes of plan.'],
                'support' => ['Shopping or arranging rides takes some help.', 'Pair the next grocery trip with a planned ride or delivery.'],
                'priority' => ['Someone else handles most errands and rides.', 'List upcoming trips and confirm who can arrange each one.'],
                'unknown' => ['It’s unclear how shopping and rides are arranged.', 'Talk through the last grocery trip or appointment.'],
            ],
        ],
        'medication' => [
            'name' => 'Medication', 'icon' => 'calendar',
            'hint' => 'Keeping track of medicines and taking them as directed',
            'choices' => [
                'steady' => ['No help with medicines was reported.', 'Keep an up-to-date list handy for appointments.'],
                'support' => ['The medication routine takes some help.', 'Ask a pharmacist about reminders or packaging that could make it easier.'],
                'priority' => ['Someone else manages most of the medication routine.', 'Review responsibilities and backup arrangements with a clinician.'],
                'unknown' => ['The medication routine is unclear.', 'Check whether any medicines are in use and who keeps track of them.'],
            ],
        ],
        'finances' => [
            'name' => 'Bills and paperwork', 'icon' => 'file',
            'hint' => 'Tracking due dates, paying bills and handling forms',
            'choices' => [
                'steady' => ['Bills and forms are managed independently.', 'Keep the filing system or reminders that work well.'],
                'support' => ['Bills or forms take some help.', 'Set a time to review due dates together, with permission.'],
                'priority' => ['Someone else handles most bills and forms.', 'Confirm who has permission to help and how to review payments together.'],
                'unknown' => ['It’s unclear how bills and forms are handled.', 'Ask how due dates are tracked without requesting account details.'],
            ],
        ],
        'phone' => [
            'name' => 'Phone use', 'icon' => 'phone',
            'hint' => 'Making calls and reaching someone for help',
            'choices' => [
                'steady' => ['Calls can be made without help.', 'Keep the phone within reach and important numbers easy to find.'],
                'support' => ['Making a call takes some help.', 'Set up a shortcut for a trusted contact and try it together.'],
                'priority' => ['Most calls depend on another person.', 'Agree on a reliable way to request help when alone and test it together.'],
                'unknown' => ['It’s unclear how easy it is to call for help.', 'Ask how to reach a trusted person and try a practice call together.'],
            ],
        ],
    ];
}
