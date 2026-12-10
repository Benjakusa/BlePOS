import { expect, test } from '@playwright/test';

test('POS supports barcode scan with Enter, global buffer SKU scan with Tab, manual search, and unknown-code error feedback', async ({ page }) => {
    test.setTimeout(90_000);

    await page.goto('/tenant/login');
    await page.locator('#email').fill('cashier@citybasket.test');
    await page.locator('#password').fill('DemoCashier@2026!');
    await page.getByRole('button', { name: 'Sign In' }).click();
    await page.waitForURL(url => !/\/tenant\/login$/.test(url.pathname), { timeout: 15_000 });

    await page.goto('/tenant/pos/checkout');
    await expect(page.getByRole('heading', { name: 'POS Terminal' })).toBeVisible();
    await expect(page.locator('.product-card-add').first()).toBeVisible();

    const scanInput = page.locator('#barcode-scan-input');
    const feedback = page.locator('#scanner-feedback');
    const cartRows = page.locator('#cart-rows');

    // 1. Direct barcode scan + Enter -> adds product to cart, clears input, keeps focus
    await scanInput.fill('616100001001');
    await scanInput.press('Enter');
    await expect(cartRows).toContainText('Long Grain Rice 2kg');
    await expect(feedback).toBeVisible();
    await expect(feedback).toContainText('Added Long Grain Rice 2kg to order.');
    await expect(scanInput).toHaveValue('');
    await expect(scanInput).toBeFocused();

    // 2. Global scan buffer when focus drifted off input + case-insensitive SKU + Tab suffix
    await page.locator('#order-number').click();
    await expect(scanInput).not.toBeFocused();
    await page.keyboard.type('cb-milk-1l', { delay: 5 });
    await page.keyboard.press('Tab');
    await expect(cartRows).toContainText('Fresh Milk 1L');
    await expect(feedback).toContainText('Added Fresh Milk 1L to order.');
    await expect(scanInput).toBeFocused();

    // 3. Manual search by product name -> click card to add to cart
    await scanInput.fill('Cooking Oil');
    await expect(page.locator('.product-card-name')).toContainText(['Cooking Oil 1L']);
    await page.locator('.product-card-add[title="Add Cooking Oil 1L to the current order"]').click();
    await expect(cartRows).toContainText('Cooking Oil 1L');

    // 4. Unknown code + Enter -> visible error message, cart unchanged
    await scanInput.fill('UNKNOWN-BARCODE-999');
    await scanInput.press('Enter');
    await expect(feedback).toBeVisible();
    await expect(feedback).toContainText('No product found for code "UNKNOWN-BARCODE-999".');
    await expect(scanInput).toBeFocused();

    // 5. Global scan buffer pauses while payment modal is open
    await page.locator('#pay-btn').click();
    await expect(page.locator('#payment-modal')).toBeVisible();
    await page.keyboard.type('616100001001', { delay: 10 });
    await page.keyboard.press('Enter');
    await expect(page.locator('#cart-rows .pos-order-item')).toHaveCount(3);
    await expect(page.locator('#cart-rows .qty-input').first()).toHaveValue('1');
});
