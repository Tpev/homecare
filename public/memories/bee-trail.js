import { art, button, icon } from './week.js';

// Squares are numbered from zero in reading order. Accept any legal route.
const gardens = [
    { size: 3, flowers: [2, 4], route: [0, 1, 2, 5, 4, 7, 8] },
    { size: 4, flowers: [0, 3, 10], route: [12, 8, 4, 0, 1, 2, 3, 7, 6, 10, 11, 15] },
    { size: 4, flowers: [0, 3, 5, 12, 15], route: [9, 5, 1, 0, 4, 8, 12, 13, 14, 15, 11, 7, 3, 2, 6] },
];

function direction(from, to, size) {
    if (to === from + size) return 'down';
    if (to === from - size) return 'up';
    if (Math.floor(from / size) !== Math.floor(to / size)) return '';
    if (to === from + 1) return 'right';
    if (to === from - 1) return 'left';
    return '';
}

export function beeTrail(root, frame, finish) {
    function round(index, solved) {
        const { size, flowers, route } = gardens[index];
        const hive = route.at(-1);
        const path = [route[0]];
        const last = index === gardens.length - 1;
        const location = i => `row ${Math.floor(i / size) + 1}, column ${i % size + 1}`;
        frame(`
            <section class="bee-trail">
                <div class="step">Round ${index + 1} of ${gardens.length}</div>
                <h1 class="question">Visit every flower, then the hive</h1>
                <p>Tap an arrow to move one square. You can only visit each square once.</p>
                <div class="count" role="status" aria-atomic="true"></div>
                <div class="bee-grid" role="group" style="--size:${size}" aria-label="${size} by ${size} garden. Bee starts at ${location(path[0])}. Flowers at ${flowers.map(location).join(' and ')}. Hive at ${location(hive)}.">
                    ${Array.from({ length: size * size }, (_, i) => `<button data-cell="${i}"></button>`).join('')}
                </div>
                <div class="bee-actions">
                    <div class="controls">
                        ${button('undo', `${icon('back')} Undo`, 'secondary')}
                        ${button('restart', 'Start over', 'secondary')}
                    </div>
                    <details>
                        <summary>Need help?</summary>
                        <p>See one way through the garden and skip this round’s 20 bonus points.</p>
                        ${button('reveal', 'Show solution', 'secondary')}
                    </details>
                </div>
            </section>
        `);
        const cells = [...root.querySelectorAll('[data-cell]')];
        const actions = root.querySelector('.bee-actions');
        const action = name => actions.querySelector(`[data-action="${name}"]`);
        const status = root.querySelector('.bee-trail .count');

        function paint(event, revealed = false) {
            const bee = path.at(-1);
            const visited = flowers.filter(i => path.includes(i)).length;
            const full = visited === flowers.length;
            let moves = 0;
            cells.forEach((cell, i) => {
                const step = path.indexOf(i);
                const object = i === hive ? 'hive' : flowers.includes(i) ? 'flowers' : '';
                const move = step < 0 && (i !== hive || full) && bee !== hive && direction(bee, i, size);
                const label = [location(i), object];
                cell.disabled = !move;
                cell.innerHTML = object ? art(object) : '';
                cell.className = '';
                if (bee === i) {
                    label.push('bee');
                    cell.className = 'bee-here';
                    cell.innerHTML += art('day-8', 'bumblebee');
                } else if (step >= 0) {
                    label.push(`visited, step ${step + 1}`);
                    cell.className = `bee-track ${direction(i, path[step + 1], size)}`;
                    cell.innerHTML += `<span>${step + 1}</span>`;
                } else if (move) {
                    moves++;
                    label.unshift(`Move ${move}`);
                    cell.className = `bee-move ${move}`;
                    cell.innerHTML += icon('arrow');
                }
                cell.setAttribute('aria-label', label.filter(Boolean).join(', '));
            });

            if (bee === hive) {
                status.textContent = revealed ? 'Follow the numbers to the hive.' : 'Back at the hive! +20 points';
                if (revealed) {
                    const turns = route.slice(1).map((square, i) => direction(route[i], square, size));
                    status.insertAdjacentHTML('beforeend', `<span class="bee-position"> From the start, move ${turns.join(', ')}.</span>`);
                }
                actions.innerHTML = button('next', `${last ? 'See results' : 'Next round'} ${icon('arrow')}`);
                const next = action('next');
                next.onclick = () => {
                    const count = solved + (revealed ? 0 : 1);
                    if (last) finish(count * 20, `You solved ${count} of ${gardens.length} gardens without a reveal.`);
                    else round(index + 1, count);
                };
                next.focus({ preventScroll: true });
                next.scrollIntoView({ block: 'nearest' });
                return;
            }
            action('undo').disabled = action('restart').disabled = path.length === 1;
            status.textContent = !moves ? 'No way through here. Try Undo.'
                : full ? 'All flowers visited. Head for the hive!'
                : `${visited} of ${flowers.length} flowers visited`;
            status.insertAdjacentHTML('beforeend', `<span class="bee-position"> Bee at ${location(bee)}.</span>`);
            // The chosen square becomes disabled. Keep keyboard focus on a useful control.
            if (event?.detail === 0) (cells.find(cell => !cell.disabled) ?? action('undo')).focus();
        }

        cells.forEach((cell, i) => {
            cell.onclick = event => {
                path.push(i);
                paint(event);
            };
        });
        action('undo').onclick = event => { path.pop(); paint(event); };
        action('restart').onclick = event => { path.length = 1; paint(event); };
        action('reveal').onclick = event => {
            path.splice(0, path.length, ...route);
            paint(event, true);
        };
        paint();
    }

    round(0, 0);
}
