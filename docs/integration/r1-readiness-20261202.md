# R1 — jalur percepatan menuju operasional, 2 Desember 2026

Baseline remote: `e139797dacd8c90b8779cbaca62f938339039d44` (PR #38 merged). Scope operasional pertama tetap Finance R1: single-company MGI, jasa langsung IDR dan AP parsial. Scope ERP yang lebih luas tetap mengikuti master plan. Status: **F03 IN_PROGRESS; produksi NO-GO**.

| Jalur paralel | Bukti sekarang | Syarat berikutnya |
| --- | --- | --- |
| Engineering — shipment dan writer | #38: MariaDB 6/162 dengan race rollback, stok manual tetap, hold tetap; 15/139 pada regresi terfokus lintas shipment, legacy sync yang dinonaktifkan, dan posting recovery. | Buktikan kompatibilitas sync legacy bila memang dibutuhkan untuk R1; jangan nyalakan untuk mencoba. Lanjutkan audit purchase return hanya dengan mapping yang dapat dibuktikan; mapping historis/tumpang tindih tidak tercakup. |
| Engineering — storage dan browser | AC07 storage privat lokal: 1/32 PASS. Harness browser Edge loopback: 4/4 PASS, termasuk kegagalan yang diharapkan untuk data/akses yang tidak cocok; bukan browser aplikasi staging atau Finance UAT. | Jalankan pada target terisolasi yang ditetapkan Ops dengan akun uji, fixture baru, dan persetujuan. Verifikasi role, 360/390/768 px, desktop, cetak, dan object privat. |
| Engineering — posting recovery | AC05 HTTP partial AP MariaDB disposable: 2/2 skenario process-loss lulus. Retry mengembalikan HTTP 200 dengan satu jurnal; perubahan amount ditolak dengan 409. DB dan storage disposable terhapus. | Gunakan sebagai bukti teknis AC05 pada baseline ini; bukan bukti restore Ops atau UAT Finance. |
| Accounting — saldo awal | Keputusan belum tercatat; tidak ada patch. | Catat approver, tanggal efektif, horizon tanggal dan aturan pengecualian. Baru implementasikan dan uji negatif D+1, tepat nol, dan dana pengganti sah. |
| Ops/DBA — restore dan rollout | Ada runbook dan bukti dry-run teknis untuk attachment; belum ada bukti restore operasional DB+objects pada target yang disetujui. | Pilih target UAT disposable terpisah, verifikasi backup/restore dan tie-out GL/AP/bank/object hashes. Catat SHA, fixture, pemilik rollback dan kriteria stop sebelum meminta izin aktivasi. |

## Shipment legacy dan sequencing

- `platform.legacy_sync_enabled` default OFF. Jangan mengubah flag. Bila diperlukan untuk R1, uji di disposable bahwa invoice dengan mutasi tertaut tidak kehilangan detail atau penanda sumber, tabrakan tidak mengubah stok/GL, dan invoice lain tetap terproses. Source review: `ProcessPendingInvTempJob` mengganti detail invoice; FK `RESTRICT` akan menolak penghapusan detail yang masih tertaut. Seluruh chunk dapat gagal dan tetap pending. Jangan melonggarkan FK atau menebak ownership untuk menghindari kegagalan itu.
- Shipment lama tanpa bukti mutasi masuk review manual Gudang/Accounting. Tidak ada backfill berdasarkan referensi/deskripsi dan tidak ada koreksi histori yang diotorisasi.
- Untuk target yang sudah diotorisasi, jadwalkan migrasi provenance sebelum kode #38 memproses shipment; verifikasi kolom, unique key dan FK tanpa backfill. Setelah shipment baru menyimpan tautan, `down()` menghapus bukti tersebut dan bukan rollback operasional default. DBA harus memilih prosedur preservasi bukti/restore sebelum aktivasi.

## Checkpoint sebelum operasional

Gabungkan bukti sesuai master plan R1-AC01–AC10: acceptance Finance end-to-end, coverage writer/race/recovery, permission, browser/mobile/cetak, storage privat, dan restore dengan kontrol total. Finance, Accounting dan Ops/DBA menandatangani cakupan dan rollback. Merge code bukan persetujuan deploy, migrasi, atau posting. Staging `:8090`, DB utama, histori dan fixture `8912`/`8913` tidak dipakai pekerjaan ini.

Bukti lokal: `D:/ERP-Recovery/m1-r1-readiness-20261202-regression.log`, `D:/ERP-Recovery/m1-r1-readiness-20261202-storage-final.md`, `D:/ERP-Recovery/m1-r1-readiness-20261202-browser-final.log`, `D:/ERP-Recovery/m1-r1-ac05-20261202/manifest.json`.