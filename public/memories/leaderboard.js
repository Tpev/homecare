import { art, icon } from './week.js';

const endpoint = '/play-for-memories/leaderboard';
let pending = Promise.resolve();

async function request(method = 'GET', body) {
    const response = await fetch(endpoint, {
        method, body: JSON.stringify(body),
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('[name="csrf-token"]').content,
        },
    });
    if (response.status === 419) throw new Error('Please refresh the page to renew your session.');
    if (response.status === 422) {
        const result = await response.json();
        throw new Error(result.errors?.name?.[0] || 'Please check the nickname and try again.');
    }
    if (!response.ok) throw new Error('The board is unavailable. Please try again later.');
    return response.json();
}

// Only a browser that already opted in can automatically update its row.
function updateBoard(scores, notice) {
    pending = pending.then(async () => {
        const {me} = await request();
        if (me) await request('POST', {name: me.name, scores});
    }).catch(() => {
        notice.textContent = 'Couldn’t sync with the leaderboard. You can try again on the board.';
    });
}

async function showBoard(main, show, scores) {
    const points = scores.filter(Boolean).sort((a, b) => b - a).slice(0, 5).reduce((a, b) => a + b, 0);
    show(`
        <div class="game board">
            <div class="utilities"><a href="#home">${icon('back')} All games</a></div>
            <section class="panel">
                ${art('trophy', 'spot')}
                <h1>10-day leaderboard</h1>
                <p>Your best five days count. Players with the same score share a rank.</p>
                <div class="personal">My score <strong>${points} / 500</strong></div>
                <div class="standings" aria-live="polite">Loading scores…</div>
                <p role="alert" class="notice"></p>
            </section>
        </div>`);
    const area = main.querySelector('.standings');
    const error = main.querySelector('.notice');
    const showError = e => { error.textContent = e instanceof TypeError ? 'Check your connection and try again.' : e.message; };

    function render({me, entries}) {
        error.textContent = '';
        area.innerHTML = `
            ${entries.length ? `<table>
                <thead><tr><th>Rank</th><th>Player</th><th>Days</th><th>Points</th></tr></thead>
                <tbody></tbody></table>` : '<p>No players have joined yet.</p>'}
            ${points ? `<form>
                    <label for="nickname">${me ? 'Your nickname' : 'Join with a nickname'}</label>
                    <p class="note" id="board-visibility">Anyone with the link can see your nickname, days played and points. Choose a nickname that keeps your identity private.</p>
                    <div class="entry"><input id="nickname" aria-describedby="board-visibility" autocomplete="off" placeholder="e.g. Bluebell" maxlength="24" required>
                    <button class="primary">${me ? 'Update' : 'Join board'}</button></div>
                </form>` : '<a class="secondary" href="#home">Play a game to join</a>'}
            ${me ? '<button class="link leave">Leave leaderboard</button>' : ''}
            <p class="note">Joining is optional. Scores update as you play. Leave anytime. Entries expire after 30 days of inactivity.</p>`;
        const tbody = area.querySelector('tbody');
        for (const row of entries) {
            const tr = tbody.insertRow();
            if (row.me) tr.className = 'mine';
            for (const text of [row.rank, row.name + (row.me ? ' (you)' : ''), row.days, row.points]) {
                tr.insertCell().textContent = text;
            }
        }
        const input = area.querySelector('#nickname');
        if (input) {
            input.value = me?.name ?? '';
            input.form.onsubmit = e => {
                e.preventDefault();
                save('POST', {name: input.value.trim(), scores});
            };
        }
        if (me) area.querySelector('.leave').onclick = () => save('DELETE');
    }

    function save(method, body) {
        area.querySelectorAll('button').forEach(button => { button.disabled = true; });
        pending = request(method, body).then(render).catch(e => {
            area.querySelectorAll('button').forEach(button => { button.disabled = false; });
            showError(e);
        });
    }

    try {
        await pending;
        render(await request());
    } catch (e) {
        showError(e);
        area.innerHTML = '<button class="secondary">Try again</button>';
        area.querySelector('button').onclick = () => showBoard(main, show, scores);
    }
}

export { showBoard, updateBoard };
