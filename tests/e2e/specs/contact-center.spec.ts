import { expect, test } from '@playwright/test';

test('Customer Success can identify a texter, review history, reply and resolve a thread', async ({ page, baseURL }, testInfo) => {
    const mobile = testInfo.project.name === 'mobile';
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.context().route('**/*', route => {
        const url = new URL(route.request().url());
        return url.origin === baseURL || ['data:', 'blob:'].includes(url.protocol)
            ? route.continue() : route.abort('blockedbyclient');
    });

    await page.goto('/login');
    await page.getByLabel('Email', { exact: true }).fill('alex@contact-center.example.test');
    await page.getByLabel('Password', { exact: true }).fill('ContactCenter!2026');
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login$/);
    await page.goto('/admin/customer-care/contact-center');

    const rows = page.locator('.ct-row');
    const thread = page.locator('.ct-thread');
    const identity = thread.locator('.ct-identity');
    const search = page.getByLabel('Search texts', { exact: true });
    const back = async () => {
        if (mobile) await page.locator('.ct-back').click();
        await expect(search).toBeVisible();
    };
    const screenshot = async (name: string) => {
        await page.evaluate(() => document.fonts.ready);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
        await page.screenshot({ path: testInfo.outputPath(name + '.png'), animations: 'disabled' });
    };

    await expect(rows).toHaveCount(7);
    await expect(rows.first()).toContainText('Maya Chen');
    await expect(rows.first()).toContainText('Client');
    await expect(rows.first()).toContainText('Needs reply');
    if (mobile) {
        await expect(thread).toBeHidden();
        await screenshot('contact-center-mobile-list');
        await rows.first().click();
    }
    await expect(identity).toContainText('(617) 555-0142');
    await expect(identity.getByRole('link', { name: 'Maya Chen' })).toHaveAttribute('href', /\/admin\/customer-care\/customers\/\d+$/);
    await expect(thread.locator('.ct-message')).toHaveCount(5);
    await expect(thread.locator('.ct-out .ct-by strong')).toHaveText(['Alex Rivera', 'Jordan Ellis']);
    await expect(thread.locator('.ct-bubble').last()).toContainText('next week too?');
    await screenshot(mobile ? 'contact-center-mobile-thread' : 'contact-center-desktop');
    const clientCard = page.waitForEvent('popup');
    await identity.getByRole('link', { name: 'Maya Chen' }).click();
    const client = await clientCard;
    await expect(client.locator('main')).toContainText('Maya Chen');
    await client.close();
    await back();

    // A match in an older text should preserve the latest preview in the list.
    await search.fill('appointment after lunch');
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText('next week too?');
    for (const [name, type] of [['Nina Brooks', 'caregiver'], ['Luis Ortiz', 'lead']]) {
        await search.fill(name);
        const row = rows.filter({ hasText: name });
        await expect(row).toHaveAttribute('data-kind', type);
        await row.click();
        const link = identity.getByRole('link', { name });
        await expect(link).toHaveAttribute('href', new RegExp('/contact-center/' + type + '/[0-9]+$'));
        const cardOpened = page.waitForEvent('popup');
        await link.click();
        const card = await cardOpened;
        await expect(card.getByRole('heading', { name, exact: true })).toBeVisible();
        await card.close();
        await back();
    }

    await search.fill('6175550188');
    await rows.filter({ hasText: '(617) 555-0188' }).click();
    await expect(thread.locator('.ct-matches')).toContainText('Sam Parker');
    await expect(thread.locator('.ct-matches')).toContainText('Casey Parker');
    await back();

    await search.fill('617-555-0174');
    await rows.filter({ hasText: '(617) 555-0174' }).click();
    await expect(identity).toContainText('(617) 555-0174');
    await thread.getByRole('button', { name: 'Tag contact' }).click();
    await thread.getByLabel('Contact name').fill('Priya Patel');
    await thread.getByRole('combobox', { name: 'Contact type' }).selectOption('other');
    await thread.getByRole('button', { name: 'Save contact' }).click();
    await expect(identity).toContainText('Priya Patel');
    await expect(identity).toContainText('Other');

    const reply = thread.getByLabel('Reply', { exact: true });
    const body = 'Hi Priya, would a call at 3 PM work for you?';
    await thread.getByRole('button', { name: 'Add attachments' }).click();
    await thread.getByLabel('Attach photos or PDFs').setInputFiles({
        name: 'schedule.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n%%EOF'),
    });
    await expect(thread.getByRole('button', { name: 'Remove schedule.pdf' })).toBeVisible();
    await reply.fill(body);
    await thread.getByRole('button', { name: 'Send', exact: true }).click();
    await expect(thread.locator('.ct-bubble').last()).toHaveText(body);
    await expect(thread.locator('.ct-out .ct-by strong').last()).toHaveText('Alex Rivera');
    await expect(thread.getByRole('link', { name: 'Download schedule.pdf' })).toBeVisible();
    await expect(reply).toHaveValue('');
    await thread.getByRole('button', { name: 'Mark resolved', exact: true }).click();
    await expect(thread.getByRole('button', { name: 'Mark needs reply' })).toBeVisible();

    await page.reload();
    await search.fill('Priya Patel');
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText('Priya Patel');
    await expect(rows.first()).toContainText(body);
    await page.getByRole('button', { name: 'Needs reply', exact: true }).click();
    await expect(rows).toHaveCount(0);
    await search.clear();
    await expect(rows.filter({ hasText: 'Maya Chen' })).toBeVisible();
    await expect(rows.filter({ hasText: 'Priya Patel' })).toHaveCount(0);
    expect(errors).toEqual([]);
});
