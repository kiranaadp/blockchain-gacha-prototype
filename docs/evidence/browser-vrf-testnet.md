# Evidence: Browser-to-Blockchain Live VRF Experiment (Phase 3.3)

## 1. Ringkasan Status
- **Base Sepolia Contract & RPC Verification**: **PASS**
- **Browser-to-Blockchain End-to-End Live VRF**: **BLOCKED**
- **Playwright Browser E2E + Test Wallet (`viem`) & Hardhat VRF Simulation**: **PASS** (automated test environment, bukan transaksi testnet dari browser nyata)

## 2. Kondisi Infrastruktur yang Terverifikasi
- **Network / Chain ID**: Base Sepolia (`84532` / `0x14a34`)
- **RPC URL**: `https://sepolia.base.org`
- **Contract Address (`GachaAuditDraw`)**: `0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281` (bytecode aktif `code_len = 31204`)
- **Timelock Controller**: `0xba4Fe032A919a96da00868f9d3e5c0789d34e759`
- **Chainlink VRF v2.5 Subscription ID**: `104711352466769628793423681065378748054178615112608103902429450390189079324235`

## 3. Hambatan (`BLOCKED`) & Langkah Lanjutan
1. Pada `backend/.env`, `BACKEND_SIGNER_KEY` dan `RELAYER_PRIVATE_KEY` belum terkonfigurasi (`<SET=False>`), sehingga `POST /api/v1/pulls/{pull_id}/confirm` dan worker `php artisan outbox:process-chain` tidak dapat mengirim transaksi `requestDraw()` ke Base Sepolia.
2. Tidak tersedia sesi browser nyata dengan ekstensi MetaMask aktif yang terhubung ke akun testnet Base Sepolia untuk menyetujui tanda tangan EIP-712 secara interaktif.
3. **Langkah konkret untuk membuka blokir**:
   - Isi `BACKEND_SIGNER_KEY` dan `RELAYER_PRIVATE_KEY` (khusus wallet testnet ber-ETH Base Sepolia) di `backend/.env` tanpa melakukan commit.
   - Jalankan worker `php artisan outbox:process-chain` dan `php artisan chain:sync-draws` secara paralel dengan `php artisan serve`.
   - Login di browser dengan MetaMask Base Sepolia, tautkan signer di `/profile`, buat sesi `GACHA-001`, konfirmasi EIP-712, lalu catat `request_tx_hash`, `vrf_request_id`, `fulfillment_tx_hash`, `random_word_hex`, dan `prize_id` yang tampil di `/verify`.

## 4. Pemisahan Status Fisik
- Keberhasilan undian VRF (`FULFILLED`) hanya membuktikan pengacakan dan konfigurasi hadiah on-chain; pengeluaran kapsul fisik (`DISPENSED`) pada ESP32 + sensor IR tetap berstatus `NOT TESTED`.
