import { apiFetch, extractApiError, PULL_ID_REGEX, renderStatusBadgeHtml } from './utils';

const REAL_HASH_REGEX = /^0x[0-9a-fA-F]{64}$/;

export function initAuditPage() {
    const root = document.querySelector('[data-page="audit"]');
    if (!root) return;

    const form = document.getElementById('audit-search-form');
    const input = document.getElementById('audit-pull-id-input');
    const pasteBtn = document.getElementById('audit-paste-btn');
    const clearBtn = document.getElementById('audit-clear-btn');
    const retryBtn = document.getElementById('audit-retry-btn');
    const submitBtn = document.getElementById('audit-submit-btn');

    const states = {
        EMPTY: document.getElementById('audit-state-empty'),
        LOADING: document.getElementById('audit-state-loading'),
        INVALID: document.getElementById('audit-state-invalid'),
        NOT_FOUND: document.getElementById('audit-state-not-found'),
        ERROR: document.getElementById('audit-state-error'),
        FOUND: document.getElementById('audit-state-found'),
    };

    let lastQueriedId = '';

    function showState(name) {
        Object.entries(states).forEach(([key, el]) => {
            el?.classList.toggle('hidden', key !== name);
        });
    }

    function setText(id, value) {
        const el = document.getElementById(id);
        if (el) el.textContent = value !== null && value !== undefined && value !== '' ? String(value) : 'Belum tersedia';
    }

    function renderAudit(data) {
        const draw = data?.draw_record || null;
        const refund = data?.refund || null;
        const drawStatus = String(draw?.draw_status || data?.pull_status || 'PENDING').toUpperCase();
        const isFulfilled = draw && String(draw.draw_status || '').toUpperCase() === 'FULFILLED';

        setText('audit-summary-title', isFulfilled ? 'Catatan Undian Ditemukan' : 'Pull Tercatat · Menunggu On-Chain');
        const badgeWrap = document.getElementById('audit-summary-badge');
        if (badgeWrap) badgeWrap.innerHTML = renderStatusBadgeHtml(drawStatus);

        setText(
            'audit-summary-text',
            isFulfilled
                ? `Pull ID ini terdaftar pada backend dan memiliki catatan hasil undian VRF (Prize ID: ${draw.prize_id || '-'}).`
                : 'Pull ID ini valid dan tercatat di backend, tetapi hasil undian on-chain belum selesai (bukan transaksi hilang).'
        );

        setText('audit-pull-id-display', data?.pull_id || '');
        setText('audit-machine-code', data?.machine_code);
        setText('audit-config-version', data?.config_version !== undefined ? `v${data.config_version}` : null);
        setText('audit-config-hash', data?.config_hash);
        setText('audit-manifest-hash', data?.manifest_hash);
        setText('audit-vrf-request-id', draw?.vrf_request_id);
        setText('audit-random-word', draw?.random_word_hex);
        setText('audit-prize-id', draw?.prize_id);
        setText('audit-req-block', draw?.request_block_number);
        setText('audit-fulfill-block', draw?.fulfillment_block_number);
        setText('audit-req-tx', draw?.request_tx_hash);
        setText('audit-fulfill-tx', draw?.fulfillment_tx_hash);

        const refundBlock = document.getElementById('audit-refund-block');
        if (refundBlock) {
            refundBlock.classList.toggle('hidden', !refund);
            setText('audit-refund-status', refund?.status || '');
            setText('audit-refund-reason', refund?.reason || '');
        }

        const reqBase = document.getElementById('audit-req-basescan');
        if (reqBase) {
            const validReq = REAL_HASH_REGEX.test(draw?.request_tx_hash || '');
            reqBase.classList.toggle('hidden', !validReq);
            if (validReq) reqBase.href = `https://sepolia.basescan.org/tx/${draw.request_tx_hash}`;
        }

        const fulfillBase = document.getElementById('audit-fulfill-basescan');
        if (fulfillBase) {
            const validFulfill = REAL_HASH_REGEX.test(draw?.fulfillment_tx_hash || '');
            fulfillBase.classList.toggle('hidden', !validFulfill);
            if (validFulfill) fulfillBase.href = `https://sepolia.basescan.org/tx/${draw.fulfillment_tx_hash}`;
        }
    }

    async function lookupAudit(pullId) {
        const cleaned = String(pullId || '').trim();
        lastQueriedId = cleaned;

        if (!cleaned) {
            showState('EMPTY');
            return;
        }
        if (!PULL_ID_REGEX.test(cleaned)) {
            showState('INVALID');
            return;
        }

        const url = new URL(window.location.href);
        url.searchParams.set('pullId', cleaned);
        window.history.replaceState({}, '', url.toString());

        showState('LOADING');
        if (submitBtn) submitBtn.disabled = true;
        try {
            const res = await apiFetch(`/api/v1/pulls/${encodeURIComponent(cleaned)}/audit`);
            if (res.status === 404) {
                showState('NOT_FOUND');
                return;
            }
            if (res.status === 422 || res.status === 400) {
                showState('INVALID');
                return;
            }
            if (!res.ok || !res.payload?.data) {
                setText('audit-error-message', extractApiError(res.payload, res.status));
                showState('ERROR');
                return;
            }
            renderAudit(res.payload.data);
            showState('FOUND');
        } catch {
            setText('audit-error-message', 'Tidak dapat menghubungi server backend. Periksa koneksi Anda dan coba lagi.');
            showState('ERROR');
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    }

    form?.addEventListener('submit', (event) => {
        event.preventDefault();
        lookupAudit(input?.value || '');
    });

    pasteBtn?.addEventListener('click', async () => {
        try {
            const text = await navigator.clipboard.readText();
            if (input && text) input.value = text.trim();
        } catch {
            input?.focus();
        }
    });

    clearBtn?.addEventListener('click', () => {
        if (input) input.value = '';
        const url = new URL(window.location.href);
        url.searchParams.delete('pullId');
        window.history.replaceState({}, '', url.toString());
        showState('EMPTY');
    });

    retryBtn?.addEventListener('click', () => lookupAudit(lastQueriedId || input?.value || ''));
}
