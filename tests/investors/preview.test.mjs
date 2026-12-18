import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { after, before, test } from 'node:test';
import { chromium, expect } from '@playwright/test';
import { seed } from '../../resources/investors/model.js';

let server, browser, url;

before(async () => {
    server = spawn(process.execPath, ['resources/investors/serve.mjs', '0'], {
        cwd: new URL('../../', import.meta.url), stdio: ['ignore', 'pipe', 'inherit'], windowsHide: true,
    });
    const [startup] = await Promise.race([once(server.stdout, 'data'), once(server, 'exit')]);
    url = String(startup).match(/http:\/\/127\.0\.0\.1:\d+\//)?.[0];
    assert.ok(url, 'Investor preview failed to start');
    browser = await chromium.launch();
});

after(async () => {
    server?.kill();
    await browser?.close();
});

async function preview(t, path, viewport) {
    const context = await browser.newContext({ baseURL: url, viewport });
    const errors = [];
    context.setDefaultTimeout(5000);
    await context.route('https://i.ytimg.com/vi_webp/_nve3ZnFsGM/**', route =>
        route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="480" height="360"/>' }));
    context.on('weberror', error => errors.push(error.error().message));
    context.on('response', response => {
        if (!response.ok()) errors.push(`${response.status()} ${response.url()}`);
    });
    t.after(async () => {
        await context.close();
        assert.deepEqual(errors, []);
    });
    const page = await context.newPage();
    await page.goto(path);
    return page;
}

const button = (scope, name) => scope.getByRole('button', { name, exact: true });
const link = (scope, name) => scope.getByRole('link', { name, exact: true });
const sectionNav = page => page.getByRole('navigation', { name: 'Overview sections' });

async function expectInvestorSurface(page) {
    await expect(page.locator('body')).not.toContainText(
        /\b(?:sample|demo|preview|pitch deck|founder dashboard|review as founder|switch investor|investor view|visitor view|use sample details)\b/i,
    );
    await expect(page.locator([
        'a[href^="#founder/"]', 'a[href^="#preview/"]', '[data-action="views"]', '[data-action="view-as"]',
        '[data-action="reset"]', '[data-action="deck"]', '[data-action^="slide-"]',
    ].join(', '))).toHaveCount(0);
}

test('an investor session uses server state only and cannot switch to management through a URL', async t => {
    const page = await preview(t, 'about:blank');
    const investor = {
        id: 'my-record', name: 'Taylor Hall', email: 'taylor@example.com',
        status: 'approved', amount: 0, note: '', questions: [],
    };
    const round = {
        ...seed().rounds[0], people: [investor], reservedTotal: 25000, reservationCount: 1,
    };
    const state = { rounds: [round] };
    const shell = await (await page.request.get('/')).text();
    const requested = [];
    page.on('request', request => requested.push(request.url()));
    await page.route(url => url.pathname === '/investor/first', route => route.fulfill({
        contentType: 'text/html',
        body: shell.replace('data-mode="standalone"',
            `data-mode="investor" data-contact="calls@example.test" data-csrf="test-token" data-endpoint="/investor/first/actions" data-state='${JSON.stringify(state)}'`),
    }));
    let submitted;
    await page.route('**/investor/first/actions', route => {
        const request = route.request();
        submitted = { data: request.postDataJSON(), token: request.headers()['x-csrf-token'] };
        investor.amount = Number(submitted.data.amount);
        round.reservedTotal += investor.amount;
        round.reservationCount++;
        return route.fulfill({ json: state });
    });

    await page.goto('/investor/first#founder/first');
    await expectInvestorSurface(page);
    await expect(page.locator('.reserved')).toContainText('$25,000');
    await expect(button(page, 'Investor profile')).toBeVisible();
    const watermark = page.locator('#app .room-watermark');
    await expect(watermark).toContainText(investor.name);
    await expect(watermark).toContainText(investor.email);
    await expect(watermark).toHaveCSS('pointer-events', 'none');
    const call = link(page, 'Schedule a call with the founding team');
    await expect(call).toHaveAttribute('href', /^mailto:calls@example\.test\?subject=.+&body=.+/);
    await link(page, 'Q&A').click();
    await expect(call).toBeVisible();
    await expect(watermark).toContainText(investor.email);
    await link(page, 'Overview').click();
    await button(page, 'Make a reservation').click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Reservation amount').fill('10000');
    await button(dialog, 'Submit reservation').click();
    await expect(dialog).toContainText('Reservation saved');
    await button(dialog, 'Done').click();
    assert.equal(submitted.token, 'test-token');
    assert.equal(submitted.data.type, 'reserve');
    assert.equal(submitted.data.personId, undefined);
    await expect(page.locator('.reserved')).toContainText('$35,000');
    await expect(button(page, /Manage reservation.*10,000/)).toBeVisible();
    await page.goto('/investor/first#preview/first');
    await expectInvestorSurface(page);
    assert.equal(requested.some(url => /\/founder(?:\.js)?$/.test(url)), false);
    assert.deepEqual(await page.evaluate(() => [localStorage.length, sessionStorage.length]), [0, 0]);
});

test('the homepage video plays inline and stops on close or opening a reservation', async t => {
    const page = await preview(t, '/');
    const cover = page.locator('.video-cover');
    const video = cover.locator('iframe[title="How LoLo Care works for families"]');
    const play = cover.getByRole('button', { name: /Watch video/ });
    await expect(cover.locator('iframe')).toHaveCount(0);
    await page.route('https://www.youtube-nocookie.com/embed/_nve3ZnFsGM?*', route =>
        route.fulfill({ contentType: 'text/html', body: '<p>LoLo video</p>' }));
    await play.click();
    await expect(video).toHaveAttribute('src', /_nve3ZnFsGM\?autoplay=1/);
    await expect(video.contentFrame().getByText('LoLo video')).toBeVisible();
    await button(cover, 'Close video').click();
    await expect(cover.locator('iframe')).toHaveCount(0);
    await expect(play).toBeFocused();
    await page.setViewportSize({ width: 320, height: 800 });
    assert.ok(await cover.evaluate(node => node.scrollWidth <= node.clientWidth));
    await play.click();
    await expect(video).toBeVisible();
    await button(page, 'Make a reservation').click();
    await expect(cover.locator('iframe')).toHaveCount(0);
    await expect(page.getByRole('dialog').getByLabel('Reservation amount')).toBeVisible();
    await expectInvestorSurface(page);
});

test('the overview distinguishes national billings, industry size and modeled net revenue', async t => {
    const page = await preview(t, '/');
    const nav = sectionNav(page);
    await expect(page.locator('header nav a')).toHaveText(['Overview', 'Q&A']);
    await expectInvestorSurface(page);
    await expect(page.locator('[data-action="profile"]')).toHaveCount(0);
    await expect(page.locator('.round')).toContainText('$350,000');
    await expect(page.locator('.round')).not.toContainText('$140,000');
    await expect(page.locator('.round .meter')).toHaveCount(0);
    await expect(nav.getByRole('link')).toHaveText([
        'Summary', 'Market', 'Opportunity', 'Business model', 'Traction', '2027 plan', 'Vision',
    ]);
    assert.deepEqual(await page.locator('section[data-chapter]').evaluateAll(nodes => nodes.map(n => n.dataset.chapter)),
        ['summary', 'market', 'opportunity', 'model', 'traction', 'plan', 'vision']);
    await link(nav, 'Market').click();
    await expect(page).toHaveURL(url + '#overview/first/market');
    const market = page.locator('section[data-chapter="market"]');
    await expect(market).toBeInViewport();
    await expect(market.getByRole('heading', { level: 2 })).toContainText('$191.6B');
    await expect(market.locator(':scope > p').first()).toContainText('17 million people');
    await expect(market.locator('a[href*="ibisworld.com/united-states/market-size/"]')).toBeVisible();
    await expect(market).toContainText('64.8 million');
    await expect(market).not.toContainText(/Charlotte|Wake County|North Carolina|\$101\.6B/);
    await expect(market.locator('input, select, [contenteditable]')).toHaveCount(0);

    const tiers = market.locator('.market-tier');
    await expect(tiers.locator('h4 b')).toHaveText(['TAM', 'SAM', 'SOM']);
    await expect(tiers.locator('strong')).toHaveText(['12.6M', '1.84M', '56,776']);
    await expect(tiers.nth(1)).toContainText('14.6%');
    await expect(tiers.nth(2)).toContainText('3.1% of SAM');
    await expect(tiers.nth(2)).toContainText('all 387 U.S. metro areas');
    const target = market.locator('.market-target');
    await expect(target).toContainText('5 hours a week × 52 weeks × $31/hour');
    await expect(target.locator('b')).toHaveText(['$457.6M', '$100.7M']);
    await expect(target).toContainText('Family billings');
    await expect(target).toContainText('Net revenue at $6.82/hour (22%)');
    await expect(market.getByRole('columnheader', { name: 'Net revenue' })).toBeVisible();
    const coverage = market.getByRole('table').locator('tbody tr');
    await expect(coverage.locator('th')).toHaveText(['Triangle', 'Top 50 metros', 'Top 100 metros', 'All 387 metros']);
    await expect(coverage.first().locator('td')).toHaveText(['355,220', '372', '$3M', '$660K']);
    await expect(coverage.nth(1).locator('td')).toHaveText(['33,119,733', '34,704', '$279.7M', '$61.5M']);
    await expect(coverage.nth(2).locator('td')).toHaveText(['41,031,659', '42,994', '$346.5M', '$76.2M']);
    await expect(coverage.last().locator('td')).toHaveText(['54,184,477', '56,776', '$457.6M', '$100.7M']);
    await expect(page.locator('.economics .spread b')).toHaveText('$31');
    await expect(page.locator('.economics dd')).toHaveText(['$6.82', '22%']);
    await expect(page.locator('.economics small')).toContainText('$34.10 in weekly net revenue');
    await expect(page.locator('[data-chapter="model"]')).toContainText('$6.82 in net revenue per hour');
    await expect(page.locator('.overview-story')).not.toContainText(/\$4\b|\bmargin\b/i);

    await expect(market.locator('.market-note')).toContainText('283,879 staffed hours');
    const comparison = market.locator('.market-scale');
    await expect(comparison.locator('b')).toHaveText('0.24%');
    await expect(comparison.locator('strong')).toHaveText(['$457.6M in annual family billings', '$191.6B']);
    await market.getByText('Sources & assumptions').click();
    await expect(market).toContainText('3.9% revenue growth in 2026');
    await expect(market.getByText(/\$131\.36 billion/)).toBeVisible();
    await expect(market.locator('a[href*="mordorintelligence.com"]')).toBeVisible();
    const study = market.locator('a[href*="healthaffairs.org"]');
    await expect(study).toBeVisible();
    await expect(study).toHaveAttribute('target', '_blank');
    await expect(market.locator('a[href*="census.gov"]')).toHaveCount(4);
});

test('overview compares partial Q4 with all of Q3 and links the partnership and review excerpts', async t => {
    const page = await preview(t, '/#overview/first/traction');
    const section = page.locator('[data-chapter="traction"]');
    await expect(section).toBeInViewport();
    await expect(section.locator('h2')).toContainText('31.2% growth in care hours with Q4 still underway');
    await expect(section.locator('.volume-chart .spread span')).toHaveText(['Q3 2026 · Full quarter', 'Q4 2026 · Through mid-December']);
    await expect(section.locator('.volume-chart b')).toHaveText(['359 hours', '471 hours']);
    await expect(section.locator('.progress-breakdown .comparison b')).toHaveText(['$60', '$30', '≈$14–$17']);
    await expect(link(section, 'Cost Per Lead')).toHaveAttribute('href', '#traction/first/2');
    await expect(section.locator('.progress-breakdown strong')).toHaveText(['2 per week', '84.62%', '646']);
    await expect(section.locator('.progress-breakdown')).toContainText('caregivers have created an account on LoLo Care.');
    await expect(link(section, 'ALZ.org')).toHaveAttribute('href', 'https://www.alz.org/');
    await expect(section.getByRole('heading', { name: '25 five-star reviews' })).toBeVisible();
    await expect(section.locator('blockquote')).toHaveCount(3);
    await expect(section.locator('figcaption b')).toHaveText(['Chris Hooks', 'Phil Collins', 'Margaleine Tondo']);
    for (const quote of await section.locator('figure').all()) {
        await expect(quote.getByRole('link')).toHaveAttribute('href', await quote.locator('blockquote').getAttribute('cite'));
    }
    await page.setViewportSize({ width: 360, height: 800 });
    await expect(section.locator('.care-growth')).toBeVisible();
    assert.ok(await section.evaluate(node => node.scrollWidth <= node.clientWidth));
});

test('the 2027 expansion plan leads to a non-binding reservation from Our ambition', async t => {
    const page = await preview(t, '/#overview/first/plan');
    const plan = page.locator('[data-chapter="plan"]');
    await expect(plan.locator('.milestone strong')).toHaveText('500');
    await expect(plan.locator('.milestone')).toContainText(/weekly customers.*December 2027/is);
    await expect(plan.locator('.roadmap li')).toContainText([/March 2027.*North Carolina/is, /July 2027.*second state/is]);

    await link(sectionNav(page), 'Vision').click();
    const vision = page.locator('[data-chapter="vision"]');
    await expect(vision.locator('img')).toHaveCount(0);
    await button(vision, 'Reserve in this round').click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByLabel('Reservation amount')).toBeVisible();
    await expect(dialog).toContainText('non-binding interest only');
});

test('reserve at the minimum, edit, then withdraw after the founder closes the round', async t => {
    const page = await preview(t, '/');
    const dialog = page.getByRole('dialog');
    const vision = page.locator('[data-chapter="vision"]');
    await button(page, 'Make a reservation').click();
    await expect(dialog.getByText('Post-money SAFE Note')).toBeVisible();
    await expect(dialog.getByText('$8,000,000 valuation cap · 20% discount')).toBeVisible();
    await dialog.getByLabel('Reservation amount').fill('9999');
    await button(dialog, 'Submit reservation').click();
    await expect(dialog.getByRole('alert')).toContainText('$10,000');
    await button(dialog, '$10,000').click();
    await button(dialog, 'Submit reservation').click();
    await expect(dialog).toContainText(/non-binding/i);
    await expectInvestorSurface(page);
    await button(dialog, 'Done').click();
    await expect(page.locator('.round .reserved b')).toHaveText('$10,000');
    await expect(button(vision, 'Manage my reservation')).toBeEnabled();
    await button(page, /Manage reservation.*10,000/).click();
    await button(dialog, '$25,000').click();
    await button(dialog, 'Save reservation').click();
    await button(dialog, 'Done').click();
    await page.reload();
    await expect(page.locator('.round .reserved b')).toHaveText('$25,000');

    await page.goto('/#founder/first');
    await button(page, 'Close round').click();
    await button(dialog, 'Close round').click();
    await page.goto('/#overview/first');
    await button(page, /Manage reservation.*25,000/).click();
    await expect(dialog.getByLabel('Reservation amount')).toHaveCount(0);
    await button(dialog, 'Withdraw reservation').click();
    await button(dialog, 'Confirm withdrawal').click();
    await expect(button(page.locator('.round'), 'Reservations closed')).toBeDisabled();
    await expect(button(vision, 'Reservations closed')).toBeDisabled();
    await expect(page.locator('.round')).toContainText('$350,000');
    await expect(page.locator('.round .meter')).toHaveCount(0);
    await expectInvestorSurface(page);
});

test('a guest receives approval and a private answer from a separate founder tab', async t => {
    const guest = await preview(t, '/#access/first', { width: 390, height: 844 });
    await expectInvestorSurface(guest);
    await guest.getByLabel('Full name').fill('Robin Lee');
    await guest.getByLabel('Email address').fill('robin@example.com');
    await button(guest, 'Request access').click();
    await expect(guest.getByText('Request received.')).toBeVisible();
    await expectInvestorSurface(guest);

    const founder = await guest.context().newPage();
    await founder.goto('/#founder/first');
    const contact = founder.locator('.contact').filter({ hasText: 'robin@example.com' });
    await button(contact, 'Approve').click();
    await expectInvestorSurface(guest);
    await link(guest, 'Enter investor room').click();
    await expectInvestorSurface(guest);
    await link(guest, 'Q&A').click();
    await guest.getByLabel('Ask the team').fill('Can we meet this week?');
    await button(guest, 'Send question').click();
    await expect(guest.getByText('No reply yet.')).toBeVisible();
    await expectInvestorSurface(guest);

    await link(founder, /^Questions/).click();
    await expect(contact).toContainText('Can we meet this week?');
    await contact.getByLabel('Private reply').fill('Thursday works for us.');
    await button(contact, 'Reply').click();
    await expect(guest.getByText('Thursday works for us.')).toBeVisible();
    await founder.goto('/#questions/first');
    await expect(founder.getByText('No questions yet.')).toBeVisible();
});

test('a new round starts as a private draft and opens independently', async t => {
    const page = await preview(t, '/#founder/first');
    const dialog = page.getByRole('dialog');
    await button(page, 'New round').click();
    await dialog.getByLabel('Round name').fill('Seed round');
    await dialog.getByLabel('Target').fill('700000');
    await dialog.getByRole('textbox', { name: /Valuation cap/ }).fill('9000000');
    await dialog.getByLabel('Discount (%)').fill('15');
    await dialog.getByLabel('Minimum reservation').fill('25000');
    await button(dialog, 'Create draft').click();
    await expect(page.getByText('Only visible to founders until opened.')).toBeVisible();
    await expect(link(page, 'View access page')).toHaveCount(0);
    const roundId = await page.getByLabel('Select round').inputValue();
    await link(page, 'Review round').click();
    await expect(page.locator('section[data-chapter]')).toHaveCount(7);
    await link(sectionNav(page), 'Market').click();
    await expect(page).toHaveURL(url + '#preview/' + roundId + '/market');
    await expect(page.locator('main a:is([href^="#traction/"], [href^="#questions/"], [href^="#documents/"])')).toHaveCount(0);
    await expect(button(page, 'Make a reservation')).toBeDisabled();
    await expect(button(page.locator('[data-chapter="vision"]'), 'Reserve in this round')).toBeDisabled();
    await expect(page.getByText('$9,000,000')).toBeVisible();
    await expect(page.getByText('15%')).toBeVisible();
    await page.goto('/#founder/' + roundId);
    await button(page, 'Open round').click();
    await button(dialog, 'Open round').click();
    await expect(link(page, 'View access page')).toBeVisible();
    for (const amount of ['$0', '$700,000', '$9,000,000', '$25,000']) {
        await expect(page.getByText(amount, { exact: true })).toBeVisible();
    }
    await expect(page.getByText('No access requests for this round yet.')).toBeVisible();
    await link(page, 'View access page').click();
    await page.getByLabel('Full name').fill('Alex Morgan');
    await page.getByLabel('Email address').fill('alex@example.com');
    await button(page, 'Request access').click();
    await expect(page.getByText('Request received.')).toBeVisible();
    await expectInvestorSurface(page);
    await page.goto('/#founder/' + roundId);
    await page.getByLabel('Select round').selectOption('first');
    await expect(page.locator('.stats')).toContainText('$0');
    await expect(page.getByText('20% discount')).toBeVisible();
    await expect(button(page, 'Close round')).toBeVisible();
    await expect(page.getByText('alex@example.com')).toHaveCount(0);
});

test('changing the round structure hides the SAFE discount and persists the new terms', async t => {
    const page = await preview(t, '/#founder/first');
    const dialog = page.getByRole('dialog');
    await button(page, 'Edit round').click();
    await dialog.getByRole('combobox').selectOption('valuation');
    await expect(dialog.getByLabel('Discount (%)')).toBeHidden();
    await button(dialog, 'Save changes').click();
    await page.reload();
    await link(page, 'Review round').click();
    await expect(page.getByText('Valuation', { exact: true })).toBeVisible();
    await expect(page.getByText('Discount', { exact: true })).toHaveCount(0);
    await expect(page.locator('.round')).toContainText('$350,000');
});

test('investor materials work at phone width, including both documents and return to the round', async t => {
    const page = await preview(t, '/', { width: 360, height: 800 });
    const dialog = page.getByRole('dialog');
    const fits = async () => assert.ok(await page.evaluate(() =>
        document.documentElement.scrollWidth <= document.documentElement.clientWidth));
    const jump = page.getByRole('combobox', { name: 'Jump to section' });
    await jump.selectOption('market');
    const market = page.locator('section[data-chapter="market"]');
    await expect(market).toBeInViewport();
    await expect(market.getByRole('combobox')).toHaveCount(0);
    await expect(market.locator('.market-tier strong')).toHaveText(['12.6M', '1.84M', '56,776']);
    await expect(market.getByRole('table').getByText('$100.7M')).toBeVisible();
    await market.getByText('Sources & assumptions').click();
    await fits();
    await jump.selectOption('vision');
    await expect(page).toHaveURL(url + '#overview/first/vision');
    await expect(page.locator('section[data-chapter="vision"]')).toBeInViewport();
    await fits();
    await jump.selectOption('summary');
    await expect(page.locator('section[data-chapter="summary"]')).toBeInViewport();
    await expect(page.getByText(/Post-money SAFE Note/)).toBeVisible();
    await expect(page.getByText('$8,000,000')).toBeVisible();
    await expect(page.getByText('20%', { exact: true })).toBeVisible();
    await expectInvestorSurface(page);
    await link(page, 'View traction').click();
    await expect(page.getByRole('heading', { name: 'Traction', exact: true })).toBeVisible();
    await expect(page.getByText('84.62%')).toBeVisible();
    await expect(page.locator('.detail-chart')).toContainText('received multiple visits or arranged recurring care');
    await expect(page.getByText('Launched in Wake County', { exact: true })).toBeVisible();
    await expect(page.getByText('Expanded to Charlotte', { exact: true })).toBeVisible();
    await fits();
    await link(page, /^Care volume/).click();
    await expect(page.getByText('112 more hours than in all of Q3.')).toBeVisible();
    await expect(page.getByText('Q4 2026 to date')).toBeVisible();
    await link(page, /^Cost Per Lead/).click();
    await expect(page.getByText('$60', { exact: true })).toBeVisible();
    await expect(page.getByText('$30', { exact: true })).toBeVisible();
    await expect(page.getByText('≈$14–$17', { exact: true })).toBeVisible();
    await link(page, /^New customers/).click();
    await expect(page.getByText(/averaging 2 new customers a week/)).toBeVisible();
    await fits();
    await expect(page.locator('header nav a')).toHaveText(['Overview', 'Q&A']);
    await expectInvestorSurface(page);
    await page.goto('/#documents/first');
    await expect(page.locator('main button')).toHaveCount(2);
    await expectInvestorSurface(page);
    await button(page, /^Operating metrics/).click();
    for (const fact of ['85% of our customers', '84.62%', '359 h', '471 h', '≈$14–$17', '2 per week', 'Wake County', 'Charlotte in November 2026']) {
        await expect(dialog).toContainText(fact);
    }
    await expectInvestorSurface(page);
    await button(dialog, 'Close dialog').click();
    await button(page, /^Round summary/).click();
    await expect(dialog.getByText('$350,000')).toBeVisible();
    await expect(dialog.getByText('Post-money SAFE Note')).toBeVisible();
    await expect(dialog.getByText('Valuation cap')).toBeVisible();
    await expect(dialog.getByText('$8,000,000')).toBeVisible();
    await expect(dialog.getByText('20%')).toBeVisible();
    await expectInvestorSurface(page);
    await fits();
    await button(dialog, 'Close dialog').click();
    await link(page, 'Overview').click();
    await expect(button(page, 'Make a reservation')).toBeVisible();
    await fits();
    await page.goto('/#founder/first');
    await expect(button(page, 'New round')).toBeVisible();
    await fits();
});
