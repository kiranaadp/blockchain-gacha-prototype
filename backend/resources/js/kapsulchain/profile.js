import { apiFetch, ensureBaseSepoliaNetwork, extractApiError } from './utils';

export function initProfilePage() {
    const root = document.querySelector('[data-page="profile"]');
    if (!root) return;

    const chainId = parseInt(root.dataset.chainId || '84532', 10);
    const linkBtn = document.getElementById('link-signer-btn');
    const errBox = document.getElementById('signer-error');
    const okBox = document.getElementById('signer-success');
    const openLogoutBtn = document.getElementById('open-logout-modal-btn');
    const logoutModal = document.getElementById('logout-modal');

    function showError(msg) {
        okBox?.classList.add('hidden');
        if (!errBox) return;
        errBox.textContent = msg;
        errBox.classList.remove('hidden');
    }

    function showSuccess(msg) {
        errBox?.classList.add('hidden');
        if (!okBox) return;
        okBox.textContent = msg;
        okBox.classList.remove('hidden');
    }

    linkBtn?.addEventListener('click', async () => {
        errBox?.classList.add('hidden');
        okBox?.classList.add('hidden');

        if (!window.ethereum) {
            showError('Provider EVM (seperti MetaMask) tidak ditemukan di browser ini. Pasang MetaMask atau gunakan browser Web3 untuk menautkan signer.');
            return;
        }

        linkBtn.disabled = true;
        try {
            const accounts = await window.ethereum.request({ method: 'eth_requestAccounts' });
            const address = String(accounts?.[0] || '').trim();
            if (!address) {
                throw new Error('Tidak ada alamat wallet EVM yang dipilih.');
            }

            await ensureBaseSepoliaNetwork(window.ethereum, chainId);

            const challengeUrl = `/api/v1/me/signers/challenge?chain_id=${encodeURIComponent(chainId)}&signer_address=${encodeURIComponent(address)}`;
            const challengeRes = await apiFetch(challengeUrl);
            if (!challengeRes.ok || !challengeRes.payload?.data?.message) {
                throw new Error(extractApiError(challengeRes.payload, challengeRes.status));
            }

            const message = challengeRes.payload.data.message;
            const signature = await window.ethereum.request({
                method: 'personal_sign',
                params: [message, address],
            });

            const linkRes = await apiFetch('/api/v1/me/signers', {
                method: 'POST',
                body: {
                    chain_id: chainId,
                    signer_address: address,
                    message,
                    signature,
                },
            });

            if (!linkRes.ok) {
                throw new Error(extractApiError(linkRes.payload, linkRes.status));
            }

            showSuccess('Signer EVM berhasil diverifikasi dan terhubung ke akun Anda. Memuat ulang...');
            setTimeout(() => window.location.reload(), 900);
        } catch (err) {
            showError(err?.code === 4001
                ? 'Permintaan tanda tangan kepemilikan signer dibatalkan di MetaMask.'
                : (err?.message || 'Gagal menautkan signer EVM.'));
        } finally {
            linkBtn.disabled = false;
        }
    });

    openLogoutBtn?.addEventListener('click', () => logoutModal?.showModal());
    logoutModal?.addEventListener('click', (event) => {
        if (event.target === logoutModal) logoutModal.close();
    });
}
