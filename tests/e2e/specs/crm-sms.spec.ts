import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';

test('SDR manages templates, sends from both CRM views, and sees replies', async ({ page }, testInfo) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.context().route('**/*', route => {
        const url = new URL(route.request().url());
        return url.hostname === '127.0.0.1' || ['data:', 'blob:'].includes(url.protocol)
            ? route.continue() : route.abort('blockedbyclient');
    });
    const leadId = testInfo.project.name === 'desktop' ? 1 : 2;
    const templateName = `Callback ${testInfo.project.name}`;
    const body = `Hi ${testInfo.project.name}, what time works for a call?`;
    await page.goto('/login');
    await page.getByLabel('Email', { exact: true }).fill('crm.sms.sdr@example.test');
    await page.getByLabel('Password', { exact: true }).fill('CrmSmsQA!2026');
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login$/);
    await page.goto(`/admin/crm?lead=${leadId}`);
    await page.getByRole('button', { name: 'Manage SMS templates', exact: true }).click();
    await page.getByLabel('Template name', { exact: true }).fill(templateName);
    await page.getByLabel('Template text', { exact: true }).fill('When can we call?');
    await page.getByRole('button', { name: 'Save template', exact: true }).click();
    await expect(page.getByRole('status')).toContainText('SMS template saved.');
    await page.getByRole('button', { name: `Edit template ${templateName}`, exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Edit template', exact: true })).toBeVisible();
    await expect(page.getByLabel('Template text', { exact: true })).toHaveValue('When can we call?');
    await page.getByLabel('Template text', { exact: true }).fill('What time works for a call?');
    await page.getByRole('button', { name: 'Save template', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Create template', exact: true })).toBeVisible();
    await expect(page.getByText('What time works for a call?', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Close templates', exact: true }).click();
    await expect(page.getByLabel('Template text', { exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'Send SMS', exact: true }).click();
    await expect(page.getByRole('radio', { name: 'Free text', exact: true })).toBeChecked();
    await page.getByRole('radio', { name: 'Use a template', exact: true }).check();
    await page.getByRole('combobox', { name: 'Message template', exact: true }).selectOption({ label: templateName });
    await expect(page.getByLabel('Message', { exact: true })).toHaveValue('What time works for a call?');
    await page.getByLabel('Message', { exact: true }).fill(body);
    await page.locator('section').filter({ has: page.getByRole('heading', { name: 'Text messages', exact: true }) }).scrollIntoViewIfNeeded();
    await page.screenshot({ path: testInfo.outputPath('crm-sms-composer.png') });
    await page.getByRole('button', { name: 'Send text', exact: true }).click();
    await expect(page.getByRole('status')).toContainText('Text submitted');
    await expect(page.getByText(body, { exact: true })).toBeVisible();
    await expect(page.getByText('Delivery: Queued', { exact: true })).toBeVisible();

    await page.goto(`/admin/family-leads?lead=${leadId}`);
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), 'Family CRM fits the viewport').toBeLessThanOrEqual(1);
    await expect(page.getByText(body, { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Send SMS', exact: true }).click();
    await expect(page.getByRole('radio', { name: 'Free text', exact: true })).toBeChecked();
    await expect(page.getByRole('combobox', { name: 'Message template', exact: true })).toHaveCount(0);
    await page.getByRole('radio', { name: 'Use a template', exact: true }).check();
    await page.getByRole('combobox', { name: 'Message template', exact: true }).selectOption({ label: templateName });
    await expect(page.getByLabel('Message', { exact: true })).toHaveValue('What time works for a call?');
    await page.getByRole('radio', { name: 'Free text', exact: true }).check();
    await expect(page.getByRole('combobox', { name: 'Message template', exact: true })).toHaveCount(0);
    await expect(page.getByLabel('Message', { exact: true })).toHaveValue('What time works for a call?');
    await page.getByLabel('Message', { exact: true }).fill('A free text from the family CRM.');
    await page.getByRole('button', { name: 'Send text', exact: true }).click();
    await expect(page.getByRole('status')).toContainText('Text submitted');
    await expect(page.getByText('A free text from the family CRM.', { exact: true })).toBeVisible();
    const reply = `Tomorrow at 10 works for ${testInfo.project.name}.`;
    const response = await page.request.post('/webhooks/twilio/sms', { form: {
        MessageSid: `SM_browser_${testInfo.project.name}`, From: `+1919555100${leadId}`,
        To: '+19195550000', Body: reply, NumMedia: '0', SmsStatus: 'received',
    } });
    expect(response.ok()).toBeTruthy();
    await page.getByText('Timeline', { exact: true }).scrollIntoViewIfNeeded();
    await expect(page.getByText(reply, { exact: true })).toBeVisible({ timeout: 25_000 });
    await expect(page.getByText('Status: Received', { exact: true })).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('crm-sms-timeline.png') });
    await page.getByRole('button', { name: 'Manage SMS templates', exact: true }).click();
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: `Delete template ${templateName}`, exact: true }).click();
    await expect(page.getByRole('status')).toContainText('SMS template deleted');
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
    expect(errors).toEqual([]);
});

test('CRM receives and sends photos and PDF attachments with clear previews', async ({ page }, testInfo) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.context().route('**/*', route => {
        const url = new URL(route.request().url());
        return url.hostname === '127.0.0.1' || ['data:', 'blob:'].includes(url.protocol)
            ? route.continue() : route.abort('blockedbyclient');
    });
    const leadId = testInfo.project.name === 'desktop' ? 1 : 2;
    await page.goto('/login');
    await page.getByLabel('Email', { exact: true }).fill('crm.sms.sdr@example.test');
    await page.getByLabel('Password', { exact: true }).fill('CrmSmsQA!2026');
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login$/);
    await page.goto(`/admin/family-leads?lead=${leadId}`);
    await page.getByRole('button', { name: 'Send SMS', exact: true }).click();
    const input = page.getByLabel('Attach photos or PDFs');
    await input.setInputFiles({ name: 'care-schedule.png', mimeType: 'image/png', buffer: readFileSync('storage/app/crm-sms-qa-photo.png') });
    await expect(page.getByText('Picture message', { exact: true })).toBeVisible();
    await expect(page.getByAltText('Preview of care-schedule.png')).toBeVisible();
    const pdf = { name: 'care-plan.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF') };
    await input.setInputFiles(pdf);
    await expect(page.getByText('Download link', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Remove care-plan.pdf' }).click();
    await expect(page.getByRole('button', { name: 'Remove care-plan.pdf' })).toHaveCount(0);
    await input.setInputFiles(pdf);
    await expect(page.getByText('Download link', { exact: true })).toBeVisible();
    await expect(page.getByLabel('Message', { exact: true })).toHaveValue('');
    await expect(page.getByRole('button', { name: 'Send message', exact: true })).toBeEnabled();
    await page.getByText('Attachments', { exact: false }).filter({ hasText: '2/5' }).scrollIntoViewIfNeeded();
    await page.screenshot({ path: testInfo.outputPath('crm-media-composer.png'), fullPage: false });
    await page.getByRole('button', { name: 'Send message', exact: true }).click();
    await expect(page.getByRole('status')).toContainText('Message with attachments submitted');
    await expect(page.getByRole('link', { name: 'Download care-plan.pdf' })).toBeVisible();
    const [download] = await Promise.all([
        page.waitForEvent('download'), page.getByRole('link', { name: 'Download care-plan.pdf' }).click(),
    ]);
    expect(download.suggestedFilename()).toBe('care-plan.pdf');
    const incomingSid = `MM${leadId.toString().repeat(32)}`;
    const response = await page.request.post('/webhooks/twilio/sms', { form: {
        MessageSid: incomingSid, AccountSid: 'ACaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', From: `+1919555100${leadId}`,
        To: '+19195550000', Body: '', NumMedia: '1', SmsStatus: 'received',
        MediaUrl0: `https://api.twilio.com/2010-04-01/Accounts/ACaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/Messages/${incomingSid}/Media/MEcccccccccccccccccccccccccccccccc`,
        MediaContentType0: 'image/png',
    } });
    expect(response.ok()).toBeTruthy();
    await page.getByText('Timeline', { exact: true }).scrollIntoViewIfNeeded();
    const incoming = page.getByAltText('Photo 1', { exact: true });
    await expect(incoming).toBeVisible({ timeout: 25_000 });
    await expect.poll(() => incoming.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth > 0)).toBeTruthy();
    await incoming.scrollIntoViewIfNeeded();
    await page.screenshot({ path: testInfo.outputPath('crm-media-received.png') });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
    expect(errors).toEqual([]);
});

test('admin inbox displays incoming media and sends an attachment-only reply', async ({ page }, testInfo) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('/login');
    await page.getByLabel('Email', { exact: true }).fill('crm.sms.admin@example.test');
    await page.getByLabel('Password', { exact: true }).fill('CrmSmsQA!2026');
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login$/);
    const incomingSid = `MM${(testInfo.project.name === 'desktop' ? '4' : '5').repeat(32)}`;
    const received = await page.request.post('/webhooks/twilio/sms', { form: {
        MessageSid: incomingSid, AccountSid: 'ACaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', From: '+19195551009',
        To: '+19195550000', Body: '', NumMedia: '1', SmsStatus: 'received',
        MediaUrl0: `https://api.twilio.com/2010-04-01/Accounts/ACaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/Messages/${incomingSid}/Media/MEcccccccccccccccccccccccccccccccc`,
        MediaContentType0: 'image/png',
    } });
    expect(received.ok()).toBeTruthy();
    await page.goto('/admin/sms');
    await expect(page.getByRole('heading', { name: 'Text Messages' })).toBeVisible();
    const incoming = page.getByAltText('Photo 1', { exact: true }).filter({ visible: true }).first();
    await expect(incoming).toBeVisible();
    await incoming.scrollIntoViewIfNeeded();
    await expect.poll(() => incoming.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth > 0)).toBeTruthy();
    await page.getByLabel('To', { exact: true }).fill('+19195551009');
    await page.getByLabel('Attach photos or PDFs').setInputFiles({
        name: `reply-${testInfo.project.name}.png`, mimeType: 'image/png', buffer: readFileSync('storage/app/crm-sms-qa-photo.png'),
    });
    await expect(page.getByText('Picture message', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Send message', exact: true }).click();
    await expect(page.getByText('Message submitted to +19195551009. Check delivery status below.')).toBeVisible();
    await expect(page.getByRole('link', { name: `Download reply-${testInfo.project.name}.png` }).filter({ visible: true })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
    await page.screenshot({ path: testInfo.outputPath('sms-inbox-media.png') });
    expect(errors).toEqual([]);
});
