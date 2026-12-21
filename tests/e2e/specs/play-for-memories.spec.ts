import { expect, test, type Page } from '@playwright/test';

const home = '/play-for-memories';
test.use({ viewport: { width: 360, height: 800 }, hasTouch: true });

async function fitsPhone(page: Page) {
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow, 'The game should fit without horizontal scrolling').toBeLessThanOrEqual(0);
}

async function start(page: Page, day: number) {
    await page.goto(`${home}#day-${day}`);
    const play = page.locator('[data-action="start"]');
    await expect(play).toBeVisible();
    await fitsPhone(page);
    await play.tap();
    if (day === 1 || day === 6) {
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
        await page.goto(home);
        await page.reload();
        await expect(page.locator(`[data-day="${day}"]`)).toHaveAttribute('data-best', '100');
        await fitsPhone(page);
    });
});

test('A missed answer costs 20 points without replacing the best score', async ({ page }) => {
    await start(page, 2);
    await quiz(page, [1, 0, 2]);
    await expect(page.locator('[data-score="100"]')).toBeVisible();
    await page.goto(home);
    await start(page, 2);
    await quiz(page, [0, 0, 2]);
    await expect(page.locator('[data-score="80"]')).toBeVisible();
    await page.goto(home);
    await expect(page.locator('[data-day="2"]')).toHaveAttribute('data-best', '100');
});

test('The public board is opt-in, syncs scores and can be left without losing a personal best', async ({ page }) => {
    test.setTimeout(60_000);
    await page.goto(home);
    await page.locator('[data-day="1"]').tap();
    await page.locator('[data-action="start"]').tap();
    await page.locator('[data-action="ready"]').tap();
    await checkSet(page, 'food', ['Apple', 'Bread', 'Milk', 'Carrots', 'Lettuce']);
    await expect(page.locator('[data-score="88"]')).toBeVisible();

    await page.locator('#nav-board').tap();
    const nickname = `Rose ${Date.now()}`;
    await expect(page.getByText('Anyone with the link', { exact: false })).toBeVisible();
    await page.getByLabel('Join with a nickname').fill(nickname);
    await page.getByRole('button', { name: 'Join board' }).tap();
    const row = page.locator('tr.mine');
    await expect(row).toContainText(nickname);
    await expect(row.locator('td').last()).toHaveText('88');
    await fitsPhone(page);

    await start(page, 2);
    await quiz(page, [0, 1, 0]);
    await expect(page.locator('[data-score="40"]')).toBeVisible();
    await page.locator('#nav-board').tap();
    await expect(row.locator('td').last()).toHaveText('128', { timeout: 15_000 });
    await page.getByRole('button', { name: 'Leave leaderboard' }).tap();
    await expect(page.getByLabel('Join with a nickname')).toBeVisible();
    await expect(page.getByText(nickname, { exact: false })).toHaveCount(0);
    await page.locator('#nav-home').tap();
    await expect(page.locator('[data-day="1"]')).toHaveAttribute('data-best', '88');
});

test('Pairs stay visible until the next turn and the first three misses are free', async ({ page }) => {
    await start(page, 4);
    for (let i = 0; i < 4; i++) {
        await page.locator('[data-card="0"]').tap();
        await page.locator('[data-card="1"]').tap();
        await expect(page.locator('.flipped')).toHaveCount(2);
        await page.locator('[data-card="0"]').tap();
    }
    await games[3](page);
    await expect(page.locator('[data-score="90"]')).toBeVisible();
});

test('A revealed word group skips only its own bonus', async ({ page }) => {
    await start(page, 7);
    await checkSet(page, 'word', ['Shirt', 'Saw', 'Bottle']);
    await expect(page.locator('.feedback')).toContainText('Try a different trio');
    await page.getByText('Need more help?').tap();
    await page.locator('[data-action="reveal"]').tap();
    await checkSet(page, 'word', ['Shirt', 'Guitar', 'Bottle']);
    await checkSet(page, 'word', ['Clock', 'Coin', 'Dice']);
    await expect(page.locator('[data-score="80"]')).toBeVisible();
});

test('Old scores carry over, day ten completes the garden and LoLo links keep donations separate', async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('memories.week1.scores', JSON.stringify([88, 80, 60, 90, 100, 40, 100])));
    await page.goto(home);
    await expect(page.locator('[data-day]')).toHaveCount(10);
    await expect(page.locator('.progress')).toContainText('7 of 10 complete');
    await expect(page.locator('.lolo-logo img')).toHaveJSProperty('complete', true);
    expect(await page.locator('.lolo-logo img').evaluate((img: HTMLImageElement) => img.naturalWidth)).toBeGreaterThan(0);
    const referral = 'https://carelolo.com/?utm_source=play_for_memories&utm_medium=referral&utm_campaign=alz_awareness&utm_content=';
    await expect(page.locator('.lolo-logo')).toHaveAttribute('href', referral + 'header_logo');
    await expect(page.locator('.care-link')).toHaveAttribute('href', referral + 'footer');
    await page.locator('.donate').tap();
    await expect(page.locator('#support a')).toHaveAttribute('href', 'https://www.alz.org/get-involved-now/donate');
    await page.locator('#support .close').tap();
    await page.locator('[data-day="8"]').tap();
    await page.locator('[data-action="start"]').tap();
    for (let i = 0; i < 3; i++) {
        await page.getByText('Need help?').tap();
        await page.locator('[data-action="reveal"]').tap();
        await page.locator('[data-action="next"]').tap();
    }
    await expect(page.locator('[data-score="40"]')).toBeVisible();
    await expect(page.locator('.care-link')).toHaveAttribute('href', referral + 'game_results');
    await page.getByRole('link', { name: 'Play day 9' }).tap();
    await page.locator('[data-action="start"]').tap();
    await games[8](page);
    await page.getByRole('link', { name: 'Play day 10' }).tap();
    await page.locator('[data-action="start"]').tap();
    await page.getByText('Need help?').tap();
    await page.locator('[data-action="place"]').tap();
    for (const i of [1, 5, 2, 5, 3, 4, 4, 5]) await page.locator(`[data-piece="${i}"]`).tap();
    await expect(page.locator('[data-score="90"]')).toBeVisible();
    await page.getByRole('link', { name: 'See all games' }).tap();
    await expect(page.locator('.garden')).toContainText('all ten games');
    await expect(page.locator('[data-day="1"]')).toHaveAttribute('data-best', '88');
    await page.locator('#nav-board').tap();
    await expect(page.locator('.personal')).toContainText('480 / 500');
});
