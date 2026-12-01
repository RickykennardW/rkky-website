# CampusSpace — diagnosis drift fingerprint Supabase dan perbaikan reactivation

Branch: `development/supabase-https-refactor`. Reactivation production **tidak dijalankan**. Seluruh audit production menggunakan transaksi eksplisit **REPEATABLE READ READ ONLY**, dengan koneksi PostgreSQL Supabase dari .env lokal. Password/API key tidak dicetak atau disalin ke laporan.

## Diagnosis penyebab error

Penyebabnya adalah pengurutan teks pada guard fingerprint versi sebelumnya yang masih mengikuti kolasi default database. Guard tersebut keliru memperlakukan perbedaan urutan array metadata sebagai drift struktur.

| Lingkungan | PostgreSQL | Kolasi database |
| --- | --- | --- |
| Supabase production | 17.11 | en_US.UTF-8 |
| Pengujian terisolasi Windows | 17.12 | C |

Ekspresi yang memicu perbedaan:

```sql
jsonb_agg(... order by p.oid::regprocedure::text)
```

Dua objek yang bertukar posisi adalah:

1. `public.create_booking(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb)`.
2. `public.create_booking_with_facilities(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb,text[])`.

Pada array metadata fungsi, posisi 11 dan 12 di production berisi create_booking_with_facilities lalu create_booking. Pada kolasi C lokal urutannya create_booking lalu create_booking_with_facilities. **Isi metadata masing-masing fungsi sama.**

JSONB mengabaikan urutan key object, tetapi urutan elemen array tetap bermakna. Akibatnya array yang tersusun berbeda menghasilkan fingerprint berbeda.

| Pemeriksaan | Fingerprint |
| --- | --- |
| Guard lama pada metadata production | 3e2a9ecdaec42bcae566379f92679796 |
| Referensi rolled_back lokal | 6756cdc87c77201d29372edfb32aea4b |
| Metadata production dengan pengurutan C eksplisit, dievaluasi READ ONLY | 6756cdc87c77201d29372edfb32aea4b |
| Referensi applied yang dipertahankan | 1bb31e62f6e55ec3d7be85f4bc9c72af |

Nilai referensi tidak diganti. Kolasi Inggris `en-US-x-icu` pada PostgreSQL lokal berhasil mereproduksi hash gagal production **yang sama persis**, 3e2a9ecdaec42bcae566379f92679796. Dengan pengurutan C eksplisit, hash kembali ke referensi semula.

## Perbandingan metadata production dan hasil rollback lokal

Metadata dibandingkan per identitas objek terlebih dahulu, kemudian urutan array diperiksa secara terpisah. Hasil audit pada scope aplikasi:

| Kelompok | Jumlah | Hasil per objek |
| --- | ---: | --- |
| Schemas | 2 | Owner dan ACL sama |
| Relations | 13 | Kolom/default/NOT NULL, owner, ACL dan flag RLS sama; terdiri dari 12 tabel dan satu sequence |
| Enum types | 3 | Owner dan labels sama |
| Functions | 23 | Definisi, signature, search_path, owner dan ACL sama; hanya urutan dua entri array berbeda |
| Constraints | 59 | Definisi dan validasi sama |
| Indexes | 22 | Definisi, validity dan readiness sama |
| RLS policies | 7 | Command, role, USING, WITH CHECK dan permissive flag sama |
| Triggers | 4 | Definisi, callback dan enabled state sama, termasuk auth.users |
| Event triggers | 1 | ensure_rls beserta fungsi callback, owner, tags dan enabled state sama |
| Default privilege entries | 6 | Owner, schema, object type dan privileges sama |

Tidak ditemukan perbedaan metadata objek yang berbahaya pada kategori aplikasi yang diperiksa. Snapshot original_functions mempunyai tepat tiga entri dan cocok dengan fungsi hasil rollback. Kedua timestamp valid, dua trigger notifikasi disabled sebagaimana rollback, dan RPC baru tidak memiliki grant non-owner pada state rolled_back.

## Perbandingan dengan backup aktual

Backup acuan tetap:

`backups/supabase-pre-transition-20261126-214703/campusspace-public-campus_private.dump`

SHA-256: `e96f59d349f04c2f9fac8ff101ef841c2df0428e73dffbb90a4b6cbfdb0743e7`.

- Seluruh **17 fungsi sebelum transisi**, termasuk tiga yang dipulihkan rollback, mempertahankan definisi dan owner yang sama dengan backup.
- Enam fungsi baru adalah validator fasilitas, dua helper notifikasi, wrapper booking beserta fasilitas, list_notifications dan mark_notifications_read; semuanya cocok dengan hasil transisi lokal.
- Penambahan kolom fasilitas, dua tabel privat transisi, constraint/index/trigger terkait merupakan perubahan yang memang dihasilkan migration 001 dan dipertahankan rollback.
- Atribut role relevan serta keanggotaan role production tidak berubah dibanding inventaris backup. Definisi auth.uid() juga tetap sama.
- Backup asli tidak diubah dan checksum-nya tetap sama.

## Perbedaan platform yang dipisahkan dari drift berbahaya

**Perbedaan representasi yang tidak menunjukkan perubahan objek aplikasi:**

- Kolasi en_US.UTF-8 versus C memengaruhi ORDER BY metadata. Perbaikannya hanya menentukan kolasi ekspresi pengurutan fingerprint; kolasi database, kolom dan pengurutan data aplikasi tidak diubah.
- Minor version PostgreSQL 17.11 versus 17.12 tidak menghasilkan perbedaan definisi objek yang diaudit.
- Role postgres pada harness lokal adalah NOLOGIN SUPERUSER untuk kebutuhan pemilik event trigger di PostgreSQL standar. Production postgres adalah LOGIN, NOSUPERUSER dengan BYPASSRLS, sesuai inventaris backup. Ini prasyarat sandbox yang sudah didokumentasikan, bukan perubahan role production dan bukan penyebab hash berbeda. Atribut anon, authenticated dan service_role yang dibandingkan tetap cocok; tidak ada bypass baru untuk pengguna aplikasi.

**Perubahan yang tetap ditolak sebagai drift nyata:**

Perubahan owner/ACL, grant RPC ke anon atau role lain, modifikasi policy, default/constraint/index, RLS, enabled state trigger atau definisi fungsi tidak dinormalisasi agar diterima. Guard tetap membandingkan isi metadata secara ketat. Regresi mencakup perubahan grant, policy, default kolom dan fungsi yang memang harus gagal.

## Revisi SQL reactivation

File final: `supabase/review/202611260004_reactivate.sql`.

Perubahan hanya pada canonicalization:

```sql
jsonb_agg(... order by p.oid::regprocedure::text COLLATE "C")
```

Semua sort key teks pada agregasi metadata memakai COLLATE C eksplisit: nama schema/relation/type/function/constraint/index/policy/trigger, owner/grantee dan privilege. Sort numerik/boolean tetap memakai aturan semula. Perbaikan diterapkan pada **kedua guard**, sebelum perubahan dan pada postcondition.

Pemeriksaan kode membuktikan bahwa setelah tambahan COLLATE C dan komentar dikeluarkan, logika SQL lainnya sama dengan versi sebelumnya. Secara khusus:

- Dua nilai fingerprint referensi **tidak berubah**.
- Ketiga blok definisi fungsi yang dipulihkan **tidak berubah**.
- Guard state rolled_back, snapshot tiga fungsi, timestamp, disabled triggers dan ACL rollback **tidak dihapus atau dilonggarkan**.
- RLS, SECURITY DEFINER/INVOKER yang sesuai, search_path kosong, role Student saat registrasi, Admin administratif dan otorisasi RPC dipertahankan.
- BEGIN/COMMIT, advisory transaction lock 832150425, table locks, timeout, postcondition dan update status setelah keberhasilan tetap sama.
- Snapshot original_functions serta applied_at/rolled_back_at tetap dipertahankan.
- NOTIFY PostgREST tetap dikirim hanya setelah commit berhasil.

Tidak ada penggantian fingerprint dengan hash production yang gagal. Hash 3e2a9ecdaec42bcae566379f92679796 tidak dijadikan kondisi penerimaan baru.

## Hasil pengujian ulang

### Audit READ ONLY pada production

PASS: query canonicalization yang direvisi menghasilkan fingerprint **6756cdc87c77201d29372edfb32aea4b**, cocok dengan konstanta lama. Pemeriksaan state/snapshot juga lulus. Ini evaluasi metadata tanpa menjalankan script reactivation, row locks atau DDL production.

Audit akhir memastikan status tetap **rolled_back** dan keseluruhan baris state, termasuk snapshot dan timestamp, sama dengan awal audit. Tidak ada perubahan production yang dilakukan.

### Siklus SQL pada PostgreSQL terisolasi

PASS pada salinan existing dari backup aktual. Salinan yang masih sebelum transisi digunakan kembali, tanpa membuat ulang database atau menghapus data. Prasyarat event trigger lokal diselesaikan sesuai paket restore; tidak ada perubahan role pada production.

Siklus yang dijalankan:

`migration 001 → verification 002 → rollback 003 → reactivation 004 → verification 002`

Hasil:

- **53 pemeriksaan perilaku SQL lulus**: registrasi Student, admin authorization, RLS antar pengguna, atomisitas fasilitas/booking/items, notifikasi, approval, cancellation, pickup/return dan jadwal.
- **28 pemeriksaan tahap/guard/regresi lulus**, termasuk reproduksi kegagalan kolasi Inggris dan perbaikan pengurutan portabel.
- Perubahan grant, policy, default dan fungsi yang tidak sesuai tetap ditolak; penggantian state/snapshot/timestamp atau trigger aktif sebagian juga ditolak.
- Kegagalan setelah perubahan fungsi/trigger/grant membatalkan seluruh transaksi.
- Dua approval konkuren pada slot sama: hanya satu berhasil, yang lain ditolak app_room_conflict setelah menunggu lock.
- Rollback/reactivation berikutnya tetap bekerja setelah terdapat akun dan booking. Fingerprint seluruh tabel bisnis/Auth yang dibandingkan tidak berubah; snapshot asli tetap sama.
- Migration ulang dan reactivation berulang pada state yang tidak sesuai tetap ditolak.

### Laravel tanpa driver PostgreSQL

PASS: **29 tests, 117 assertions**, PHP 8.4.27, dengan pdo_pgsql dan pgsql dinonaktifkan. Runtime aplikasi tetap Supabase Auth + REST API + RPC; tidak ada Demo Mode yang ditambahkan kembali.

Server PostgreSQL pengujian sudah dihentikan.

## Instruksi eksekusi manual

1. Gunakan file **004 versi revisi dari paket ini** dan verifikasi checksum file bila perlu. Siapkan backup sesuai kondisi terbaru serta role administratif pemilik objek yang sama dengan instalasi awal.
2. Baca status melalui SQL Editor pada project yang benar:

```sql
select status, applied_at, rolled_back_at
from campus_private.https_transition_state;
```

Harus ada tepat satu baris rolled_back dengan timestamp tersedia.

3. Jalankan **seluruh 202611260004_reactivate.sql** sebagai satu batch, dengan BEGIN, semua guard, lock dan COMMIT tetap utuh.
4. Sesudah sukses, jalankan **202611260002_verification.sql** secara terpisah. Hasil yang diharapkan: verification_passed dan status applied.
5. Jika masih ada penolakan drift, hentikan dan audit per objek. Jangan mengganti hash, mengubah status manual, menonaktifkan RLS atau menghapus objek agar script lolos.
6. Lakukan smoke test pada lingkungan yang disetujui setelah verification diterima: Register/Login, booking, approval, pickup/return dan notifikasi.

Migration 001 dan rollback 003 tidak menjadi bagian dari batch reactivation. Keduanya tetap disimpan untuk tujuan masing-masing dan tidak diubah pada perbaikan ini.

## File yang berubah

- Direvisi: supabase/review/202611260004_reactivate.sql — pengurutan metadata eksplisit memakai C pada kedua guard.
- Direvisi: tests/Sql/reactivation_structure.sql — query referensi memakai aturan canonicalization yang sama.
- Direvisi: tests/Sql/run_reactivation_cycle.py — regresi lintas kolasi ditambahkan.
- Ditambahkan: laporan ini; laporan reactivation sebelumnya diberi penunjuk ke diagnosis terbaru.
- Tidak diubah: migration 001, rollback 003, verification 002, runtime PHP, konfigurasi Auth/REST/RPC, .env CloudPanel dan backup asli.

## Sumber teknis

[PostgreSQL 17 — Collation Support](https://www.postgresql.org/docs/17/collation.html) menjelaskan bahwa ORDER BY memakai kolasi ekspresi, dan bahwa COLLATE dapat menetapkan aturan pengurutan per operasi. Hasil diagnosis di atas juga dibuktikan langsung dengan metadata production READ ONLY dan reproduksi lokal.

Tidak ada reactivation production, penghapusan tabel/data, pelemahan guard, penonaktifan RLS, push atau deployment yang dilakukan.
