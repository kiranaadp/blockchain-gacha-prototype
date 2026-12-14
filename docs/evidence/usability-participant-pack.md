# Paket Pengumpulan Data Usability — KapsulChain

**Status:** instrumen siap digunakan; belum ada peserta atau respons yang dikumpulkan.

## 1. Tujuan dan batas pengujian

Sesi ini mengevaluasi apakah pengguna dapat memahami dan menyelesaikan tugas utama pada prototipe pemain KapsulChain. Pengujian menggunakan lingkungan simulasi penelitian. Peserta tidak diminta mengirim uang sungguhan, melakukan transfer bank, memberikan kredensial pembayaran, membagikan password, atau memasukkan private key.

Target awal adalah 20 peserta dewasa (18 tahun atau lebih) dengan teknik convenience sampling. Hasilnya bersifat eksploratif, bukan representasi seluruh populasi pengguna. Pastikan persetujuan etik kampus/dosen pembimbing atau izin institusi telah dipenuhi sebelum merekrut peserta apabila diwajibkan.

## 2. Informasi untuk calon peserta

Bacakan teks berikut sebelum sesi.

> Kami sedang mengevaluasi kemudahan penggunaan prototipe aplikasi KapsulChain untuk penelitian. Sesi ini berisi beberapa tugas sederhana di aplikasi, dilanjutkan dengan 10 pernyataan penilaian pengalaman penggunaan. Waktu sesi diperkirakan sekitar 20–30 menit.
>
> Aplikasi ini merupakan prototipe penelitian, bukan layanan pembayaran atau permainan berhadiah yang beroperasi secara komersial. Seluruh transaksi yang ditampilkan dalam sesi ini bersifat simulasi. Anda tidak perlu membayar apa pun dan tidak boleh memasukkan informasi pembayaran asli.
>
> Partisipasi bersifat sukarela. Anda boleh melewati pertanyaan atau menghentikan sesi kapan saja tanpa konsekuensi. Hasil akan dicatat menggunakan kode peserta, bukan nama. Kami tidak meminta password, private key, nomor rekening, nomor telepon, atau data sensitif lainnya.
>
> Catatan penggunaan hanya akan dipakai untuk evaluasi akademik dan dilaporkan dalam bentuk agregat atau tanpa identitas pribadi. Apakah Anda bersedia menjadi peserta pada sesi ini?

## 3. Formulir persetujuan

Lengkapi informasi kontak penelitian dan kebijakan penyimpanan sebelum rekrutmen; jangan membiarkannya kosong pada lembar yang diberikan kepada peserta.

- Nama peneliti/fasilitator: __________________
- Program studi/institusi: __________________
- Email kontak penelitian: __________________
- Dosen pembimbing/kontak etik (bila berlaku): __________________
- Lokasi dan periode penyimpanan data: __________________
- Lama penyimpanan dan tanggal penghapusan yang direncanakan: __________________
- Kode peserta: `P01`–`P20`
- Konfirmasi usia 18 tahun atau lebih: Ya / Tidak
- Tujuan, prosedur, dan sifat simulasi sudah dijelaskan: Ya / Tidak
- Peserta memahami partisipasi sukarela dan hak berhenti: Ya / Tidak
- Peserta setuju mengikuti sesi: Ya / Tidak
- Izin pencatatan komentar tertulis: Ya / Tidak
- Izin perekaman layar/audio (opsional, terpisah): Ya / Tidak / Tidak diminta
- Tanggal sesi: __________________
- Inisial fasilitator: __________________

**Aturan:** jika peserta tidak menyetujui partisipasi atau tidak memenuhi usia, jangan lanjutkan sesi dan jangan masukkan respons ke dataset. Simpan formulir persetujuan secara terpisah dari data hasil.

## 4. Panduan fasilitator

1. Siapkan prototipe dalam kondisi awal yang sama untuk setiap peserta. Gunakan akun dan saldo simulasi khusus, bukan akun dengan informasi pribadi.
2. Berikan kode peserta P01–P20. Jangan menuliskan nama atau identitas lain di CSV hasil.
3. Bacakan tugas satu per satu. Jangan memberi petunjuk langkah demi langkah.
4. Catat waktu sejak tugas dibacakan sampai peserta menyatakan selesai atau menyerah.
5. Catat bantuan yang diberikan, kesalahan yang terlihat, serta apakah tugas berhasil, sebagian berhasil, atau gagal.
6. Jika peserta benar-benar terblokir, berikan bantuan minimum agar sesi dapat dilanjutkan dan catat intervensi tersebut.
7. Setelah tujuh tugas selesai, minta peserta mengisi 10 butir SUS secara mandiri.
8. Jangan menjelaskan jawaban benar sebelum peserta selesai menilai sistem.

### Kategori penyelesaian

- `S` — berhasil tanpa bantuan yang memengaruhi penyelesaian.
- `P` — berhasil sebagian atau hanya setelah intervensi fasilitator.
- `F` — gagal/tidak selesai.
- `NA` — tidak dilakukan karena masalah teknis atau sesi dihentikan; tulis alasannya di catatan.

## 5. Skenario tugas peserta

Bacakan instruksi tanpa mengarahkan ke tombol tertentu.

| No. | Instruksi kepada peserta | Kriteria selesai |
|---|---|---|
| T1 | Temukan saldo dompet Anda. Jelaskan perbedaan saldo tersedia dan saldo tertahan. | Menemukan kedua nilai dan menjelaskan perbedaannya secara masuk akal. |
| T2 | Temukan halaman isi saldo. Sebutkan nominal dan metode pembayaran yang tersedia. | Menemukan halaman dan mengidentifikasi informasi top-up. Tidak melakukan pembayaran nyata. |
| T3 | Temukan mesin gacha dan buka informasi QR/sesi mesin. Jelaskan informasi apa yang ditampilkan. | Menemukan mesin serta memahami identitas mesin/sesi yang ditampilkan. |
| T4 | Ikuti alur simulasi untuk menyiapkan dan mengotorisasi satu pull. | Mencapai status simulasi yang menunjukkan otorisasi/pull berhasil, tanpa transaksi uang nyata. |
| T5 | Temukan status hasil undian dan identifikasi Pull ID. | Menemukan status serta Pull ID yang sesuai. |
| T6 | Buka halaman audit publik. Temukan versi konfigurasi, Prize ID, dan bukti verifikasi yang ditampilkan. | Menemukan ketiga informasi tanpa harus dibantu. |
| T7 | Berdasarkan informasi di aplikasi, jelaskan apa yang dapat dan tidak dapat dibuktikan sistem tentang keacakan, pembayaran, dan pengeluaran hadiah fisik. | Peserta dapat membedakan bukti undian on-chain dari settlement pembayaran dan pengeluaran fisik. |

Untuk setiap tugas, catat: hasil S/P/F/NA, durasi dalam detik, jumlah bantuan, jumlah kesalahan yang teramati, dan komentar singkat.

## 6. System Usability Scale (SUS)

Minta peserta memberi nilai 1 sampai 5 untuk setiap pernyataan berikut.

1 = Sangat tidak setuju; 2 = Tidak setuju; 3 = Netral; 4 = Setuju; 5 = Sangat setuju.

| No. | Pernyataan |
|---|---|
| 1 | Saya ingin menggunakan sistem ini secara rutin. |
| 2 | Saya merasa sistem ini terlalu rumit. |
| 3 | Saya merasa sistem ini mudah digunakan. |
| 4 | Saya membutuhkan bantuan orang teknis untuk dapat menggunakan sistem ini. |
| 5 | Saya merasa fitur-fitur dalam sistem ini terintegrasi dengan baik. |
| 6 | Saya menemukan terlalu banyak ketidakkonsistenan dalam sistem ini. |
| 7 | Saya membayangkan kebanyakan orang akan cepat mempelajari cara menggunakan sistem ini. |
| 8 | Saya merasa sistem ini merepotkan untuk digunakan. |
| 9 | Saya merasa percaya diri saat menggunakan sistem ini. |
| 10 | Saya perlu mempelajari banyak hal terlebih dahulu sebelum dapat menggunakan sistem ini. |

### Perhitungan skor SUS

- Butir ganjil (1, 3, 5, 7, 9): skor kontribusi = jawaban − 1.
- Butir genap (2, 4, 6, 8, 10): skor kontribusi = 5 − jawaban.
- Skor SUS = jumlah 10 kontribusi × 2,5.
- Rentang skor adalah 0–100. Skor SUS bukan persentase.

Pastikan seluruh jawaban berada pada rentang 1–5. Jangan mengubah urutan atau polaritas butir ketika menghitung skor. Karena versi bahasa Indonesia ini merupakan terjemahan kerja untuk studi ini, lakukan pemeriksaan keterbacaan awal sebelum pengumpulan utama dan jelaskan adaptasi bahasa dalam paper.

## 7. Pengelolaan data dan pelaporan

- Simpan file persetujuan terpisah dari `usability-responses.csv`.
- Gunakan kode P01–P20 saja. Jangan menambahkan nama, email, nomor telepon, alamat, atau informasi sensitif.
- Batasi akses ke data mentah dan simpan di lokasi yang dilindungi.
- Laporkan jumlah peserta yang menyelesaikan sesi, task completion, waktu per tugas, bantuan, kesalahan, skor SUS (mean, median, standar deviasi, rentang), serta komentar yang dianonimkan.
- Nyatakan cara rekrutmen, karakteristik agregat yang relevan, dan keterbatasan convenience sampling.
- Jangan mengisi baris kosong dengan data simulasi dan jangan menyatakan hasil SUS sebelum respons nyata terkumpul.


## 8. Pemeriksaan sebelum rekrutmen

Sebelum mulai mengundang peserta, fasilitator wajib:
- Mengisi seluruh detail kontak peneliti/institusi dan periode retensi data di bagian persetujuan.
- Memastikan izin kampus/dosen pembimbing atau persetujuan etik institusi bila diwajibkan.
- Melakukan uji keterbacaan SUS versi Indonesia kepada sejumlah kecil pembaca awal; catat setiap perubahan redaksi sebelum pengambilan data utama dan jangan mengganti butir setelah data utama mulai dikumpulkan.
- Menyiapkan prototipe demo dengan akun/saldo fiktif yang tidak terhubung ke provider pembayaran live.
- Memastikan formulir persetujuan disimpan terpisah dari CSV respons dan catatan tugas.
