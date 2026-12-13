import { apiFetch, extractApiError, formatIdr, generateIdempotencyKey } from './utils';

export function initWalletPage() {
    const root = document.querySelector('[data-page="wallet"]');
    if (!root) return;

    const form = document.getElementById('topup-form');
    const amountInput = document.getElementById('topup-amount');
    const vaWrapper = document.getElementById('va-bank-wrapper');
    const bankSelect = document.getElementById('topup-bank');
    const errorBox = document.getElementById('topup-error');
    const submitBtn = document.getElementById('topup-submit-btn');

    const panel = document.getElementById('payment-instruction-panel');
    const piOrderId = document.getElementById('pi-order-id');
    const piStatusBadge = document.getElementById('pi-status-badge');
    const piAmount = document.getElementById('pi-amount');
    const piQrisBox = document.getElementById('pi-qris-box');
    const piQrisImg = document.getElementById('pi-qris-img');
    const piVaBox = document.getElementById('pi-va-box');
    const piVaBank = document.getElementById('pi-va-bank');
    const piVaNumber = document.getElementById('pi-va-number');
    const piCopyVaBtn = document.getElementById('pi-copy-va-btn');
    const piExpires = document.getElementById('pi-expires');
    const piStatusNote = document.getElementById('pi-status-note');
    const piCheckBtn = document.getElementById('pi-check-status-btn');

    const availableEl = document.getElementById('wallet-available-balance');
    const reservedEl = document.getElementById('wallet-reserved-balance');

    let activeOrderId = null;
    let activeIdempotencyKey = null;
    let lastAttemptSignature = null;

    function showError(msg) {
        if (!errorBox) return;
        errorBox.textContent = msg;
        errorBox.classList.remove('hidden');
    }

    function clearError() {
        if (!errorBox) return;
        errorBox.classList.add('hidden');
        errorBox.textContent = '';
    }

    root.querySelectorAll('[data-preset-amount]').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (amountInput) amountInput.value = btn.getAttribute('data-preset-amount');
            root.querySelectorAll('.preset-amount-btn').forEach((b) => {
                b.classList.remove('border-secondary', 'bg-secondary-container/40');
            });
            btn.classList.add('border-secondary', 'bg-secondary-container/40');
        });
    });

    form?.querySelectorAll('input[name="payment_method"]').forEach((radio) => {
        radio.addEventListener('change', () => {
            const isVa = radio.value === 'va' && radio.checked;
            vaWrapper?.classList.toggle('hidden', !isVa);
        });
    });

    function renderInstruction(data) {
        if (!panel || !data) return;
        activeOrderId = data.order_id;
        panel.classList.remove('hidden');

        if (piOrderId) piOrderId.textContent = data.order_id || '-';
        if (piAmount) piAmount.textContent = formatIdr(data.amount);
        const status = String(data.status || 'PENDING').toUpperCase();
        if (piStatusBadge) {
            piStatusBadge.textContent = status;
            piStatusBadge.className = status === 'SETTLED' || status === 'COMPLETED' || status === 'CONFIRMED'
                ? 'inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-tertiary-container text-on-tertiary-container font-label text-[11px] font-semibold'
                : (['EXPIRED', 'FAILED', 'CANCELLED'].includes(status)
                    ? 'inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-error-container text-on-error-container font-label text-[11px] font-semibold'
                    : 'inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-warning-container text-on-warning-container font-label text-[11px] font-semibold');
        }

        const qrisUrl = data.qr_code_url || data.qris_url || data.instructions?.qr_code_url || null;
        const vaNumber = data.va_number || data.instructions?.va_number || null;
        const vaBank = data.bank_code || data.instructions?.bank || 'VIRTUAL ACCOUNT';

        if (qrisUrl) {
            piQrisBox?.classList.remove('hidden');
            if (piQrisImg) piQrisImg.src = qrisUrl;
        } else {
            piQrisBox?.classList.add('hidden');
        }

        if (vaNumber) {
            piVaBox?.classList.remove('hidden');
            if (piVaBank) piVaBank.textContent = `${String(vaBank).toUpperCase()} VIRTUAL ACCOUNT`;
            if (piVaNumber) piVaNumber.textContent = vaNumber;
            piCopyVaBtn?.setAttribute('data-copy-text', vaNumber);
        } else {
            piVaBox?.classList.add('hidden');
        }

        if (piExpires) {
            piExpires.textContent = data.expires_at ? new Date(data.expires_at).toLocaleString('id-ID') : '-';
        }

        if (piStatusNote) {
            if (['SETTLED', 'COMPLETED', 'CONFIRMED'].includes(status)) {
                piStatusNote.textContent = 'Pembayaran telah terverifikasi settlement oleh backend. Saldo wallet sudah diperbarui.';
            } else if (['EXPIRED', 'FAILED', 'CANCELLED'].includes(status)) {
                piStatusNote.textContent = `Order berstatus ${status}. Silakan buat instruksi pembayaran baru.`;
            } else {
                piStatusNote.textContent = 'Menunggu konfirmasi settlement dari Midtrans melalui webhook/verifikasi backend. Saldo belum berubah.';
            }
        }
    }

    async function refreshWallet() {
        const res = await apiFetch('/api/v1/wallet');
        if (res.ok && res.payload?.data) {
            const w = res.payload.data;
            if (availableEl) availableEl.textContent = formatIdr(w.available_balance);
            if (reservedEl) reservedEl.textContent = formatIdr(w.reserved_balance);
        }
    }

    async function checkOrderStatus(orderId) {
        if (!orderId) return;
        if (piCheckBtn) piCheckBtn.disabled = true;
        try {
            const res = await apiFetch(`/api/v1/topups/${encodeURIComponent(orderId)}`);
            if (!res.ok) {
                showError(extractApiError(res.payload, res.status));
                return;
            }
            clearError();
            renderInstruction(res.payload?.data);
            await refreshWallet();
            panel?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        } finally {
            if (piCheckBtn) piCheckBtn.disabled = false;
        }
    }

    form?.addEventListener('submit', async (event) => {
        event.preventDefault();
        clearError();

        const amount = parseInt(amountInput?.value || '0', 10);
        const method = form.querySelector('input[name="payment_method"]:checked')?.value || 'qris';
        const bankCode = method === 'va' ? (bankSelect?.value || 'bca') : undefined;

        if (!Number.isInteger(amount) || amount < 1000) {
            showError('Nominal top-up minimal Rp1.000 (bilangan bulat IDR).');
            return;
        }

        const attemptSig = `${amount}|${method}|${bankCode || ''}`;
        if (attemptSig !== lastAttemptSignature || !activeIdempotencyKey) {
            lastAttemptSignature = attemptSig;
            activeIdempotencyKey = generateIdempotencyKey('topup');
        }

        if (submitBtn) submitBtn.disabled = true;
        try {
            const body = { amount, payment_method: method };
            if (bankCode) body.bank_code = bankCode;

            const res = await apiFetch('/api/v1/topups', {
                method: 'POST',
                headers: { 'Idempotency-Key': activeIdempotencyKey },
                body,
            });

            if (!res.ok) {
                showError(extractApiError(res.payload, res.status));
                return;
            }

            // Completed creation: reset idempotency key for any future distinct top-up
            activeIdempotencyKey = null;
            lastAttemptSignature = null;
            renderInstruction(res.payload?.data);
            panel?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        } catch {
            showError('Gagal menghubungi server. Coba lagi dengan tombol yang sama agar idempotency key tetap terjaga.');
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    });

    piCheckBtn?.addEventListener('click', () => checkOrderStatus(activeOrderId));

    root.querySelectorAll('[data-inspect-order]').forEach((btn) => {
        btn.addEventListener('click', () => checkOrderStatus(btn.getAttribute('data-inspect-order')));
    });
}
