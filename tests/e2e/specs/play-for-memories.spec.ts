import { expect, test, type Page } from '@playwright/test';

const home = '/play-for-memories';
test.use({ viewport: { width: 360, height: 800 }, hasTouch: true });

async function fitsPhone(page: Page) {
    await page.waitForLoadState('load');
    const overflow = await page.evaluate(async () => {
        await document.fonts.ready;
        return document.documentElement.scrollWidth - document.documentElement.clientWidth;
    });
    expect(overflow, 'The game should fit without horizontal scrolling').toBeLessThanOrEqual(0);
}

async function start(page: Page, day: number) {
    await page.setExtraHTTPHeaders({'X-Test-Day': String(day)});
    await page.goto(home);
    await page.locator('.hero .primary').tap();
    const play = page.locator('[data-action="start"]');
    await expect(play).toBeVisible();
    await expect(page.locator('.tip h1')).not.toBeEmpty();
    await expect(page.locator('.tip .source')).toHaveAttribute('href', /^https:\/\//);
    await fitsPhone(page);
    await play.tap();
    if (day % 10 === 1 || day % 10 === 6) {
        await fitsPhone(page);
        await page.locator('[data-action="ready"]').tap();
    }
    await fitsPhone(page);
}

async function checkSet(page: Page, kind: 'food' | 'word', items: string[]) {
    for (const item of items) {
        await page.locator(`[data-${kind}="${item}"]`).tap();
    }
    await page.locator('[data-action="check"]').tap();
}

async function quiz(page: Page, answers: number[]) {
    for (const answer of answers) {
        await page.locator(`[data-choice="${answer}"]`).tap();
        await fitsPhone(page);
        await page.locator('[data-action="next"]').tap();
    }
}

const games = [
    (page: Page) => checkSet(page, 'food', ['Apple', 'Bread', 'Milk', 'Carrots', 'Cheese']),
    (page: Page) => quiz(page, [1, 0, 2]),
    (page: Page) => quiz(page, [2, 1, 0]),
    async (page: Page) => {
        for (const card of [0, 7, 1, 9, 2, 4, 3, 10, 5, 8, 6, 11]) {
            await page.locator(`[data-card="${card}"]`).tap();
        }
    },
    async (page: Page) => {
        for (const items of [['Apple', 'Bread'], ['Milk', 'Cheese'], ['Eggs', 'Grapes']]) {
            await checkSet(page, 'food', items);
            await page.locator('[data-action="next"]').tap();
        }
    },
    (page: Page) => quiz(page, [0, 2, 1]),
    async (page: Page) => {
        for (const words of [['Comb', 'Saw', 'Zipper'], ['Shirt', 'Guitar', 'Bottle'], ['Clock', 'Coin', 'Dice']]) {
            await checkSet(page, 'word', words);
        }
    },
    async (page: Page) => {
        const routes = [
            [1, 2, 5, 4, 7, 8],
            [8, 4, 0, 1, 2, 3, 7, 6, 10, 11, 15],
            [5, 1, 0, 4, 8, 12, 13, 14, 15, 11, 7, 3, 2, 6],
        ];
        await expect(page.locator('[data-cell="4"]')).toBeDisabled();
        await page.locator('[data-cell="1"]').tap();
        await page.locator('[data-action="undo"]').tap();
        for (const path of routes) {
            for (const i of path) await page.locator(`[data-cell="${i}"]`).tap();
            await fitsPhone(page);
            await page.locator('[data-action="next"]').tap();
        }
    },
    async (page: Page) => {
        for (const events of [[2, 0, 1], [1, 2, 0], [2, 1, 0]]) {
            await expect(page.locator('[data-action="check"]')).toBeDisabled();
            for (const i of events) await page.locator(`[data-event="${i}"]`).tap();
            await page.locator('[data-action="check"]').tap();
            await fitsPhone(page);
            await page.locator('[data-action="next"]').tap();
        }
    },
    async (page: Page) => {
        for (const i of [0, 2, 1, 5, 2, 5, 3, 4, 4, 5]) {
            await page.locator(`[data-piece="${i}"]`).tap();
        }
    },
];

games.forEach((solve, index) => {
    const day = index + 1;
    test(`Day ${day} fits a phone and saves a perfect score`, async ({ page }) => {
        await start(page, day);
        await solve(page);
        await expect(page.locator('[data-score="100"]')).toBeVisible();
        await fitsPhone(page);
        await page.locator('#nav-home').tap();
        await expect(page.locator('.hero .primary')).toHaveText('Play again');
        await expect(page.locator('.monthly')).toContainText('100 points');
        await fitsPhone(page);
    });
});

test('Day 360 uses its own accessible illustration and tile layout', async ({page}) => {
    await start(page, 360);
    await expect(page.locator('.postcard-photo')).toHaveAttribute('src', '/memories/art/postcard-36.webp');
    await expect(page.locator('[data-piece="0"]')).toHaveAccessibleName(/Wooden mill roof/);
    await expect(page.locator('[data-piece="0"]')).toHaveCSS('background-image', /postcard-36\.webp/);
    for (const i of [0, 2, 1, 2, 2, 5, 3, 5, 4, 5]) {
        await page.locator(`[data-piece="${i}"]`).tap();
    }
    await expect(page.locator('[data-score="100"]')).toBeVisible();
    await fitsPhone(page);
});

test('Day 365 shows the last tip and accepts the three final baskets', async ({page}) => {
    await start(page, 365);
    await expect(page.locator('.step')).toContainText('The gift basket shop');
    const baskets = [
        ['$9', 'Grapes', 'Honey'], ['$8.50', 'Onion', 'Pear'], ['$27.75', 'Pretzel', 'Cheese'],
    ];
    for (const [amount, a, b] of baskets) {
        await expect(page.locator('h1:visible')).toContainText(amount);
        await checkSet(page, 'food', [a, b]);
        await expect(page.locator('.feedback')).toContainText('Exactly right');
        await fitsPhone(page);
        await page.locator('[data-action="next"]').tap();
    }
    await expect(page.locator('[data-score="100"]')).toBeVisible();
});

test('Sign up after playing, join, share, return on day two and go private', async ({page}) => {
    test.setTimeout(75_000);
    const nickname = 'River ' + Date.now();
    const email = 'player-' + Date.now() + '@example.test';
    await start(page, 1);
    await games[0](page);
    await expect(page.locator('[data-score="100"]')).toBeVisible();
    await page.locator('.results [data-share]').tap();
    const dialog = page.locator('#share-invite');
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('#invite-email')).toHaveAttribute('href', /^mailto:/);
    await expect(dialog.locator('#invite-facebook')).toHaveAttribute('href', /facebook\.com\/sharer/);
    await expect(page.locator('#invite-message')).not.toContainText('100');
    await page.locator('#invite-score').check();
    await expect(page.locator('#invite-message')).toContainText('100');
    await page.locator('#invite-instagram').tap();
    await expect(page.locator('#story-save')).toHaveAttribute('href', /^blob:/);
    await dialog.locator('.close').tap();
    await page.locator('.results .secondary').tap();
    await fitsPhone(page);
    await page.getByLabel('Email address').fill(email);
    const code = page.waitForResponse(r => r.url().endsWith('/account/code'));
    await page.locator('#request-code button').tap();
    const response = await (await code).json();
    expect(response.preview_code).toMatch(/^[0-9]{6}$/);
    await page.getByLabel('Six-digit code').fill(response.preview_code);
    await page.locator('#verify-code [type=submit]').tap();
    await expect(page.getByRole('textbox', {name:'Nickname'})).toBeVisible();
    await fitsPhone(page);
    await page.getByRole('textbox', {name:'Nickname'}).fill(nickname);
    await page.locator('[name=avatar][value=hive]').check();
    await page.getByLabel(/Show me on the leaderboard/).check();
    await page.locator('#update-profile button').tap();
    await expect(page.locator('tr.mine')).toContainText(nickname);
    await expect(page.locator('tr.mine')).toContainText('100');
    await page.getByRole('button', {name:'Global'}).tap();
    await expect(page.locator('tr.mine')).toContainText(nickname);
    await fitsPhone(page);
    await start(page, 2);
    await games[1](page);
    await expect(page.locator('.streak-award')).toContainText('2-day streak');
    await expect(page.locator('.streak-award')).toContainText('+2 streak points');
    await page.locator('#nav-board').tap();
    await expect(page.locator('tr.mine')).toContainText('202');
    await page.locator('#nav-profile').tap();
    await page.getByLabel(/Show me on the leaderboard/).uncheck();
    await page.locator('#update-profile button').tap();
    await expect(page.locator('.monthly')).toContainText('202 points');
    await page.locator('.archive-link').tap();
    await expect(page.locator('.archive-row')).toContainText('The Shopping List');
    await expect(page.locator('.archive-row')).toContainText('100 pts');
    await page.locator('#nav-board').tap();
    await expect(page.locator('.board .join')).toBeVisible();
    await expect(page.locator('.standings')).not.toContainText(nickname);
    await page.locator('#nav-profile').tap();
    await page.locator('#sign-out').tap();
    await expect(page.locator('.hero .primary')).toHaveText('Play as guest');
    await expect(page.locator('.monthly')).toContainText('0 points');
});

test('Archive URLs cannot start a past game and replays keep the best score', async ({page}) => {
    await page.setExtraHTTPHeaders({'X-Test-Day':'2'});
    await page.goto(home + '#day-1');
    await expect(page.locator('#featured')).toHaveText('Word Links');
    await expect(page.locator('[data-action=start]')).toHaveCount(0);
    await start(page, 2);
    await games[1](page);
    await expect(page.locator('[data-score="100"]')).toBeVisible();
    await page.locator('[data-action=again]').tap();
    await page.locator('[data-action=start]').tap();
    await quiz(page, [0,0,2]);
    await expect(page.locator('[data-score="80"]')).toBeVisible();
    await expect(page.locator('.results')).toContainText('Your best score of 100 still counts.');
});

test('A challenge open at midnight cannot score for yesterday', async ({page}) => {
    await start(page, 1);
    await page.setExtraHTTPHeaders({'X-Test-Day':'2'});
    await games[0](page);
    await expect(page.getByRole('alert')).toContainText('closed');
    await page.getByText('Refresh today’s game').tap();
    await expect(page.locator('#featured')).toHaveText('Word Links');
    await expect(page.locator('.monthly')).toContainText('0 points');
});
