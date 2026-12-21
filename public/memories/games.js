import { art, button, icon } from './week.js';
import { cardBack } from './assets.js';
import { beeTrail } from './bee-trail.js?v=3';
import { timeline } from './timeline.js?v=3';
import { postcard } from './postcard.js?v=3';

function playDay(day, root, frame, finish, date, puzzle) {
    const { shoppingList, shelves, prices, baskets, pairs, groups, words } = puzzle;
    const total = items => items.reduce((sum, item) => sum + prices[item], 0);
    const proof = [];
    const get = selector => root.querySelector(selector);
    const all = selector => root.querySelectorAll(selector);
    const action = name => get(`[data-action="${name}"]`);
    const step = n => `<div class="step">Round ${n + 1} of 3</div>`;
    const nextButton = n => button('next', `${n < 2 ? 'Next round' : 'See results'} ${icon('arrow')}`);
    const peek = (label, text) => `<details><summary>${label}</summary><p>${text}</p></details>`;
    const picture = item => art(item.toLowerCase().replaceAll(' ', '-'));
    const food = item => `${picture(item)}<span>${item}</span>`;
    const price = value => '$' + (Number.isInteger(value) ? value : value.toFixed(2));
    const feedback = '<div role="status" class="feedback"></div>';

    // Apply the same selection and keyboard behavior to groceries and word groups.
    function selectSet(kind, limit, check) {
        const tiles = all(`[data-${kind}]`);
        const picked = new Set();
        const submit = action('check');
        const update = () => {
            submit.disabled = picked.size !== limit;
            get('.count').textContent = `${picked.size} of ${limit} selected`;
            tiles.forEach(tile => {
                const active = picked.has(tile.dataset[kind]);
                tile.setAttribute('aria-pressed', active);
                tile.disabled = !active && picked.size === limit;
            });
        };
        tiles.forEach(tile => {
            tile.onclick = () => {
                const value = tile.dataset[kind];
                if (picked.has(value)) picked.delete(value);
                else picked.add(value);
                get('.feedback').textContent = '';
                update();
            };
        });
        submit.onclick = () => check([...picked]);
        update();
    }

    function study() {
        const shop = day === 1;
        frame(`
            <h1>${puzzle.title}</h1>
            ${shop ? `<p>Take a good look at these five items. Find them on the shelf when you’re ready.</p>
                <ul class="list">${shoppingList.map(item => `<li>${food(item)}</li>`).join('')}</ul>`
                : `<p class="story">${puzzle.text}</p><p class="note">Next, answer three questions about the story.</p>`}
            ${button('ready', `${shop ? 'Go to the market' : 'Start questions'} ${icon('arrow')}`)}
        `, true);
        action('ready').onclick = () => shop ? market() : quiz(puzzle.questions);
    }

    function market(round = 0, correct = 0) {
        const shop = day === 1;
        const target = shop ? null : total(baskets[round]);
        frame(`
            <div class="step">${puzzle.title}${shop ? '' : ' · Round ' + (round + 1) + ' of 3'}</div>
            <h1>${shop ? 'Find the five items' : `Spend exactly ${price(target)}`}</h1>
            <p>${shop ? 'Choose five items. Tap again to put one back.' : 'Pick two items that add up to this amount.'}</p>
            ${shop ? peek('Peek at the list', shoppingList.join(', ')) : ''}
            <div class="grid food">
                ${(shop ? shelves : Object.keys(prices)).map(item => `
                    <button data-food="${item}">${food(item)}${shop ? '' : `<b>${price(prices[item])}</b>`}</button>`).join('')}
            </div>
            <div class="controls"><span class="count" role="status"></span>${button('check', 'Check basket')}</div>
            ${feedback}
        `);
        selectSet('food', shop ? 5 : 2, picked => {
            if (shop) {
                const missing = shoppingList.filter(item => !picked.includes(item));
                const found = 5 - missing.length;
                const review = missing.length ? `<p class="note">Also on the list — ${missing.join(', ')}</p>` : '';
                finish(12 * found, `You found ${found} of the 5 items.`, review, picked);
                return;
            }
            proof.push(picked);
            const cost = total(picked);
            const match = target === cost;
            const solution = (match ? picked : baskets[round]).map(item => `${item} (${price(prices[item])})`).join(' + ');
            reveal(`${match ? 'Exactly right!' : `Your basket came to ${price(cost)}.`} ${solution} = ${price(target)}.`, round, correct + Number(match), market);
        });
    }

    function quiz(questions, round = 0, correct = 0) {
        const q = questions[round];
        frame(`
            ${step(round)}
            <h1 class="question">${q.prompt}</h1>
            ${q.clues ? `<div class="clues">${q.clues.map(clue => `<span>${clue.replace('___', '<i class="blank"> blank </i>')}</span>`).join('')}</div>` : ''}
            ${day === 6 ? peek('Read the story again', puzzle.text) : ''}
            <div class="choices">${q.choices.map((choice, i) => `<button data-choice="${i}">${choice}</button>`).join('')}</div>
            ${feedback}
        `, true);
        all('[data-choice]').forEach((choice, i) => {
            choice.onclick = () => {
                proof.push(i);
                const match = i === q.answer;
                const right = get(`[data-choice="${q.answer}"]`);
                right.classList.add('right');
                right.insertAdjacentHTML('beforeend', icon('check'));
                if (!match) choice.classList.add('picked');
                const source = q.source ? ` <a href="${q.source}" target="_blank" rel="noopener noreferrer">Source ${icon('external')}</a>` : '';
                reveal(`${match ? 'That’s right!' : `The answer is ${q.choices[q.answer]}.`} ${q.explanation}${source}`,
                    round, correct + Number(match), (n, score) => quiz(questions, n, score));
            };
        });
    }

    function reveal(message, round, correct, advance) {
        all('.choices button, .grid button').forEach(tile => { tile.disabled = true; });
        get('.controls')?.remove();
        get('.feedback').innerHTML = `<p>${message}</p>${nextButton(round)}`;
        const next = action('next');
        next.onclick = () => {
            if (round < 2) advance(round + 1, correct);
            else finish(correct * 20, `You got ${correct} out of 3 rounds right.`, '', proof);
        };
        next.focus({ preventScroll: true });
        next.scrollIntoView({ block: 'nearest' });
    }

    function matching() {
        const open = [];
        let matches = 0;
        let misses = 0;
        frame(`
            <h1>${puzzle.title}</h1>
            <p>Turn over two cards at a time. If they differ, choose another card to keep playing.</p>
            <div class="count" role="status">0 of 6 pairs found</div>
            <div class="grid cards">
                ${pairs.map((_, i) => `<button data-card="${i}"></button>`).join('')}
            </div>
        `);
        const status = get('.count');
        const cover = card => {
            const number = Number(card.dataset.card) + 1;
            card.innerHTML = `<img src="${cardBack}" alt="">`;
            card.className = 'covered';
            card.setAttribute('aria-label', `Card ${number}, face down`);
        };
        all('[data-card]').forEach((card, i) => {
            cover(card);
            card.onclick = () => {
                if (open.includes(card)) {
                    if (open.length === 2) {
                        open.splice(0).forEach(cover);
                        status.textContent = `${matches} of 6 pairs found. Choose two cards.`;
                    }
                    return;
                }
                // Mismatches stay readable until the player decides to continue.
                if (open.length === 2) open.splice(0).forEach(cover);
                card.className = 'flipped';
                card.innerHTML = picture(pairs[i]);
                card.setAttribute('aria-label', `Card ${i + 1}, ${pairs[i]}`);
                open.push(card);
                if (open.length === 1) {
                    status.textContent = `${matches} of 6 pairs found. ${pairs[i]} revealed.`;
                    return;
                }
                const first = pairs[open[0].dataset.card];
                proof.push(Number(open[0].dataset.card), i);
                if (first === pairs[i]) {
                    matches++;
                    open.splice(0).forEach(tile => {
                        tile.className = 'matched';
                        tile.disabled = true;
                        tile.insertAdjacentHTML('beforeend', icon('check'));
                    });
                    if (matches === 6) {
                        const extra = Math.max(0, misses - 3);
                        finish(Math.max(0, 60 - 10 * extra), `All six pairs found in ${6 + misses} turns.`, '', proof);
                        return;
                    }
                    status.textContent = `A match! ${matches} of 6 pairs found.`;
                } else {
                    misses++;
                    status.textContent = `${first} and ${pairs[i]}. Try another pair.`;
                }
            };
        });
    }

    function groupWords(found = [], score = 0) {
        const left = groups.filter(group => !found.includes(group));
        const solved = found.map(group => `<div class="solved"><b>${group.name}</b> ${group.words.join(' · ')}</div>`).join('');
        if (!left.length) {
            finish(score, `You found ${score / 20} of 3 groups without a reveal.`, solved, proof);
            return;
        }
        const available = words.filter(word => left.some(group => group.words.includes(word)));
        frame(`
            <h1>Find three groups</h1>
            <p>Choose three words with a common feature.</p>
            ${solved}
            <div class="grid words">${available.map(word => `<button data-word="${word}">${word}</button>`).join('')}</div>
            <div class="controls"><span role="status" class="count"></span>${button('check', 'Check group')}</div>
            ${feedback}
            ${peek('Get a hint', `Look for ${left[0].name.toLowerCase()}.`)}
            <details><summary>Need more help?</summary>
                <p>You can reveal one group and skip its 20 points.</p>
                ${button('reveal', 'Reveal a group', 'secondary')}
            </details>
        `);
        action('reveal').onclick = () => {
            proof.push(null);
            groupWords([...found, left[0]], score);
        };
        selectSet('word', 3, picked => {
            const group = left.find(group => picked.every(word => group.words.includes(word)));
            if (group) {
                proof.push(picked);
                groupWords([...found, group], score + 20);
            } else get('.feedback').textContent = 'Try a different trio. Tap a word to put it back.';
        });
    }

    switch (day) {
        case 1:
        case 6: return study();
        case 2:
        case 3: return quiz(puzzle.questions);
        case 4: return matching();
        case 5: return market();
        case 7: return groupWords();
        case 8: return beeTrail(root, frame, finish, puzzle.gardens);
        case 9: return timeline(root, frame, finish, puzzle.rounds);
        case 10: return postcard(root, frame, finish, puzzle);
    }
}

export { playDay };
