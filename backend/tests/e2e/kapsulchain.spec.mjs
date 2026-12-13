import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const SCREENSHOT_DIR = path.join(process.cwd(), 'tests', 'e2e', 'screenshots');
fs.mkdirSync(SCREENSHOT_DIR, { recursive: true });

async function assertCleanLayout(page, label) {
    const metrics = await page.evaluate(() => {
        const doc = document.documentElement;
        const brokenImages = Array.from(document.images)
            .filter((img) => {
                const style = window.getComputedStyle(img);
                return style.display !== 'none' && img.getAttribute('src') && !img.complete;
            })
            .map((img) => img.getAttribute('src'));

        return {
            scrollWidth: doc.scrollWidth,
            innerWidth: window.innerWidth,
            brokenImages,
        };
    });

    expect(metrics.scrollWidth, `${label} horizontal overflow`).toBeLessThanOrEqual(metrics.innerWidth);
    expect(metrics.brokenImages, `${label} broken images`).toEqual([]);
}

test.describe('KapsulChain Player Application Browser E2E', () => {
    test('Scenario 1: Splash, Onboarding slides, Password toggle, Register, Dashboard, Logout across viewports', async ({ page }) => {
        const errors = [];
        page.on('pageerror', (err) => errors.push(err.message));
        page.on('console', (msg) => {
            if (msg.type() === 'error') errors.push(msg.text());
        });

        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/');
        await expect(page.getByRole('heading', { name: 'KapsulChain' })).toBeVisible();
        await assertCleanLayout(page, 'Splash 390x844');
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '01-splash-390x844.png') });

        // Onboarding
        await page.getByRole('link', { name: /Get Started/i }).click();
        await expect(page).toHaveURL(/\/onboarding$/);
        await expect(page.locator('#slide-0')).toBeVisible();
        await page.locator('#btn-next').click();
        await expect(page.locator('#slide-1')).toBeVisible();
        await page.locator('#btn-next').click();
        await expect(page.locator('#slide-2')).toBeVisible();
        await page.locator('[data-slide-dot="0"]').click();
        await expect(page.locator('#slide-0')).toBeVisible();
        await page.locator('[data-slide-dot="2"]').click();
        await page.locator('#btn-next').click();
        await expect(page).toHaveURL(/\/login$/);

        // Login password toggle
        const loginPw = page.locator('#login-password');
        await expect(loginPw).toHaveAttribute('type', 'password');
        await page.locator('[data-toggle-pw="login-password"]').click();
        await expect(loginPw).toHaveAttribute('type', 'text');

        // Register new player
        await page.getByRole('link', { name: 'Register' }).click();
        await expect(page).toHaveURL(/\/register$/);
        const regPw = page.locator('#reg-pw');
        await page.locator('[data-toggle-pw="reg-pw"]').click();
        await expect(regPw).toHaveAttribute('type', 'text');

        const email = `e2e-${Date.now()}@example.com`;
        await page.locator('input[name="name"]').fill('E2E Browser Player');
        await page.locator('input[name="email"]').fill(email);
        await page.locator('input[name="password"]').fill('Password123!');
        await page.locator('input[name="password_confirmation"]').fill('Password123!');
        await page.getByRole('button', { name: /Buat Akun/i }).click();

        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page.getByText('E2E Browser Player')).toBeVisible();
        await assertCleanLayout(page, 'Dashboard 390x844');
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '02-dashboard-390x844.png') });

        // Check smaller mobile 360x800 and desktop 1280x800 viewports
        await page.setViewportSize({ width: 360, height: 800 });
        await assertCleanLayout(page, 'Dashboard 360x800');
        await page.setViewportSize({ width: 1280, height: 800 });
        await assertCleanLayout(page, 'Dashboard 1280x800');

        // Profile + Logout modal
        await page.setViewportSize({ width: 390, height: 844 });
        await page.getByRole('link', { name: 'Profile', exact: true }).click();
        await expect(page).toHaveURL(/\/profile$/);
        await assertCleanLayout(page, 'Profile 390x844');
        await page.locator('#open-logout-modal-btn').click();
        await expect(page.locator('#logout-modal')).toBeVisible();
        await page.locator('#logout-modal button[type="submit"]').click();
        await expect(page).toHaveURL(/\/login$/);

        // Protected route redirects back to login after logout
        await page.goto('/dashboard');
        await expect(page).toHaveURL(/\/login$/);
        expect(errors, 'Console/page errors').toEqual([]);
    });

    test('Scenario 2: Wallet QRIS & VA UI toggle and payment_details rendering (UI simulation)', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const email = `wallet-e2e-${Date.now()}@example.com`;

        await page.goto('/register');
        await page.locator('input[name="name"]').fill('Wallet E2E');
        await page.locator('input[name="email"]').fill(email);
        await page.locator('input[name="password"]').fill('Password123!');
        await page.locator('input[name="password_confirmation"]').fill('Password123!');
        await page.getByRole('button', { name: /Buat Akun/i }).click();
        await expect(page).toHaveURL(/\/dashboard$/);

        await page.goto('/wallet');
        await assertCleanLayout(page, 'Wallet 390x844');

        // Preset amount + VA dropdown toggle
        await page.locator('[data-preset-amount="50000"]').click();
        await expect(page.locator('#topup-amount')).toHaveValue('50000');
        await page.locator('input[name="payment_method"][value="va"]').check({ force: true });
        await expect(page.locator('#va-bank-wrapper')).toBeVisible();
        await page.locator('input[name="payment_method"][value="qris"]').check({ force: true });
        await expect(page.locator('#va-bank-wrapper')).toBeHidden();

        // UI simulation of canonical TopupController payment_details responses to verify stale state isolation
        let callIdx = 0;
        await page.route('**/api/v1/topups', async (route) => {
            if (route.request().method() !== 'POST') return route.continue();
            callIdx += 1;
            if (callIdx === 1) {
                return route.fulfill({
                    status: 201,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        data: {
                            order_id: 'GCH-UI-SIM-QRIS-1',
                            amount: 50000,
                            status: 'PENDING',
                            payment_method: 'qris',
                            payment_details: {
                                qr_string: '000201010212-SIMULATED-QR-STRING',
                                expires_at: '2026-12-13T18:00:00+07:00',
                            },
                        },
                    }),
                });
            }
            return route.fulfill({
                status: 201,
                contentType: 'application/json',
                body: JSON.stringify({
                    data: {
                        order_id: 'GCH-UI-SIM-VA-2',
                        amount: 50000,
                        status: 'PENDING',
                        payment_method: 'va',
                        bank_code: 'bca',
                        payment_details: {
                            bank_code: 'bca',
                            va_number: '80880000999888',
                            expires_at: '2026-12-14T18:00:00+07:00',
                        },
                    },
                }),
            });
        });

        // 1st submit: QRIS fallback qr_string
        await page.locator('#topup-submit-btn').click();
        await expect(page.locator('#pi-qris-string-box')).toBeVisible();
        await expect(page.locator('#pi-qris-string')).toContainText('000201010212-SIMULATED-QR-STRING');
        await expect(page.locator('#pi-va-box')).toBeHidden();

        // 2nd submit: VA must hide previous QRIS and show BCA VA number
        await page.locator('input[name="payment_method"][value="va"]').check({ force: true });
        await page.locator('#topup-submit-btn').click();
        await expect(page.locator('#pi-va-box')).toBeVisible();
        await expect(page.locator('#pi-va-bank')).toContainText('BCA VIRTUAL ACCOUNT');
        await expect(page.locator('#pi-va-number')).toContainText('80880000999888');
        await expect(page.locator('#pi-qris-string-box')).toBeHidden();
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '03-wallet-va-390x844.png') });
    });

    test('Scenario 3 & 4: Scan manual JSON, Pull Confirmation prize mapping, History, and Public Audit', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const email = `scan-e2e-${Date.now()}@example.com`;

        await page.goto('/register');
        await page.locator('input[name="name"]').fill('Scan E2E');
        await page.locator('input[name="email"]').fill(email);
        await page.locator('input[name="password"]').fill('Password123!');
        await page.locator('input[name="password_confirmation"]').fill('Password123!');
        await page.getByRole('button', { name: /Buat Akun/i }).click();

        await page.goto('/scan');
        await assertCleanLayout(page, 'Scan 390x844');
        await page.locator('#qr-json-input').fill(JSON.stringify({
            v: 1,
            machine_id: 'GACHA-001',
            nonce: 'demo-nonce-ui-check',
            config_version: 1,
        }));
        await page.locator('#parse-json-btn').click();
        await expect(page.locator('#scan-machine-id')).toHaveValue('GACHA-001');
        await expect(page.locator('#scan-machine-nonce')).toHaveValue('demo-nonce-ui-check');
        await page.getByRole('button', { name: /Lanjut ke Konfirmasi Pull/i }).click();

        await expect(page).toHaveURL(/\/pull\/confirmation/);
        await assertCleanLayout(page, 'Pull Confirmation 390x844');
        await expect(page.getByText('PRIZE_SSR').first()).toBeVisible();
        await expect(page.getByText('PRIZE_RARE').first()).toBeVisible();

        await page.goto('/history');
        await assertCleanLayout(page, 'History 390x844');

        // Scenario 4: Public Audit without login
        await page.goto('/profile');
        await page.locator('#open-logout-modal-btn').click();
        await page.locator('#logout-modal button[type="submit"]').click();

        await page.goto('/verify');
        await assertCleanLayout(page, 'Verify 390x844');
        await page.locator('#audit-pull-id-input').fill('invalid-id');
        await page.locator('#audit-submit-btn').click();
        await expect(page.locator('#audit-state-invalid')).toBeVisible();

        await page.locator('#audit-pull-id-input').fill('0x' + '0'.repeat(64));
        await page.locator('#audit-submit-btn').click();
        await expect(page.locator('#audit-state-not-found')).toBeVisible();
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '04-verify-not-found-390x844.png') });

        await page.locator('#audit-clear-btn').click();
        await expect(page.locator('#audit-state-empty')).toBeVisible();
    });
});
