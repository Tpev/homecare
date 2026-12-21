<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Play for Memories · A year of play</title>
<style>
<?= $style ?>
body { background:#fbf9f4 }
.review-top {padding:20px 0; border-bottom:1px solid #e6e1d9; background:#fff}
.review-top .wrap {display:flex; align-items:center; gap:18px}
.review-top img {width:102px}
.review-top strong {font:700 1.5rem/1.1 var(--serif); color:var(--evergreen); letter-spacing:-.03em}
.review-top span {margin-left:auto; color:var(--purple); font-weight:650; font-size:.9rem}
.review {display:grid; grid-template-columns: minmax(270px,345px) minmax(0,1fr); gap:clamp(22px,4vw,70px); margin-block:38px 60px; max-width:1100px}
.review aside {min-width:0}
.review h2 {font:700 2.2rem/1.08 var(--serif); letter-spacing:-.04em; color:var(--evergreen)}
.review aside p {font-size:.92rem; color:#575765; margin:12px 0 24px}
.review label {display:block; font-size:.89rem; font-weight:660; margin-top:15px}
.review input, .review select {background:white; color:var(--ink); font:inherit; font-size:.94rem; display:block; min-height:50px; border:1px solid #b5afbe; border-radius:11px; padding:8px 10px; margin:5px 0; width:100%}
.review select {text-overflow:ellipsis}
.review .pager {display:flex; justify-content:space-between; gap:8px; margin:14px 0 22px}
.review .pager button {min-height:48px; min-width:0; font-size:.95rem; flex:1; font-weight:650; color:var(--purple); border-radius:11px; background:#eee5fa}
.pager button:disabled {opacity:.5}
#position {color:var(--muted); font-size:.85rem; display:block; margin-top:10px}
.review .game {margin:0 auto}
.review .game:focus {outline:none}
.review .game-name {justify-content:space-between; padding-inline:24px}
.review .game-name span {display:flex; align-items:center; gap:10px; text-align:left}
.review .game-name small {font-weight:550; white-space:nowrap; font-size:.89rem}
.review .source {display:inline-flex; align-items:center; gap:6px; justify-content:center}
.review .instructions {padding-top:18px}
.review details.key {text-align:left; border-top:1px solid var(--line); margin-top:22px; padding:6px 0; overflow-wrap:anywhere}
.key li {margin:12px 0}
.key ol {padding-left:22px}
.key .ref {font-size:.9rem}
.key h3 {margin-top:12px; font-size:1.04rem}
.review .back {font-weight:600; color:var(--purple); display:block; min-height:48px; margin:12px auto 0}
.review .primary {margin:18px auto 0}
.review .result strong {display:block; font-size:2.5rem; color:var(--purple)}
@media(max-width:850px) {
    .review {display:block; max-width:670px; margin-block:19px}
    .review aside p {margin:7px 0 14px}
    .review h2 {font-size:1.72rem}
    .review-top span {display:none}
    .review-top strong {font-size:1.25rem}
    .review-top img {width:78px}
    .review-top {padding:14px 0}
    .review .game-name {padding-inline:13px}
    .review label {margin-top:9px}
    .review .game-name small {font-size:.79rem}
    .review .game-name img {width:32px}
    .review .pager {margin:12px 0 17px}
}
</style>
<script type="importmap"><?= forBrowser(['imports' => $imports]) ?></script>
</head>
<body>
<?= $icons[0] ?>
<div class="review-top">
    <div class="wrap"><img src="<?= $logo ?>" alt="LoLo Care">
    <strong>Play for Memories</strong><span>Offline preview</span></div>
</div>
<main class="review wrap">
    <aside aria-label="Browse the year">
        <h2>A year of play</h2>
        <p>Try any of the 365 challenges. Preview scores stay off the leaderboard. Each day includes a tip and an answer key.</p>
        <label for="type">Game</label>
        <select id="type"><option value="">All 10 games</option></select>
        <label for="search">Search the year</label>
        <input type="search" id="search" placeholder="Try a word, date or tip">
        <label for="date">Challenge date</label>
        <select id="date"></select>
        <output id="position" aria-live="polite"></output>
        <div class="pager">
            <button id="prev">← Previous</button><button id="next">Next →</button>
        </div>
    </aside>
    <div id="preview" tabindex="-1"><noscript>Turn on JavaScript to explore the year.</noscript></div>
</main>
<script type="application/json" id="art"><?= forBrowser($art) ?></script>
<script type="application/json" id="calendar"><?= forBrowser($days) ?></script>
<script type="module">
import { playDay } from 'memories/games';
import { art, icon } from 'memories/week';
const days = JSON.parse(document.getElementById('calendar').textContent);
const games = <?= forBrowser($games) ?>;
const get = id => document.getElementById(id);
const type = get('type'), search = get('search'), date = get('date'), root = get('preview');
const external = (url, label = 'Source') => `<a class="ref" target="_blank" rel="noopener noreferrer" href="${url}">${label} ${icon('external')}</a>`;
const list = (items, render) => `<ol>${items.map(item => `<li>${render(item)}</li>`).join('')}</ol>`;
const cells = numbers => numbers.map(n => n+1).join(' → ');
const price = n => '$' + n.toFixed(2);
const searchable = days.map(day => [day.number, day.date, day.label, games[day.game-1].name,
    day.tip.tip, day.tip.advice, day.tip.sourceLabel, JSON.stringify(day.puzzle)].join(' ').toLowerCase());
let matches;

function key({game, puzzle:p}) {
    switch (game) {
    case 1:
        return `<b>Shopping list</b><p>${p.shoppingList.join(', ')}</p><b>On the shelf</b><p>${p.shelves.join(' · ')}</p>`;
    case 2: case 3: case 6:
        return (p.text ? `<p>${p.text}</p>` : '') + list(p.questions, q =>
            `${q.prompt}<br><b>${q.choices[q.answer]}</b> · ${q.explanation} ${q.source ? external(q.source) : ''}`);
    case 4:
        return '<p>Card numbers run from left to right, starting at 1.</p>' + list([...new Set(p.pairs)], name =>
            `${name} · Cards ${p.pairs.indexOf(name)+1} and ${p.pairs.lastIndexOf(name)+1}`);
    case 5:
        return list(p.baskets, ([a,b]) => `${a} (${price(p.prices[a])}) + ${b} (${price(p.prices[b])}) = <b>${price(p.prices[a]+p.prices[b])}</b>`);
    case 7:
        return list(p.groups, group => `<b>${group.name}</b><br>${group.words.join(' · ')}`);
    case 8:
        return '<p>One route per garden. Number the squares across each row from the top left, starting at 1.</p>'
            + list(p.gardens, g => `<b>${g.title} · ${g.size} × ${g.size}</b><br>${cells(g.route)}`);
    case 9:
        return p.rounds.map(round => `<h3>${round.title}</h3>${list([...round.events].sort((a,b)=>a.year-b.year), event =>
            `<b>${event.year}</b> · ${event.label} ${external(event.source)}`)}<p>${round.fact}</p>`).join('');
    case 10:
        return art(p.image, 'postcard-photo') + `<p>${p.scenes.join(' · ')}</p>`;
    }
}

function show() {
    const index = date.selectedIndex;
    get('prev').disabled = index <= 0;
    get('next').disabled = index < 0 || index === matches.length - 1;
    get('position').textContent = index < 0 ? 'No matching days' : matches.length === 1 ? 'One matching day' : `${index+1} of ${matches.length} days`;
    if (index < 0) {
        root.innerHTML = '<div class="panel"><p>Try another search or choose a different game.</p></div>';
        return;
    }
    const day = matches[index], game = games[day.game-1], {tip, puzzle} = day;
    const title = puzzle.title ?? game.name;
    root.className = 'game day-' + day.game;
    const heading = `<div class="game-name"><span>${art('day-' + day.game)}${game.name}</span><small>Day ${day.number} / 365</small></div>`;
    function frame(html) {
        root.innerHTML = `<section class="panel">${heading}${html}</section><button class="back">Back to the daily tip</button>`;
        root.querySelector('.back').onclick = show;
        root.focus({preventScroll:true});
        root.scrollIntoView({block:'start'});
    }
    const play = () => playDay(day.game, root, frame, (points, summary, review = '') => {
        frame(`<div class="result"><h1>Challenge complete!</h1><strong>${40+points} / 100</strong>
            <p>${summary}</p>${review}<p class="note">Preview score only</p>
            <button class="primary" id="replay">Try again</button></div>`);
        get('replay').onclick = play;
    }, day.date, puzzle);
    root.innerHTML = `<section class="panel">
        ${heading}
        <div class="tip">
            ${art('flowers','spot')}
            <div class="eyebrow">Daily health tip · ${day.label}</div>
            <h1>${tip.tip}</h1><p>${tip.advice}</p>
            <div class="source">${external(tip.source, tip.sourceLabel)}</div>
        </div>
        <div class="instructions">
            <h2>${title}</h2><p>${game.intro}</p>
            <p class="note">40 points for finishing. ${game.scoring || 'Earn 20 more points for each correct answer.'}</p>
            <button class="primary" id="preview-play">Try this challenge ${icon('arrow')}</button>
        </div>
        <details class="key"><summary>Show answer key</summary>${key(day)}</details>
    </section>`;
    get('preview-play').onclick = play;
}
function filter() {
    const text = search.value.toLowerCase().trim();
    matches = days.filter((d,i) => (!type.value || Number(type.value)===d.game) && searchable[i].includes(text));
    date.replaceChildren(...matches.map(d => new Option(`${d.number} · ${d.label}`, d.number)));
    date.disabled = matches.length === 0;
    show();
}
games.forEach((g,i) => type.add(new Option(g.name, i+1)));
type.onchange = filter;
search.oninput = filter;
date.onchange = show;
get('prev').onclick = () => { date.selectedIndex--; show(); };
get('next').onclick = () => { date.selectedIndex++; show(); };
filter();
</script>
</body>
</html>
