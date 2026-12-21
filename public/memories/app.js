import { art, button, icon } from './week.js';
import { playDay } from './games.js?v=3';
import { records } from './leaderboard.js?v=2';
import { profile } from './profile.js';
import { shareInvite } from './share.js';

const state = JSON.parse(document.getElementById('daily-state').textContent);
const { date, day, game } = state;
const key = {date, game: day};
const home = document.getElementById('home-screen');
const screen = document.getElementById('screen');
const main = document.querySelector('main');
const care = document.querySelector('.care-link');
const originalTitle = document.title;
const remaining = (state.reset - state.serverTime) * 1000;
const refreshAt = Date.now() + remaining;
let changed = false;
let generation = 0;

async function api(path, body, method = body === undefined ? 'GET' : 'POST') {
    const response = await fetch('/play-for-memories' + path, {
        method, body: JSON.stringify(body), keepalive: path === '/action',
        headers: {
            Accept: 'application/json', 'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('[name="csrf-token"]').content,
        },
    }).catch(() => { throw new Error('Check your connection and try again.'); });
    const data = await response.json().catch(() => null);
    if (response.status === 419) throw new Error('Please refresh the page to renew your session.');
    if (response.status === 429) throw new Error('Please wait a few minutes before trying again.');
    if (response.status >= 500 || !data) throw new Error('We couldn’t connect to the game. Please try again.');
    if (!response.ok) throw new Error(data.message || 'Please try again.');
    return data;
}

function track(action) {
    api('/action', {action}).catch(() => {});
}

function focusScreen() {
    window.speechSynthesis?.cancel();
    const referral = new URL(care.href);
    referral.searchParams.set('utm_content', screen.querySelector('.results') ? 'game_results' : 'footer');
    care.href = referral.href;
    const heading = screen.querySelector('h1');
    document.title = heading ? heading.textContent + ' · Play for Memories' : originalTitle;
    main.focus({preventScroll: true});
    window.scrollTo(0, 0);
}

function speak(event) {
    const control = event.currentTarget;
    if (speechSynthesis.speaking) {
        speechSynthesis.cancel();
        control.textContent = 'Listen';
        return;
    }
    const voice = new SpeechSynthesisUtterance(screen.querySelector('.panel').innerText);
    voice.lang = 'en-US';
    voice.rate = 0.9;
    control.textContent = 'Stop reading';
    voice.onend = () => { control.textContent = 'Listen'; };
    voice.onerror = e => { control.textContent = ['canceled', 'interrupted'].includes(e.error) ? 'Listen' : 'Audio unavailable'; };
    speechSynthesis.speak(voice);
}

function challenge() {
    const id = ++generation;
    const listenButton = 'speechSynthesis' in window && 'SpeechSynthesisUtterance' in window
        ? button('listen', icon('sound') + ' Listen', 'link') : '';
    function frame(html, listen = false) {
        if (id !== generation) return;
        screen.innerHTML = `
            <div class="game day-${day}">
                <div class="utilities">
                    <a href="#home">${icon('back')} Today’s game</a>
                    ${listen ? listenButton : ''}
                </div>
                <section class="panel">
                    <div class="game-name">${art('day-' + day)}<span>${game.name}</span></div>
                    ${html}
                </section>
            </div>`;
        screen.querySelector('[data-action="listen"]')?.addEventListener('click', speak);
        focusScreen();
    }
    const action = name => screen.querySelector('[data-action="' + name + '"]');
    function failure(error, retry) {
        if (id !== generation) return;
        frame(`<h1>One moment</h1><p role="alert"></p>
            <a class="primary" href="/play-for-memories">Refresh today’s game</a>
            ${button('retry', 'Try again', 'secondary')}`);
        screen.querySelector('[role=alert]').textContent = error.message;
        action('retry').onclick = retry;
    }

    async function finish(bonus, summary, review = '', proof) {
        frame('<p role="status">Saving your score…</p>');
        try {
            const {score, stats} = await api('/finish', {...key, proof});
            state.stats = stats;
            changed = true;
            if (id !== generation) return;
            frame(`
                <div class="results">
                    <h1>${score === 100 ? 'Wonderful work!' : 'Challenge complete!'}</h1>
                    <div class="score" data-score="${score}">${score}<small> / 100 points</small></div>
                    <p class="breakdown">40 for finishing + ${score - 40} bonus points</p>
                    <p>${summary}</p>
                    ${review || ''}
                    ${stats.score > score ? '<p>Your best score of ' + stats.score + ' still counts.</p>' : ''}
                    <div class="streak-award">${art('flowers')}
                        <div><b>${stats.streak}-day streak</b>
                        <br>${stats.bonus ? '+' + stats.bonus + ' streak points today' : 'Come back tomorrow for 2 extra points.'}</div>
                    </div>
                    <p class="note">Today’s total · ${stats.score + stats.bonus} points</p>
                    <button class="primary" data-share>${icon('invite')} Invite a friend</button>
                    <a href="${state.listed ? '#leaderboard' : '#profile'}" class="secondary">${icon('trophy')}
                        ${state.listed ? 'View leaderboard' : state.registered ? 'Join leaderboard' : 'Sign up to keep my score'}</a>
                    ${button('again', 'Play again', 'link')}
                </div>`);
            action('again').onclick = challenge;
        } catch (error) {
            failure(error, () => finish(bonus, summary, review, proof));
        }
    }

    async function start() {
        action('start')?.setAttribute('disabled', '');
        try {
            const {puzzle} = await api('/start', key);
            if (id === generation) playDay(day, screen, frame, finish, date, puzzle);
        } catch (error) {
            failure(error, start);
        }
    }

    frame(`
        <div class="tip">
            ${art('flowers', 'spot')}
            <div class="eyebrow">Daily health tip</div>
            <h1>${game.tip}</h1>
            <p>${game.advice}</p>
            <a class="source" href="${game.source}" target="_blank" rel="noopener noreferrer">${game.sourceLabel} ${icon('external')}</a>
        </div>
        <div class="instructions">
            <h2>${game.name}</h2>
            <p>${game.intro}</p>
            <p class="note">Get 40 points for finishing. ${game.scoring || 'Earn 20 more points for each correct answer.'} Take your time.</p>
        </div>
        ${button('start', 'Start game ' + icon('arrow'))}
        <p class="note">Closes at midnight Eastern time.</p>
    `, true);
    action('start').onclick = start;
}

function navigate() {
    generation++;
    const route = location.hash.slice(1);
    const isHome = !['challenge', 'leaderboard', 'profile', 'archive'].includes(route);
    if (isHome && (changed || (remaining > 0 && Date.now() >= refreshAt))) return location.reload();
    home.hidden = !isHome;
    screen.hidden = isHome;
    screen.replaceChildren();
    document.querySelectorAll('nav a').forEach(a => {
        const current = ['profile', 'leaderboard'].includes(route) ? route : 'home';
        if (a.id === 'nav-' + current) a.setAttribute('aria-current', 'page');
        else a.removeAttribute('aria-current');
    });
    if (route === 'challenge') return challenge();
    if (route === 'leaderboard' || route === 'archive') records(screen, state, api, route === 'archive');
    if (route === 'profile') profile(screen, state, api);
    focusScreen();
}

document.addEventListener('click', event => {
    const target = event.target.closest('button,a');
    if (!target) return;
    if (target.dataset.dialog) {
        window.speechSynthesis?.cancel();
        document.getElementById(target.dataset.dialog).showModal();
    }
    if (target.hasAttribute('data-share')) {
        shareInvite({score: state.stats.score, streak: state.stats.streak, title: game.name, track});
    }
    if (target.hasAttribute('data-donate')) track('donate');
});
window.addEventListener('hashchange', navigate);
window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
// Refresh an idle homepage at the Eastern date change, without interrupting play or sign-in.
if (remaining > 0 && remaining <= 26 * 3600000) {
    const refresh = () => {
        if (!home.hidden && !document.hidden && !document.querySelector('dialog[open]') && Date.now() >= refreshAt) location.reload();
    };
    setTimeout(refresh, remaining + 1000);
    document.addEventListener('visibilitychange', refresh);
    document.addEventListener('close', refresh, true);
}
navigate();
