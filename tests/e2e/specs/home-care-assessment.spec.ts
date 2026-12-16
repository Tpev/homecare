import { expect, test } from '@playwright/test';

test.describe('public home care guidance', () => {
    test.use({ javaScriptEnabled: false });

    test('families can read the hours example and FAQ without starting the wizard', async ({ page }) => {
        await page.goto('/tools/home-care-assessment');
        await expect(page.locator('#questions')).toBeHidden();
        await expect(page.locator('#weekly-hours')).toContainText('4–9 extra hours per week');
        const hours = page.locator('#faq details').filter({ hasText: 'How many hours of home care' });
        await hours.locator('summary').click();
        await expect(hours.locator('p')).toBeVisible();
    });
});

for (const mobile of [false, true]) {
    test(`home care report, revision and export on ${mobile ? 'mobile' : 'desktop'}`, async ({ page }) => {
        await page.setViewportSize(mobile ? { width: 390, height: 844 } : { width: 1366, height: 768 });
        await page.goto('/tools/home-care-assessment');
        const next = page.locator('#next');
        const results = page.locator('#results');
        const choose = async (id: string, value: string) => {
            await page.locator(`input[name="${id}"][value="${value}"]`).check();
            await next.click();
        };
        await page.getByRole('button', { name: 'See a sample report' }).click();
        await expect(page.getByRole('dialog')).toContainText('A few weekly visits could help');
        await expect(page.getByRole('dialog')).toContainText('4–9 hrs');
        await page.keyboard.press('Escape');
        await next.click();
        await expect(page.getByRole('alert')).toContainText('Select one answer');
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Enter');
        await expect(page.locator('fieldset:visible')).toContainText('Who lives with your mother?');
        await expect(page.locator('#faq')).toBeHidden();
        await page.locator('#back').click();
        await expect(page.getByLabel('My mother', { exact: true })).toBeChecked();
        await next.click();
        await choose('living', 'alone');
        await next.click();
        await expect(page.getByRole('alert')).toContainText('Getting around');
        for (const ids of [['mobility', 'transfer', 'bathing'], ['dressing', 'toileting', 'eating'],
            ['meals', 'household', 'travel'], ['medication', 'finances', 'phone']]) {
            for (const id of ids) {
                const value = id === 'meals' ? 'support' : id === 'travel' ? 'priority' : 'steady';
                await page.locator(`input[name="${id}"][value="${value}"]`).check();
            }
            await next.click();
        }
        await choose('visits', 'weekly');
        await choose('company', 'support');
        await choose('helpers', 'steady');
        await choose('supervision', 'steady');
        await choose('safety', 'steady');
        await choose('changes', 'steady');
        await choose('goal', 'independence');
        await choose('coverage', 'few');
        await choose('duration', 'routine');
        const access = page.locator('#report-access');
        await expect(access.locator('.dial strong')).toHaveText('3');
        await expect(results).toBeEmpty();
        await expect(access).not.toContainText('2–6 hrs');
        await expect(access.getByRole('checkbox')).not.toBeChecked();
        await access.getByRole('button', { name: 'View full report' }).click();
        await expect(access.getByLabel('Your first name')).toBeFocused();
        await access.getByLabel('Your first name').fill('Avery');
        await access.getByLabel('ZIP code for care').fill('02139');
        await access.getByLabel('Contact email').fill('reader@example.test');
        await access.getByRole('button', { name: 'Back' }).click();
        await expect(page.locator('input[name=duration][value=routine]')).toBeChecked();
        await next.click();
        await expect(access.getByLabel('Your first name')).toHaveValue('Avery');
        if (mobile) await access.getByRole('checkbox').check();

        const contacts: unknown[] = [];
        page.on('request', request => {
            if (request.url().endsWith('/tools/home-care-assessment/contact')) {
                contacts.push(request.postDataJSON());
            }
        });
        await access.getByRole('button', { name: 'View full report' }).click();
        await expect(results).toContainText('A few weekly visits could help');
        await expect(page.getByLabel('Your email address')).toHaveValue('reader@example.test');
        await expect(results.locator('.dial strong')).toHaveText('3');
        await expect(results.locator('.hours-metric')).toContainText('2–6 hrs');
        await expect(results.locator('.note')).toContainText('independently');
        if (mobile) {
            await results.getByRole('link', { name: 'Email or download' }).click();
            await expect(page.getByLabel('Your email address')).toBeInViewport();
        }
        await expect(results.locator('details .status')).toHaveCount(17);
        await results.locator('#edit').click();
        await page.getByRole('button', { name: /How often does someone visit/ }).click();
        await choose('visits', 'never');
        await expect(results).toContainText('There are no regular visits');
        await expect(results.locator('details .status')).toHaveCount(16);
        await expect(page.locator('input[name=helpers]:checked')).toHaveCount(0);
        await expect(results.locator('.estimate')).toHaveAttribute('open', '');
        const hours = page.getByLabel('Hours of care per week');
        await hours.fill('2');
        const expected = Number(await hours.getAttribute('data-cents')) * 2 / 100;
        await expect(results.locator('output')).toContainText('$' + expected.toFixed(2));
        const download = page.waitForEvent('download');
        await page.getByRole('button', { name: 'Download PDF' }).click();
        expect((await download).suggestedFilename()).toBe('lolo-home-care-report.pdf');

        // The real MIME message and PDF are covered by the in-memory PHP mailer tests.
        await page.route('**/tools/home-care-assessment/email', async route => {
            const { email, answers } = route.request().postDataJSON();
            expect(email).toBe('reader@example.test');
            expect(answers.visits).toBe('never');
            expect(answers.helpers).toBeUndefined();
            await route.fulfill({ json: { sent: true } });
        });
        await expect(page.getByLabel('Your email address')).toHaveValue('reader@example.test');
        await page.getByRole('button', { name: 'Email my report' }).click();
        await expect(results.locator('#sent')).toBeVisible();
        expect(await page.evaluate(() => document.body.scrollWidth <= window.innerWidth)).toBe(true);
        await results.locator('#edit').click();
        await page.getByRole('button', { name: /safely spend time alone/ }).click();
        await choose('supervision', 'priority');
        await expect(results.locator('.hours-metric')).toContainText('Review needed');
        await expect(results.locator('.safety')).toBeVisible();
        await expect(page.locator('input:is([name=coverage],[name=duration]):checked')).toHaveCount(0);
        await results.locator('#edit').click();
        await page.getByRole('button', { name: /safely spend time alone/ }).click();
        await choose('supervision', 'steady');
        await choose('coverage', 'covered');
        await expect(results.locator('.hours-metric')).toContainText('0 hrs');
        await expect(results.locator('.dial strong')).toHaveText('3');
        expect(contacts).toEqual([{ name: 'Avery', email: 'reader@example.test', zip: '02139', consent_to_contact: mobile }]);
        await page.getByRole('button', { name: 'Start a new assessment' }).click();
        await expect(page.locator('#questions input:checked')).toHaveCount(0);
        await expect(access.locator('input[name="email"]')).toHaveValue('');
        await expect(access.locator('input[name="zip"]')).toHaveValue('');
        await expect(access.locator('input[name="name"]')).toHaveValue('');
        await expect(access.locator('input[type="checkbox"]')).not.toBeChecked();
        await expect(results).toBeEmpty();
    });
}
