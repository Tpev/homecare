<?php

return [
    'discoverable' => env('MEMORIES_DISCOVERABLE', true),
    'preview_codes' => env('MEMORIES_PREVIEW_CODES', false),
    'games' => [
        [
            'name' => 'The Shopping List', 'skill' => 'Memory', 'minutes' => 2,
            'intro' => 'Remember five items, then find them on the market shelf.',
            'scoring' => 'Earn 12 more points for each item you remember.',
        ],
        [
            'name' => 'Word Links', 'skill' => 'Language', 'minutes' => 2,
            'intro' => 'Find the one word that fits all three clues.',
        ],
        [
            'name' => 'Back in Time', 'skill' => 'History', 'minutes' => 2,
            'intro' => 'Explore three moments in history, one question at a time.',
        ],
        [
            'name' => 'Perfect Pairs', 'skill' => 'Visual memory', 'minutes' => 3,
            'intro' => 'Turn over the cards and find six matching pairs.',
            'scoring' => 'Start with 60 bonus points. The first three misses are free. Each extra miss uses 10 bonus points.',
        ],
        [
            'name' => 'The Corner Store', 'skill' => 'Mental math', 'minutes' => 2,
            'intro' => 'Pick two items that add up to the exact total.',
        ],
        [
            'name' => 'Story Time', 'skill' => 'Recall', 'minutes' => 3,
            'intro' => 'Read a short story and see which details stay with you.',
        ],
        [
            'name' => 'Common Ground', 'skill' => 'Reasoning', 'minutes' => 3,
            'intro' => 'Sort nine words into three groups with hidden connections.',
            'scoring' => 'Earn 20 more points for each group you find. You can ask for a group to be revealed if you get stuck.',
        ],
        [
            'name' => 'Bee Trail', 'skill' => 'Planning', 'minutes' => 3,
            'intro' => 'Guide a bee to every flower and back to the hive.',
            'scoring' => 'Earn 20 more points for each garden you solve. Undo and start over as often as you like.',
        ],
        [
            'name' => 'Time Machine', 'skill' => 'Sequencing', 'minutes' => 3,
            'intro' => 'Put three sets of milestones in order, from earliest to latest.',
            'scoring' => 'Earn 20 more points for each timeline in the right order.',
        ],
        [
            'name' => 'Postcard Puzzle', 'skill' => 'Spatial skills', 'minutes' => 2,
            'intro' => 'Swap six pieces to bring today’s illustrated postcard to life.',
            'scoring' => 'Start with 60 bonus points. Swaps and peeks are free. Each piece you ask us to place uses 10 points.',
        ],
    ],
];
