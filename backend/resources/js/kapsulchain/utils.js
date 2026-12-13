export const PULL_ID_REGEX = /^0x[0-9a-fA-F]{64}$/;
export const BASE_SEPOLIA_CHAIN_ID = 84532;
export const BASE_SEPOLIA_HEX = '0x14a34';

export function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

export function formatIdr(amount) {
    const n = Number(amount || 0);
    return `Rp${Math.trunc(n).toLocaleString('id-ID')}`;
}

export function generateIdempotencyKey(prefix = 'kc') {
    if (window.crypto?.randomUUID) {
        return `${prefix}-${window.crypto.randomUUID()}`;
    }
    const bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
    return `${prefix}-${hex}`;
}

export async function apiFetch(url, options = {}) {
    const headers = {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken(),
        'X-Requested-With': 'XMLHttpRequest',
        ...(options.headers || {}),
    };

    if (options.body && typeof options.body !== 'string') {
        headers['Content-Type'] = 'application/json';
    }

    const response = await fetch(url, {
        credentials: 'same-origin',
        ...options,
        headers,
        body: options.body && typeof options.body !== 'string'
            ? JSON.stringify(options.body)
            : options.body,
    });

    let payload = null;
    try {
        payload = await response.json();
    } catch {
        payload = null;
    }

    return { ok: response.ok, status: response.status, payload };
}

export function extractApiError(payload, status) {
    if (payload?.message) return payload.message;
    if (payload?.error?.message) return payload.error.message;
    if (payload?.errors) {
        const first = Object.values(payload.errors)[0];
        if (Array.isArray(first) && first[0]) return first[0];
    }
    if (status === 401) return 'Sesi login telah berakhir. Silakan login kembali.';
    if (status === 403) return 'Anda tidak memiliki izin untuk mengakses data ini.';
    if (status === 404) return 'Data tidak ditemukan pada backend.';
    if (status === 409) return 'Konflik idempotency atau transaksi sedang diproses.';
    if (status === 422) return 'Data yang dikirim tidak valid.';
    if (status === 503) return 'Layanan backend sedang tidak tersedia.';
    return `Terjadi kesalahan (HTTP ${status || 'network'}).`;
}

export async function copyToClipboard(text) {
    if (!text) return false;
    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(text);
            return true;
        }
    } catch {
        // fallback below
    }
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    let ok = false;
    try {
        ok = document.execCommand('copy');
    } catch {
        ok = false;
    }
    ta.remove();
    return ok;
}

export function badgeClassesForStatus(status) {
    const s = String(status || 'UNKNOWN').toUpperCase();
    if (['FULFILLED', 'DISPENSED', 'COMPLETED', 'SETTLED', 'CONFIRMED', 'ACTIVE', 'ONLINE', 'AVAILABLE', 'RECORDED_ONCHAIN'].includes(s)) {
        return { wrap: 'bg-tertiary-container text-on-tertiary-container', dot: 'bg-tertiary' };
    }
    if (['FAILED', 'CANCELLED', 'EXPIRED', 'NOT_FOUND', 'INVALID', 'ERROR', 'REFUNDED'].includes(s)) {
        return { wrap: 'bg-error-container text-on-error-container', dot: 'bg-error' };
    }
    return { wrap: 'bg-warning-container text-on-warning-container', dot: 'bg-warning' };
}

export function renderStatusBadgeHtml(status, label = null) {
    const text = String(label || status || 'UNKNOWN').toUpperCase();
    const { wrap, dot } = badgeClassesForStatus(status);
    return `<span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full shrink-0 whitespace-nowrap ${wrap}">
        <span class="w-1.5 h-1.5 rounded-full ${dot}" aria-hidden="true"></span>
        <span class="font-label text-[11px] font-semibold tracking-wide">${escapeHtml(text)}</span>
    </span>`;
}

export function escapeHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

export function abbreviatePullId(id) {
    if (!id || id.length < 22) return id || '';
    return `${id.slice(0, 12)}…${id.slice(-8)}`;
}

export async function ensureBaseSepoliaNetwork(provider, targetChainId = BASE_SEPOLIA_CHAIN_ID) {
    const targetHex = `0x${Number(targetChainId).toString(16)}`;
    const currentHex = await provider.request({ method: 'eth_chainId' });
    if (String(currentHex).toLowerCase() === targetHex.toLowerCase()) {
        return;
    }
    try {
        await provider.request({
            method: 'wallet_switchEthereumChain',
            params: [{ chainId: targetHex }],
        });
    } catch (err) {
        if (err?.code === 4902 && Number(targetChainId) === BASE_SEPOLIA_CHAIN_ID) {
            await provider.request({
                method: 'wallet_addEthereumChain',
                params: [{
                    chainId: BASE_SEPOLIA_HEX,
                    chainName: 'Base Sepolia',
                    nativeCurrency: { name: 'ETH', symbol: 'ETH', decimals: 18 },
                    rpcUrls: ['https://sepolia.base.org'],
                    blockExplorerUrls: ['https://sepolia.basescan.org'],
                }],
            });
            return;
        }
        throw err;
    }
}

export function initGlobalInteractions() {
    document.addEventListener('click', async (event) => {
        const copyBtn = event.target.closest('[data-copy-text], [data-copy-target]');
        if (copyBtn) {
            let text = copyBtn.getAttribute('data-copy-text');
            if (!text) {
                const targetId = copyBtn.getAttribute('data-copy-target');
                text = document.getElementById(targetId)?.textContent?.trim() || '';
            }
            if (!text || text === 'Belum tersedia') return;
            const ok = await copyToClipboard(text);
            const labelSpan = copyBtn.querySelector('span:last-child') || copyBtn;
            const original = copyBtn.getAttribute('data-copy-label') || labelSpan.textContent;
            labelSpan.textContent = ok ? 'Tersalin!' : 'Gagal';
            setTimeout(() => { labelSpan.textContent = original; }, 1600);
            return;
        }

        const toggleBtn = event.target.closest('[data-toggle-pull-id]');
        if (toggleBtn) {
            const fullId = toggleBtn.getAttribute('data-full-id') || '';
            const valueEl = document.getElementById('pull-id-value');
            if (!valueEl) return;
            const hidden = toggleBtn.dataset.collapsed === '1';
            if (hidden) {
                valueEl.textContent = fullId;
                toggleBtn.textContent = 'Hide Full ID';
                toggleBtn.dataset.collapsed = '0';
            } else {
                valueEl.textContent = abbreviatePullId(fullId);
                toggleBtn.textContent = 'Show Full ID';
                toggleBtn.dataset.collapsed = '1';
            }
            return;
        }

        const closeModalBtn = event.target.closest('[data-close-modal]');
        if (closeModalBtn) {
            closeModalBtn.closest('dialog')?.close();
        }
    });

    // Password visibility toggles (login/register)
    document.querySelectorAll('[data-toggle-password], [data-toggle-pw]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const targetId = btn.getAttribute('data-toggle-password') || btn.getAttribute('data-toggle-pw');
            const input = document.getElementById(targetId);
            if (!input) return;
            const isPw = input.type === 'password';
            input.type = isPw ? 'text' : 'password';
            const icon = btn.querySelector('.material-symbols-outlined');
            if (icon) icon.textContent = isPw ? 'visibility_off' : 'visibility';
        });
    });

    // Onboarding slide navigation
    const onboardingRoot = document.querySelector('[data-page="onboarding"]');
    if (onboardingRoot) {
        const slides = [0, 1, 2].map((i) => document.getElementById(`slide-${i}`)).filter(Boolean);
        const dots = Array.from(onboardingRoot.querySelectorAll('[data-slide-dot]'));
        const nextBtn = document.getElementById('btn-next');
        const nextLabel = document.getElementById('btn-next-label');
        const loginUrl = onboardingRoot.dataset.loginUrl || '/login';
        let currentIndex = 0;

        const showSlide = (idx) => {
            currentIndex = Math.max(0, Math.min(slides.length - 1, idx));
            slides.forEach((el, i) => {
                el.hidden = i !== currentIndex;
            });
            dots.forEach((dot, i) => {
                dot.className = i === currentIndex
                    ? 'h-2 w-7 rounded-full bg-primary transition-all'
                    : 'h-2 w-2 rounded-full bg-outline-variant transition-all';
            });
            if (nextLabel) {
                nextLabel.textContent = currentIndex === slides.length - 1 ? 'Mulai Login' : 'Next';
            }
        };

        dots.forEach((dot) => {
            dot.addEventListener('click', () => {
                const idx = parseInt(dot.getAttribute('data-slide-dot') || '0', 10);
                showSlide(idx);
            });
        });

        nextBtn?.addEventListener('click', () => {
            if (currentIndex < slides.length - 1) {
                showSlide(currentIndex + 1);
            } else {
                window.location.href = loginUrl;
            }
        });
    }
}
