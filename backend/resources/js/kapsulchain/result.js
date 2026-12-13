import { apiFetch, formatIdr, renderStatusBadgeHtml } from './utils';

const PRIZE_ARTWORKS = {
    PRIZE_SSR: '/images/kapsulchain/capsule-mascot.png',
    PRIZE_RARE: '/images/kapsulchain/prize-mint-neko.png',
    PRIZE_COMMON: '/images/kapsulchain/prize-origami-kitsune.png',
};

const MAX_POLLS = 20;
const POLL_INTERVAL_MS = 4000;

export function initDrawResultPage() {
    const root = document.querySelector('[data-page="draw-result"]');
    if (!root) return;

    const pullId = root.dataset.pullId;
    if (!pullId) return;

    const refreshBtn = document.getElementById('result-refresh-btn');
    const drawBadgeWrap = document.getElementById('result-draw-badge');
    const dispenseBadgeWrap = document.getElementById('result-dispense-badge');
    const prizeImg = document.getElementById('result-prize-img');
    const headlineLabel = document.getElementById('result-headline-label');
    const prizeTitle = document.getElementById('result-prize-title');
    const prizeNote = document.getElementById('result-prize-note');
    const refundCard = document.getElementById('result-refund-card');
    const refundStatus = document.getElementById('result-refund-status');
    const refundReason = document.getElementById('result-refund-reason');
    const refundAmount = document.getElementById('result-refund-amount');
    const pollStatusEl = document.getElementById('result-poll-status');

    let pollCount = 0;
    let pollTimer = null;

    function stopPolling(message) {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
        if (pollStatusEl && message) pollStatusEl.textContent = message;
    }

    function applyData(data) {
        if (!data) return false;
        const drawStatus = String(data.draw?.draw_status || data.status || 'UNKNOWN').toUpperCase();
        // NEVER infer DISPENSED from FULFILLED or missing data
        const dispenseStatus = String(data.dispense?.status || 'NOT_STARTED').toUpperCase();
        const prizeId = data.draw?.prize_id || null;
        const isFulfilled = drawStatus === 'FULFILLED' && Boolean(prizeId);

        if (drawBadgeWrap) drawBadgeWrap.innerHTML = renderStatusBadgeHtml(drawStatus);
        if (dispenseBadgeWrap) dispenseBadgeWrap.innerHTML = renderStatusBadgeHtml(dispenseStatus);

        if (isFulfilled) {
            if (prizeImg) {
                prizeImg.src = PRIZE_ARTWORKS[String(prizeId).toUpperCase()] || PRIZE_ARTWORKS.PRIZE_COMMON;
                prizeImg.classList.remove('opacity-60', 'grayscale');
            }
            if (headlineLabel) {
                headlineLabel.textContent = 'Undian VRF Selesai';
                headlineLabel.className = 'font-label text-xs font-semibold uppercase tracking-wide text-tertiary';
            }
            if (prizeTitle) prizeTitle.textContent = `Hadiah: ${prizeId}`;
            if (prizeNote) prizeNote.textContent = 'Hasil ditentukan oleh Chainlink VRF dan dicatat terpisah dari status pengeluaran kapsul fisik.';
        }

        if (data.refund && refundCard) {
            refundCard.classList.remove('hidden');
            if (refundStatus) refundStatus.textContent = data.refund.status || 'REFUNDED';
            if (refundReason) refundReason.textContent = data.refund.reason_code || data.refund.reason || '';
            if (refundAmount) refundAmount.textContent = formatIdr(data.refund.amount ?? data.refund.amount_idr ?? data.price_idr ?? 0);
        }

        const stillPending = ['PREPARED', 'RESERVED', 'PENDING', 'VRF_PENDING'].includes(drawStatus)
            || ['PREPARED', 'ACTUATING', 'COMMAND_SENT', 'WAITING'].includes(dispenseStatus);
        return stillPending;
    }

    async function fetchStatus() {
        const res = await apiFetch(`/api/v1/pulls/${encodeURIComponent(pullId)}`);
        if (!res.ok) {
            if (pollStatusEl) pollStatusEl.textContent = 'Gagal memperbarui status. Gunakan tombol refresh untuk mencoba lagi.';
            return true;
        }
        return applyData(res.payload?.data);
    }

    refreshBtn?.addEventListener('click', async () => {
        refreshBtn.disabled = true;
        try {
            const stillPending = await fetchStatus();
            if (!stillPending) stopPolling('Status terbaru berhasil dimuat dari backend Laravel.');
        } finally {
            refreshBtn.disabled = false;
        }
    });

    if (root.dataset.pollActive === '1') {
        pollTimer = setInterval(async () => {
            pollCount += 1;
            const stillPending = await fetchStatus();
            if (!stillPending) {
                stopPolling('Status final telah diterima dari backend Laravel.');
                return;
            }
            if (pollCount >= MAX_POLLS) {
                stopPolling('Batas polling otomatis tercapai (20×). Ketuk ikon refresh untuk memeriksa kembali.');
            } else if (pollStatusEl) {
                pollStatusEl.textContent = `Memperbarui otomatis (${pollCount}/${MAX_POLLS})...`;
            }
        }, POLL_INTERVAL_MS);
    }
}
