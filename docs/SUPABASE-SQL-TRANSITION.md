# CampusSpace — SQL transition review

Tanggal: 26 November 2026. Branch: `development/supabase-https-refactor`.

## Kondisi database yang menjadi dasar

Berdasarkan audit terbaru dari user: auth.users=0, profiles=0, campus_private.users=0; akun testing lama sudah dihapus dengan persetujuan. Katalog, booking dan loans masih kosong. RLS aktif. Trigger campus_profile_after_auth tersedia. Notifications lama memakai UUID untuk id/notifiable_id, TEXT untuk data dan timestamptz untuk waktu. Kolom bookings.required_facilities belum ada.

Tidak ada kebutuhan migrasi akun lama. Pengguna membuat akun baru lewat Register. Tidak ada koneksi atau perubahan production dalam pekerjaan ini; fakta database live di atas berasal dari audit user, bukan klaim inspeksi live oleh agent.

## Pemeriksaan migration fasilitas

Migration Laravel `2026_11_13_000000_enforce_booking_facilities.php` dibaca seluruhnya dan tidak diubah. Isinya bukan hanya penambahan kolom:

| Bagian | Perubahan yang diperlukan |
| --- | --- |
| Kolom + constraint | required_facilities JSONB NOT NULL, default [], harus array dengan maksimal enam elemen |
| Fungsi validator | campus_private.require_booking_facilities() memeriksa setiap fasilitas pada booking pending/approved terhadap room_facilities; akses EXECUTE helper dicabut |
| Trigger | booking_required_facilities berjalan BEFORE INSERT atau UPDATE status, room_id, required_facilities, untuk tiap baris |
| Ketersediaan | room_free berubah agar hanya approved yang menghalangi interval; interval memakai batas setengah terbuka |
| Jadwal | room_schedule memasukkan approved serta completed yang sudah berakhir; validasi auth.uid, waktu finite, urutan waktu dan window maksimal 31 hari dipertahankan |

Kolom yang hilang memastikan bagian kolom/constraint belum lengkap. Keberadaan dan definisi fungsi/trigger lain pada live belum diasumsikan: preflight menampilkan definisi aktual dan menolak pemasangan parsial/collision. Migration memasang seluruh paket di atas secara atomik, sehingga tidak bergantung pada anggapan bahwa fungsi lama sudah diganti. Fungsi availability dan check_booking memakai room_free yang sama; approval kembali memicu validasi fasilitas ketika status berubah.

Constraint diberi nama eksplisit `bookings_required_facilities_check`; perilakunya mengikuti migration Laravel. **Jangan menjalankan migration Laravel fasilitas setelah SQL paket ini** karena objek yang sama sudah ada. Deployment PHP tetap tidak menjalankan migrate.

## SQL preflight

`202611260000_preflight.sql` bersifat read-only. Pemeriksaan meliputi signature RPC, SECURITY DEFINER dan search_path pada fungsi terkait, ACL EXECUTE, RLS, larangan akses anon dan direct write authenticated, trigger profile, tipe notifications, serta collision objek transisi/fasilitas. Data TEXT inbox yang masih ada harus dapat di-cast ke JSONB; kegagalan dilaporkan tanpa menampilkan payload. Output agregat tidak memuat email, password atau token.

Preflight memerlukan semua schema/objek baseline yang sudah ada. Ia bukan installer database baru. Review fungsi live, ownership, kebijakan RLS dan grants sebelum memberi persetujuan. Apabila suatu bagian berbeda, script berhenti; jangan menghapus guard atau menambahkan IF NOT EXISTS untuk menyembunyikan drift.

## SQL migration

`202611260001_https_transition.sql` sekarang mencakup:

- Guard yang sama dengan preflight di dalam transaksi, lock timeout 5 detik, statement timeout 30 detik dan advisory transaction lock yang sama dengan RPC booking.
- Snapshot privat definisi asli sync_profile, room_free dan room_schedule untuk rollback. CREATE OR REPLACE mempertahankan OID, owner dan ACL fungsi tersebut.
- Seluruh bagian migration fasilitas yang dijelaskan di atas.
- sync_profile yang secara eksplisit memasukkan role student dan mengabaikan role dari raw_user_meta_data. Pada UUID yang sudah ada, sinkronisasi hanya memperbarui email dan tidak mengubah role administratif.
- create_booking_with_facilities yang memanggil create_booking dan memperbarui fasilitas dalam **satu transaksi**. Null/duplikat, array multidimensi dan lebih dari enam fasilitas ditolak. Fasilitas yang tidak tersedia memicu trigger dan membatalkan booking beserta itemnya.
- Inbox baru private.auth_notifications yang tidak bergantung pada private.users, sambil mempertahankan inbox lama TEXT tanpa mengubah isi atau tipe. RPC list/read membatasi pemilik dari auth.uid(). Private schema tidak dijadikan endpoint REST.
- Trigger notifikasi status dan pickup dalam transaksi database. Return menghasilkan notifikasi lewat perubahan status completed.
- ACL minimal untuk RPC baru, RLS pada tabel privat baru dan pemberitahuan reload schema PostgREST setelah commit.

Tidak ada import akun, perubahan UUID, reset password, DROP TABLE, pengosongan tabel, penonaktifan RLS atau pemberian akses tabel ke anon. Normal request tetap memakai token Supabase Auth pengguna; secret administratif tidak digunakan untuk melewati RLS.

## SQL verification

`202611260002_verification.sql` bersifat read-only. Script menegaskan kolom/type/default/NOT NULL, constraint tervalidasi, trigger fasilitas, RLS/grants, keamanan fungsi dan trigger profile. Output menampilkan metadata RPC terkait untuk review. Gunakan role DBA yang sesuai; role authenticated biasa memang tidak boleh membaca snapshot privat.

Verification metadata tidak menggantikan pengujian perilaku. Setelah pemasangan pada development Supabase yang disetujui, lakukan smoke test Register/Login, katalog, booking, approval, pickup/return dan notifikasi menggunakan akun development.

## SQL rollback

`202611260003_rollback.sql` adalah **rollback kompatibilitas tanpa penghapusan data**, bukan pengembalian schema fisik secara destruktif:

1. Hentikan traffic aplikasi refactor dan review snapshot terlebih dahulu.
2. Dalam transaksi dengan advisory lock, pulihkan definisi asli ketiga fungsi dari snapshot.
3. Nonaktifkan dua trigger notifikasi baru dan cabut EXECUTE tiga RPC baru.
4. Tandai transisi rolled_back dan reload cache PostgREST.

Kolom/constraint/trigger fasilitas, tabel inbox baru, snapshot dan semua baris tetap disimpan. Dengan demikian persyaratan fasilitas dan histori tidak hilang. Rollback ini membuat endpoint HTTP baru tidak tersedia; ia tidak mengembalikan akun/password Laravel dan tidak boleh dipakai sambil tetap melayani aplikasi refactor. Pemulihan aplikasi maupun penerapan ulang membutuhkan review terpisah. Script rollback dan migration ulang menolak state yang tidak sesuai, alih-alih menimpa objek diam-diam.

## Pengujian PostgreSQL terisolasi

Pengujian benar-benar dijalankan pada PostgreSQL **17.12 Windows**, bind **127.0.0.1:55439**, cluster baru di folder ignored `work/pg-isolated/`. Binary portable dari EDB diverifikasi SHA-256. Tidak memakai pdo_pgsql atau koneksi Supabase bersama.

Fixture mereproduksi baseline repository, kondisi profiles tanpa FK auth lama, tabel private yang sudah ada dan keadaan tanpa required_facilities. Fixture dan script perilaku menolak database selain `campusspace_sql_*` di endpoint lokal khusus tersebut. Setiap run membuat database baru tanpa menghapus database sebelumnya.

Hasil final:

- Preflight, migration dan verification: PASS.
- **53 pemeriksaan perilaku SQL: PASS.** Cakupan meliputi signup dengan metadata Admin tetap Student; tindakan DBA untuk Admin; sinkronisasi email tidak menurunkan Admin; katalog authenticated; anon denial; RLS profiles/bookings/items/loans; admin authorization; facility rollback termasuk booking_equipment; approval revalidation setelah perubahan fasilitas; konflik ruangan/stok; batas jadwal; notifikasi per pemilik; pickup/return; early completion; constraint JSONB/NOT NULL/max 6; cancellation.
- Migration kedua ditolak tanpa menimpa snapshot: PASS.
- Dua koneksi approval konkuren: transaksi pertama menahan advisory lock; transaksi kedua menunggu lalu ditolak app_room_conflict; tepat satu booking approved: PASS.
- Rollback: PASS. Definisi fungsi dibandingkan persis dengan snapshot. Fingerprint isi bookings tetap identik, inbox dan loans tetap ada, dan integritas fasilitas dipertahankan.
- Laravel: **29 tests, 117 assertions PASS** dengan ekstensi PostgreSQL dinonaktifkan.
- Instance PostgreSQL pengujian dihentikan setelah run. Tidak ada secret di output.

Satu kesalahan pada pemeriksaan JSON di draft rollback ditemukan saat eksekusi awal, diperbaiki, lalu seluruh paket dijalankan kembali sampai lulus. Paket yang diserahkan adalah versi setelah perbaikan tersebut.

Fixture ini menguji SQL dan kebijakan PostgreSQL pada schema repository. Infrastruktur Supabase asli (Auth HTTP, PostgREST schema cache, SMTP, konfigurasi exposed schemas dan ACL live) tetap perlu smoke test development sebelum persetujuan production. Tidak ada klaim bahwa migration telah diterapkan di production.

## Menjalankan pengujian ulang

Dengan Python dan binary PostgreSQL Windows tersedia:

```powershell
./tests/Sql/run-isolated.ps1 -PgBin 'C:\path\to\pgsql\bin'
php -c work/no-pgsql.ini vendor/bin/phpunit
```

Runner menolak port yang sudah terpakai, membuat cluster khusus baru, menjalankan SQL pada database bernama acak, lalu menghentikan hanya cluster miliknya di blok finally. Data lokal dipertahankan untuk inspeksi; tidak ada delete/reset database. `work/no-pgsql.ini` adalah konfigurasi lokal task sebelumnya, bukan file repository atau persyaratan runtime.

Binary portable tersedia di [halaman resmi EDB](https://www.enterprisedb.com/download-postgresql-binaries). Gunakan checksum resmi yang sesuai dengan arsip yang diunduh.

## File yang berubah dalam kelanjutan ini

- Direvisi: supabase/review/202611260001_https_transition.sql.
- Ditambahkan: 202611260000_preflight.sql, 202611260002_verification.sql, 202611260003_rollback.sql di folder yang sama.
- Ditambahkan: tests/Sql/private_fixture.sql, behavior.sql, rollback_verify.sql, run_isolated.py dan run-isolated.ps1.
- Ditambahkan: laporan ini. README, deployment guide dan laporan refactor diperbarui untuk menghapus kebutuhan migrasi dua akun lama dan asumsi bahwa kolom fasilitas sudah tersedia.
- Tidak ada perubahan runtime PHP, migration Laravel historis, workflow deployment atau konfigurasi production dalam kelanjutan ini.

## Checklist review sebelum eksekusi yang disetujui

- [x] Seluruh bagian migration fasilitas diidentifikasi dan dimasukkan.
- [x] Signup Student; Admin administratif; tanpa migrasi akun lama.
- [x] SQL diuji pada PostgreSQL terisolasi, termasuk RLS, atomisitas, konkurensi dan rollback.
- [x] Aplikasi HTTP tetap lulus tes tanpa driver PostgreSQL.
- [ ] DBA menjalankan dan meninjau preflight read-only pada project tujuan yang benar.
- [ ] Review seluruh definisi RPC live, grants, policies dan ownership; pastikan tidak ada drift.
- [ ] Backup/snapshot serta jendela pemeliharaan disetujui.
- [ ] SQL dipasang dan smoke test pada Supabase development, termasuk Register baru dan notifikasi.
- [ ] Persetujuan terpisah diberikan sebelum migration production.
- [ ] Migration dan verification production dijalankan manual oleh DBA setelah persetujuan.

Tidak ada push ke main, deployment otomatis atau migration production yang dilakukan.
