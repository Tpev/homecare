// Run after php scripts/qa/memory-year.php. No server, player or leaderboard access.
import { chromium, webkit } from 'playwright';
import { strict as assert } from 'node:assert';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const folder = resolve('outputs/play-for-memories');
for (const engine of [chromium, webkit]) {
    const browser = await engine.launch();
    try {
        const page = await browser.newPage({ viewport: {width: 1280, height: 900} });
        await page.route(/^https?:/, route => route.abort());
        const errors = [];
        page.on('pageerror', err => errors.push(err.message));
        page.on('request', req => {
            if (/^https?:/.test(req.url())) errors.push(req.url());
        });
        await page.goto(pathToFileURL(resolve(folder, 'Year-in-Review.html')).href);
        await page.waitForLoadState('load');
        assert.deepEqual(errors, []);
        assert.equal(await page.locator('#date option').count(), 365);
        if (engine === chromium) {
            await page.screenshot({path: resolve(folder, 'year-desktop.png'), fullPage:true});
        }
        await page.setViewportSize({width: 360, height: 800});
        await page.selectOption('#type', '10');
        assert.equal(await page.locator('#date option').count(), 36);
        await page.fill('#search', 'watermill');
        await page.selectOption('#date', '360');
        await page.click('#preview-play');
        await page.locator('.postcard-photo').evaluate(image => image.decode());
        if (engine === chromium) {
            await page.screenshot({path: resolve(folder, 'year-mobile.png'), fullPage:true});
        }
        await page.fill('#search', '');
        await page.selectOption('#type', '');
        // Drive the same buttons as a player. Check layout on every board and every round.
        const passed = await page.evaluate(async () => {
            await document.fonts.ready;
            const days = JSON.parse(document.querySelector('#calendar').textContent);
            const date = document.querySelector('#date');
            const tips = new Set();
            for (const {number, game, puzzle: p} of days) {
                function check(condition, message) {
                    if (!condition) throw new Error('Day ' + number + ' · ' + message);
                }
                function fits() {
                    check(document.documentElement.scrollWidth <= innerWidth, 'Horizontal overflow');
                }
                function click(selector) {
                    const el = document.querySelector(selector);
                    check(el && !el.disabled, 'Unavailable control ' + selector);
                    el.click();
                }
                function pick(kind, value) { click('[data-' + kind + '="' + value + '"]'); }
                function action(name) { pick('action', name); }
                date.value = String(number);
                date.dispatchEvent(new Event('change'));
                const tip = document.querySelector('.tip p').innerText;
                check(!tips.has(tip), 'Repeated health tip');
                tips.add(tip);
                check(document.querySelector('.key').textContent.length > 18, 'Missing answer key');
                fits();
                click('#preview-play');
                fits();
                if (game === 1 || game === 6) action('ready');
                switch (game) {
                case 1:
                    p.shoppingList.forEach(item => pick('food',item));
                    fits();
                    action('check');
                    break;
                case 2: case 3: case 6:
                    for (const q of p.questions) {
                        pick('choice',q.answer);
                        fits();
                        action('next');
                    }
                    break;
                case 4:
                    for (const face of new Set(p.pairs)) {
                        pick('card',p.pairs.indexOf(face));
                        pick('card',p.pairs.lastIndexOf(face));
                    }
                    break;
                case 5:
                    for (const basket of p.baskets) {
                        basket.forEach(item => pick('food',item));
                        action('check');
                        fits();
                        action('next');
                    }
                    break;
                case 7:
                    for (const group of p.groups) {
                        group.words.forEach(word => pick('word',word));
                        fits();
                        action('check');
                    }
                    break;
                case 8:
                    for (const garden of p.gardens) {
                        garden.route.slice(1).forEach(n => pick('cell',n));
                        fits();
                        action('next');
                    }
                    break;
                case 9:
                    for (const {events} of p.rounds) {
                        [...events].sort((a,b) => a.year-b.year).forEach(event => pick('event',events.indexOf(event)));
                        action('check');
                        fits();
                        action('next');
                    }
                    break;
                case 10:
                    await document.querySelector('.postcard-photo').decode();
                    const pieces = [...p.pieces];
                    for (let i=0; i<pieces.length; i++) {
                        if (pieces[i] === i) continue;
                        const j = pieces.indexOf(i);
                        pick('piece',i);
                        pick('piece',j);
                        [pieces[i],pieces[j]] = [pieces[j],pieces[i]];
                    }
                    break;
                }
                check(document.querySelector('.result strong')?.innerText === '100 / 100', 'Expected perfect score');
                fits();
                if (number % 10 === 0) await new Promise(resolve => setTimeout(resolve,0));
            }
            return tips.size;
        });
        assert.deepEqual(errors, []);
        assert.equal(passed, 365);
        console.log(engine.name(), passed, 'dates completed at phone width, all 100/100, no network requests.');
    } finally {
        await browser.close();
    }
}
