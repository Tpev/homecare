import { button, icon } from './week.js';

// Each round has the same shuffled starting order for everyone.
const rounds = [
    {
        title: 'Taking flight',
        events: [
            // https://www.nps.gov/places/12-12-seconds-that-changed-the-world.htm
            { year: 1903, label: 'The Wright Flyer takes off' },
            // https://www.nasa.gov/mission/sts-1/
            { year: 1981, label: 'NASA launches its first space shuttle' },
            // https://loc.gov/exhibits/dreamofflight/dream-dream.html
            { year: 1783, label: 'People first fly in a hot air balloon' },
        ],
        fact: 'The balloon stayed aloft for 25 minutes. The Wright Flyer’s first flight lasted just 12 seconds.',
    },
    {
        title: 'Music on the move',
        events: [
            // https://newsroom.spotify.com/spotify-timeline/
            { year: 2009, label: 'Spotify comes to mobile phones' },
            // https://www.sony.com/en/SonyInfo/CorporateInfo/History/sonyhistory-e.html
            { year: 1979, label: 'Sony introduces the cassette Walkman' },
            { year: 1984, label: 'The first portable CD player arrives' },
        ],
        fact: 'Just five years after the first Walkman, Sony made a portable player about the size of four CD cases stacked together.',
    },
    {
        title: 'Famous landmarks',
        events: [
            // https://www.sydneyoperahouse.com/our-story/50-years-extraordinary-moments
            { year: 1973, label: 'The Sydney Opera House opens' },
            // https://www.goldengate.org/bridge/history-research/statistics-data/faqs/
            { year: 1937, label: 'The Golden Gate Bridge opens' },
            // https://www.toureiffel.paris/en/the-monument/history
            { year: 1889, label: 'The Eiffel Tower opens' },
        ],
        fact: 'The Eiffel Tower welcomed visitors to the Paris World’s Fair nearly half a century before cars crossed the Golden Gate Bridge.',
    },
];

export function timeline(root, frame, finish) {
    const action = name => root.querySelector(`[data-action="${name}"]`);
    const positions = ['1st', '2nd', '3rd'];

    function play(round, correct) {
        const { title, events, fact } = rounds[round];
        const picks = [];
        frame(`
            <div class="step">Round ${round + 1} of ${rounds.length}</div>
            <h1>${title}</h1>
            <p>Tap the events from earliest to latest. Tap again to remove a choice.</p>
            <div class="choices timeline">
                ${events.map(({ label }, i) => `<button data-event="${i}"><b></b>${label}</button>`).join('')}
            </div>
            <div class="count" role="status"></div>
            <div class="actions">
                ${button('clear', 'Clear order', 'secondary', true)}
                ${button('check', 'Check order', 'primary', true)}
            </div>
            <div class="feedback" role="status"></div>
        `, true);

        const choices = root.querySelectorAll('[data-event]');
        const count = root.querySelector('.count');
        const clear = action('clear');
        const check = action('check');
        function update() {
            choices.forEach((choice, i) => {
                const index = picks.indexOf(events[i]);
                choice.querySelector('b').textContent = index < 0 ? '' : `${positions[index]} · `;
                choice.classList.toggle('picked', index >= 0);
                choice.setAttribute('aria-pressed', index >= 0);
            });
            clear.disabled = picks.length === 0;
            check.disabled = picks.length !== events.length;
            count.textContent = ['Which came first?', 'Which came second?', 'Choose the last event.', 'Ready to check your order.'][picks.length];
        }

        choices.forEach((choice, i) => {
            choice.onclick = () => {
                const index = picks.indexOf(events[i]);
                if (index < 0) picks.push(events[i]);
                else picks.splice(index, 1);
                update();
            };
        });
        clear.onclick = () => {
            picks.length = 0;
            update();
            choices[0].focus();
        };
        update();

        check.onclick = () => {
            const ordered = [...events].sort((a, b) => a.year - b.year);
            const match = ordered.every((event, i) => event === picks[i]);
            const score = correct + Number(match);
            const last = round === rounds.length - 1;
            choices.forEach(choice => { choice.disabled = true; });
            count.remove();
            root.querySelector('.actions').remove();
            root.querySelector('.feedback').innerHTML = `
                <p><strong>${match ? 'Right on time! You earned 20 points.' : 'Here’s how it happened.'}</strong></p>
                ${ordered.map(({ year, label }) => `<div class="timeline-line"><b>${year}</b> · ${label}</div>`).join('')}
                <p>${fact}</p>
                ${button('next', `${last ? 'See results' : 'Next round'} ${icon('arrow')}`)}
            `;
            const next = action('next');
            next.onclick = () => {
                if (last) finish(score * 20, `You put ${score} of ${rounds.length} timelines in order.`);
                else play(round + 1, score);
            };
            next.focus({ preventScroll: true });
            next.scrollIntoView({ block: 'nearest' });
        };
    }

    play(0, 0);
}
