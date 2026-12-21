import { button, icon } from './week.js';

export function timeline(root, frame, finish, rounds) {
    const proof = [];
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
            count.textContent = ['Choose the first event.', 'Choose the second event.', 'Choose the last event.', 'Ready to check your order.'][picks.length];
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
            proof.push(picks.map(event => events.indexOf(event)));
            const ordered = [...events].sort((a, b) => a.year - b.year);
            const match = ordered.every((event, i) => event === picks[i]);
            const score = correct + Number(match);
            const last = round === rounds.length - 1;
            choices.forEach(choice => { choice.disabled = true; });
            count.remove();
            root.querySelector('.actions').remove();
            root.querySelector('.feedback').innerHTML = `
                <p><strong>${match ? 'Right on time! You earned 20 points.' : 'Here’s how it happened.'}</strong></p>
                ${ordered.map(({ year, label, source }) => `<div class="timeline-line"><b>${year}</b> · ${label}
                    ${source ? `<a href="${source}" target="_blank" rel="noopener noreferrer">Source ${icon('external')}</a>` : ''}
                </div>`).join('')}
                <p>${fact}</p>
                ${button('next', `${last ? 'See results' : 'Next round'} ${icon('arrow')}`)}
            `;
            const next = action('next');
            next.onclick = () => {
                if (last) finish(score * 20, `You put ${score} of ${rounds.length} timelines in order.`, '', proof);
                else play(round + 1, score);
            };
            next.focus({ preventScroll: true });
            next.scrollIntoView({ block: 'nearest' });
        };
    }

    play(0, 0);
}
