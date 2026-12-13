import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import fs from 'node:fs';
import path from 'node:path';

const requireFromContracts = createRequire(path.resolve(process.cwd(), '..', 'contracts', 'package.json'));
const { privateKeyToAccount } = requireFromContracts('viem/accounts');

// Deterministic test-only Hardhat fixture wallet (NEVER used in production)
const TEST_PLAYER_KEY = '0x59c6995e998f97a5a0044966f0945389dc9e86dae88c7a8412f4603b6b78690d';
const testAccount = privateKeyToAccount(TEST_PLAYER_KEY);
const DEVICE_SECRET = 'dev-device-secret-gacha-001';

const SCREENSHOT_DIR = path.join(process.cwd(), 'tests', 'e2e', 'screenshots');
fs.mkdirSync(SCREENSHOT_DIR, { recursive: true });

function attachErrorListeners(page) {
    const errors = [];
    const expectedHttpFailures = [];
    const expectedConsoleResourceCounts = new Map();

    const consumeExpectedFailure = (method, url, status) => {
        const idx = expectedHttpFailures.findIndex(
            (entry) => (!entry.method || entry.method === method)
                && url.includes(entry.urlPattern)
                && entry.status === status
                && !entry.consumed,
        );
        if (idx !== -1) {
            expectedHttpFailures[idx].consumed = true;
            expectedConsoleResourceCounts.set(
                status,
                (expectedConsoleResourceCounts.get(status) || 0) + 1,
            );
            return true;
        }
        return false;
    };

    page.on('pageerror', (err) => errors.push(`pageerror: ${err.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        const text = msg.text();
        // Browser emits "Failed to load resource: the server responded with a status of <CODE>"
        // after page.on('response') has already verified the exact (method, urlPattern, status) match.
        const match = text.match(/^Failed to load resource: the server responded with a status of (\d{3})\b/);
        if (match) {
            const status = Number(match[1]);
            const remaining = expectedConsoleResourceCounts.get(status) || 0;
            if (remaining > 0) {
                expectedConsoleResourceCounts.set(status, remaining - 1);
                return;
            }
        }
        errors.push(`console.error: ${text}`);
    });
    page.on('requestfailed', (req) => {
        const reason = req.failure()?.errorText || 'unknown';
        if (!reason.includes('ERR_ABORTED')) {
            errors.push(`requestfailed: ${req.method()} ${req.url()} (${reason})`);
        }
    });
    page.on('response', (res) => {
        const status = res.status();
        if (status >= 500) {
            errors.push(`http_${status}: ${res.request().method()} ${res.url()}`);
            return;
        }
        if (status >= 400 && !consumeExpectedFailure(res.request().method(), res.url(), status)) {
            errors.push(`unexpected_http_${status}: ${res.request().method()} ${res.url()}`);
        }
    });

    return {
        errors,
        expectHttpFailure(method, urlPattern, status) {
            expectedHttpFailures.push({ method, urlPattern, status, consumed: false });
        },
        assertNoUnexpectedErrors() {
            const unconsumed = expectedHttpFailures.filter((e) => !e.consumed);
            expect(unconsumed, 'Expected negative HTTP failures were not observed').toEqual([]);
            expectedConsoleResourceCounts.clear();
            expect(errors, 'Unexpected browser/network errors').toEqual([]);
        },
    };
}

async function assertCleanLayout(page, label) {
    await page.waitForLoadState('load');
    await page.evaluate(async () => {
        const imgs = Array.from(document.images).filter((img) => {
            const style = window.getComputedStyle(img);
            return style.display !== 'none' && style.visibility !== 'hidden' && img.offsetParent !== null && Boolean(img.getAttribute('src'));
        });
        await Promise.all(imgs.map((img) => {
            if (img.complete) return Promise.resolve();
            return new Promise((resolve) => {
                img.addEventListener('load', resolve, { once: true });
                img.addEventListener('error', resolve, { once: true });
                setTimeout(resolve, 5000);
            });
        }));
    });

    const metrics = await page.evaluate(() => {
        const doc = document.documentElement;
        const body = document.body;
        const innerWidth = window.innerWidth;

        const brokenImages = Array.from(document.images)
            .filter((img) => {
                const style = window.getComputedStyle(img);
                const visible = style.display !== 'none' && style.visibility !== 'hidden' && img.offsetParent !== null;
                return visible && Boolean(img.getAttribute('src')) && (!img.complete || img.naturalWidth === 0 || img.naturalHeight === 0);
            })
            .map((img) => ({ src: img.getAttribute('src'), naturalWidth: img.naturalWidth, naturalHeight: img.naturalHeight }));

        const overflowing = [];
        for (const el of document.querySelectorAll('body *')) {
            const rect = el.getBoundingClientRect();
            if (rect.width > 0 && rect.right > innerWidth + 1) {
                overflowing.push(`${el.tagName.toLowerCase()}#${el.id || ''}.${String(el.className || '').slice(0, 40)}`);
                if (overflowing.length >= 5) break;
            }
        }

        return {
            docScrollWidth: doc.scrollWidth,
            bodyScrollWidth: body.scrollWidth,
            innerWidth,
            brokenImages,
            overflowing,
        };
    });

    expect(metrics.docScrollWidth, `${label} documentElement horizontal overflow (${metrics.overflowing.join(', ')})`).toBeLessThanOrEqual(metrics.innerWidth);
    expect(metrics.bodyScrollWidth, `${label} body horizontal overflow (${metrics.overflowing.join(', ')})`).toBeLessThanOrEqual(metrics.innerWidth);
    expect(metrics.brokenImages, `${label} broken visible images`).toEqual([]);
}

function seedPlayerBalance(email, amountIdr) {
    const dbPath = path.join(process.cwd(), 'database', 'playwright.sqlite');
    const phpCode = `
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
        $u = App\\Models\\User::where('email', $argv[1])->firstOrFail();
        App\\Models\\Wallet::where('user_id', $u->id)->update(['available_balance' => (int) $argv[2]]);
    `;
    execFileSync('php', ['-r', phpCode, email, String(amountIdr)], {
        cwd: process.cwd(),
        env: { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: dbPath },
        stdio: 'inherit',
    });
}

function queryPlayerDbState(email, pullId = null) {
    const dbPath = path.join(process.cwd(), 'database', 'playwright.sqlite');
    const phpCode = `
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
        $u = App\\Models\\User::where('email', $argv[1])->firstOrFail();
        $w = App\\Models\\Wallet::where('user_id', $u->id)->firstOrFail();
        $pullIds = App\\Models\\Pull::where('user_id', $u->id)->pluck('pull_id')->all();
        $targetPullId = $argv[2] ?? '';
        $targetPull = $targetPullId !== '' ? App\\Models\\Pull::where('pull_id', $targetPullId)->first() : null;
        $reserveCount = $targetPullId !== ''
            ? App\\Models\\WalletLedger::where('wallet_id', $w->id)->where('entry_type', 'PULL_RESERVE')->where('reference_id', $targetPullId)->count()
            : App\\Models\\WalletLedger::where('wallet_id', $w->id)->where('entry_type', 'PULL_RESERVE')->count();
        $outboxCount = $targetPullId !== ''
            ? App\\Models\\OutboxMessage::where('event_type', 'SUBMIT_DRAW_ONCHAIN')->where('aggregate_id', $targetPullId)->count()
            : (count($pullIds) > 0 ? App\\Models\\OutboxMessage::where('event_type', 'SUBMIT_DRAW_ONCHAIN')->whereIn('aggregate_id', $pullIds)->count() : 0);
        echo json_encode([
            'available_balance' => (int) $w->available_balance,
            'reserved_balance' => (int) $w->reserved_balance,
            'pulls_count' => count($pullIds),
            'target_pull_status' => $targetPull?->status,
            'reserve_ledger_count' => $reserveCount,
            'outbox_draw_count' => $outboxCount,
        ]);
    `;
    const out = execFileSync('php', ['-r', phpCode, email, pullId || ''], {
        cwd: process.cwd(),
        env: { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: dbPath },
        encoding: 'utf8',
    });
    return JSON.parse(out.trim());
}

function expireMachineSessionByNonce(nonce) {
    const dbPath = path.join(process.cwd(), 'database', 'playwright.sqlite');
    const phpCode = `
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
        $nonceHash = hash('sha256', strtolower($argv[1]));
        $session = App\\Models\\MachineSession::where('nonce_hash', $nonceHash)->firstOrFail();
        // Fixture-only expiry setup: keep status = ISSUED so PullController::prepare() exercises expires_at->isPast()
        $session->forceFill(['expires_at' => now()->subMinutes(5)])->save();
        $fresh = $session->fresh();
        echo json_encode([
            'id' => $fresh->id,
            'machine_id' => $fresh->machine_id,
            'nonce_hash' => $fresh->nonce_hash,
            'status' => $fresh->status,
            'expires_at' => $fresh->expires_at->toIso8601String(),
            'is_past' => $fresh->expires_at->isPast(),
        ]);
    `;
    const out = execFileSync('php', ['-r', phpCode, nonce], {
        cwd: process.cwd(),
        env: { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: dbPath },
        encoding: 'utf8',
    });
    return JSON.parse(out.trim());
}

function getMachineSessionStatus(nonce) {
    const dbPath = path.join(process.cwd(), 'database', 'playwright.sqlite');
    const phpCode = `
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
        $nonceHash = hash('sha256', strtolower($argv[1]));
        $session = App\\Models\\MachineSession::where('nonce_hash', $nonceHash)->firstOrFail();
        echo $session->status;
    `;
    return execFileSync('php', ['-r', phpCode, nonce], {
        cwd: process.cwd(),
        env: { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: dbPath },
        encoding: 'utf8',
    }).trim();
}

async function installTestEthereumProvider(page, { privateKey = TEST_PLAYER_KEY, rejectSign = false } = {}) {
    const account = privateKeyToAccount(privateKey);

    await page.exposeFunction('__e2eSignPersonal', async (message) => {
        if (rejectSign) throw Object.assign(new Error('User rejected'), { code: 4001 });
        return account.signMessage({ message });
    });

    await page.exposeFunction('__e2eSignTypedData', async (typedDataJson) => {
        if (rejectSign) throw Object.assign(new Error('User rejected'), { code: 4001 });
        const td = JSON.parse(typedDataJson);
        return account.signTypedData({
            domain: td.domain,
            types: { PullAuthorization: td.types.PullAuthorization },
            primaryType: td.primaryType,
            message: td.message,
        });
    });

    await page.addInitScript(({ address }) => {
        let currentChain = '0x14a34';
        window.ethereum = {
            isMetaMask: true,
            async request({ method, params }) {
                if (method === 'eth_requestAccounts' || method === 'eth_accounts') return [address];
                if (method === 'eth_chainId') return currentChain;
                if (method === 'wallet_switchEthereumChain') {
                    currentChain = params?.[0]?.chainId || '0x14a34';
                    return null;
                }
                if (method === 'personal_sign') {
                    return window.__e2eSignPersonal(params[0]);
                }
                if (method === 'eth_signTypedData_v4') {
                    return window.__e2eSignTypedData(params[1]);
                }
                throw new Error(`Unsupported test RPC method: ${method}`);
            },
        };
    }, { address: account.address });
}

test.describe('KapsulChain Player Application Browser E2E', () => {
    test('Scenario 1: Splash, Onboarding, Auth, Dashboard & Profile across viewports (with screenshots)', async ({ page }) => {
        const monitor = attachErrorListeners(page);

        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/');
        await expect(page.getByRole('heading', { name: 'KapsulChain' })).toBeVisible();
        await assertCleanLayout(page, 'Splash 390x844');
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '01-splash.png') });

        // Onboarding
        await page.getByRole('link', { name: /Get Started/i }).click();
        await expect(page).toHaveURL(/\/onboarding$/);
        await assertCleanLayout(page, 'Onboarding 390x844');
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '02-onboarding.png') });
        await page.locator('#btn-next').click();
        await expect(page.locator('#slide-1')).toBeVisible();
        await page.locator('#btn-next').click();
        await expect(page.locator('#slide-2')).toBeVisible();
        await page.locator('[data-slide-dot="0"]').click();
        await expect(page.locator('#slide-0')).toBeVisible();
        await page.locator('[data-slide-dot="2"]').click();
        await page.locator('#btn-next').click();
        await expect(page).toHaveURL(/\/login$/);

        // Login
        await assertCleanLayout(page, 'Login 390x844');
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '03-login.png') });
        const loginPw = page.locator('#login-password');
        await page.locator('[data-toggle-pw="login-password"]').click();
        await expect(loginPw).toHaveAttribute('type', 'text');

        // Register
        await page.getByRole('link', { name: 'Register' }).click();
        await expect(page).toHaveURL(/\/register$/);
        await assertCleanLayout(page, 'Register 390x844');
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '04-register.png') });

        const email = `e2e-${Date.now()}@example.com`;
        await page.locator('input[name="name"]').fill('E2E Browser Player');
        await page.locator('input[name="email"]').fill(email);
        await page.locator('input[name="password"]').fill('Password123!');
        await page.locator('input[name="password_confirmation"]').fill('Password123!');
        await page.getByRole('button', { name: /Buat Akun/i }).click();

        await expect(page).toHaveURL(/\/dashboard$/);
        await assertCleanLayout(page, 'Dashboard 390x844');
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '05-dashboard.png') });

        // Check 360x800 & 1280x800 viewports
        await page.setViewportSize({ width: 360, height: 800 });
        await assertCleanLayout(page, 'Dashboard 360x800');
        await page.setViewportSize({ width: 1280, height: 800 });
        await assertCleanLayout(page, 'Dashboard 1280x800');

        // Profile & Logout
        await page.setViewportSize({ width: 390, height: 844 });
        await page.getByRole('link', { name: 'Profile', exact: true }).click();
        await expect(page).toHaveURL(/\/profile$/);
        await assertCleanLayout(page, 'Profile 390x844');
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '13-profile.png') });

        await page.locator('#open-logout-modal-btn').click();
        await expect(page.locator('#logout-modal')).toBeVisible();
        await page.locator('#logout-modal button[type="submit"]').click();
        await expect(page).toHaveURL(/\/login$/);

        await page.goto('/dashboard');
        await expect(page).toHaveURL(/\/login$/);
        monitor.assertNoUnexpectedErrors();
    });

    test('Scenario 2: Wallet QRIS & VA UI toggle and payment_details rendering (UI simulation)', async ({ page }) => {
        const monitor = attachErrorListeners(page);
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

        await page.locator('[data-preset-amount="50000"]').click();
        await expect(page.locator('#topup-amount')).toHaveValue('50000');
        await page.locator('input[name="payment_method"][value="va"]').check({ force: true });
        await expect(page.locator('#va-bank-wrapper')).toBeVisible();
        await page.locator('input[name="payment_method"][value="qris"]').check({ force: true });

        // Explicit UI simulation (not live Midtrans settlement)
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

        await page.locator('#topup-submit-btn').click();
        await expect(page.locator('#pi-qris-string-box')).toBeVisible();
        await expect(page.locator('#pi-va-box')).toBeHidden();

        await page.locator('input[name="payment_method"][value="va"]').check({ force: true });
        await page.locator('#topup-submit-btn').click();
        await expect(page.locator('#pi-va-box')).toBeVisible();
        await expect(page.locator('#pi-va-number')).toContainText('80880000999888');
        await expect(page.locator('#pi-qris-string-box')).toBeHidden();
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '06-wallet.png') });
        monitor.assertNoUnexpectedErrors();
    });

    test('Scenario 3 & 4: Full Browser Pull Flow (Signer link -> Scan -> EIP-712 Confirm -> Receipt -> Result -> History -> Audit)', async ({ page, request }) => {
        const monitor = attachErrorListeners(page);
        await page.setViewportSize({ width: 390, height: 844 });
        await installTestEthereumProvider(page);

        const email = `pull-e2e-${Date.now()}@example.com`;
        await page.goto('/register');
        await page.locator('input[name="name"]').fill('Pull E2E Player');
        await page.locator('input[name="email"]').fill(email);
        await page.locator('input[name="password"]').fill('Password123!');
        await page.locator('input[name="password_confirmation"]').fill('Password123!');
        await page.getByRole('button', { name: /Buat Akun/i }).click();
        await expect(page).toHaveURL(/\/dashboard$/);

        seedPlayerBalance(email, 50000);

        // Link signer via test MetaMask provider (real personal_sign)
        await page.goto('/profile');
        await Promise.all([
            page.waitForNavigation({ waitUntil: 'load', timeout: 15_000 }),
            page.locator('#link-signer-btn').click(),
        ]);
        await expect(page.locator('#linked-signer-address')).toBeVisible({ timeout: 10_000 });
        await page.waitForURL(/\/profile$/);
        await expect(page.locator('#linked-signer-address')).toContainText(testAccount.address.toLowerCase());

        // Create real device session
        const sessionRes = await request.post('http://127.0.0.1:8011/api/v1/device/v1/machines/GACHA-001/sessions', {
            headers: { 'X-Device-Auth': DEVICE_SECRET },
        });
        expect(sessionRes.status()).toBe(201);
        const sessionJson = await sessionRes.json();

        // Scan machine QR
        await page.goto('/scan');
        await assertCleanLayout(page, 'Scan 390x844');
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '07-scan.png') });
        const qrText = typeof sessionJson.qr_payload === 'string'
            ? sessionJson.qr_payload
            : JSON.stringify(sessionJson.qr_payload);
        await page.locator('#qr-json-input').fill(qrText);
        await page.locator('#parse-json-btn').click();
        await page.getByRole('button', { name: /Lanjut ke Konfirmasi Pull/i }).click();

        // Pull Confirmation + real EIP-712 signing
        await expect(page).toHaveURL(/\/pull\/confirmation/);
        await assertCleanLayout(page, 'Pull Confirmation 390x844');
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '08-pull-confirmation.png') });
        await page.locator('#initiate-pull-btn').click();

        // Redirects to Receipt with exact backend 66-char Pull ID
        await page.waitForURL(/\/pulls\/0x[0-9a-f]{64}\/receipt$/);
        const pullId = page.url().match(/0x[0-9a-f]{64}/)[0];
        await assertCleanLayout(page, 'Receipt 390x844');
        await expect(page.locator('#pull-id-value')).toHaveText(pullId);
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '09-receipt.png') });

        // Draw Result (separated draw & dispense statuses)
        await page.getByRole('link', { name: /Lihat Hasil Undian/i }).click();
        await expect(page).toHaveURL(new RegExp(`/pulls/${pullId}/result$`));
        await assertCleanLayout(page, 'Draw Result 390x844');
        await expect(page.locator('#result-draw-badge')).toContainText('RESERVED');
        await expect(page.locator('#result-dispense-badge')).toContainText('NOT_STARTED');
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '10-draw-result.png') });

        // History shows same Pull ID
        await page.goto('/history');
        await assertCleanLayout(page, 'History 390x844');
        await page.locator(`[data-pull-id="${pullId}"]`).click();
        await expect(page.locator('#pull-detail-modal')).toBeVisible();
        await expect(page.locator('#modal-pull-id')).toHaveText(pullId);
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '11-history.png') });

        // Public Verify / Audit without login
        await page.goto('/profile');
        await page.locator('#open-logout-modal-btn').click();
        await page.locator('#logout-modal button[type="submit"]').click();
        await expect(page).toHaveURL(/\/login$/);

        await page.goto(`/verify?pullId=${pullId}`);
        await assertCleanLayout(page, 'Verify 390x844');
        await expect(page.locator('#audit-state-found')).toBeVisible();
        await expect(page.locator('#audit-pull-id-display')).toHaveText(pullId);
        await page.screenshot({ path: path.join(SCREENSHOT_DIR, '12-verify.png') });

        monitor.assertNoUnexpectedErrors();
    });

    test('Scenario 5 (Negative): Malformed, unregistered, expired, and used nonces + cancelled EIP-712 signature', async ({ page, request }) => {
        const monitor = attachErrorListeners(page);
        await page.setViewportSize({ width: 390, height: 844 });
        // Distinct Hardhat test-only account #3 so signer does not collide with Scenario 3
        await installTestEthereumProvider(page, {
            privateKey: '0x7c852118294e51e653712a81e05800f419141751be58f605c371e15141b007a6',
            rejectSign: false,
        });

        const email = `neg-e2e-${Date.now()}@example.com`;
        await page.goto('/register');
        await page.locator('input[name="name"]').fill('Neg E2E Player');
        await page.locator('input[name="email"]').fill(email);
        await page.locator('input[name="password"]').fill('Password123!');
        await page.locator('input[name="password_confirmation"]').fill('Password123!');
        await page.getByRole('button', { name: /Buat Akun/i }).click();
        await expect(page).toHaveURL(/\/dashboard$/);
        seedPlayerBalance(email, 50000);

        await page.goto('/profile');
        await Promise.all([
            page.waitForNavigation({ waitUntil: 'load', timeout: 15_000 }),
            page.locator('#link-signer-btn').click(),
        ]);
        await expect(page.locator('#linked-signer-address')).toBeVisible({ timeout: 10_000 });

        // 1. Malformed machine nonce -> 422 validation error, zero DB side effects
        const beforeInvalid = queryPlayerDbState(email);
        expect(beforeInvalid.available_balance).toBe(50000);
        expect(beforeInvalid.reserved_balance).toBe(0);

        await page.goto('/pull/confirmation?machine_id=GACHA-001&machine_nonce=invalid-nonce-999&config_version=1');
        monitor.expectHttpFailure('POST', '/api/v1/pulls/prepare', 422);
        const [malformedRes] = await Promise.all([
            page.waitForResponse((res) => res.url().includes('/api/v1/pulls/prepare') && res.request().method() === 'POST'),
            page.locator('#initiate-pull-btn').click(),
        ]);
        expect(malformedRes.status()).toBe(422);
        await expect(page.locator('#pull-error')).toBeVisible({ timeout: 15_000 });
        await expect(page).toHaveURL(/\/pull\/confirmation/);

        const afterMalformed = queryPlayerDbState(email);
        expect(afterMalformed.pulls_count).toBe(0);
        expect(afterMalformed.available_balance).toBe(50000);
        expect(afterMalformed.reserved_balance).toBe(0);
        expect(afterMalformed.reserve_ledger_count).toBe(0);
        expect(afterMalformed.outbox_draw_count).toBe(0);

        // 2. Valid-format (0x + 64 hex) but unregistered machine nonce -> 409 NONCE_USED_OR_EXPIRED, zero DB side effects
        const unregisteredNonce = '0x' + 'f'.repeat(64);
        await page.goto(`/pull/confirmation?machine_id=GACHA-001&machine_nonce=${unregisteredNonce}&config_version=1`);
        monitor.expectHttpFailure('POST', '/api/v1/pulls/prepare', 409);
        const [unregisteredRes] = await Promise.all([
            page.waitForResponse((res) => res.url().includes('/api/v1/pulls/prepare') && res.request().method() === 'POST'),
            page.locator('#initiate-pull-btn').click(),
        ]);
        expect(unregisteredRes.status()).toBe(409);
        const unregisteredBody = await unregisteredRes.json();
        expect(unregisteredBody.error?.code).toBe('NONCE_USED_OR_EXPIRED');
        await expect(page.locator('#pull-error')).toBeVisible({ timeout: 15_000 });

        const afterUnregistered = queryPlayerDbState(email);
        expect(afterUnregistered.pulls_count).toBe(0);
        expect(afterUnregistered.available_balance).toBe(50000);
        expect(afterUnregistered.reserved_balance).toBe(0);
        expect(afterUnregistered.reserve_ledger_count).toBe(0);
        expect(afterUnregistered.outbox_draw_count).toBe(0);

        // 3. Expired machine nonce (valid issued session with expires_at in past, status remains ISSUED) -> 409 NONCE_USED_OR_EXPIRED
        const expiredSessionRes = await request.post('http://127.0.0.1:8011/api/v1/device/v1/machines/GACHA-001/sessions', {
            headers: { 'X-Device-Auth': DEVICE_SECRET },
        });
        expect(expiredSessionRes.status()).toBe(201);
        const expiredNonce = (await expiredSessionRes.json()).nonce;
        const expiredFixture = expireMachineSessionByNonce(expiredNonce);
        expect(expiredFixture.status).toBe('ISSUED');
        expect(expiredFixture.is_past).toBe(true);

        await page.goto(`/pull/confirmation?machine_id=GACHA-001&machine_nonce=${encodeURIComponent(expiredNonce)}&config_version=1`);
        monitor.expectHttpFailure('POST', '/api/v1/pulls/prepare', 409);
        const [expiredRes] = await Promise.all([
            page.waitForResponse((res) => res.url().includes('/api/v1/pulls/prepare') && res.request().method() === 'POST'),
            page.locator('#initiate-pull-btn').click(),
        ]);
        expect(expiredRes.status()).toBe(409);
        const expiredBody = await expiredRes.json();
        expect(expiredBody.error?.code).toBe('NONCE_USED_OR_EXPIRED');
        await expect(page.locator('#pull-error')).toBeVisible({ timeout: 15_000 });
        expect(getMachineSessionStatus(expiredNonce)).toBe('ISSUED');

        const afterExpired = queryPlayerDbState(email);
        expect(afterExpired.pulls_count).toBe(0);
        expect(afterExpired.available_balance).toBe(50000);
        expect(afterExpired.reserved_balance).toBe(0);
        expect(afterExpired.reserve_ledger_count).toBe(0);
        expect(afterExpired.outbox_draw_count).toBe(0);

        // 4. User cancels EIP-712 signature -> Pull stays PREPARED, zero balance reservation, zero outbox draw event
        const sessionRes = await request.post('http://127.0.0.1:8011/api/v1/device/v1/machines/GACHA-001/sessions', {
            headers: { 'X-Device-Auth': DEVICE_SECRET },
        });
        const nonce = (await sessionRes.json()).nonce;

        await page.goto(`/pull/confirmation?machine_id=GACHA-001&machine_nonce=${encodeURIComponent(nonce)}&config_version=1`);
        await page.evaluate(() => {
            const orig = window.ethereum.request;
            window.ethereum.request = async (args) => {
                if (args.method === 'eth_signTypedData_v4') {
                    const err = new Error('User denied message signature');
                    err.code = 4001;
                    throw err;
                }
                return orig(args);
            };
        });
        await page.locator('#initiate-pull-btn').click();
        await expect(page.locator('#pull-partial-state')).toBeVisible({ timeout: 15_000 });
        await expect(page.locator('#partial-pull-id')).toHaveText(/^0x[0-9a-f]{64}$/);
        const cancelledPullId = (await page.locator('#partial-pull-id').textContent())?.trim();

        const afterCancel = queryPlayerDbState(email, cancelledPullId);
        expect(afterCancel.pulls_count).toBe(1);
        expect(afterCancel.target_pull_status).toBe('PREPARED');
        expect(afterCancel.available_balance).toBe(50000);
        expect(afterCancel.reserved_balance).toBe(0);
        expect(afterCancel.reserve_ledger_count).toBe(0);
        expect(afterCancel.outbox_draw_count).toBe(0);

        // 5. Reusing the already-CLAIMED nonce with a fresh Idempotency-Key -> 409 NONCE_USED_OR_EXPIRED, no 2nd pull
        await page.goto(`/pull/confirmation?machine_id=GACHA-001&machine_nonce=${encodeURIComponent(nonce)}&config_version=1`);
        monitor.expectHttpFailure('POST', '/api/v1/pulls/prepare', 409);
        const [usedNonceRes] = await Promise.all([
            page.waitForResponse((res) => res.url().includes('/api/v1/pulls/prepare') && res.request().method() === 'POST'),
            page.locator('#initiate-pull-btn').click(),
        ]);
        expect(usedNonceRes.status()).toBe(409);
        const usedNonceBody = await usedNonceRes.json();
        expect(usedNonceBody.error?.code).toBe('NONCE_USED_OR_EXPIRED');
        await expect(page.locator('#pull-error')).toBeVisible({ timeout: 15_000 });

        const afterUsedNonce = queryPlayerDbState(email);
        expect(afterUsedNonce.pulls_count).toBe(1);
        expect(afterUsedNonce.available_balance).toBe(50000);
        expect(afterUsedNonce.reserved_balance).toBe(0);
        expect(afterUsedNonce.reserve_ledger_count).toBe(0);
        expect(afterUsedNonce.outbox_draw_count).toBe(0);

        monitor.assertNoUnexpectedErrors();
    });
});
