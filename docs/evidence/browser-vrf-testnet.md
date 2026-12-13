# Evidence: Browser-to-Blockchain Live VRF Experiment (Phase 3.3.2)

## 1. Ringkasan Status
- **Base Sepolia Contract & RPC Verification**: **PASS**
- **Browser-to-Blockchain End-to-End Live VRF**: **COMPLETED — DOCUMENTED EVIDENCE** (Chromium + injected EIP-1193 secp256k1 test wallet, bukan interaksi GUI MetaMask → Laravel MySQL → `ViemBlockchainRelayer` → Base Sepolia `GachaAuditDraw` → Chainlink VRF v2.5 → Public Audit)
- **Physical ESP32 Dispense (`DISPENSED`) & Usability Testing**: **NOT TESTED** (`dispense_job.status = PREPARED`, `wallet.reserved_balance = 10000`)

## 2. Kondisi Infrastruktur yang Terverifikasi
- **Network / Chain ID**: Base Sepolia (`84532` / `0x14a34`)
- **RPC URL**: `https://sepolia.base.org`
- **Contract Address (`GachaAuditDraw`)**: `0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281`
- **Timelock Controller**: `0xba4Fe032A919a96da00868f9d3e5c0789d34e759`
- **Active Config Version**: `1` (`config_hash: 0xf3d365b833a29a26289b98e22723722b4d8c3e65524ff7542d59bf`)
- **Relayer / Backend Signer Address**: `0x34029B4540fc2b4Ad7cD908e2c5dd899e3922fAE` (`DRAW_RELAYER_ROLE = true`, `BACKEND_SIGNER_ROLE = true`)
- **Chainlink VRF v2.5 Subscription ID**: `104711352466769628793423681065378748054178615112608103902429450390189079324235` (`vrfConsumerIncluded = true`, `4.998795822931566321 LINK`)

## 3. Bukti Eksekusi Browser-to-VRF Live (13 Desember 2026)
1. **Player & Signer Linking (`/register`, `/profile`)**:
   - Pemain terdaftar di MySQL dan menautkan signer `0xf39Fd6e51aad88F6F4ce6aB8827279cffFb92266` melalui EIP-191 `personal_sign` (`GET /api/v1/me/signers/challenge` → `POST /api/v1/me/signers`).
   - Saldo awal `Rp10.000` disuntikkan sebagai *test fixture* pada wallet pemain untuk pengujian VRF ini (sedangkan settlement Midtrans live dibuktikan terpisah pada Phase 3.3.1).
2. **Machine Session & QR Scan (`/scan`, `/pull/confirmation`)**:
   - `MachineSession` valid diterbitkan untuk `GACHA-001` (`machine_nonce: 0xf1aa00c133708dd3bf1f273468fe427a8c7e2b34b5204c0dcd950745f4002a30`).
   - Payload QR dipindai via `/scan`, dilanjutkan ke `/pull/confirmation`, lalu pemain menandatangani EIP-712 typed data (`POST /api/v1/pulls/prepare` → `POST /api/v1/pulls/{pull_id}/confirm`).
   - **Pull ID**: `0x61826b91999746345e5058d50e6f4828f5f32a92409c90fca07a08fa900c0ef0`
   - **Wallet Reservation**: `available_balance: 0`, `reserved_balance: 10000` (`Pull.status = DRAW_COMPLETED`).
3. **Relayer & Chainlink VRF v2.5 Fulfillment (`outbox:process-chain`, `chain:sync-draws`)**:
   - **Request Tx Hash**: `0x2a2ad50353427f55431791f4250e1234d49b01295d6ddbfc984c9712244f3d89` (Base Sepolia block `71215992`, `gas_used = 337674`)
   - **VRF Request ID**: `113438118490252265108422715468827538188783276597324848735363252602894217401330`
   - **Fulfillment Tx Hash**: `0x2987d67c6528912a9b14881454be8c226c78fe0954bdcdd2972d9e8a924ad68b` (Base Sepolia block `71216013`)
   - **Random Word (hex)**: `0x43e4a33374cfd01ea6e6788b1d2d910f2c77bbe8756f32c1181fbec238a17a35`
   - **Prize ID**: `0x9a8bfde2c7e3b3ba38c642f362cf7c08467e722902f42e727db5d263b3a4382d`
   - **Draw Status (MySQL & On-Chain)**: `FULFILLED` (on-chain `getDraw(pullId).status = 2`).
4. **Public Audit Verification (`/verify?pullId=...` & `GET /api/v1/pulls/{pull_id}/audit`)**:
   - Halaman publik `/verify` (setelah logout) dan endpoint `/api/v1/pulls/0x61826b91999746345e5058d50e6f4828f5f32a92409c90fca07a08fa900c0ef0/audit` (`HTTP 200`) menampilkan `pull_id`, `request_tx_hash`, `fulfillment_tx_hash`, `vrf_request_id`, `random_word_hex`, dan `prize_id` yang identik 100% dengan pembacaan langsung `getDraw(pullId)` pada Base Sepolia via `viem`.

## 4. Pemisahan Status & Batasan
- **Browser Wallet**: Penandatanganan dilakukan melalui Chromium dengan *injected EIP-1193 provider* (`window.ethereum`) berbasis kunci uji secp256k1 (`0xf39Fd6e51aad88F6F4ce6aB8827279cffFb92266`), bukan interaksi manual ekstensi MetaMask GUI.
- **Pemisahan dari Pembayaran Midtrans**: Saldo `Rp10.000` pada eksperimen ini disuntikkan sebagai *test fixture* dan bukan berasal dari transaksi BCA VA `GCH-20261213-PNDOPLD4`. Eksperimen Midtrans BCA VA dan VRF ini merupakan dua eksperimen terpisah (belum dibuktikan sebagai satu alur *payment-to-draw* terintegrasi).
- **Physical Hardware**: Keberhasilan undian VRF (`FULFILLED`) hanya membuktikan pengacakan dan konfigurasi hadiah on-chain; pengeluaran kapsul fisik (`DISPENSED`) pada ESP32 + sensor IR tetap berstatus `NOT TESTED`.
