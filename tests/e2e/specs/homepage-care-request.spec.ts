import { expect, test, type Page } from '@playwright/test';

const futureDate = () => new Date(Date.now() + 14 * 86400_000).toISOString().slice(0, 10);

test.beforeEach(async ({ page }) => {
    await page.context().route('**/*', route => {
        const url = new URL(route.request().url());
        return url.hostname === '127.0.0.1' || ['data:', 'blob:'].includes(url.protocol)
            ? route.continue() : route.abort('blockedbyclient');
    });
});

async function careDetails(page: Page, self = false) {
    const form = page.getByTestId('homepage-care-request');
    if (!self) {
        await form.getByLabel('Care recipient’s name', { exact: true }).fill('Morgan Preview');
        await form.getByLabel('They are my…', { exact: true }).selectOption('Parent');
    }
    await form.getByLabel('Street address', { exact: true }).fill('100 Test Street');
    await form.getByLabel('City', { exact: true }).fill('Durham');
    await form.getByLabel(/Anything that would help/).fill('Help with breakfast and a short walk.');
    await form.getByRole('button', { name: 'Review & finish' }).click();
    await expect(form.getByRole('heading', { name: 'Review & post your request' })).toBeVisible();
}

test('guest completes care needs before signup and posts a real request', async ({ page }, testInfo) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('/');
    await page.locator('.nav-actions').getByRole('link', { name: 'Find care', exact: true }).click();
    const entry = page.getByTestId('care-request-entry');
    await expect(entry.getByRole('heading', { name: 'How often do you need care?' })).toBeVisible();
    await expect(page.getByTestId('homepage-care-request')).toHaveCount(0);
    expect((await entry.boundingBox())!.height).toBeLessThan(230);
    await expect(page.getByText('Free to post', { exact: false })).toHaveCount(0);
    await page.screenshot({ path: testInfo.outputPath('homepage-compact-entry.png') });
    await entry.getByRole('button', { name: /^One-time care/ }).click();
    await expect(page).toHaveURL(/\/request-care$/);
    const form = page.getByTestId('homepage-care-request');
    await expect(form.locator('.hpr-kind')).toHaveText('One-time care');
    await expect(form.locator('aside')).toHaveCount(0);
    await expect(form.getByText('Your account comes last.', { exact: true })).toHaveCount(0);
    await expect(form.getByRole('heading', { name: 'What would you like help with?' })).toBeVisible();
    await expect(form.getByLabel('Email address', { exact: true })).toHaveCount(0);
    await page.screenshot({ path: testInfo.outputPath('dedicated-care-request.png') });
    await form.getByRole('button', { name: 'Continue to schedule' }).click();
    await expect(form.getByRole('alert')).toContainText('Choose who the care is for');
    await form.getByLabel('Companionship', { exact: true }).check();
    await form.getByLabel('Meal preparation', { exact: true }).check();
    await form.getByLabel('A loved one', { exact: true }).check();
    await form.getByLabel('ZIP code where care is needed', { exact: true }).fill('27704');
    await page.screenshot({ path: testInfo.outputPath('homepage-care-needs.png'), fullPage: false });
    await form.getByRole('button', { name: 'Continue to schedule' }).click();
    await expect(form.getByRole('heading', { name: 'When would you like care?' })).toBeVisible();
    const tomorrow = new Date(`${await form.getByLabel('Visit date', { exact: true }).getAttribute('min')}T12:00:00Z`);
    tomorrow.setUTCDate(tomorrow.getUTCDate() + 1);
    await expect(form.getByLabel('Visit date', { exact: true })).toHaveValue(tomorrow.toISOString().slice(0, 10));
    await form.getByLabel('Visit date', { exact: true }).fill(futureDate());
    await form.getByLabel('Start time', { exact: true }).fill('09:00');
    await form.getByLabel('Visit length', { exact: true }).selectOption({ label: '12+ hours' });
    await form.getByLabel('Total hours', { exact: true }).fill('16.5');
    await form.getByLabel('Visit length', { exact: true }).selectOption('150');
    await expect(form.getByLabel('Total hours', { exact: true })).toBeHidden();
    await form.getByLabel('Visit length', { exact: true }).selectOption('12_plus');
    await expect(form.getByLabel('Total hours', { exact: true })).toHaveValue('16.5');
    await page.screenshot({ path: testInfo.outputPath('request-long-visit.png') });
    await form.getByRole('button', { name: 'Continue to care details' }).click();
    await careDetails(page);
    await expect(form).toContainText('100 Test Street');
    await expect(form).toContainText('1:30 AM');
    await form.getByRole('button', { name: 'Edit schedule', exact: true }).click();
    await expect(form.getByLabel('Visit date', { exact: true })).toHaveValue(futureDate());
    await expect(form.getByLabel('Visit length', { exact: true })).toHaveValue('12_plus');
    await expect(form.getByLabel('Total hours', { exact: true })).toHaveValue('16.5');
    await form.getByRole('button', { name: 'Continue to care details' }).click();
    await expect(form.getByLabel('Care recipient’s name', { exact: true })).toHaveValue('Morgan Preview');
    await form.getByRole('button', { name: 'Review & finish' }).click();
    await form.getByLabel('Your full name', { exact: true }).fill('Jamie '+testInfo.project.name);
    await form.getByLabel('Email address', { exact: true }).fill(`new.${testInfo.project.name}@example.test`);
    await form.getByLabel('Create a password', { exact: true }).fill('FamilyRequest!2026');
    await form.getByRole('button', { name: 'Show password', exact: true }).click();
    await expect(form.getByLabel('Create a password', { exact: true })).toHaveAttribute('type', 'text');
    await form.getByRole('button', { name: 'Hide password', exact: true }).click();
    await form.getByRole('checkbox', { name: /^I agree to the/ }).check();
    await expect(form.getByLabel('Phone number', { exact: true })).toHaveJSProperty('required', true);
    await form.getByRole('button', { name: 'Create account & post request' }).click();
    await expect(form.getByRole('alert')).toContainText('Enter your phone number');
    await form.getByLabel('Phone number', { exact: true }).fill(testInfo.project.name === 'mobile' ? '919-555-0102' : '919-555-0101');
    await form.scrollIntoViewIfNeeded();
    await page.screenshot({ path: testInfo.outputPath('homepage-account-and-review.png'), fullPage: false });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
    await form.getByRole('button', { name: 'Create account & post request' }).click();
    await expect(page).toHaveURL(/\/family\/requests\/\d+\?tab=invite/);
    await expect(page.getByRole('heading', { name: 'Care visit in Durham', exact: true })).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('homepage-posted-request.png') });
    expect(errors).toEqual([]);
});

test('recurring request survives reload and existing family signs in at the last step', async ({ page }, testInfo) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('/#booking');
    await page.getByTestId('care-request-entry').getByRole('button', { name: /^Regular care/ }).click();
    await expect(page).toHaveURL(/\/request-care$/);
    const form = page.getByTestId('homepage-care-request');
    await expect(form.locator('.hpr-kind')).toHaveText('Regular care');
    await form.getByLabel('Light housekeeping', { exact: true }).check();
    await form.getByLabel('Myself', { exact: true }).check();
    await form.getByLabel('ZIP code where care is needed', { exact: true }).fill('27704');
    await form.getByRole('button', { name: 'Continue to schedule' }).click();
    await expect(form.getByLabel('Every week', { exact: true })).toBeChecked();
    await form.getByLabel('Mon', { exact: true }).check();
    await form.getByLabel('Wed', { exact: true }).check();
    await form.getByLabel('Starting on or after', { exact: true }).fill(futureDate());
    await form.getByLabel('Use different hours on different days', { exact: true }).check();
    await expect(form.getByLabel('Mon', { exact: true })).toBeChecked();
    await expect(form.getByLabel('Wed', { exact: true })).toBeChecked();
    await expect(form.getByLabel('Starting on or after', { exact: true })).toHaveValue(futureDate());
    await form.getByLabel('Monday start time', { exact: true }).fill('08:00');
    await form.getByLabel('Monday visit length', { exact: true }).selectOption({ label: '12+ hours' });
    await form.getByLabel('Monday total hours', { exact: true }).fill('13.5');
    await form.getByLabel('Wednesday start time', { exact: true }).fill('13:00');
    await form.getByLabel('Wednesday visit length', { exact: true }).selectOption('180');
    await page.screenshot({ path: testInfo.outputPath('homepage-weekly-schedule.png') });
    await form.getByRole('button', { name: 'Continue to care details' }).click();
    await page.reload();
    await expect(form.getByRole('heading', { name: 'Who will we be helping?' })).toBeVisible();
    await careDetails(page, true);
    await expect(form).toContainText('Weekly, starting');
    await expect(form).toContainText('8:00 AM–9:30 PM');
    await expect(form).toContainText('1:00 PM–4:00 PM');
    await form.getByRole('button', { name: 'Sign in', exact: true }).click();
    await form.getByLabel('Email address', { exact: true }).fill('family.preview@example.test');
    await form.getByLabel('Password', { exact: true }).fill('CarePreview!2026');
    await form.getByRole('button', { name: 'Sign in & post request' }).click();
    await expect(page).toHaveURL(/\/family\/requests\/\d+\?tab=invite/);
    await expect(page.getByRole('heading', { name: 'Recurring care in Durham', exact: true })).toBeVisible();
    expect(errors).toEqual([]);
});
