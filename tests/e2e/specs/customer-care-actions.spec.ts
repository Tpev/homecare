import { expect, test } from '@playwright/test';

for (const role of ['admin', 'customer_success']) {
    test(`${role} edits and removes a caregiver from Customer Success`, async ({ page }, testInfo) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.context().route('**/*', route => {
            const url = new URL(route.request().url());
            return url.hostname === '127.0.0.1' || ['data:', 'blob:'].includes(url.protocol) ? route.continue() : route.abort();
        });
        await page.goto('/login');
        await page.getByLabel('Email', { exact: true }).fill(`${role}@example.test`);
        await page.getByLabel('Password', { exact: true }).fill('CustomerCareQA!2026');
        await page.getByRole('button', { name: 'Log in', exact: true }).click();
        await expect(page).not.toHaveURL(/\/login$/);
        await page.goto('/admin/customer-care');
        const title = `Quick care ${role} ${testInfo.project.name}`;
        await page.getByRole('link').filter({ hasText: title }).click();
        await page.waitForFunction(() => Array.from(document.querySelectorAll('[wire\\:id]')).some(element =>
            (element as any).__livewire?.name === 'customer-care.request-actions'));
        await page.getByRole('button', { name: 'Edit request', exact: true }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        await dialog.getByLabel('Care needed', { exact: true }).fill('Please help with lunch and companionship.');
        await dialog.screenshot({ path: testInfo.outputPath('edit-request.png') });
        await dialog.getByRole('button', { name: 'Save changes', exact: true }).click();
        await expect(dialog).not.toBeVisible();
        await expect(page.getByText('Changes saved.', { exact: true }).first()).toBeVisible();
        await page.getByRole('button', { name: 'Edit request', exact: true }).click();
        await expect(dialog.getByLabel('Care needed', { exact: true })).toHaveValue('Please help with lunch and companionship.');
        await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
        await page.getByRole('button', { name: 'Caregiver pay', exact: true }).first().click();
        await expect(dialog.getByRole('heading', { name: 'Caregiver pay', exact: true })).toBeVisible();
        await dialog.getByLabel('Gross hourly rate (USD)', { exact: true }).fill('35.50');
        await expect(dialog.getByText('Estimated LoLo contribution', { exact: true })).toBeVisible();
        await expect(dialog.getByText('$71.00', { exact: true })).toBeVisible();
        await expect(dialog.getByText('$62.00', { exact: true })).toBeVisible();
        await dialog.screenshot({ path: testInfo.outputPath('caregiver-pay.png') });
        await dialog.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(dialog).not.toBeVisible();
        await expect(page.getByText('Caregiver pay saved. Family pricing is unchanged.', { exact: true }).first()).toBeVisible();
        await expect(page.getByText('$35.50/hour', { exact: false }).first()).toBeVisible();
        await page.getByRole('button', { name: 'Caregiver pay', exact: true }).first().click();
        await dialog.getByRole('button', { name: 'Use standard rate', exact: true }).click();
        await dialog.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(dialog.getByRole('alert')).toContainText('Accepted caregiver pay cannot be reduced');
        await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
        await page.getByRole('button', { name: 'Remove caregiver', exact: true }).first().click();
        await expect(dialog.getByText('Alex Caregiver', { exact: false })).toBeVisible();
        await dialog.screenshot({ path: testInfo.outputPath('remove-caregiver.png') });
        await dialog.getByRole('button', { name: 'Remove caregiver & reopen job', exact: true }).click();
        await expect(dialog).not.toBeVisible();
        await expect(page.getByText('Caregiver removed. Needs caregiver — find a replacement below.', { exact: true }).first()).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
        expect(errors).toEqual([]);
    });
}
