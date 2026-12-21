import { art, icon } from './week.js';

function paging(root, page, next, display) {
    const area = root.querySelector('.paging');
    area.replaceChildren();
    for (const [label, target] of [['Previous', page - 1], ['Next', page + 1]]) {
        if (target < 1 || (target > page && !next)) continue;
        const control = document.createElement('button');
        control.textContent = label;
        control.className = 'secondary';
        control.onclick = () => display(target);
        area.appendChild(control);
    }
}

export function records(root, state, api, archive) {
    const signup = state.listed ? '' : '<a class="secondary join" href="#profile">' +
        (state.registered ? 'Join the leaderboard' : 'Sign up to join') + '</a>';
    root.innerHTML = `
        <div class="game board">
            <div class="utilities"><a href="#home">${icon('back')} Today’s game</a>
                <button class="link" data-share>${icon('invite')} Invite friends</button></div>
            <section class="panel">
                ${art(archive ? 'day-9' : 'trophy', 'spot')}
                <h1>${archive ? 'Challenge archive' : 'Leaderboard'}</h1>
                ${archive ? '<p>Past games are closed. Only today’s challenge earns points.</p>' : `
                    <div class="period"><button data-period="month">This month</button><button data-period="global">Global</button></div>
                    <p class="note period-caption"></p>
                    <div class="personal"></div>
                    ${signup}`}
                <div class="standings" aria-live="polite"></div>
                <div class="paging"></div>
                <a class="link" href="#challenge">Play today’s challenge ${icon('arrow')}</a>
            </section>
        </div>`;
    const area = root.querySelector('.standings');
    const periods = root.querySelectorAll('[data-period]');
    let period = 'month';
    let request = 0;
    async function display(page) {
        const id = ++request;
        area.textContent = 'Loading…';
        root.querySelector('.paging').replaceChildren();
        if (!archive) {
            periods.forEach(btn => btn.setAttribute('aria-pressed', btn.dataset.period === period));
            root.querySelector('.period-caption').textContent = (period === 'month' ? 'This calendar month' : 'All time') +
                ' · Daily bests plus streak bonuses. Tied players share a rank.';
            root.querySelector('.personal').textContent = '';
        }
        try {
            const result = await api((archive ? '/archive?' : '/leaderboard?period=' + period + '&') + 'page=' + page);
            if (request !== id) return;
            if (archive) {
                area.innerHTML = result.days.map(day => `
                    <div class="archive-row">${art('day-' + day.game)}
                        <div><small>${day.date}</small><br><b>${day.name}</b></div>
                        <span>${day.points === null ? 'Closed' : day.points + ' pts'}</span>
                    </div>`).join('') || '<p>Your first archived challenge will appear here tomorrow.</p>';
            } else {
                const total = period === 'month' ? state.stats.monthly : state.stats.points;
                root.querySelector('.personal').textContent = (result.me ? 'Your rank · #' + result.me.rank + '  ·  ' : 'Your score · ') +
                    total.toLocaleString() + ' points';
                area.innerHTML = result.entries.length ?
                    '<table><thead><tr><th>Rank</th><th>Player</th><th>Days</th><th>Points</th></tr></thead><tbody></tbody></table>' :
                    '<p>No scores on the board yet. Complete today’s challenge to get started.</p>';
                for (const entry of result.entries) {
                    const tr = area.querySelector('tbody').insertRow();
                    if (entry.me) tr.className = 'mine';
                    tr.insertCell().textContent = entry.rank;
                    const cell = tr.insertCell();
                    const picture = new Image();
                    picture.alt = '';
                    picture.src = '/memories/art/' + entry.avatar + '.webp';
                    cell.append(picture, entry.name + (entry.me ? ' (you)' : ''));
                    tr.insertCell().textContent = entry.days;
                    tr.insertCell().textContent = entry.points.toLocaleString();
                }
            }
            paging(root, page, result.next, display);
            if (page > 1) root.scrollIntoView();
        } catch (error) {
            if (request !== id) return;
            area.textContent = error.message;
            const retry = document.createElement('button');
            retry.className = 'secondary';
            retry.textContent = 'Try again';
            retry.onclick = () => display(page);
            area.appendChild(retry);
        }
    }
    periods.forEach(btn => { btn.onclick = () => { period = btn.dataset.period; display(1); }; });
    display(1);
}
