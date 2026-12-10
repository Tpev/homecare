import { expect, test } from '@playwright/test';

test.describe('Public LoLo landing page', () => {
    test('matches the new responsive experience and keeps the care entry functional', async ({ page }) => {
        const pageErrors: string[] = [];
        page.on('pageerror', (error) => pageErrors.push(error.message));

        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/');

        await expect(page.getByRole('heading', { name: /Trusted help at home/ })).toBeVisible();
        await expect(page.getByRole('img', { name: /A caregiver and an older adult sitting together at home/ })).toHaveJSProperty('complete', true);
        await expect(page.locator('.nav-actions').getByRole('link', { name: 'Find care' })).toHaveAttribute('href', '#booking');

        const mobileOverflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);
        expect(mobileOverflow).toBe(false);

        await page.getByText('Menu', { exact: true }).click();
        await expect(page.getByRole('navigation', { name: 'Mobile navigation' })).toBeVisible();
        await expect(page.getByRole('navigation', { name: 'Mobile navigation' }).getByRole('link', { name: 'Become a caregiver' })).toHaveAttribute('href', /\/caregiver\/register$/);
        await page.getByText('Menu', { exact: true }).click();

        const entry = page.getByTestId('care-request-entry');
        await expect(entry).toBeVisible();
        await entry.getByRole('button', { name: /^One-time care/ }).click();
        await expect(page).toHaveURL(/\/request-care$/);
        const form = page.getByTestId('homepage-care-request');
        await form.getByLabel('Companionship', { exact: true }).check();
        await form.getByLabel('Myself', { exact: true }).check();
        await form.getByLabel('ZIP code where care is needed', { exact: true }).fill('27601');
        await form.getByRole('button', { name: 'Continue to schedule' }).click();
        await expect(form.getByRole('heading', { name: 'When would you like care?' })).toBeVisible();
        await expect(page).not.toHaveURL(/\/get-care/);

        await page.setViewportSize({ width: 1440, height: 1000 });
        await page.goto('/');

        await expect(page.getByRole('link', { name: 'Caregiver? Join LoLo' })).toHaveAttribute('href', /\/caregiver\/register$/);
        const featuredCaregivers = page.locator('.profile-grid .caregiver-card');
        expect(await featuredCaregivers.count()).toBeGreaterThan(0);
        await expect(featuredCaregivers.first().getByRole('link', { name: 'View profile' })).toHaveAttribute('href', /\/caregivers\//);
        expect(await page.getByRole('heading', { name: /Trusted help at home/ }).evaluate((element) => getComputedStyle(element).color)).toBe('rgb(23, 63, 53)');
        expect(await page.getByRole('heading', { name: 'Find someone who fits your family.' }).evaluate((element) => getComputedStyle(element).color)).toBe('rgb(23, 63, 53)');
        expect(await page.getByRole('heading', { name: 'Care at home, made simple.' }).evaluate((element) => getComputedStyle(element).color)).toBe('rgb(255, 247, 234)');
        const portraitBox = await featuredCaregivers.first().locator('.portrait').boundingBox();
        expect(portraitBox).not.toBeNull();
        expect((portraitBox?.width ?? 0) / (portraitBox?.height ?? 1)).toBeGreaterThan(1.5);
        expect(portraitBox?.height ?? 0).toBeGreaterThanOrEqual(220);
        const portraitImage = featuredCaregivers.first().locator('.portrait').evaluate((portrait) => {
            portrait.classList.add('has-photo');
            const image = document.createElement('img');
            image.alt = 'Test caregiver portrait';
            image.src = 'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" width="400" height="1200"/%3E';
            portrait.prepend(image);
            const imageStyle = getComputedStyle(image);
            const imageRect = image.getBoundingClientRect();
            const portraitRect = portrait.getBoundingClientRect();

            return {
                imageHeight: imageRect.height,
                imageWidth: imageRect.width,
                objectFit: imageStyle.objectFit,
                objectPosition: imageStyle.objectPosition,
                portraitHeight: portraitRect.height,
                portraitWidth: portraitRect.width,
                position: imageStyle.position,
            };
        });
        expect(await portraitImage).toMatchObject({
            objectFit: 'cover',
            objectPosition: '50% 42%',
            position: 'absolute',
        });
        const fittedPortrait = await portraitImage;
        expect(fittedPortrait.imageWidth).toBeCloseTo(fittedPortrait.portraitWidth, 0);
        expect(fittedPortrait.imageHeight).toBeCloseTo(fittedPortrait.portraitHeight, 0);
        await page.locator('[data-youtube-id]').click();
        await expect(page.getByTitle('How LoLo Care works for families')).toHaveAttribute('src', /youtube-nocookie\.com\/embed\/_nve3ZnFsGM/);
        await expect(page.locator('.nav-shell .brand img')).toHaveAttribute('src', /lolo-wordmark-evergreen\.svg/);
        await expect(page.getByRole('heading', { name: 'Care at home, made simple.' })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'What families ask us.' })).toBeVisible();

        const desktopOverflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);
        expect(desktopOverflow).toBe(false);
        expect(pageErrors, pageErrors.join('\n')).toEqual([]);
    });
});
