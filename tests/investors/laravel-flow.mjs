import assert from 'node:assert/strict';
import { mkdir } from 'node:fs/promises';
import { chromium, expect as playwrightExpect } from '@playwright/test';

const port = process.env.LOLO_INVESTOR_TEST_PORT ?? '8732';
assert.ok(['8732', '8733'].includes(port), 'Expected the isolated investor server on 8732 or 8733');
const origin = 'http://127.0.0.1:' + port;
const address = 'taylor@example.test';
const screenshots = '.tmp/investor-flow';
const expect = playwrightExpect.configure({ timeout: 90000 });
const browser = await chromium.launch();
const button = (page, name) => page.getByRole('button', { name, exact: true });
const snap = (page, name) => page.screenshot({ path: `${screenshots}/${name}.png` });
const step = title => console.log('PASS', title);

async function newSession(viewport) {
    const context = await browser.newContext({ baseURL: origin, viewport });
    context.setDefaultTimeout(120000);
    await context.route('**/*', route =>
        new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    context.on('weberror', err => console.error('Browser error:', err.error().message));
    context.on('response', r => {
        if (r.status() >= 400) console.warn('HTTP', r.status(), new URL(r.url()).pathname);
    });
    return context.newPage();
}

async function inbox(page) {
    const response = await page.goto('/_test/inbox');
    assert.equal(response.status(), 200);
    assert.equal(response.headers()['x-lolo-investor-test'], 'isolated');
    assert.match(response.headers()['content-type'], /^text\/plain/);
    return page.locator('body').innerText();
}

function emailLink(text, path) {
    const links = text.match(/https?:\/\/[^\s<>]+/g) ?? [];
    const link = links.find(url => url === origin + path);
    assert.ok(link, 'Expected one plain-text notification link to ' + path);
    assert.equal(links.filter(url => url === link).length, 1);
    return link;
}

const founder = await newSession({ width: 1370, height: 900 });
const investor = await newSession({ width: 412, height: 860 });
try {
    await mkdir(screenshots, { recursive: true });
    const signIn = await founder.goto('/login');
    assert.equal(signIn.headers()['x-lolo-investor-test'], 'isolated', 'Use the dedicated Laravel test router');
    assert.equal(signIn.status(), 200);
    await founder.locator('input[name=email]').fill('founder@example.test');
    await founder.locator('input[name=password]').fill('LocalRound-777');
    await button(founder, 'Log in').click();
    await founder.waitForURL('**/admin/fundraising');
    await expect(founder.getByRole('heading', { name: 'Fundraising', exact: true })).toBeVisible();
    await expect(founder.locator('.room-watermark, .call-link')).toHaveCount(0);
    step('Founder signed in through the app and opened the restricted dashboard');

    if (await button(founder, 'Open round').isVisible()) {
        await button(founder, 'Open round').click();
        await button(founder.getByRole('dialog'), 'Open round').click();
    }
    await expect(button(founder, 'Close round')).toBeVisible();
    await expect(founder.locator('.stats')).toContainText('$0');
    step('Round open, no reservations');

    await investor.goto('/investor/first');
    await investor.getByLabel('Full name').fill('Taylor Morgan');
    await investor.getByLabel('Email address').fill(address);
    await snap(investor, '01-request');
    await button(investor, 'Request access').click();
    await expect(investor.getByLabel('Verification code')).toBeVisible();
    const emailTab = await investor.context().newPage();
    const code = (await inbox(emailTab)).match(/code is (\d{6})\./)?.[1];
    assert.ok(code, 'No verification code in the local test inbox');
    await emailTab.close();
    const beforeVerification = await inbox(founder);
    assert.ok(!beforeVerification.includes(code) && !beforeVerification.includes('/admin/fundraising'));
    await investor.getByLabel('Verification code').fill(code);
    await button(investor, 'Verify email').click();
    await expect(investor.getByText('Request received.')).toBeVisible();
    await expect(investor.locator('.room-watermark, .call-link')).toHaveCount(0);
    await expect(button(investor, 'Make a reservation')).toHaveCount(0);
    await snap(investor, '02-pending');
    step('Email verified, investor sees only the pending access screen');

    const requestMail = await inbox(founder);
    assert.ok(!requestMail.includes(address) && !requestMail.includes('Taylor Morgan'));
    await founder.goto(emailLink(requestMail, '/admin/fundraising#founder/first/requests'));
    const contact = founder.locator('.contact').filter({ hasText: address });
    await expect(contact).toContainText('Taylor Morgan');
    await snap(founder, '03-approval');
    await button(contact, 'Approve').click();
    await expect(contact).toHaveCount(0);
    await founder.getByRole('link', { name: /^All contacts/ }).click();
    await expect(contact).toContainText(/approved/i);
    step('Founder followed the request email and approved the verified investor');

    const approvalMail = await inbox(investor);
    assert.ok(!approvalMail.includes(code) && !approvalMail.includes('/admin/fundraising'));
    const approvalURL = emailLink(approvalMail, '/investor/first?returning=1');
    const stranger = await newSession({ width: 412, height: 860 });
    await stranger.goto(approvalURL);
    await expect(stranger.getByLabel('Email address')).toHaveValue('');
    await expect(button(stranger, 'Send verification code')).toBeVisible();
    await expect(stranger.locator('[data-state], [data-chapter]')).toHaveCount(0);
    await expect(stranger.locator('.room-watermark, .call-link')).toHaveCount(0);
    await expect(button(stranger, 'Make a reservation')).toHaveCount(0);
    await snap(stranger, 'forwarded-link');
    const strangerMail = await inbox(stranger);
    assert.ok(!strangerMail.includes(code) && !strangerMail.includes(origin));
    await stranger.context().close();
    step('Forwarding the link to a fresh browser only opens sign-in');

    await investor.goto(approvalURL);
    await expect(button(investor, 'Make a reservation')).toBeVisible();
    await expect(investor.locator('[data-chapter]')).toHaveCount(7);
    const mark = investor.locator('.room-watermark');
    await expect(mark).toBeVisible();
    await expect(mark).toHaveAttribute('aria-hidden', 'true');
    await expect(mark).toHaveCSS('pointer-events', 'none');
    await expect(mark).toContainText('Taylor Morgan');
    await expect(mark).toContainText(address);
    const callLabel = 'Schedule a call with the founding team';
    const callURL = new URL(await investor.getByRole('link', { name: callLabel }).getAttribute('href'));
    assert.equal(callURL.protocol, 'mailto:');
    assert.equal(callURL.pathname, 'hello@carelolo.com');
    assert.ok(callURL.searchParams.get('body').includes('founding team'));
    assert.ok(!decodeURIComponent(callURL.href).includes(address));
    await snap(investor, 'watermark-mobile');
    await investor.setViewportSize({ width: 1440, height: 900 });
    await snap(investor, 'watermark-desktop');
    await investor.getByRole('link', { name: 'Market', exact: true }).click();
    await snap(investor, 'watermark-market');
    await investor.getByRole('link', { name: 'Overview', exact: true }).click();
    await investor.setViewportSize({ width: 412, height: 860 });
    await expect(investor.locator('a[href*="founder"],a[href*="/admin/"]')).toHaveCount(0);
    step('The approval email opens the full Overview for the verified investor');
    await button(investor, 'Make a reservation').click();
    const dialog = investor.getByRole('dialog');
    await dialog.getByLabel('Reservation amount').fill('9999');
    await button(dialog, 'Submit reservation').click();
    await expect(dialog.getByRole('alert')).toContainText('$10,000');
    await button(dialog, '$10,000').click();
    await snap(investor, '04-reservation');
    await button(dialog, 'Submit reservation').click();
    await expect(dialog).toContainText('Reservation saved');
    await expect(dialog).toContainText('No payment has been taken');
    await expect(dialog).toContainText('What happens next?');
    await expect(dialog.getByRole('link', { name: callLabel })).toHaveAttribute('href', callURL.href);
    await snap(investor, '05-saved');
    await button(dialog, 'Done').click();
    await investor.reload();
    await expect(button(investor, /Manage reservation.*10,000/)).toBeVisible();
    step('Minimum enforced and one $10,000 non-binding reservation persisted after reload');

    const reservationMail = await inbox(founder);
    assert.ok(!reservationMail.includes(address) && !reservationMail.includes('Taylor Morgan')
        && !reservationMail.includes('$10,000') && !reservationMail.includes(approvalURL));
    await founder.goto(emailLink(reservationMail, '/admin/fundraising#founder/first/reservations'));
    await expect(contact).toContainText('$10,000');
    await expect(founder.locator('.contact')).toHaveCount(1);
    await expect(founder.locator('.stats')).toContainText('$10,000');
    await snap(founder, '06-founder-confirmation');
    step('Founder followed the reservation email to the matching investor, reservation and total');
} catch (error) {
    for (const [label, page] of [['founder', founder], ['investor', investor]]) {
        console.error(label, page.url(), await page.locator('h1,h2,.error,[role=alert]').allTextContents().catch(() => []));
    }
    throw error;
} finally {
    await browser.close();
}
