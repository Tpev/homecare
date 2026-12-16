import { expect, test } from '@playwright/test';

test('silent cleanup previews and preserves history', async ({ page }, testInfo) => {
    test.setTimeout(240_000);
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.context().route('**/*', route => new URL(route.request().url()).hostname === '127.0.0.1' ? route.continue() : route.abort());
    const role = testInfo.project.name === 'desktop' ? 'admin' : 'customer_success';
    const label = 'Cleanup ' + role + ' ' + testInfo.project.name;
    await page.goto('/login');
    await page.getByLabel('Email', {exact: true}).fill(role + '@example.test');
    await page.getByLabel('Password', {exact: true}).fill('CustomerCareQA!2026');
    await page.getByRole('button', {name:'Log in', exact:true}).click();
    await expect(page).not.toHaveURL(/\/login$/);
    await page.goto('/admin/customer-care/cleanup?search=' + encodeURIComponent(label));
    await expect(page.getByText('1 matching visit')).toBeVisible();
    const visitUrl = await page.getByRole('link',{name:/Request #/}).getAttribute('href');
    const requestUrl = new URL(visitUrl!).pathname;
    await page.getByRole('button',{name:'Select eligible on page'}).click();
    await expect(page.getByRole('checkbox',{name:/Select visit/})).toBeChecked();
    await page.screenshot({path:testInfo.outputPath('list.png'), fullPage:true});
    await page.getByRole('button',{name:/Preview selection/}).click();
    const approve = async () => {
        await expect(page.getByText(/No notifications · No deletion/)).toBeVisible();
        await page.getByLabel('Internal reason and evidence').fill('Verified duplicate. No visit took place.');
        await page.getByLabel(/I verified the listed/).check();
        await page.screenshot({path:testInfo.outputPath('preview.png'),fullPage:true});
        await page.getByRole('button',{name:/silently$/}).click();
        await expect(page.getByRole('status')).toContainText('No notifications sent.');
    };
    await approve();
    await page.goto(requestUrl);
    await page.getByRole('link',{name:'Archive & cleanup'}).click();
    await approve();
    await page.goto('/admin/customer-care?view=archived');
    await expect(page.locator('a[href*="' + requestUrl + '?"]').filter({hasText:label}).first()).toBeVisible();
    expect(errors).toEqual([]);
});

for (const purpose of ['authorization', 'payment']) {
    test(`payment recovery ${purpose} has editable SMS and a private guest page`, async ({ page, browser }, testInfo) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.context().route('**/*', route => new URL(route.request().url()).hostname === '127.0.0.1' ? route.continue() : route.abort());
        await page.goto('/login');
        await page.getByLabel('Email', { exact: true }).fill('customer_success@example.test');
        await page.getByLabel('Password', { exact: true }).fill('CustomerCareQA!2026');
        await page.getByRole('button', { name: 'Log in', exact: true }).click();
        await expect(page).not.toHaveURL(/\/login$/);
        await page.goto(`/admin/customer-care?status=${purpose === 'payment' ? 'closed' : 'filled'}&search=Payment%20recovery`);
        await page.getByRole('link').filter({ hasText: `Payment recovery ${purpose} customer_success ${testInfo.project.name}` }).click();
        await page.waitForFunction(() => (window as any).Livewire?.all().some((c: any) => c.name === 'customer-care.payment-recovery'));
        await page.getByRole('button', { name: 'Send recovery link', exact: true }).click();
        const dialog = page.getByRole('dialog');
        const url = await dialog.getByLabel('Secure customer link').inputValue();
        const bounds = await dialog.boundingBox();
        expect(bounds!.y).toBeGreaterThanOrEqual(0);
        expect(bounds!.y + bounds!.height).toBeLessThanOrEqual(page.viewportSize()!.height);
        await dialog.getByRole('button', {name:'Copy link', exact:true}).click();
        await expect(dialog.getByRole('button', {name:'Copied!', exact:true})).toBeVisible();
        await dialog.getByLabel('SMS message', { exact: true }).fill(`Hi Sarah, here is your secure LoLo link: ${url} No login needed. Reply if you need help.`);
        await dialog.screenshot({path: testInfo.outputPath('recovery-sms-preview.png')});
        await dialog.getByRole('button', {name:'Send SMS', exact:true}).click();
        await expect(dialog.getByRole('status')).toContainText('SMS');
        const guest = await browser.newContext({ viewport: testInfo.project.name === 'mobile' ? {width:393,height:851} : {width:1440,height:1000} });
        await guest.route('**/*', route => new URL(route.request().url()).hostname === '127.0.0.1' ? route.continue() : route.abort());
        const customer = await guest.newPage();
        customer.on('pageerror', error => errors.push(error.message));
        await customer.goto(url);
        await expect(customer.getByText('Secure payment with Stripe · No login needed')).toBeVisible();
        await expect(customer.getByText('You also agree to save the card you confirm', {exact:false})).toBeVisible();
        await expect(customer.getByRole('heading', {name: purpose === 'authorization' ? 'Keep your care on track.' : 'Let’s finish your payment.'})).toBeVisible();
        expect(await customer.content()).not.toContain('caregiver_gross');
        expect(await customer.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
        await customer.screenshot({path:testInfo.outputPath('recovery-customer-page.png'),fullPage:true});
        await customer.getByRole('button', {name: /Continue to/}).click();
        await expect(customer.getByRole('alert')).toContainText('unavailable in this preview');
        await expect(customer.getByText('No payment has been taken.', {exact:false})).toBeVisible();
        await guest.close();
        expect(errors).toEqual([]);
    });
}

for (const type of ['one_time', 'recurring']) {
    test(`CS edits private family request pay for ${type}`, async ({ page }, testInfo) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.context().route('**/*', route => {
            const url = new URL(route.request().url());
            return url.hostname === '127.0.0.1' || ['data:', 'blob:'].includes(url.protocol) ? route.continue() : route.abort();
        });
        await page.goto('/login');
        await page.getByLabel('Email', { exact: true }).fill('customer_success@example.test');
        await page.getByLabel('Password', { exact: true }).fill('CustomerCareQA!2026');
        await page.getByRole('button', { name: 'Log in', exact: true }).click();
        await expect(page).not.toHaveURL(/\/login$/);
        await page.goto('/admin/customer-care?search=Family%20pay');
        await page.getByRole('link').filter({ hasText: `Family pay ${type} customer_success ${testInfo.project.name}` }).click();
        const requestId = new URL(page.url()).pathname.split('/').pop();
        await page.waitForFunction(() => (window as any).Livewire?.all().some((component: any) => component.name === 'customer-care.request-actions'));
        await page.getByRole('button', { name: 'Edit request', exact: true }).click();
        const dialog = page.getByRole('dialog');
        const rate = dialog.getByLabel('Gross hourly rate (USD)', { exact: true });
        await expect(rate).toHaveValue('24.00');
        await rate.fill('31.25');
        await rate.scrollIntoViewIfNeeded();
        await dialog.screenshot({ path: testInfo.outputPath('private-caregiver-pay.png') });
        await dialog.getByRole('button', { name: 'Save changes', exact: true }).click();
        await expect(page.getByText('Changes saved.', { exact: true })).toBeVisible();
        await page.getByRole('button', { name: 'Edit request', exact: true }).click();
        await expect(rate).toHaveValue('31.25');
        await dialog.getByRole('button', { name: 'Close panel' }).click();
        const token = await page.locator('meta[name="csrf-token"]').getAttribute('content');
        await page.request.post('/logout', { form: { _token: token! } });
        await page.goto('/login');
        await page.getByLabel('Email', { exact: true }).fill(`family.pay.customer_success.${testInfo.project.name}@example.test`);
        await page.getByLabel('Password', { exact: true }).fill('CustomerCareQA!2026');
        await page.getByRole('button', { name: 'Log in', exact: true }).click();
        await expect(page).not.toHaveURL(/\/login$/);
        await page.goto(`/family/requests/${requestId}?tab=applicants`);
        await expect(page.getByRole('heading', { name: `Family pay ${type} customer_success ${testInfo.project.name}`, exact: true })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Caregiver pay', exact: true })).toHaveCount(0);
        for (const privateValue of ['31.25', 'caregiver_pay_override_cents', 'caregiver_accepted_rate_cents']) {
            expect(await page.content()).not.toContain(privateValue);
        }
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
        expect(errors).toEqual([]);
    });
}

for (const role of ['admin', 'customer_success']) {
    test(`${role} sees informational weekday shifts while inviting`, async ({ page }, testInfo) => {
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
        await page.goto('/admin/customer-care?search=Weekday%20shifts');
        await page.getByRole('link').filter({ hasText: `Weekday shifts ${role} ${testInfo.project.name}` }).click();
        await page.waitForFunction(() => (window as any).Livewire?.all().some((component: any) => component.name === 'customer-care.manage-care-request'));
        await page.getByRole('button', { name: /Find caregivers/ }).first().click();
        const caregiverName = `Morgan Weekday ${role.replaceAll('_', ' ')} ${testInfo.project.name}`;
        await page.getByRole('searchbox', { name: 'Search caregivers by name, city, or certification' }).fill(caregiverName);
        await expect(page.getByTestId('discovery-row')).toHaveCount(1);
        const card = page.getByTestId('discovery-row').filter({ hasText: caregiverName });
        const indicator = card.getByTestId('caregiver-weekday-shifts');
        await expect(indicator).toContainText('Existing shifts on 2 of 3 requested days');
        await expect(indicator.locator('[data-weekday="1"]')).toHaveCSS('background-color', 'rgb(180, 35, 24)');
        await expect(indicator.locator('[data-weekday="3"]')).toHaveAttribute('data-busy', 'false');
        await expect(indicator.locator('[data-weekday="5"]')).toHaveAttribute('data-busy', 'true');
        await indicator.locator('summary').click();
        await expect(indicator.getByText('Recurring care commitment').first()).toBeVisible();
        await expect(indicator.getByTestId('occupied-shift-customer')).toHaveText([
            `Customer: Jordan Customer ${role} ${testInfo.project.name}`,
            `Customer: Jordan Customer ${role} ${testInfo.project.name}`,
        ]);
        await card.screenshot({ path: testInfo.outputPath('weekday-shifts.png') });
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
        await card.getByRole('button', { name: 'Invite Morgan', exact: true }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog.getByTestId('caregiver-weekday-shifts')).toContainText('Existing shifts on 2 of 3 requested days');
        await dialog.getByRole('button', { name: 'Send invitation', exact: true }).click();
        await expect(dialog).toBeHidden();
        await page.getByRole('button', { name: /^Invited/ }).click();
        const invited = page.getByTestId('invitation-row');
        await expect(invited.getByTestId('caregiver-weekday-shifts')).toContainText('Existing shifts on 2 of 3 requested days');
        await invited.screenshot({ path: testInfo.outputPath('invited-weekday-shifts.png') });
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
        expect(errors).toEqual([]);
    });

    test(`${role} ends care and removes a request with one confirmation`, async ({ page }, testInfo) => {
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
        await page.goto('/admin/customer-care?status=filled&search=End%20and%20remove');
        const title = `End and remove ${role} ${testInfo.project.name}`;
        await page.getByRole('link').filter({ hasText: title }).click();
        await page.waitForFunction(() => !!(document.querySelector('dialog[aria-labelledby="remove-request-title"]') as any)?._x_dataStack);
        await page.getByRole('button', { name: 'Remove request (notifies caregivers)', exact: true }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog.getByRole('heading', { name: 'End care and remove this request?' })).toBeVisible();
        await expect(dialog.getByLabel('Note (optional)')).toBeEmpty();
        await expect(dialog.getByRole('button', { name: 'End care & remove request', exact: true })).toBeEnabled();
        await dialog.screenshot({ path: testInfo.outputPath('end-care-and-remove.png') });
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
        await dialog.getByRole('button', { name: 'End care & remove request', exact: true }).click();
        await expect(page.getByText('Care ended and request removed.', { exact: false })).toBeVisible();
        await expect(page.getByRole('link').filter({ hasText: title })).toHaveCount(0);
        await page.getByRole('link', { name: 'Archived requests', exact: true }).click();
        await page.getByRole('link').filter({ hasText: title }).click();
        await expect(page.getByText('Archived request · Recorded care', { exact: false })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Remove request (notifies caregivers)', exact: true })).toHaveCount(0);
        expect(errors).toEqual([]);
    });

    test(`${role} confirms a changed schedule from an informational hire review`, async ({ page }, testInfo) => {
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
        await page.goto('/admin/customer-care?search=Changed%20schedule');
        await page.getByRole('link').filter({ hasText: `Changed schedule ${role} ${testInfo.project.name}` }).click();
        await page.waitForFunction(() => (window as any).Livewire?.all().some((component: any) => component.name === 'customer-care.manage-care-request'));
        expect(errors).toEqual([]);
        await page.getByRole('button', { name: /Review applicants/ }).first().click();
        await expect(page.getByTestId('hire-caregiver').first()).toBeVisible();
        await page.getByTestId('hire-caregiver').first().click();
        const review = page.locator('#care-decision-review');
        await expect(review.getByTestId('hire-schedule-changed')).toBeVisible();
        await expect(review).toContainText('This request has changed since they applied.');
        await expect(review).toContainText('by text or phone');
        await expect(review).toContainText('5:00 PM');
        await expect(review).toContainText('7:00 PM');
        await expect(review.getByRole('alert')).toHaveCount(0);
        await expect(review.getByRole('button', { name: 'Confirm hire', exact: true })).toBeEnabled();
        await review.screenshot({ path: testInfo.outputPath('changed-schedule-review.png') });
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
        await review.getByRole('button', { name: 'Confirm hire', exact: true }).click();
        await expect(page).toHaveURL(/panel=visits/);
        await expect(page.getByText('Visit #', { exact: false }).first()).toBeVisible();
        expect(errors).toEqual([]);
    });

    test(`${role} sets caregiver pay while creating one-time and recurring requests`, async ({ page }, testInfo) => {
        test.setTimeout(180_000);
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
        await page.getByRole('navigation', { name: 'Positions by status' }).getByRole('link', { name: /^Filled\b/ }).click();
        await page.getByRole('link').filter({ hasText: `Quick care ${role} ${testInfo.project.name}` }).click();
        const customerUrl = await page.getByRole('link', { name: 'Prepaid hours', exact: true }).getAttribute('href');
        for (const frequency of ['one_time', 'recurring']) {
            await page.goto(customerUrl!);
            await page.getByRole('link', { name: 'Create a request', exact: true }).click();
            await expect(page.getByLabel('Starts on', { exact: true })).toBeHidden();
            await page.getByLabel('Request title', { exact: true }).fill(`Starting pay ${role} ${frequency} ${testInfo.project.name}`);
            await page.getByLabel('What should the caregiver do?', { exact: true }).fill('Companionship and help preparing meals.');
            await page.getByLabel('Companionship', { exact: true }).check();
            await page.getByRole('combobox', { name: 'Frequency', exact: true }).selectOption(frequency);
            const start = new Date(Date.now() + 7 * 86400000).toISOString().slice(0, 10);
            if (frequency === 'one_time') {
                await page.getByLabel('Visit start', { exact: true }).fill(`${start}T10:00`);
                await page.getByLabel('Visit end', { exact: true }).fill(`${start}T12:00`);
            } else {
                await page.getByLabel('Mon', { exact: true }).check();
                await page.getByLabel('Start time', { exact: true }).fill('10:00');
                await page.getByLabel('End time', { exact: true }).fill('12:00');
                await page.getByLabel('Starts on', { exact: true }).fill(start);
                await expect(page.getByText('This rate applies to every visit created from this recurring request.', { exact: false })).toBeVisible();
            }
            await page.getByLabel('Street address', { exact: true }).fill('123 Main Street');
            await page.getByLabel('City', { exact: true }).fill('Raleigh');
            await page.getByLabel('State (two-letter code)', { exact: true }).fill('NC');
            await page.getByLabel('ZIP code', { exact: true }).fill('27601');
            await page.getByLabel('Gross hourly rate (USD, optional)', { exact: true }).fill('35.25');
            await page.getByRole('heading', { name: 'Caregiver pay', exact: true }).scrollIntoViewIfNeeded();
            await page.screenshot({ path: testInfo.outputPath(`create-pay-${frequency}.png`) });
            expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
            await page.getByRole('button', { name: 'Post request', exact: true }).click();
            await expect(page.getByRole('heading', { name: `Starting pay ${role} ${frequency} ${testInfo.project.name}`, exact: true })).toBeVisible();
            await page.waitForFunction(() => Array.from(document.querySelectorAll('[wire\\:id]')).some(element =>
                (element as any).__livewire?.name === 'customer-care.caregiver-pay'));
            await page.getByRole('button', { name: 'Caregiver pay', exact: true }).first().click();
            await expect(page.getByRole('dialog').getByLabel('Gross hourly rate (USD)', { exact: true })).toHaveValue('35.25');
            await page.getByRole('dialog').getByRole('button', { name: 'Cancel', exact: true }).click();
        }
        await page.goto('/admin/customer-care?status=open&search=Starting%20pay');
        for (const frequency of ['one_time', 'recurring']) {
            const row = page.getByRole('row').filter({ hasText: `Starting pay ${role} ${frequency} ${testInfo.project.name}` });
            await expect(row).toContainText(frequency === 'one_time' ? 'One-time' : 'Recurring');
            await expect(row).toContainText('$35.25/hr');
        }
        expect(errors).toEqual([]);
    });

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
        await page.getByRole('navigation', { name: 'Positions by status' }).getByRole('link', { name: /^Filled\b/ }).click();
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
