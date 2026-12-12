import { createHmac } from 'node:crypto';
import { expect, test } from '@playwright/test';

const base32Alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function decodeBase32(value) {
    let bits = '';
    for (const character of value.toUpperCase()) {
        const digit = base32Alphabet.indexOf(character);
        if (digit < 0) throw new Error('Invalid base32 secret');
        bits += digit.toString(2).padStart(5, '0');
    }

    const bytes = [];
    for (let index = 0; index + 8 <= bits.length; index += 8) {
        bytes.push(Number.parseInt(bits.slice(index, index + 8), 2));
    }

    return Buffer.from(bytes);
}

function totp(secret, timestamp = Date.now()) {
    const counter = Math.floor(timestamp / 30_000);
    const message = Buffer.alloc(8);
    message.writeBigUInt64BE(BigInt(counter));
    const digest = createHmac('sha1', decodeBase32(secret)).update(message).digest();
    const offset = digest[digest.length - 1] & 0x0f;
    const binary = ((digest[offset] & 0x7f) << 24)
        | ((digest[offset + 1] & 0xff) << 16)
        | ((digest[offset + 2] & 0xff) << 8)
        | (digest[offset + 3] & 0xff);

    return String(binary % 1_000_000).padStart(6, '0');
}

async function assertNoOverlap(locators, label) {
    const boxes = [];
    for (const locator of locators) {
        if (await locator.count() === 0) continue;
        const first = locator.first();
        if (!await first.isVisible()) continue;
        const box = await first.boundingBox();
        if (box && box.width > 0 && box.height > 0) {
            boxes.push({ box, name: await first.evaluate(el => el.className || el.id || el.tagName) });
        }
    }

    for (let i = 0; i < boxes.length; i++) {
        for (let j = i + 1; j < boxes.length; j++) {
            const a = boxes[i].box;
            const b = boxes[j].box;
            const overlapX = Math.min(a.x + a.width, b.x + b.width) - Math.max(a.x, b.x);
            const overlapY = Math.min(a.y + a.height, b.y + b.height) - Math.max(a.y, b.y);
            expect(
                overlapX > 2 && overlapY > 2,
                `${label}: unexpected overlap between "${boxes[i].name}" and "${boxes[j].name}" (${overlapX.toFixed(1)}x${overlapY.toFixed(1)})`
            ).toBe(false);
        }
    }
}

async function assertNoHorizontalOverflow(page, label) {
    const overflow = await page.evaluate(() => {
        const tableContainers = [...document.querySelectorAll('.table-scroll-slider')];
        const tableCells = [...document.querySelectorAll('.table-scroll-slider th, .table-scroll-slider td')];

        return {
            scrollWidth: document.documentElement.scrollWidth,
            innerWidth: window.innerWidth,
            tableContainerOutsideViewport: tableContainers.some(container => {
                const bounds = container.getBoundingClientRect();
                return bounds.left < -1 || bounds.right > window.innerWidth + 1;
            }),
            wrappedTableCells: tableCells.some(cell => getComputedStyle(cell).whiteSpace !== 'nowrap'),
        };
    });
    expect(overflow.scrollWidth, `${label}: horizontal overflow detected`).toBeLessThanOrEqual(overflow.innerWidth + 1);
    expect(overflow.tableContainerOutsideViewport, `${label}: a table scroll area escaped the page width`).toBe(false);
    expect(overflow.wrappedTableCells, `${label}: table cell text must stay on one line`).toBe(false);
}

let hotelTotpSecret = null;

async function loginHotelOwner(page) {
    await page.goto('/tenant/login');
    await page.locator('#email').fill('hotel.owner@blepos.co.ke');
    await page.locator('#password').fill('Hotel@123456!');
    await page.getByRole('button', { name: 'Sign In' }).click();
    await page.waitForURL(url => !/\/tenant\/login$/.test(url.pathname), { timeout: 15_000 });

    if (/\/tenant\/mfa\/setup$/.test(page.url())) {
        hotelTotpSecret = (await page.locator('code').innerText()).trim();
        await page.locator('input[name="code"]').fill(totp(hotelTotpSecret));
        await page.getByRole('button', { name: 'Enable MFA' }).click();
    } else if (/\/tenant\/mfa\/(?:challenge|verify)$/.test(page.url())) {
        expect(hotelTotpSecret, 'TOTP secret must be captured from initial MFA setup').toBeTruthy();
        const code = totp(hotelTotpSecret);
        const otpDigits = page.locator('[data-otp-digit]');
        if (await otpDigits.count() === 6) {
            for (let i = 0; i < 6; i++) {
                await otpDigits.nth(i).fill(code[i]);
            }
        } else {
            await page.locator('input[name="code"]').fill(code);
        }
        await page.locator('button[type="submit"]').click();
    }
    await expect(page).toHaveURL(/\/tenant(?:\?.*)?$/);
}

async function ensureOpenShiftForPos(page) {
    await page.goto('/tenant/pos/checkout');
    if (/\/tenant\/shifts/.test(page.url())) {
        await page.goto('/tenant/shifts/create');
        await page.getByRole('button', { name: 'Open Shift & Begin Sales' }).click();
        await page.goto('/tenant/pos/checkout');
    }
}

const viewports = [
    { name: 'mobile-320', width: 320, height: 700 },
    { name: 'mobile-360', width: 360, height: 740 },
    { name: 'mobile-375', width: 375, height: 812 },
    { name: 'mobile-390', width: 390, height: 844 },
    { name: 'mobile-414', width: 414, height: 896 },
    { name: 'mobile-430', width: 430, height: 932 },
    { name: 'tablet-portrait-768', width: 768, height: 1024 },
    { name: 'tablet-landscape-1024', width: 1024, height: 768 },
    { name: 'desktop-1440', width: 1440, height: 900 },
];

test('platform administrator dashboard modules remain usable across the viewport matrix', async ({ page }) => {
    test.setTimeout(120_000);

    await page.setViewportSize({ width: 320, height: 700 });
    await page.goto('/platform-console/login');
    await page.locator('#email').fill('platform.owner@blepos.test');
    await page.locator('#password').fill('Platform@123456!');
    await page.getByRole('button', { name: 'Sign In' }).click();
    await expect(page).toHaveURL(/\/platform-console\/mfa\/setup$/);

    const secret = (await page.locator('code').innerText()).trim();
    await page.locator('input[name="code"]').fill(totp(secret));
    await page.getByRole('button', { name: 'Confirm & Finish Setup' }).click();
    await expect(page).toHaveURL(/\/platform-console\/?$/);

    const modules = [
        '/platform-console',
        '/platform-console/tenants',
        '/platform-console/tenants/create',
        '/platform-console/invoices',
        '/platform-console/invoices/create',
        '/platform-console/security',
        '/platform-console/compliance',
    ];

    for (const viewport of viewports) {
        await page.setViewportSize({ width: viewport.width, height: viewport.height });

        for (const path of modules) {
            await page.goto(path);
            await expect(page.locator('.top-bar')).toBeVisible();
            await expect(page.locator('.page-body')).toBeVisible();
            await assertNoHorizontalOverflow(page, `${viewport.name} ${path}`);

            const overflowingActionGroup = await page.evaluate(() => {
                const group = document.querySelector('.top-bar-actions');
                return group ? group.scrollWidth > group.clientWidth + 1 : false;
            });
            expect(overflowingActionGroup, `${viewport.name} ${path}: top-bar actions must remain visible`).toBe(false);
        }

        if (viewport.width <= 1023) {
            await page.locator('#sidebar-toggle').click();
            await expect(page.locator('#sidebar')).toHaveClass(/mobile-open/);
            await expect(page.locator('#sidebar .sidebar-nav a').first()).toBeVisible();
            await page.keyboard.press('Escape');
            await expect(page.locator('#sidebar')).not.toHaveClass(/mobile-open/);
        }
    }
});

test.describe.serial('Mobile and tablet responsive layout', () => {
    for (const vp of viewports) {
        test(`app and POS render cleanly without overlap on ${vp.name}`, async ({ page }) => {
            test.setTimeout(90_000);
            await page.setViewportSize({ width: vp.width, height: vp.height });

            // 0. Public auth screens (Tenant + Platform Console)
            for (const authPath of ['/tenant/login', '/platform-console/login']) {
                await page.goto(authPath);
                await expect(page.locator('form')).toBeVisible({ timeout: 15_000 });
                await assertNoHorizontalOverflow(page, `${vp.name} ${authPath}`);
            }

            await loginHotelOwner(page);

            // 1. Dashboard & off-canvas sidebar drawer (on <= 1023px)
            await expect(page.locator('.top-bar')).toBeVisible();
            await expect(page.locator('.page-body')).toBeVisible();
            await assertNoHorizontalOverflow(page, `${vp.name} dashboard`);
            await assertNoOverlap([page.locator('.top-bar'), page.locator('.page-body')], `${vp.name} shell`);

            if (vp.width <= 1023) {
                await page.locator('#sidebar-toggle').click();
                await expect(page.locator('#sidebar')).toHaveClass(/mobile-open/);
                await page.keyboard.press('Escape');
                await expect(page.locator('#sidebar')).not.toHaveClass(/mobile-open/);
            }

            // 2. App pages (Sales, Inventory, Subscription, Accounting)
            for (const path of [
                '/tenant/pos/sales',
                '/tenant/inventory',
                '/tenant/inventory/products/create',
                '/tenant/inventory/receive',
                '/tenant/users/create',
                '/tenant/subscription',
                '/tenant/accounting/accounts',
            ]) {
                await page.goto(path);
                if (/\/tenant\/security\/step-up$/.test(page.url())) {
                    expect(hotelTotpSecret, 'Step-up validation requires the test account TOTP secret').toBeTruthy();
                    await page.locator('#password').fill('Hotel@123456!');
                    await page.locator('#code').fill(totp(hotelTotpSecret));
                    await page.getByRole('button', { name: 'Confirm Identity' }).click();
                    await expect(page).toHaveURL(new RegExp(`${path.replaceAll('/', '\\/')}$`));
                }
                await expect(page.locator('.page-body')).toBeVisible();
                await assertNoHorizontalOverflow(page, `${vp.name} ${path}`);
                await assertNoOverlap([page.locator('.top-bar'), page.locator('.page-body')], `${vp.name} ${path}`);
            }

            // 3. POS Checkout (Catalog + Cart + Payment Modal + M-Pesa STK Box)
            await ensureOpenShiftForPos(page);
            await expect(page.getByRole('heading', { name: 'POS Terminal' })).toBeVisible();
            await expect(page.locator('.product-card-add').first()).toBeVisible();

            await assertNoHorizontalOverflow(page, `${vp.name} pos-checkout`);
            await assertNoOverlap(
                [page.locator('.pos-rail'), page.locator('.pos-main'), page.locator('.pos-summary')],
                `${vp.name} pos-grid`
            );
            await assertNoOverlap(
                [page.locator('.pos-main-header'), page.locator('.catalog-panel')],
                `${vp.name} pos-main`
            );

            // Check first 4 product cards do not overlap one another
            const cards = page.locator('.product-card');
            const cardCount = Math.min(4, await cards.count());
            const cardLocators = [];
            for (let i = 0; i < cardCount; i++) {
                cardLocators.push(cards.nth(i));
            }
            await assertNoOverlap(cardLocators, `${vp.name} product-cards`);

            // Add product & open Payment Modal with M-Pesa selected
            await page.locator('.product-card-add').first().click();
            await expect(page.locator('#pay-btn')).toBeEnabled();
            await page.locator('#pay-btn').click();
            await expect(page.locator('#payment-modal')).toBeVisible();
            await page.locator('#payment-method').selectOption('mpesa');
            await expect(page.locator('#mpesa-stk-box')).toBeVisible();

            await assertNoHorizontalOverflow(page, `${vp.name} pos-payment-modal`);
            await assertNoOverlap(
                [page.locator('#mpesa-phone'), page.locator('#send-stk-btn'), page.locator('#fetch-stk-btn')],
                `${vp.name} mpesa-stk-row`
            );
            await assertNoOverlap(
                [page.locator('#cancel-pay-btn'), page.locator('#submit-sale-btn')],
                `${vp.name} payment-modal-actions`
            );
        });
    }

    test('gym front desk supports split billing and M-Pesa STK panel without JS errors on mobile and tablet', async ({ page }) => {
        test.setTimeout(90_000);
        const pageErrors = [];
        page.on('pageerror', err => pageErrors.push(err.message));

        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/tenant/login');
        await page.locator('#email').fill('frontdesk@liftlab.test');
        await page.locator('#password').fill('DemoCashier@2026!');
        await page.getByRole('button', { name: 'Sign In' }).click();
        await expect(page).toHaveURL(/\/tenant(?:\?.*)?$/);

        await ensureOpenShiftForPos(page);
        await expect(page.getByRole('heading', { name: 'Gym Front Desk Terminal' })).toBeVisible();
        expect(pageErrors, 'Gym POS must not throw uncaught JS errors').toEqual([]);

        // Verify inactive Gym tab buttons have contrasting visible text (not white-on-white)
        for (const tabSelector of ['#tab_btn_checkin', '#tab_btn_daypass', '#tab_btn_plan']) {
            const colors = await page.locator(tabSelector).evaluate(el => {
                const cs = getComputedStyle(el);
                return { color: cs.color, bg: cs.backgroundColor };
            });
            expect(colors.color, `${tabSelector} text color must differ from background`).not.toBe(colors.bg);
        }

        await assertNoHorizontalOverflow(page, 'gym-mobile-390');
        await page.locator('#tab_btn_daypass').click();

        const dayPassForm = page.locator('#gym_section_daypass form');
        await dayPassForm.locator('[name="payment_method"]').selectOption('split');
        await expect(dayPassForm.locator('[data-split-box]')).toBeVisible();
        await dayPassForm.locator('[name="cash_amount"]').fill('200');
        await expect(dayPassForm.locator('[data-split-summary]')).toContainText('Cash: KES 200.00 · M-Pesa prompt: KES 300.00');
        await expect(dayPassForm.getByRole('button', { name: 'Send STK Push' })).toBeVisible();
        await expect(dayPassForm.getByRole('button', { name: 'Fetch Status' })).toBeVisible();
        await expect(dayPassForm.locator('button[type="submit"]')).toBeDisabled();

        // Also check tablet width (768x1024) has zero overflow or overlap between front desk card and check-ins panel
        await page.setViewportSize({ width: 768, height: 1024 });
        await assertNoHorizontalOverflow(page, 'gym-tablet-768');
        await assertNoOverlap(
            [page.locator('.pos-mode-split > .card').nth(0), page.locator('.pos-mode-split > .card').nth(1)],
            'gym-tablet-768 split cards'
        );
    });
});
