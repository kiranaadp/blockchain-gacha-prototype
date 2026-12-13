import { initGlobalInteractions } from './utils';
import { initWalletPage } from './wallet';
import { initScanPage } from './scan';
import { initPullConfirmationPage } from './pull';
import { initDrawResultPage } from './result';
import { initHistoryPage } from './history';
import { initAuditPage } from './audit';
import { initProfilePage } from './profile';

document.addEventListener('DOMContentLoaded', () => {
    initGlobalInteractions();
    initWalletPage();
    initScanPage();
    initPullConfirmationPage();
    initDrawResultPage();
    initHistoryPage();
    initAuditPage();
    initProfilePage();
});
