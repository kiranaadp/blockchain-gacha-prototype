# Panduan Pengukuran Biaya per Pull — Chainlink VRF v2.5

**Status:** kalkulator telah disiapkan; tidak ada biaya Rupiah baru yang diklaim sampai tersedia batch Base Sepolia yang lengkap, delta subscription yang dapat diatribusikan, dan kurs bertanggal.

## 1. Komponen biaya yang harus dipisahkan

Pada metode subscription VRF v2.5, kontrak konsumen menggunakan saldo LINK dan/atau native token pada subscription. Biaya final baru diketahui setelah request selesai; perhitungan billing dipengaruhi gas price, callback gas, verification gas, dan konfigurasi gas lane/callback. Detail resmi: [Chainlink VRF v2.5 — Subscription Method](https://docs.chain.link/vrf/v2-5/overview/subscription).

Untuk satu pull, kalkulator memisahkan:

1. **Biaya transaksi request yang dibayar relayer:** `request_gas_used × request_effective_gas_price + request_l1_fee`. Pada Base, receipt L1 fee disimpan terpisah dari gas execution.
2. **Debit subscription VRF:** penurunan saldo LINK dan/atau native token antara snapshot sebelum request dan setelah fulfillment selesai.
3. **Receipt fulfillment:** gas used, effective gas price, L1 fee, block, serta hash transaksi tetap dicatat sebagai bukti audit. Namun receipt ini **tidak dijumlahkan sekali lagi** ke total biaya pengguna ketika billing subscription sudah dihitung; hal itu berisiko menghitung dua kali biaya layanan fulfillment/verifikasi yang dibebankan ke subscription.

## 2. Formula biaya

Dengan `ETH_IDR` dan `LINK_IDR` yang diambil dari sumber bertanggal:

```text
request_cost_ETH =
  (request_gas_used × request_effective_gas_price_wei + request_l1_fee_wei) / 10^18

subscription_cost_IDR =
  (subscription_native_billed_wei / 10^18 × ETH_IDR)
  + (subscription_link_billed_juels / 10^18 × LINK_IDR)

total_cost_IDR =
  (request_cost_ETH × ETH_IDR) + subscription_cost_IDR
```

Jangan menambahkan biaya fulfillment receipt ke `total_cost_IDR` lagi apabila debit subscription telah mencakup billing VRF. Simpan nilainya untuk pelacakan dan audit.

## 3. Persyaratan agar satu sampel lengkap

- Ada request transaction receipt: hash, block, gas used, effective gas price, Base L1 fee.
- Ada fulfillment transaction receipt: hash, block, gas used, effective gas price, Base L1 fee.
- Snapshot subscription LINK dan native tepat sebelum request.
- Snapshot saldo subscription setelah fulfillment.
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

Output `vrf-cost-analysis.json` menampilkan biaya relayer request, debit LINK/native subscription, rincian biaya, dan total indikatif per sampel. Sampel yang tidak lengkap akan dikecualikan dari mean/median.

## 5. Batas interpretasi

- Hasil Base Sepolia adalah estimasi biaya testnet berdasarkan kurs eksternal, bukan tarif produksi atau penawaran harga.
- Jangan mengekstrapolasi satu draw menjadi biaya bulanan tanpa volume, pola request, gas condition, dan subscription configuration.
- Jangan menyebut nilai subscription minimum sebagai biaya aktual satu draw; jumlah yang benar-benar didebit diketahui setelah fulfillment.
- Jangan mengekstrapolasi gas units pada Hardhat local mock ke biaya Base Sepolia.
