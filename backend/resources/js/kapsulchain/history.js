export function initHistoryPage() {
    const root = document.querySelector('[data-page="history"]');
    if (!root) return;

    const searchInput = document.getElementById('history-search');
    const filterButtons = root.querySelectorAll('[data-history-filter]');
    const rows = Array.from(root.querySelectorAll('.history-row'));
    const emptyFilter = document.getElementById('history-empty-filter');

    const modal = document.getElementById('pull-detail-modal');
    const modalMachine = document.getElementById('modal-machine');
    const modalPullId = document.getElementById('modal-pull-id');
    const modalCopyBtn = document.getElementById('modal-copy-btn');
    const modalStatus = document.getElementById('modal-status');
    const modalAmount = document.getElementById('modal-amount');
    const modalDate = document.getElementById('modal-date');
    const modalReceipt = document.getElementById('modal-receipt-link');
    const modalResult = document.getElementById('modal-result-link');
    const modalVerify = document.getElementById('modal-verify-link');

    let activeFilter = 'ALL';

    function applyFilter() {
        const query = (searchInput?.value || '').trim().toLowerCase();
        let visible = 0;

        rows.forEach((row) => {
            const type = row.dataset.type || '';
            const statusGroup = row.dataset.statusGroup || '';
            const searchBlob = row.dataset.search || '';

            const matchesFilter = activeFilter === 'ALL'
                || activeFilter === type
                || activeFilter === statusGroup;
            const matchesSearch = !query || searchBlob.includes(query);

            const show = matchesFilter && matchesSearch;
            row.classList.toggle('hidden', !show);
            if (show) visible += 1;
        });

        if (emptyFilter) {
            emptyFilter.classList.toggle('hidden', rows.length === 0 || visible > 0);
        }
    }

    filterButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            activeFilter = btn.getAttribute('data-history-filter') || 'ALL';
            filterButtons.forEach((b) => {
                const isActive = b === btn;
                b.className = isActive
                    ? 'history-filter-chip shrink-0 px-3 py-1.5 rounded-full font-label text-xs font-semibold border transition-colors bg-primary text-on-primary border-primary'
                    : 'history-filter-chip shrink-0 px-3 py-1.5 rounded-full font-label text-xs font-semibold border transition-colors bg-surface-container-lowest text-on-surface-variant border-outline-variant hover:border-secondary';
            });
            applyFilter();
        });
    });

    searchInput?.addEventListener('input', applyFilter);

    root.querySelectorAll('[data-open-pull-modal]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const pullId = btn.dataset.pullId || '';
            if (modalMachine) modalMachine.textContent = btn.dataset.machine || '-';
            if (modalPullId) modalPullId.textContent = pullId;
            if (modalCopyBtn) modalCopyBtn.setAttribute('data-copy-text', pullId);
            if (modalStatus) modalStatus.textContent = btn.dataset.pullStatus || '-';
            if (modalAmount) modalAmount.textContent = btn.dataset.amount || '-';
            if (modalDate) modalDate.textContent = btn.dataset.date || '-';
            if (modalReceipt) modalReceipt.href = btn.dataset.receiptUrl || '#';
            if (modalResult) modalResult.href = btn.dataset.resultUrl || '#';
            if (modalVerify) modalVerify.href = btn.dataset.verifyUrl || '#';
            modal?.showModal();
        });
    });

    modal?.addEventListener('click', (event) => {
        if (event.target === modal) modal.close();
    });
}
