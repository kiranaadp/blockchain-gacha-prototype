import { apiFetch, ensureBaseSepoliaNetwork, extractApiError, generateIdempotencyKey } from './utils';

export function initPullConfirmationPage() {
    const root = document.querySelector('[data-page="pull-confirmation"]');
    if (!root) return;

    const initiateBtn = document.getElementById('initiate-pull-btn');
    const retryConfirmBtn = document.getElementById('retry-confirm-btn');
    const progressBox = document.getElementById('pull-progress');
    const progressTitle = document.getElementById('pull-progress-title');
    const progressDesc = document.getElementById('pull-progress-desc');
    const errorBox = document.getElementById('pull-error');
    const partialBox = document.getElementById('pull-partial-state');
    const partialPullId = document.getElementById('partial-pull-id');
    const partialReceiptLink = document.getElementById('partial-receipt-link');

    const machineId = root.dataset.machineId || '';
    const machineNonce = root.dataset.machineNonce || '';
    const configVersion = parseInt(root.dataset.configVersion || '1', 10);
    const chainId = parseInt(root.dataset.chainId || '84532', 10);
    const linkedSigner = (root.dataset.signerAddress || '').toLowerCase();

    // Reuse one idempotency key per pull attempt so network retries never create duplicates.
    let attemptIdempotencyKey = generateIdempotencyKey('pull');
    let preparedData = null;

    function setProgress(title, desc) {
        if (!progressBox) return;
        progressBox.classList.remove('hidden');
        if (progressTitle) progressTitle.textContent = title;
        if (progressDesc) progressDesc.textContent = desc;
    }

    function hideProgress() {
        progressBox?.classList.add('hidden');
    }

    function showError(msg) {
        if (!errorBox) return;
        errorBox.textContent = msg;
        errorBox.classList.remove('hidden');
    }

    function clearError() {
        errorBox?.classList.add('hidden');
    }

    function showPartialState(pullId) {
        if (!partialBox) return;
        partialBox.classList.remove('hidden');
        if (partialPullId) partialPullId.textContent = pullId;
        if (partialReceiptLink) partialReceiptLink.href = `/pulls/${encodeURIComponent(pullId)}/receipt`;
    }

    async function signAndConfirm(data) {
        if (!window.ethereum) {
            throw new Error('Wallet EVM (seperti MetaMask) tidak terdeteksi di browser ini untuk menandatangani EIP-712 PullAuthorization.');
        }

        setProgress('Menghubungkan Wallet...', 'Konfirmasi koneksi akun signer di MetaMask.');
        const accounts = await window.ethereum.request({ method: 'eth_requestAccounts' });
        const activeAccount = String(accounts?.[0] || '').toLowerCase();
        if (!activeAccount) {
            throw new Error('Tidak ada akun EVM yang dipilih.');
        }
        if (linkedSigner && activeAccount !== linkedSigner) {
            throw new Error(`Akun MetaMask aktif (${activeAccount.slice(0, 10)}...) berbeda dengan signer terhubung (${linkedSigner.slice(0, 10)}...). Ganti akun di MetaMask.`);
        }

        await ensureBaseSepoliaNetwork(window.ethereum, chainId);

        setProgress('Menunggu Tanda Tangan EIP-712...', 'Silakan tanda tangani PullAuthorization pada MetaMask Anda.');
        const signature = await window.ethereum.request({
            method: 'eth_signTypedData_v4',
            params: [activeAccount, JSON.stringify(data.typed_data)],
        });

        setProgress('Mengirim Konfirmasi...', 'Memverifikasi tanda tangan EIP-712 pada backend Laravel.');
        const confirmRes = await apiFetch(`/api/v1/pulls/${encodeURIComponent(data.pull_id)}/confirm`, {
            method: 'POST',
            body: { player_signature: signature },
        });

        if (!confirmRes.ok) {
            throw new Error(extractApiError(confirmRes.payload, confirmRes.status));
        }

        window.location.href = `/pulls/${encodeURIComponent(data.pull_id)}/receipt`;
    }

    async function runPullFlow() {
        clearError();
        if (initiateBtn) initiateBtn.disabled = true;

        try {
            if (!preparedData) {
                setProgress('Menyiapkan Pull...', 'Meminta Pull ID resmi dari backend Laravel.');
                const prepareRes = await apiFetch('/api/v1/pulls/prepare', {
                    method: 'POST',
                    headers: { 'Idempotency-Key': attemptIdempotencyKey },
                    body: {
                        machine_id: machineId,
                        machine_nonce: machineNonce,
                        config_version: configVersion,
                        ...(linkedSigner ? { player_address: linkedSigner } : {}),
                    },
                });

                if (!prepareRes.ok || !prepareRes.payload?.data?.pull_id) {
                    throw new Error(extractApiError(prepareRes.payload, prepareRes.status));
                }

                preparedData = prepareRes.payload.data;
            }

            await signAndConfirm(preparedData);
        } catch (err) {
            hideProgress();
            const message = err?.code === 4001
                ? 'Permintaan tanda tangan EIP-712 dibatalkan di MetaMask. Pull belum dikonfirmasi (status tetap PREPARED).'
                : (err?.message || 'Gagal menyiapkan atau mengonfirmasi pull.');
            showError(message);
            if (preparedData?.pull_id) {
                showPartialState(preparedData.pull_id);
            }
            if (initiateBtn) initiateBtn.disabled = false;
        }
    }

    initiateBtn?.addEventListener('click', runPullFlow);
    retryConfirmBtn?.addEventListener('click', async () => {
        if (!preparedData) return;
        clearError();
        retryConfirmBtn.disabled = true;
        try {
            await signAndConfirm(preparedData);
        } catch (err) {
            hideProgress();
            showError(err?.code === 4001
                ? 'Tanda tangan EIP-712 dibatalkan di MetaMask.'
                : (err?.message || 'Gagal mengonfirmasi tanda tangan.'));
        } finally {
            retryConfirmBtn.disabled = false;
        }
    });
}
