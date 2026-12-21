// Run php scripts/qa/memory-year.php first. This renderer never touches a real player.
import { chromium } from 'playwright';
import { mkdirSync, writeFileSync, readFileSync } from 'node:fs';
import { resolve, join } from 'node:path';
import { pathToFileURL } from 'node:url';
import assert from 'node:assert/strict';

const out = resolve('outputs/play-for-memories');
const sample = process.argv.includes('--sample');
const folder = join(out, sample ? 'Social-sample' : 'Charles');
const variants = ['Screenshots', 'Feed', 'Stories'];
const canonical = 'https://carelolo.com/play-for-memories';
const csv = [['Day','Date (Eastern)','Game','File','Facebook caption','Instagram caption','Instagram Story link sticker','Image alt text']];
const tag = channel => canonical + '?utm_source=' + channel + '&utm_medium=social&utm_campaign=play_for_memories';
const pad = n => String(n).padStart(3, '0');
const slug = name => name.toLowerCase().replaceAll(/[^a-z0-9]+/g,'-');
const browser = await chromium.launch();
const errors = [];
try {
    const page = await browser.newPage({viewport:{width:540,height:980},deviceScaleFactor:2,reducedMotion:'reduce',isMobile:true,hasTouch:true});
    page.on('pageerror', err => errors.push(err.message));
    await page.route(/^https?:/, route => route.abort());
    await page.goto(pathToFileURL(join(out, 'Year-in-Review.html')).href);
    const count = await page.evaluate(async () => {
        await document.fonts.ready;
        // Use the real game and artwork in the offline reviewer. Only the surrounding
        // controls and review metadata are replaced by the two publishing frames.
        const days = JSON.parse(document.getElementById('calendar').textContent);
        const logo = document.querySelector('.review-top img').src;
        const flower = JSON.parse(document.getElementById('art').textContent).back;
        const review = document.getElementById('preview');
        document.querySelector('.review-top').hidden = true;
        document.querySelector('main').hidden = true;
        const sheet = document.createElement('div');
        sheet.id = 'sheet';
        sheet.innerHTML = '<div id="cover"><div class="topline"><b><img class="bloom" alt="">Play for Memories</b><img class="wordmark" alt="LoLo"></div>'
            + '<div class="dateline"></div><div class="stage"></div>'
            + '<div class="invite"><strong>Play free today</strong><span>carelolo.com/play-for-memories</span></div></div>';
        sheet.querySelector('.wordmark').src = logo;
        sheet.querySelector('.bloom').src = flower;
        for (let i=0;i<4;i++) {
            const petal = document.createElement('img');
            petal.src = flower;
            petal.className = 'motif motif-' + i;
            sheet.append(petal);
        }
        document.body.append(sheet);
        sheet.querySelector('.stage').append(review);
        // Keep the game panel identical to the one in the regular application.
        window.openPuzzle = async n => {
            const day = days[n-1], puzzle = day.puzzle;
            sheet.className = 'raw day-' + day.game;
            const selector = document.querySelector('#date');
            selector.value = String(n);
            selector.dispatchEvent(new Event('change'));
            document.getElementById('preview-play').click();
            const name = review.querySelector('.game-name span');
            const title = name.textContent;
            review.querySelector('.game-name').replaceChildren(...name.childNodes);
            review.querySelector('.back').remove();
            const card = i => review.querySelector('[data-card="' + i + '"]');
            if (day.game === 4) {
                const first = (day.number * 7) % 12;
                let second = (first+5) % 12;
                if (puzzle.pairs[first] === puzzle.pairs[second]) second = (second+1) % 12;
                card(first).click();
                card(second).click();
                if (review.querySelectorAll('.flipped').length !== 2) throw Error('Expected two different cards on day ' + n);
            }
            sheet.querySelector('.dateline').textContent = 'Day ' + n + ' of 365   ·   ' + day.label.replace(/^\w+, /,'') + '   ·   Alzheimer’s awareness';
            await Promise.all([...sheet.querySelectorAll('img')].map(img => img.decode()));
            await document.fonts.ready;
            const panel = review.querySelector('.panel');
            if (panel.scrollWidth > panel.clientWidth || panel.querySelector('.choices .right, .matched, .results, .answer, .feedback:not(:empty)')) {
                throw Error('Unexpected game state on day '+n);
            }
            review.blur();
            window.scrollTo(0,0);
            const box = panel.getBoundingClientRect();
            if (sheet.getBoundingClientRect().top !== 0 || box.top !== 0 || box.height > 980) throw Error('Unexpected raw panel bounds '+n);
            const raw = {x:Math.round(box.left),y:Math.round(box.top),width:Math.ceil(box.width),height:Math.ceil(box.height)};
            const setFrame = mode => {
                sheet.className = mode + ' day-' + day.game;
                const stage = sheet.querySelector('.stage');
                const room = stage.getBoundingClientRect();
                const scale = Math.min(room.width / box.width,room.height / box.height);
                review.style.setProperty('--fit',String(scale));
                const actual = panel.getBoundingClientRect();
                if (actual.bottom > room.bottom+1 || actual.top < room.top-1 || actual.left < 0 || actual.right > 540) {
                    throw Error('Clipped panel for ' + mode + ' on day ' + n);
                }
            };
            window.framePuzzle = setFrame;
            const heading = panel.querySelector('h1').innerText;
            const description = panel.innerText.replace(/\s+/g,' ').replace('0 of 6 pairs found. Choose two cards.','').trim();
            let art = '';
            if (day.game === 4) art = ' Two cards show ' + [...panel.querySelectorAll('.flipped')].map(b=>b.ariaLabel.split(', ')[1]).join(' and ') + '.';
            if (day.game === 8) art = ' ' + panel.querySelector('.bee-grid').ariaLabel;
            if (day.game === 10) art = ' Six shuffled tiles show ' + puzzle.pieces.map(i=>puzzle.scenes[i].toLowerCase()).join(', ') + '.';
            return {raw,heading,title,game:day.game,date:day.date,description:description + art};
        };
        return days.length;
    });
    assert.equal(count,365);
    await page.addStyleTag({content:readFileSync('scripts/qa/memory-social.css','utf8')});
    const numbers = sample ? [1,2,3,4,5,6,7,8,9,10,40,73,125,236,319,350,365] : Array.from({length:count},(_,i)=>i+1);
    const hooks = [
        'Can you remember all five items on today’s shopping list?',
        'One word connects all three clues. What’s your guess?',
        'Take a trip back in time with today’s history quiz.',
        'Where are the matching cards hiding? Find all six pairs.',
        'Two items, one exact total. What goes in your basket?',
        'Read today’s short story. Which little details will you remember?',
        'Nine words belong to three groups. Which trio can you spot first?',
        'Can you guide the bee to every flower and back to the hive?',
        'Which event came first? Put today’s milestones in order.',
        'Six pieces, one picture. Which two would you swap first?',
    ];
    for (const n of numbers) {
        const {raw,heading,title,game,date,description} = await page.evaluate(day=>window.openPuzzle(day),n);
        const file = date + '_day-' + pad(n) + '_' + slug(title) + '.jpg';
        const month = date.slice(0,7);
        for (const variant of variants) {
            const destination = join(folder,variant,month);
            mkdirSync(destination,{recursive:true});
            const clip = variant === 'Screenshots' ? raw : {x:0,y:0,width:540,height:variant === 'Feed' ? 675 : 960};
            if (variant !== 'Screenshots') await page.evaluate(mode=>window.framePuzzle(mode),variant.toLowerCase());
            await page.screenshot({path:join(destination,file),type:'jpeg',quality:94,clip,animations:'disabled'});
        }
        assert.deepEqual(errors,[]);
        const prompt = [2,3].includes(game) ? heading : game === 7 ? hooks[6] : heading + ' 💜 ' + hooks[game-1];
        const lead = 'Day ' + n + ' of Play for Memories · ' + prompt;
        const invite = 'Join LoLo Care for a free daily challenge to raise Alzheimer’s awareness. Play as a guest until midnight Eastern.';
        const tags = '#PlayForMemories #AlzheimersAwareness #LoLoCare';
        csv.push([n,date,title,file,lead+' '+invite+' '+tag('facebook')+' '+tags,
            lead+' '+invite+' Visit carelolo.com/play-for-memories. '+tags,tag('instagram'),
            'Play for Memories, day '+n+'. '+description]);
        if (sample || n % 25===0 || n===365) console.log(n,title,heading,raw.height);
    }
    const quoted = val => '"' + String(val).replaceAll('"','""') + '"';
    writeFileSync(join(folder,'Posting-calendar.csv'),'\uFEFF'+csv.map(row=>row.map(quoted).join(',')).join('\r\n')+'\r\n');
    const rows = csv.slice(1).map(row => Object.fromEntries(csv[0].map((column, i) => [column, String(row[i])])));
    const template = readFileSync('scripts/qa/memory-social.view.html','utf8');
    const data = JSON.stringify(rows).replaceAll('<','\\u003c');
    writeFileSync(join(folder,'index.html'),template.replace('__DATA__', () => data));
} finally {
    await browser.close();
}
