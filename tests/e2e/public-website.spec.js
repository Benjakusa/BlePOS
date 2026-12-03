import { expect, test } from '@playwright/test';

test('public website navigation and layout work on desktop and mobile', async ({ page }) => {
    const pageErrors = [];
    page.on('pageerror', error => pageErrors.push(error.message));

    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto('/');

    await expect(page).toHaveTitle(/SangoPOS/);
    await expect(page.getByRole('heading', { name: /Run your business smarter with SangoPOS/i })).toBeVisible();
    await expect(page.locator('#marketing-nav')).toBeVisible();
    await expect(page.locator('#marketing-nav').getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', /\/tenant\/login$/);
    await expect(page.locator('#marketing-nav').getByRole('link', { name: /Get started/i })).toHaveAttribute('href', '#contact');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();

    const benefitDescription = page.locator('.marketing-why-list p').first();
    await benefitDescription.scrollIntoViewIfNeeded();
    expect((await benefitDescription.boundingBox()).width).toBeGreaterThan(250);

    await page.setViewportSize({ width: 390, height: 844 });
    await page.reload();
    const menuButton = page.getByRole('button', { name: 'Open navigation' });
    await menuButton.click();
    await expect(page.locator('#marketing-nav')).toBeVisible();
    await expect(page.locator('.marketing-menu-toggle')).toHaveAttribute('aria-expanded', 'true');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();

    await page.locator('#marketing-nav').getByRole('link', { name: 'Industries' }).click();
    await expect(page).toHaveURL(/#industries$/);
    await expect(page.locator('#marketing-nav')).toBeHidden();
    await expect(pageErrors).toEqual([]);
});

test('public sign in opens the existing tenant authentication page', async ({ page }) => {
    await page.goto('/');
    await page.locator('#marketing-nav').getByRole('link', { name: 'Sign in' }).click();

    await expect(page).toHaveURL(/\/tenant\/login$/);
    await expect(page.locator('form[action$="/tenant/login"]')).toBeAttached();
});
