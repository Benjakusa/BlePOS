import { expect, test } from '@playwright/test';

test('public website navigation and layout work on desktop and mobile', async ({ page }) => {
    const pageErrors = [];
    page.on('pageerror', error => pageErrors.push(error.message));

    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto('/');

    await expect(page).toHaveTitle(/SangoPOS/);
    await expect(page.locator('.banner-section h1').first()).toContainText(/SangoPOS for businesses|Keep daily service moving|Stay in control at every counter/);
    const desktopNavigation = page.locator('nav.main-menu.navbar-expand-md');
    await expect(desktopNavigation).toBeVisible();
    await expect(page.getByRole('link', { name: 'Sign in to SangoPOS' })).toHaveAttribute('href', /\/sign-in$/);
    await expect(desktopNavigation.getByRole('link', { name: 'Solutions' })).toHaveAttribute('href', /\/solutions$/);
    await expect(page.locator('.header-upper .outer-box').getByRole('link', { name: 'Get Started' })).toHaveAttribute('href', /\/contact$/);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();

    const benefitDescription = page.locator('.sango-tools-section details p').first();
    await benefitDescription.scrollIntoViewIfNeeded();
    expect((await benefitDescription.boundingBox()).width).toBeGreaterThan(250);

    await page.setViewportSize({ width: 390, height: 844 });
    await page.reload();
    const menuButton = page.getByRole('button', { name: 'Open navigation menu' });
    await menuButton.click();
    await expect(page.locator('#sango-mobile-menu')).toBeVisible();
    await expect(page.locator('.mobile-nav-toggler')).toHaveAttribute('aria-expanded', 'true');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();

    await page.locator('.sango-mobile-navigation').getByRole('link', { name: 'Solutions' }).click();
    await expect(page).toHaveURL(/\/solutions$/);
    await expect(page.locator('#sango-mobile-menu')).toBeHidden();
    await expect(pageErrors).toEqual([]);
});

test('public sign in opens the existing tenant authentication page', async ({ page }) => {
    await page.goto('/');
    await page.getByRole('link', { name: 'Sign in to SangoPOS' }).click();

    await expect(page).toHaveURL(/\/sign-in$/);
    await expect(page.getByRole('heading', { name: 'Choose your sign-in' })).toBeVisible();
    await page.getByRole('link', { name: /Tenant/ }).click();
    await expect(page).toHaveURL(/\/tenant\/login$/);
    await expect(page.locator('form[action$="/tenant/login"]')).toBeAttached();
});
