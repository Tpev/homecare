import { games, healthSource, art, button, icon } from './week.js';
import { playDay } from './games.js';
import { showBoard, updateBoard } from './leaderboard.js';

const main = document.querySelector('#main');
const careLink = document.querySelector('.care-link');
const today = Number(main.dataset.today);
// Keep personal bests from the original seven-day preview.
const key = 'memories.week1.scores';
const scores = games.map(() => null);
let persistent = true;

function readBests() {
    try {
        const saved = JSON.parse(localStorage.getItem(key));
        scores.forEach((_, i) => {
            const value = saved?.[i];
            if (Number.isInteger(value) && value >= 40 && value <= 100) {
                scores[i] = Math.max(scores[i] || 0, value);
            }
        });
    } catch {
        persistent = false;
    }
}

function show(html) {
    window.speechSynthesis?.cancel();
    main.innerHTML = html;
    const referral = new URL(careLink.href);
    referral.searchParams.set('utm_content', main.querySelector('.results') ? 'game_results' : 'footer');
    careLink.href = referral.href;
    const title = main.querySelector('h1');
    document.title = `${title?.textContent || 'Games'} · Play for Memories by LoLo Care`;
    main.focus({ preventScroll: true });
    window.scrollTo(0, 0);
}

function home() {
    const featured = games[today - 1];
    const done = scores.filter(Boolean).length;
    show(`
        <section class="hero day-${today}" aria-labelledby="featured">
            ${art(`hero-${today}`, 'hero-art')}
            <div class="hero-copy">
                <div class="eyebrow">${icon('sun')} Today’s challenge</div>
                <h1 id="featured">${featured.name}</h1>
                <p>${featured.intro}</p>
                <div class="meta">
                    <span>${icon('brain')}${featured.skill}</span>
                    <span>${icon('clock')}${featured.minutes} min</span>
                    <span>${icon('star')}100 pts</span>
                </div>
                <a class="primary large" href="#day-${today}">${icon('play')}${scores[today - 1] ? 'Play again' : 'Play challenge'}</a>
            </div>
        </section>
        <section aria-labelledby="all-games">
            <div class="games-heading">
                <h2 id="all-games">10 days of play</h2>
                <div class="progress">${done} of ${games.length} complete
                    <div class="track" aria-hidden="true"><div style="width:${done / games.length * 100}%"></div></div>
                </div>
            </div>
            <div class="games">
                ${games.map(({name}, i) => {
                    const day = i + 1;
                    return `<a class="tile day-${day} ${today === day ? 'today' : ''}" href="#day-${day}" data-day="${day}" data-best="${scores[i] ?? ''}" ${today === day ? 'aria-current="date"' : ''}>
                        <span class="tile-day">Day ${day}</span>
                        ${art(`day-${day}`)}
                        <span class="tile-name">${name.replace(/^The /, '')}</span>
                        ${scores[i] ? `<span class="best">${icon('check')}${scores[i]} pts</span>` : ''}
                    </a>`;
                }).join('')}
            </div>
        </section>
        ${done === games.length ? `<div class="garden">${art('flowers')}<div><h3>Your garden is in bloom!</h3>You’ve played all ten games.</div><a href="#leaderboard">See my score ${icon('arrow')}</a></div>` : ''}
    `);
}

const readButton = 'speechSynthesis' in window && 'SpeechSynthesisUtterance' in window
    ? button('listen', `${icon('sound')} Listen`, 'link') : '';

function dayScreen(day) {
    const game = games[day - 1];
    const frame = (html, listen = false) => {
        show(`
            <div class="game day-${day}">
                <div class="utilities">
                    <a href="#home">${icon('back')} All games</a>
                    ${listen ? readButton : ''}
                </div>
                <section class="panel">
                    <div class="game-name">${art(`day-${day}`)}<span>Day ${day} · ${game.name}</span></div>
                    ${html}
                </section>
            </div>`);
        main.querySelector('[data-action="listen"]')?.addEventListener('click', speak);
    };
    function finish(bonus, summary, review = '') {
        const score = 40 + bonus;
        readBests();
        scores[day - 1] = Math.max(score, scores[day - 1] || 0);
        try {
            localStorage.setItem(key, JSON.stringify(scores));
        } catch {
            persistent = false;
        }
        const next = scores.findIndex((s, i) => !s && i >= day);
        const nextDay = (next >= 0 ? next : scores.indexOf(null)) + 1;
        const days = scores.filter(Boolean).length;
        frame(`
            <div class="results">
                <h1>${score === 100 ? 'Wonderful work!' : 'Challenge complete!'}</h1>
                <div class="score" data-score="${score}">${score}<small> / 100 points</small></div>
                <p class="breakdown">40 for finishing + ${bonus} bonus points</p>
                <p>${summary}</p>
                ${review}
                ${scores[day - 1] > score ? `<p>Your best score of ${scores[day - 1]} still counts.</p>` : ''}
                ${persistent ? '' : '<p role="status">Browser storage is off. Scores will last until this page is reloaded.</p>'}
                <div class="blooms" aria-hidden="true">${scores.map(s => s ? art('flowers') : '<span></span>').join('')}</div>
                <p class="note">${days === games.length ? 'Your garden is in bloom! You played all ten games.' : `${days} of ${games.length} flowers in your garden`}</p>
                <div class="actions">
                    ${nextDay ? `<a href="#day-${nextDay}" class="primary">Play day ${nextDay} ${icon('arrow')}</a>` : '<a class="primary" href="#home">See all games</a>'}
                    ${button('again', 'Play again', 'secondary')}
                </div>
                <a href="#leaderboard" class="link">${icon('trophy')} View leaderboard</a>
                <p class="notice" role="status"></p>
            </div>
        `);
        main.querySelector('[data-action="again"]').onclick = () => dayScreen(day);
        updateBoard(scores, main.querySelector('.notice'));
    }
    frame(`
        <div class="tip">
            ${art('flowers', 'spot')}
            <div class="eyebrow">Daily brain health tip</div>
            <h1>${game.tip}</h1>
            <p>${game.advice}</p>
            <a class="source" href="${healthSource}" target="_blank" rel="noopener noreferrer">Alzheimer’s Association healthy habits ${icon('external')}</a>
        </div>
        <div class="instructions">
            <h2>${game.name}</h2>
            <p>${game.intro}</p>
            <p class="note">Get 40 points for finishing. ${game.scoring || 'Earn 20 more points for each correct answer.'} Take your time.</p>
        </div>
        ${button('start', `${icon('play')} Start game`)}
    `, true);
    main.querySelector('[data-action="start"]').onclick = () => playDay(day, main, frame, finish);
}

function speak(event) {
    const control = event.currentTarget;
    if (window.speechSynthesis.speaking) {
        window.speechSynthesis.cancel();
        control.innerHTML = `${icon('sound')} Listen`;
        return;
    }
    const text = main.querySelector('.panel').innerText;
    const voice = new SpeechSynthesisUtterance(text);
    voice.lang = 'en-US';
    voice.rate = 0.9;
    control.textContent = 'Stop reading';
    voice.onend = () => { control.innerHTML = `${icon('sound')} Listen`; };
    voice.onerror = e => {
        control.textContent = ['canceled', 'interrupted'].includes(e.error) ? 'Listen' : 'Audio unavailable';
    };
    window.speechSynthesis.speak(voice);
}

function navigate() {
    readBests();
    const board = location.hash === '#leaderboard';
    const day = Number(location.hash.match(/^#day-([1-9]\d*)$/)?.[1]);
    document.querySelector('#nav-home').setAttribute('aria-current', board ? 'false' : 'page');
    document.querySelector('#nav-board').setAttribute('aria-current', board ? 'page' : 'false');
    if (board) showBoard(main, show, scores);
    else if (day <= games.length) dayScreen(day);
    else home();
}

document.querySelectorAll('[data-dialog]').forEach(control => {
    control.onclick = () => {
        window.speechSynthesis?.cancel();
        document.getElementById(control.dataset.dialog).showModal();
    };
});
window.addEventListener('hashchange', navigate);
window.addEventListener('storage', event => {
    if (event.key !== key) return;
    readBests();
    if (main.querySelector('.games')) home();
});
navigate();
