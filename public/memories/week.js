const healthSource = 'https://www.alz.org/help-support/brain_health/10-healthy-habits-for-your-brain';
const games = [
    {
        name: 'The Shopping List', skill: 'Memory', minutes: 2,
        intro: 'Remember five items, then find them on the market shelf.',
        scoring: 'Earn 12 more points for each item you remember.',
        tip: 'Add a little color',
        advice: 'Next time you shop, pick a vegetable in a color you rarely put on your plate. Try it in a favorite soup or salad.',
    },
    {
        name: 'Word Links', skill: 'Language', minutes: 2,
        intro: 'Find the one word that fits all three clues.',
        tip: 'Try a new word',
        advice: 'Give your mind something new to try. Learn a greeting in another language and use it with a friend.',
    },
    {
        name: 'Back in Time', skill: 'History', minutes: 2,
        intro: 'Travel from radio days to the digital age in three questions.',
        tip: 'Move to the music',
        advice: 'Put on a song you love and move along in a way that feels comfortable. You can dance in your chair, too.',
    },
    {
        name: 'Perfect Pairs', skill: 'Visual memory', minutes: 3,
        intro: 'Turn over the cards and find six matching pairs.',
        scoring: 'Start with 60 bonus points. The first three misses are free. Each extra miss uses 10 bonus points.',
        tip: 'Make room for sleep',
        advice: 'Give yourself a little screen-free time before bed tonight. Try a few pages of a book or some quiet music.',
    },
    {
        name: 'The Corner Store', skill: 'Mental math', minutes: 2,
        intro: 'Pick two items that add up to the exact total.',
        tip: 'Buckle up on short trips',
        advice: 'Even if you’re just going around the corner, fasten your seat belt on every ride to help protect your head.',
    },
    {
        name: 'Story Time', skill: 'Recall', minutes: 3,
        intro: 'Read a short garden story and see which details stay with you.',
        tip: 'Keep learning',
        advice: 'Look at the classes your local library offers. Pick a subject that sparks your curiosity, from local history to photography.',
    },
    {
        name: 'Common Ground', skill: 'Reasoning', minutes: 3,
        intro: 'Sort nine words into three groups with hidden connections.',
        scoring: 'Earn 20 more points for each group you find. You can ask for a group to be revealed if you get stuck.',
        tip: 'Know your numbers',
        advice: 'At your next checkup, ask what your blood pressure reading means for you and how to keep it in a healthy range.',
    },
    {
        name: 'Bee Trail', skill: 'Planning', minutes: 3,
        intro: 'Guide a bee to every flower and back to the hive.',
        scoring: 'Earn 20 more points for each garden you solve. Undo and start over as often as you like.',
        tip: 'Move in the garden',
        advice: 'A little gardening can be a pleasant way to move. Water a few pots or tend a windowsill herb garden at your own pace.',
    },
    {
        name: 'Time Machine', skill: 'Sequencing', minutes: 3,
        intro: 'Put milestones in flight, music and architecture in order.',
        scoring: 'Earn 20 more points for each timeline in the right order.',
        tip: 'Make a clear path',
        advice: 'Take a look at the route from your bed to the bathroom. Clear away loose cords or clutter that could trip you in the dark.',
    },
    {
        name: 'Postcard Puzzle', skill: 'Spatial skills', minutes: 2,
        intro: 'Swap six pieces to put a seaside postcard back together.',
        scoring: 'Start with 60 bonus points. Swaps and peeks are free. Each piece you ask us to place uses 10 points.',
        tip: 'Try a little sketching',
        advice: 'Pick something you can see from a window and sketch it on a scrap of paper. Trying a new art activity is one way to challenge your mind.',
    },
];

function icon(id) {
    return `<svg aria-hidden="true"><use href="#${id}"/></svg>`;
}

function art(name, className = '') {
    return `<img class="${className}" alt="" src="/memories/art/${name}.webp">`;
}

function button(action, label, style = 'primary', disabled = false) {
    return `<button class="${style}" data-action="${action}" ${disabled ? 'disabled' : ''}>${label}</button>`;
}

export { healthSource, games, icon, art, button };
