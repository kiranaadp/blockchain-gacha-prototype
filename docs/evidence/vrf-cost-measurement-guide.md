# Panduan Pengukuran Biaya per Pull — Chainlink VRF v2.5

**Status:** kalkulator telah disiapkan; tidak ada biaya Rupiah baru yang diklaim sampai tersedia batch Base Sepolia yang lengkap, delta subscription yang dapat diatribusikan, dan kurs bertanggal.

## 1. Komponen biaya yang harus dipisahkan

Pada metode subscription VRF v2.5, kontrak konsumen menggunakan saldo LINK dan/atau native token pada subscription. Biaya final baru diketahui setelah request selesai; perhitungan billing dipengaruhi gas price, callback gas, verification gas, dan konfigurasi gas lane/callback. Detail resmi: [Chainlink VRF v2.5 — Subscription Method](https://docs.chain.link/vrf/v2-5/overview/subscription).

Untuk satu pull, kalkulator memisahkan:

1. **Biaya transaksi request yang dibayar relayer:** `request_gas_used × request_effective_gas_price + request_l1_fee`. Pada Base, receipt L1 fee disimpan terpisah dari gas execution.
2. **Tagihan coordinator:** event `RandomWordsFulfilled` pada transaksi fulfillment menyediakan nilai `payment` aktual, jenis pembayaran (`nativePayment`), dan status sukses. Nilai ini menjadi bukti billing VRF utama.
3. **Rekonsiliasi subscription:** selisih saldo LINK/native sebelum request dan sesudah fulfillment harus sama persis dengan nilai event coordinator pada denominasi yang sesuai. Jika tidak sama, sampel tidak lengkap dan harus diselidiki (misalnya karena aktivitas subscription lain).
4. **Receipt fulfillment:** gas used, effective gas price, L1 fee, block, serta hash transaksi tetap dicatat sebagai audit biaya jaringan oracle/operator. Nilai tersebut tidak ditambahkan lagi ke tagihan consumer ketika coordinator payment sudah dihitung; penjumlahan ganda akan menggelembungkan biaya per pull.

## 2. Formula biaya

Dengan `ETH_IDR` dan `LINK_IDR` yang diambil dari sumber bertanggal:

```text
request_cost_ETH =
  (request_gas_used × request_effective_gas_price_wei + request_l1_fee_wei) / 10^18

coordinator_payment_IDR =
  if nativePayment:
    payment / 10^18 × ETH_IDR
  else:
    payment / 10^18 × LINK_IDR

subscription_cost_IDR = coordinator_payment_IDR

reconciliation:
  coordinator payment == matching subscription balance delta

total_cost_IDR =
  (request_cost_ETH × ETH_IDR) + subscription_cost_IDR
```

Jangan menambahkan biaya fulfillment receipt ke `total_cost_IDR` lagi apabila debit subscription telah mencakup billing VRF. Simpan nilainya untuk pelacakan dan audit.

## 3. Persyaratan agar satu sampel lengkap

- Ada request transaction receipt: hash, block, gas used, effective gas price, Base L1 fee.
- Ada fulfillment transaction receipt: hash, block, gas used, effective gas price, Base L1 fee.
- Event coordinator `RandomWordsFulfilled` ditemukan pada block transaksi fulfillment, request ID dan subscription ID cocok, dan `success=true`.
- Snapshot subscription LINK dan native tepat sebelum request.
- Snapshot saldo subscription setelah fulfillment.
- Coordinator `payment` cocok persis dengan delta LINK atau native yang sesuai; delta pada denominasi lain harus nol.
- Tidak ada request VRF lain, deposit, withdrawal, atau aktivitas lain pada subscription di antara dua snapshot. Jika ada, delta tidak dapat diatribusikan ke satu pull dengan aman.
- Nilai `ETH_IDR`, `LINK_IDR`, waktu pengambilan kurs (dengan zona waktu), dan URL sumber kurs dicatat.
- Jika receipt L1 fee atau salah satu delta tidak tersedia, sampel ditandai tidak lengkap; jangan mengisi angka nol sebagai pengganti data yang hilang.

## 4. Eksekusi

Dari folder `contracts/`, setelah batch selesai dan tersimpan sebagai `vrf-batch-results.json`:

```bash
ETH_IDR=... \
LINK_IDR=... \
FX_TIMESTAMP="2026-12-14T..." \
FX_SOURCE="https://..." \
npm run vrf:cost -- vrf-batch-results.json
```

Output `vrf-cost-analysis.json` menampilkan biaya relayer request, nilai payment dari event coordinator, perbandingan event dengan debit LINK/native subscription, rincian biaya, serta total indikatif per sampel. Sampel yang event payment-nya tidak cocok dengan delta saldo akan dikecualikan dari mean/median. Self-test CI menggunakan input sintetis untuk menguji kedua mode pembayaran dan kasus mismatch; angka sintetis bukan hasil penelitian.

## 5. Batas interpretasi

- Hasil Base Sepolia adalah estimasi biaya testnet berdasarkan kurs eksternal, bukan tarif produksi atau penawaran harga.
- Jangan mengekstrapolasi satu draw menjadi biaya bulanan tanpa volume, pola request, gas condition, dan subscription configuration.
- Jangan menyebut nilai subscription minimum sebagai biaya aktual satu draw; jumlah yang benar-benar didebit diketahui setelah fulfillment.
- Jangan mengekstrapolasi gas units pada Hardhat local mock ke biaya Base Sepolia.
