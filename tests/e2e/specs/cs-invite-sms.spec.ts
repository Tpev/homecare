import { expect, test } from '@playwright/test';

test('CS reviews, edits and sends SMS beside Invite, with informational shift conflicts', async ({ page }, testInfo) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.context().route('**/*', route => {
        const url = new URL(route.request().url());
        return url.hostname === '127.0.0.1' || ['data:', 'blob:'].includes(url.protocol)
            ? route.continue() : route.abort('blockedbyclient');
    });
    const variant = testInfo.project.name;
    const requestId = variant === 'desktop' ? 1 : 2;
    await page.goto('/login');
    await page.getByLabel('Email', { exact: true }).fill('cs.sms@example.test');
    await page.getByLabel('Password', { exact: true }).fill('InviteSmsQA!2026');
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login$/);
    await page.goto(`/admin/customer-care/requests/${requestId}?tab=invite`);
    const inviteSms = page.getByRole('button', { name: `Invite SMS for Morgan ${variant}`, exact: true });
    await expect(inviteSms).toBeVisible();
    const card = page.getByTestId('discovery-row').filter({ has: inviteSms });
    await expect(card.getByRole('button', { name: 'Invite Morgan', exact: true })).toBeVisible();
    if (variant === 'desktop') {
        const standard = await card.getByRole('button', { name: 'Invite Morgan', exact: true }).boundingBox();
        const sms = await inviteSms.boundingBox();
        expect(Math.abs(standard!.y - sms!.y), 'Invite and Invite SMS sit side by side').toBeLessThan(2);
    }
    await expect(card.locator('[data-weekday="1"][data-busy="true"]')).toBeVisible();
    await card.scrollIntoViewIfNeeded();
    await page.screenshot({ path: testInfo.outputPath('invite-sms-card.png') });
    await inviteSms.click();
    const dialog = page.getByRole('dialog', { name: 'Invite by SMS', exact: true });
    await expect(dialog).toBeVisible();
    const text = dialog.getByLabel('Message preview', { exact: true });
    await expect(text).toHaveValue(/Mon, Wed, Fri 8:00 AM-10:00 AM \(6 hours\/week\)/);
    await expect(text).toHaveValue(/Tasks: Bathing, Meal preparation/);
    await expect(text).toHaveValue(/\$30.00\/hour - estimated \$180.00\/week/);
    await expect(text).toHaveValue(/Reply YES.*or NO/);
    const draft = await text.inputValue();
    await text.fill(`${draft}\nPlease let us know which days work for you.`);
    await page.screenshot({ path: testInfo.outputPath('invite-sms-preview.png') });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(inviteSms).toBeFocused();
    await inviteSms.click();
    await expect(text).toHaveValue(draft);
    const edited = `${draft}\nPlease let us know which days work for you.`;
    await text.fill(edited);
    await dialog.getByRole('button', { name: 'Send SMS', exact: true }).click();
    await expect(dialog.getByRole('status')).toContainText('SMS Queued');
    await expect(text).toHaveValue(edited);
    await expect(text).not.toBeEditable();
    await expect(dialog.getByRole('button', { name: 'Send SMS', exact: true })).toHaveCount(0);
    await page.screenshot({ path: testInfo.outputPath('invite-sms-sent.png') });
    await dialog.getByRole('button', { name: 'Done', exact: true }).click();
    await inviteSms.click();
    await expect(dialog).toContainText('Previous SMS for this request: Queued');
    await dialog.getByRole('button', { name: 'Close SMS invitation', exact: true }).click();
    expect(errors).toEqual([]);
});

test('nested SMS preview returns to the caregiver invitation panel', async ({ page }, testInfo) => {
    await page.context().route('**/*', route => {
        const url = new URL(route.request().url());
        return url.hostname === '127.0.0.1' || ['data:', 'blob:'].includes(url.protocol)
            ? route.continue() : route.abort('blockedbyclient');
    });
    const variant = testInfo.project.name;
    await page.goto('/login');
    await page.getByLabel('Email', { exact: true }).fill('cs.sms@example.test');
    await page.getByLabel('Password', { exact: true }).fill('InviteSmsQA!2026');
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login$/);
    await page.goto(`/admin/customer-care/requests/${variant === 'desktop' ? 1 : 2}?tab=invite`);
    const smsName = `Invite SMS for Morgan ${variant}`;
    // Open the shared panel directly: discovery's Back button intentionally closes it.
    const componentId = await page.locator('.hc-care-workspace[wire\\:id]').getAttribute('wire:id');
    await page.evaluate(id => (window as any).Livewire.find(id).call('openCaregiverInvitePanel'), componentId);
    const invitation = page.getByRole('dialog', { name: 'Invite a caregiver to this request', exact: true });
    await expect(invitation).toBeVisible();
    const smsButton = invitation.getByRole('button', { name: smsName, exact: true });
    await smsButton.click();
    const sms = page.getByRole('dialog', { name: 'Invite by SMS', exact: true });
    await expect(sms).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(sms).toHaveCount(0);
    await expect(invitation).toBeVisible();
    await expect(smsButton).toBeFocused();
    await invitation.getByRole('button', { name: 'Close caregiver invitation', exact: true }).click();
    await expect(invitation).toHaveCount(0);
});
