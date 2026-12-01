# CampusSpace — backup sebelum SQL Transition

Status: backup dan uji restore terisolasi berhasil. Branch tetap `development/supabase-https-refactor`. Tidak ada SQL Transition, perubahan production, penghapusan data, push atau deployment.

## Lokasi dan integritas backup

Folder lokal yang diabaikan Git:

`C:\Users\My ASUS\OneDrive\Documents\GitHub\rkky-website\backups\supabase-pre-transition-20261126-214703`

Arsip utama: `campusspace-public-campus_private.dump`.

- Ukuran: **69.060 bytes** (sekitar 67,44 KiB).
- SHA-256: `e96f59d349f04c2f9fac8ff101ef841c2df0428e73dffbb90a4b6cbfdb0743e7`.
- Server sumber PostgreSQL 17.11; pg_dump/pg_restore portable 17.12.
- Backup memakai konfigurasi PostgreSQL pada .env lokal, TLS sesuai konfigurasi, serta transaksi REPEATABLE READ READ ONLY. Dump dan inventaris memakai satu exported snapshot yang sama.
- Password hanya diteruskan dalam environment proses sementara. Tidak ada password atau API key di argumen perintah, output, atau artefak backup yang diperiksa. File .env tidak disalin.

`/backups/` ditambahkan ke .gitignore sebelum backup dibuat. Arsip, SQL hasil decode, inventaris, log lokal dan checksum tetap di folder ignored tersebut; tidak ditambahkan ke Git.

## Cakupan logical backup

Arsip custom-format pg_dump mencakup schema **public** dan **campus_private**, data, ownership, grants/revokes, default privileges, enum/types, sequence, fungsi/RPC, trigger dalam kedua schema, constraints, indexes, policies serta pengaktifan RLS. Tidak digunakan opsi yang menghilangkan owner, ACL atau data. Large objects juga diminta dalam dump; inventaris sumber mencatat jumlahnya nol.

Inventaris sumber mencatat:

| Kelompok | Jumlah |
| --- | ---: |
| Tabel | 10 |
| Sequence | 1 |
| Fungsi | 17 |
| Constraints | 53 |
| Policies RLS | 7 |
| Tabel dengan RLS aktif | 10 |
| Trigger CampusSpace pada auth.users | 1 |
| Event trigger terkait fungsi public | 1 |
| Default privilege entries | 6 |

Data katalog, booking, equipment, loans, profiles, private.users dan private.notifications berjumlah nol pada snapshot. `public.migrations` mempunyai **2 baris**, dan data ini ikut dipulihkan. `auth.users` berjumlah nol; data schema auth tidak diekspor.

## Inventaris dependency lintas schema

- `auth.users` mempunyai trigger aktif **campus_profile_after_auth**, yang memanggil **campus_private.sync_profile()**. Definisi dan enabled state disimpan dalam `campusspace-auth-triggers.sql`, karena trigger pada schema auth tidak termasuk dump yang memilih public/campus_private saja.
- Kebijakan/fungsi CampusSpace memakai **auth.uid()**. Definisi helper dan metadata kolom auth.users dicatat pada `external-auth-dependencies.json`. Pada Supabase development, gunakan layanan Auth bawaan platform. Pada uji PostgreSQL biasa digunakan tabel Auth minimal dan helper yang dicatat, tanpa menyalin data Auth.
- Event trigger **ensure_rls** memanggil **public.rls_auto_enable()**. Definisi event trigger, tag, owner dan enabled state dicatat pada `campusspace-event-triggers.sql`. Fungsi callback ikut dalam arsip utama. Event trigger ini tidak muncul dalam TOC dump dua schema, sehingga disimpan terpisah.
- Foreign key lintas public/campus_private, policy dependencies, owner/grantee roles, role memberships dan installed extensions dicatat dalam `inventory.json`. Role passwords tidak dibaca atau diekspor.
- Function body SQL/PLpgSQL tidak selalu membentuk dependency katalog yang lengkap. Karena itu, selain pg_depend, disimpan definisi fungsi lengkap dan daftar qualifier tekstual untuk review; qualifier dapat merupakan alias dan bukan dependency schema. Restore lokal membuktikan kebutuhan schema aplikasi dapat dipenuhi dengan Auth prerequisites minimal pada PostgreSQL 17.

Ini merupakan backup aplikasi, bukan salinan penuh semua layanan Supabase. Data managed Auth/Storage/Vault, password role, API keys, pengaturan project, SMTP dan file Storage tidak termasuk. Metadata extension dicatat sebagai prasyarat; extension platform tidak dipasang ulang otomatis.

## File penting dalam folder backup

| File | Kegunaan |
| --- | --- |
| campusspace-public-campus_private.dump | Arsip utama schema dan data |
| archive-toc.txt | Daftar isi dari pg_restore --list |
| decoded-backup.sql | Seluruh arsip berhasil dibaca sebagai SQL, termasuk data |
| schema-only.sql | SQL schema untuk inspeksi tanpa mencetak data |
| inventory.json | Inventaris sumber pada snapshot yang sama |
| external-auth-dependencies.json | Auth helper dan bentuk tabel managed yang dibutuhkan |
| campusspace-auth-triggers.sql | Tambahan trigger aplikasi pada auth.users |
| campusspace-event-triggers.sql | Tambahan event trigger untuk pemulihan yang ditinjau |
| verification.json | Hasil 108 pemeriksaan cakupan arsip |
| restore-verification.json | Hasil perbandingan source/hasil restore |
| restored-inventory.json | Metadata hasil restore lokal |
| restore-isolated.ps1 / restore-isolated.py | Utilitas restore khusus loopback, tidak membaca .env |
| inventory-query.sql | Query metadata untuk verifikasi ulang |
| manifest.json / SHA256SUMS.txt | Ukuran, scope, waktu, checksum serta hasil akhir |

Log dan catatan percobaan validasi awal juga dipertahankan untuk audit. Catatan kegagalan awal sudah digantikan oleh verifikasi akhir PASS; tidak ada backup yang dihapus. Pemeriksaan awal yang hanya melihat TOC diperbaiki untuk mengenali CHECK constraints yang memang disimpan inline pada definisi tabel.

## Hasil verifikasi arsip

1. `pg_restore --list` berhasil membaca arsip.
2. Seluruh arsip berhasil di-decode, termasuk bagian data; bukan hanya header atau schema.
3. **108 pemeriksaan objek lulus**, mencakup tabel/data, fungsi, constraints, policies, trigger dan RLS. ACL ditemukan dalam arsip; constraint CHECK diperiksa pada SQL tabel inline.
4. Trigger auth dan event trigger di luar cakupan schema disimpan sebagai pelengkap.
5. Scan nilai password/API key dari konfigurasi lokal tidak menemukan nilainya di artefak.

## Hasil uji restore terisolasi

Arsip benar-benar dipulihkan pada cluster PostgreSQL lokal baru, bind **127.0.0.1:55440**, ke database bernama acak berawalan `campusspace_restore_`. Tidak ada koneksi production yang dipakai untuk restore. Script tidak membaca .env dan membersihkan variabel PG/DB/Supabase dari environment koneksi restore.

Semua kelompok berikut lulus perbandingan:

- Jumlah baris seluruh tabel, termasuk dua baris migrations.
- Schema ownership dan effective grants.
- Kolom/default/NOT NULL, table ownership, effective grants, RLS dan FORCE RLS.
- Definisi fungsi/RPC, signature, owner, grants, SECURITY DEFINER dan konfigurasi.
- Seluruh constraints dan status validasinya.
- Policies RLS, role tujuan, USING dan WITH CHECK.
- Trigger aplikasi, termasuk trigger profil pada auth.users, beserta enabled state.
- Event trigger ensure_rls dan default privileges.

Urutan entri ACL tidak mempunyai arti izin. Dua ACL private yang secara eksplisit berisi hak bawaan owner ekuivalen dengan ACL implisit bawaan owner pada hasil restore; perbandingan memakai hak efektif, bukan teks mentah.

Pada PostgreSQL standar, pemilik event trigger wajib superuser. Harness membuat role placeholder pemilik event trigger sebagai **NOLOGIN SUPERUSER hanya di cluster lokal sementara** untuk mempertahankan owner. Ini bukan instruksi untuk mengubah role pada Supabase. Role lain memakai placeholder NOLOGIN; restore ini menguji schema/data aplikasi dan bukan salinan penuh model role/service Supabase.

Schema public sudah ada dalam database PostgreSQL baru. Hanya entri CREATE SCHEMA public yang dikecualikan lewat TOC list lokal; ACL/comment tetap dipulihkan dan owner disesuaikan dengan inventaris. Arsip asli tidak diubah. Tidak digunakan --clean, DROP, reset atau penghapusan data.

Cluster pengujian sudah dihentikan. Semua data lokal percobaan dipertahankan dalam folder work/ yang ignored. Tidak ada SQL Transition dijalankan, termasuk pada restore lokal ini.

## Prosedur restore ulang pada PostgreSQL development lokal

1. Pastikan berada pada workspace repository, port 55440 kosong dan binary portable tersedia pada `work/pg-isolated/runtime/pgsql/bin`.
2. Periksa checksum arsip terhadap nilai dalam SHA256SUMS.txt. Jika berbeda, hentikan restore dan investigasi.
3. Jalankan dari PowerShell, dengan lokasi backup yang benar:

```powershell
& './backups/supabase-pre-transition-20261126-214703/restore-isolated.ps1'
```

4. Script membuat cluster dan database baru, menyiapkan Auth minimal serta role placeholders lokal, memulihkan arsip dalam satu transaksi dengan exit-on-error, lalu memasang supplemental triggers dan memverifikasi metadata/data.
5. Script menolak port yang sedang digunakan dan tidak menyentuh server yang sudah ada. File backup dibaca tanpa diubah; log dan hasil pengujian berikutnya ditulis ke `work/backup-restore/<run-id>`.
6. Blok finally menghentikan hanya cluster yang dibuat oleh script. Script tidak menghapus cluster, database atau backup.

Script ini sengaja tidak menerima URL/host production atau mengambil kredensial dari .env. Restore ke Supabase development terpisah menggunakan prosedur di bawah, bukan mengubah parameter loopback script ini.

## Persiapan restore ke Supabase development terpisah

1. Siapkan project Supabase development baru dengan identitas project yang berbeda dari sumber. Simpan koneksi target terpisah; **jangan memakai .env lokal sumber untuk perintah restore**.
2. Review metadata owner/grantee roles, extensions, auth.uid(), auth.users dan dependency lintas schema. Gunakan Auth bawaan platform; jangan jalankan local-postgres-prerequisites.sql pada Supabase, jangan membuat ulang managed schemas atau role platform.
3. Periksa collision pada schema public, rls_auto_enable, event trigger ensure_rls dan objek aplikasi. Target harus bersih dari objek/data aplikasi. Bila ada konflik, hentikan dan review; jangan menggunakan --clean, DROP atau menimpa objek otomatis.
4. Siapkan TOC list target yang ditinjau. public sudah ada; pertahankan owner/grants/comment yang sesuai dan tinjau perbedaan platform secara eksplisit. Jangan mematikan RLS atau membuang ACL agar restore terlihat berhasil.
5. Operator yang sah memakai koneksi **development** dengan pg_restore --exit-on-error --single-transaction dan TOC list yang disetujui. Jangan menyalin password ke argumen/URL/log. Owner/grants yang tidak dapat dipulihkan memerlukan review; jangan diam-diam menambahkan --no-owner/--no-privileges.
6. Pulihkan trigger campus_profile_after_auth setelah schema/fungsinya tersedia, hanya bila belum ada. Jika ada, bandingkan definisi dan enabled state terlebih dahulu. Schema auth dan data user bawaan tidak diganti.
7. Tinjau ensure_rls secara terpisah. Jika platform sudah menyediakannya, bandingkan definisinya dan jangan membuat duplikat atau mengubah privilege role platform. Supplemental event trigger disediakan untuk pemulihan oleh administrator yang berwenang.
8. Jalankan query inventaris read-only di target dan bandingkan row counts, function definitions, constraints, policies/RLS, owner/grants/default privileges serta triggers. Backup saat ini memiliki nol Auth users, sehingga tidak ada akun lama yang harus diimpor.
9. Setelah verifikasi restore diterima, akun baru dapat dibuat pada development melalui Register untuk smoke test aplikasi. Penerapan SQL Transition merupakan langkah terpisah yang belum dijalankan dan tidak termasuk prosedur backup ini.

## Sumber teknis

[Dokumentasi pg_dump PostgreSQL 17](https://www.postgresql.org/docs/17/app-pgdump.html) menjelaskan format arsip, pemilihan schema dan batas dependency. [Dokumentasi backup/restore Supabase](https://supabase.com/docs/guides/platform/migrating-within-supabase/backup-restore) menjelaskan bahwa penyesuaian pada managed schemas seperti Auth perlu ditangani terpisah. Untuk project ini, objek tersebut telah diinventarisasi dan diuji pada restore lokal.
