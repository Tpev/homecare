// Each answer is the zero-based index of the correct choice.
export const links = [
    {
        prompt: 'Which word goes at the start of all three?',
        clues: ['___shine', '___flower', '___burn'],
        choices: ['Moon', 'Sun', 'Star'],
        answer: 1,
        explanation: 'Sun gives us sunshine, sunflower and sunburn.',
    },
    {
        prompt: 'Which word goes at the end of all three?',
        clues: ['note___', 'cook___', 'scrap___'],
        choices: ['Book', 'Pad', 'Paper'],
        answer: 0,
        explanation: 'Book completes notebook, cookbook and scrapbook.',
    },
    {
        prompt: 'Which word fits all three blanks, at either end?',
        clues: ['candle___', '___house', 'day___'],
        choices: ['Stick', 'Fire', 'Light'],
        answer: 2,
        explanation: 'Light completes candlelight, lighthouse and daylight.',
    },
];

export const historyQuiz = [
    {
        prompt: 'In a 1938 radio drama, news bulletins reported visitors from Mars. Which story was on the air?',
        choices: ['The Time Machine', 'The Invisible Man', 'The War of the Worlds'],
        answer: 2,
        explanation: 'Orson Welles staged The War of the Worlds as a series of news reports. Some listeners thought the reports were real.',
        source: 'https://blogs.loc.gov/loc/2016/10/lcm-page-from-the-past-war-of-the-worlds/',
    },
    {
        prompt: 'When Apollo 11 reached the Moon in 1969, which bird gave the lunar lander its name?',
        choices: ['Falcon', 'Eagle', 'Hawk'],
        answer: 1,
        explanation: 'Neil Armstrong radioed Houston from the Moon with the words “The Eagle has landed.”',
        source: 'https://www.nasa.gov/history/55-years-ago-apollo-11s-one-small-step-one-giant-leap/',
    },
    {
        prompt: 'Which music player put up to 1,000 songs in your pocket when Apple introduced it in 2001?',
        choices: ['iPod', 'Walkman', 'Discman'],
        answer: 0,
        explanation: 'The first iPod had a scroll wheel so you could browse your music with one thumb.',
        source: 'https://www.apple.com/newsroom/2001/10/23Apple-Presents-iPod/',
    },
];

export const story = {
    title: 'Through the Garden Fence',
    text: 'On Saturday, Alma was tying up her tomato plants when she heard a tiny clink. Beneath the leaves sat a blue teacup full of strawberries. A note tucked under the saucer read, “Your turn.” Alma knew that handwriting. She ate the berries, filled the cup with cherry tomatoes and slipped it through a gap in the fence. From next door came her sister’s familiar laugh.',
    questions: [
        {
            prompt: 'What did Alma find beneath the leaves?',
            choices: ['A blue teacup', 'A white bowl', 'A green mug'],
            answer: 0,
            explanation: 'The little clink led Alma to a blue teacup and saucer.',
        },
        {
            prompt: 'What did the note say?',
            choices: ['“For you.”', '“Tea at four.”', '“Your turn.”'],
            answer: 2,
            explanation: 'The note under the saucer said “Your turn.”',
        },
        {
            prompt: 'What did Alma send back through the fence?',
            choices: ['Strawberries', 'Cherry tomatoes', 'Sweet peas'],
            answer: 1,
            explanation: 'Alma ate the strawberries and filled the cup with cherry tomatoes for her sister.',
        },
    ],
};

export const groups = [
    { name: 'Things with teeth', words: ['Comb', 'Saw', 'Zipper'] },
    { name: 'Things with a neck', words: ['Shirt', 'Guitar', 'Bottle'] },
    { name: 'Things with faces', words: ['Clock', 'Coin', 'Dice'] },
];
