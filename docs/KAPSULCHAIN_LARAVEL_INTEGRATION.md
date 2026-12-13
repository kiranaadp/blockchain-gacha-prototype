# KapsulChain Player Application — Laravel 13 Integration Guide

Dokumen ini menjelaskan integrasi prototipe antarmuka mobile **KapsulChain** (12 layar referensi Stitch) ke dalam aplikasi **Laravel 13** di direktori `backend/`.

---

## 1. Tujuan Penelitian & Threat Model (Threat T5)

Implementasi ini berfokus pada pembuktian alur **Threat T5** (pencegahan operator menyembunyikan atau memanipulasi catatan undian):

1. Pemain melakukan gacha pull melalui aplikasi web mobile Laravel (`390 × 844 px`).
2. Backend Laravel menghasilkan **Pull ID unik 66 karakter** (`0x` + 64 hex) melalui `POST /api/v1/pulls/prepare`.
3. Aplikasi menampilkan Pull ID penuh asli dari `data.pull_id` (tidak pernah dibuat di frontend).
4. Pemain dapat menyalin Pull ID penuh dan menemukannya kembali di **Riwayat Transaksi (`/history`)**.
5. Pemain atau pihak ketiga dapat memverifikasi Pull ID tersebut pada **Verify Your Draw (`/verify`)** yang memanggil `GET /api/v1/pulls/{pull_id}/audit`.
6. Halaman audit menampilkan data asli backend/blockchain, serta membedakan kondisi *valid & menunggu on-chain*, *selesai (fulfilled)*, *format tidak valid*, *tidak ditemukan*, *gagal koneksi*, dan *refund*.

---

## 2. Daftar Halaman & Named Routes Laravel

Didefinisikan pada `backend/routes/web.php`:

| Route | Nama Route | Auth | Layar / Fungsi |
| :--- | :--- | :--- | :--- |
| `GET /` | `player.splash` | Publik | Splash Screen |
| `GET /onboarding` | `player.onboarding` | Publik | Onboarding |
| `GET /login` | `player.login` | Guest | Login Pemain |
| `POST /login` | `player.login.submit` | Guest | Proses Login Session Web |
| `GET /register` | `player.register` | Guest | Registrasi Pemain |
| `POST /register` | `player.register.submit` | Guest | Proses Registrasi + Wallet IDR |
| `POST /logout` | `player.logout` | Auth | Logout & Invalidate Session |
| `GET /verify` | `player.verify` | Publik | Verify Your Draw / Public Audit |
| `GET /dashboard` | `player.dashboard` | Auth | Player Dashboard |
| `GET /wallet` | `player.wallet` | Auth | Wallet & Top-Up (Midtrans Sandbox) |
| `GET /scan` | `player.scan` | Auth | Scan Gacha Machine (QR / Manual) |
| `GET /pull/confirmation` | `player.pull.confirmation` | Auth | Pull Confirmation & EIP-712 Signing |
| `GET /pulls/{pull_id}/receipt` | `player.pulls.receipt` | Auth (Owner) | Pull ID Receipt (Full 66 chars) |
| `GET /pulls/{pull_id}/result` | `player.pulls.result` | Auth (Owner) | Draw Result & Separate Dispense Status |
| `GET /history` | `player.history` | Auth | Riwayat Transaksi (Pull / Top-Up / Refund) |
| `GET /profile` | `player.profile` | Auth | Profile, Linked Signer & Settings |

---

## 3. Struktur Blade Views & Komponen

```text
backend/resources/views/
├── layouts/
│   └── player.blade.php
├── components/
│   ├── bottom-navigation.blade.php
│   ├── pull-id-card.blade.php
│   ├── status-badge.blade.php
│   ├── transaction-item.blade.php
│   └── wallet-card.blade.php
└── player/
    ├── splash.blade.php
    ├── onboarding.blade.php
    ├── login.blade.php
    ├── register.blade.php
    ├── dashboard.blade.php
    ├── wallet.blade.php
    ├── scan.blade.php
    ├── pull-confirmation.blade.php
    ├── receipt.blade.php
    ├── draw-result.blade.php
    ├── history.blade.php
    ├── audit.blade.php
    └── profile.blade.php
```

Controller baru:
- `backend/app/Http/Controllers/Web/PlayerAuthController.php`
- `backend/app/Http/Controllers/Web/PlayerController.php`

---

## 4. Organisasi Aset Frontend (Vite & Tailwind v4)

- **Gambar lokal**: diekstrak dari base64 / diunduh dari referensi Stitch ke `backend/public/images/kapsulchain/`:
  - `capsule-mascot.png`
  - `machine-daruma.png`
  - `prize-mint-neko.png`
  - `prize-origami-kitsune.png`
- **CSS Theme**: `backend/resources/css/kapsulchain.css` (token warna warm ivory `#FDF9F1`, midnight navy `#141B2D`, vermilion `#C12202` / `#F04424`, tertiary `#006C49`, tipografi `Wix Madefor Display`, `Instrument Sans`, `Source Code Pro`).
- **Modular JS**: `backend/resources/js/kapsulchain/`:
  - `app.js` — entry point
  - `utils.js` — `apiFetch` (CSRF + same-origin credentials), clipboard copy, toggle Pull ID, network switcher Base Sepolia
  - `wallet.js` — Top-up QRIS/VA Midtrans Sandbox dengan `Idempotency-Key` & cek status
  - `scan.js` — Kamera `BarcodeDetector` + fallback input manual JSON/nonce
  - `pull.js` — `POST /api/v1/pulls/prepare` → MetaMask `eth_signTypedData_v4` → `POST /api/v1/pulls/{pull_id}/confirm`
  - `result.js` — Polling terbatas (maks 20×, interval 4 detik) dengan pemisahan status VRF vs dispense fisik
  - `history.js` — Pencarian, filter chip, modal detail Pull ID penuh
  - `audit.js` — Pencarian audit publik dengan 6 state UI & link BaseScan khusus hash valid
  - `profile.js` — Penautan signer EVM (`personal_sign`) & modal konfirmasi logout
- **Vite Config**: `backend/vite.config.js` telah ditambahkan input `resources/css/kapsulchain.css` dan `resources/js/kapsulchain/app.js`.

---

## 5. Arsitektur Autentikasi

- Menggunakan **Laravel Web Session (`web` guard)** dengan cookie `HttpOnly` dan proteksi **CSRF**.
- `backend/bootstrap/app.php` mengaktifkan `$middleware->statefulApi();` agar request `fetch('/api/v1/...')` dari browser yang sama otomatis terautentikasi oleh Sanctum melalui session cookie tanpa menyimpan bearer token di `localStorage` atau `sessionStorage`.
- Private key dan seed phrase pengguna **tidak pernah** diminta atau disimpan oleh aplikasi.

---

## 6. Pemetaan Integrasi API

### API Lama yang Digunakan Kembali (Tidak Diubah Kontraknya)
- `GET /api/v1/me`
- `GET /api/v1/me/signers/challenge`
- `POST /api/v1/me/signers`
- `GET /api/v1/configs/active`
- `GET /api/v1/wallet`
- `POST /api/v1/topups`
- `GET /api/v1/topups/{order_id}`
- `POST /api/v1/pulls/prepare`
- `POST /api/v1/pulls/{pull_id}/confirm`
- `GET /api/v1/pulls/{pull_id}`
- `GET /api/v1/pulls/{pull_id}/audit` (ditambah field non-breaking: `pull_status`, `machine_code`, `created_at`)

### API Tambahan Minimal (Aditif)
| Endpoint | Auth | Alasan |
| :--- | :--- | :--- |
| `GET /api/v1/machines` | Publik | Menampilkan metadata aman mesin aktif (`machine_code`, `name`, `status`, `last_seen_at`) tanpa secret perangkat |
| `GET /api/v1/topups` | Auth | Daftar paginated order top-up milik user login |
| `GET /api/v1/pulls` | Auth | Daftar paginated pull milik user login untuk riwayat transaksi |

Tidak ada perubahan skema database (migrasi lama tetap utuh).

---

## 7. Alur Pull ID & Konfirmasi EIP-712

1. Pemain memindai QR sesi mesin (atau memasukkan `machine_id`, `machine_nonce`, `config_version` dari sesi perangkat valid).
2. Halaman `/pull/confirmation` menyiapkan satu `Idempotency-Key` per percobaan pull dan memanggil `POST /api/v1/pulls/prepare`.
3. Backend mengembalikan `data.pull_id` (66 karakter) dan `data.typed_data`.
4. Browser meminta tanda tangan EIP-712 asli (`eth_signTypedData_v4`) melalui wallet EVM yang sudah terhubung (MetaMask di jaringan Base Sepolia `84532`).
5. Browser mengirim `player_signature` ke `POST /api/v1/pulls/{pull_id}/confirm`.
6. Setelah diterima (`202`), pemain diarahkan ke `/pulls/{pull_id}/receipt` yang menampilkan Pull ID penuh asli.
7. Jika tanda tangan dibatalkan, aplikasi menampilkan status jujur `PREPARED` beserta Pull ID asli dan tombol ulangi tanda tangan / lihat struk.

---

## 8. Pemisahan Status VRF vs Dispense Fisik

Pada `/pulls/{pull_id}/result`:
- **Status Undian (`draw.draw_status`)**: `PREPARED`, `RESERVED`, `PENDING`, `FULFILLED`, `CANCELLED`, `UNKNOWN`.
- **Status Dispense (`dispense.status`)**: `NOT_STARTED`, `PREPARED`, `ACTUATING`, `DISPENSED`, `FAILED`, `UNKNOWN`.
- Status `FULFILLED` **tidak pernah** disimpulkan sebagai `DISPENSED`.
- Hadiah tidak ditampilkan sebelum status undian benar-benar `FULFILLED` dengan `prize_id`.
- Kartu refund hanya tampil bila objek `refund` dari backend tersedia.

---

## 9. Audit Publik (`/verify`)

- Dapat diakses tanpa login.
- Menerima query `?pullId=0x...` dan mendukung pencarian dinamis via `GET /api/v1/pulls/{pull_id}/audit`.
- Memisahkan tampilan menjadi **Ringkasan Pemain** (Bahasa Indonesia sederhana) dan **Detail Audit Teknis** (hash konfigurasi, manifest, VRF request ID, random word, prize ID, block number, tx hash + tombol salin).
- Link **BaseScan Sepolia** (`https://sepolia.basescan.org/tx/{hash}`) hanya muncul bila hash valid 66 karakter hex.

---

## 10. Variabel Lingkungan yang Diperlukan

Konfigurasi pada `backend/.env` (jangan pernah commit nilai rahasia):
- `APP_KEY`, `APP_URL`, `SANCTUM_STATEFUL_DOMAINS`
- `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, `MIDTRANS_IS_PRODUCTION`
- `CHAIN_ID=84532`, `CONTRACT_ADDRESS`, `RPC_URL`

---

## 11. Keterbatasan & Ketergantungan Teknis (Jujur)

1. **Signer EVM Eksternal (MetaMask)**: Backend saat ini masih mewajibkan alamat EVM terhubung dan tanda tangan EIP-712 dari pemain. Pengalaman pemain sepenuhnya *wallet-free* membutuhkan arsitektur *managed/embedded signer* tambahan yang belum tersedia di repositori ini.
2. **QR Nonce Perangkat**: Nonce harus berasal dari sesi perangkat valid (`/api/v1/device/v1/machines/{code}/sessions`). Browser pemain tidak boleh memakai HMAC secret ESP32.
3. **Midtrans Sandbox**: Pembayaran top-up tetap `PENDING` sampai Midtrans mengirim settlement / verifikasi backend. Aplikasi tidak menyediakan tombol simulasi lunas palsu.
4. **Pengujian Perangkat Fisik ESP32**: Build firmware CI telah ada, namun pengujian aktuator/sensor IR pada ESP32 fisik masih harus dilakukan secara terpisah.
5. **Klaim Audit Blockchain**: Verifikasi on-chain membuktikan integritas pengacakan dan konfigurasi hadiah, namun **tidak membuktikan** settlement fiat ataupun keberhasilan pengeluaran kapsul fisik.

---

## 12. Hasil Pengujian & Build Aktual

- **Vite Production Build** (`npm --prefix backend run build`): **Berhasil** (`980ms`)
  - `public/build/assets/kapsulchain-e8NoZkKd.css` (`55.45 kB` / gzip `12.60 kB`)
  - `public/build/assets/app-CgfJpsLg.js` (`25.48 kB` / gzip `8.22 kB`)
- **PHPUnit Existing Suite** (`php backend/vendor/bin/phpunit -c backend/phpunit.xml --testdox`): **24 passed** (seluruh tes lama lulus).
- **PHPUnit New Integration Suite** (`PlayerAppIntegrationTest`): **6 passed, 60 assertions** (`1.08s`):
  - Public pages render without authentication
  - Protected player pages redirect guests to login
  - Web register dashboard and logout flow
  - Pull and topup history apis are authenticated and isolated
  - Receipt and result enforce ownership and preserve full pull id
  - Public audit distinguishes pending fulfilled invalid not found and refunded

---

## 13. Menjalankan Aplikasi Secara Lokal

```powershell
# 1. Masuk ke folder backend
cd backend

# 2. Install dependency (jika belum)
npm install

# 3. Build aset Vite (KapsulChain CSS & JS)
npm run build

# 4. Jalankan server Laravel
php artisan serve
```

Untuk pengujian otomatis:
```powershell
php vendor/bin/phpunit --testdox
```
