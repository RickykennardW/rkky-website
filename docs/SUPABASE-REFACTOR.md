# Laporan refactor CampusSpace — 26 November 2026

## Pembaruan audit database dan SQL

Audit terbaru user: auth.users=0, profiles=0, campus_private.users=0; akun testing lama sudah dihapus dengan persetujuan. Tidak perlu migrasi akun lama. Kolom required_facilities belum tersedia. **Laporan dan checklist SQL terbaru ada di SUPABASE-SQL-TRANSITION.md**, termasuk 53 pemeriksaan perilaku PostgreSQL, konkurensi dan rollback yang sudah lulus. Bagian audit awal di bawah dipertahankan sebagai riwayat; angka dua akun dan prasyarat fasilitas lama sudah digantikan oleh pembaruan ini.

## Status dan batas pekerjaan

Perubahan berada lokal pada branch development/supabase-https-refactor dari checkout main yang bersih. Tidak ada push, deploy, koneksi database production, migration production, perubahan UUID, reset password atau penghapusan data Supabase. SQL dalam supabase/review adalah bahan review, sudah diuji lokal dan belum dieksekusi di production. Status akhir adalah kandidat refactor lokal, belum dinyatakan siap production.

## Audit source code dan dependency lokal

Audit mencakup controller, request, model, service, policy, route, konfigurasi, tiga migration Laravel, SQL baseline, seed, notification, demo, workflow dan test lama. Sebelumnya seluruh katalog memakai Eloquent SQL; Accounts menyimpan password di campus_private.users; DatabaseActor menyuntikkan JWT claim lewat set_config pada transaksi PDO; Reservations dan Inventory mengeksekusi RPC melalui DB facade. Notifikasi menggunakan database channel Laravel. Readiness dan deployment mengharuskan PostgreSQL serta menjalankan migrate. Composer mewajibkan ext-pdo_pgsql. Demo Mode mengganti auth, routes dan data aplikasi.

Lingkungan lokal: PHP 8.4.27, Composer 2.10.2, Node 22.22.2; vendor dan node_modules tersedia. Tidak ditemukan executable psql atau Docker, sehingga integrasi SQL terisolasi belum dijalankan. Tidak ada AGENTS.md yang ditemukan melalui pencarian repository dan parent langsung.

## Perubahan arsitektur

- Client Laravel HTTP terpusat memakai HTTPS Supabase, publishable key dan bearer token pengguna. Redirect dinonaktifkan, TLS verification dipertahankan, timeout dibatasi. Response error disanitasi; write tidak diulang otomatis karena status commit saat timeout bisa tidak diketahui.
- AuthSession menangani signup, login, pemeriksaan identitas lewat Auth API, refresh token, logout dan konfirmasi email. Token disimpan pada session server terenkripsi; refresh diserialkan melalui session blocking. Role hanya dibaca dari profiles, bukan user metadata/input.
- ReadQuery menerjemahkan filter menjadi PostgREST, memakai embedded relations dan pagination/count server. Model lama dipertahankan untuk cast dan tampilan Blade; HttpReadModel menolak koneksi database langsung. Private schema tidak diakses melalui REST.
- Availability, Reservations, Inventory memakai RPC HTTPS. Sepuluh fungsi baseline dipetakan sesuai signature SQL repository. Booking + required_facilities menggunakan satu RPC pembungkus agar tetap satu transaksi. Advisory lock dan validasi bentrok tetap berada pada database.
- Notifikasi melalui list_notifications dan mark_notifications_read yang membatasi pemilik berdasarkan auth.uid(). Draft SQL mempertahankan inbox lama dan membuat inbox baru yang tidak tergantung private.users. Trigger status dan pickup membuat notifikasi dalam transaksi database.
- Monitoring mahasiswa memakai room_schedule agar interval okupansi booking lain dapat ditampilkan tanpa membocorkan pemilik, judul atau booking ID. Admin tetap memakai baca bookings dengan RLS.
- Homepage publik baru di /, dashboard terlindungi di /dashboard. Fitur guest menuju login. Katalog, history, booking, approval, pickup/return, scheduling, planner dan monitoring tetap memiliki routes.
- Demo controller/service/routes/UI, fictional seed dan pengujian demo dilepas dari source lokal. Tidak ada data Supabase yang dihapus. Seeder default sekarang tidak menulis data.
- Workflow main diperbarui untuk tests dan build sebelum deploy, tanpa driver PostgreSQL. Deployment tidak menjalankan migrate atau menulis APP_KEY/.env. Provisioner lama sengaja dinonaktifkan.

## Status identitas terbaru

Tidak ada migrasi akun lama. Berdasarkan audit terbaru user, auth.users, public.profiles dan campus_private.users semuanya kosong. Pengguna baru memakai halaman Register; trigger SQL selalu membuat profil Student. Admin hanya boleh ditetapkan melalui tindakan DBA yang sah, bukan metadata/input registrasi.

## Audit RPC dan SQL migration untuk review

Sumber yang diperiksa: supabase/migrations/20261111000100_campusspace.sql dan database/migrations/2026_11_13_000000_enforce_booking_facilities.php. Signature live belum dapat diasumsikan identik.

| RPC | Parameter utama | Otorisasi sumber |
| --- | --- | --- |
| resource_availability | p_start, p_end | auth.uid wajib; hanya status ketersediaan |
| room_schedule | p_room, p_start, p_end | auth.uid wajib; interval maksimal 31 hari |
| create_booking | room, judul, deskripsi, peserta, panitia, waktu, items, planner | auth.uid sebagai pemilik; advisory transaction lock |
| cancel_booking | p_booking | pemilik, pending |
| review_booking | p_booking, p_approve, p_reason | is_admin; validasi ulang dalam lock |
| save_room | id, data ruangan, layout, facilities | is_admin; lock dan proteksi alokasi |
| save_equipment | id, nama, kategori, deskripsi, total, unusable, status | is_admin; lock dan proteksi stok |
| record_pickup | p_booking | is_admin; window waktu dan stok |
| record_return | p_booking, p_items, p_note | is_admin; validasi jumlah, stok dan status atomik |
| complete_room_booking | p_booking | is_admin; booking berakhir dan tanpa item |

File identity_rpc_audit.sql memeriksa definisi/signature, SECURITY DEFINER, search_path, EXECUTE anon/authenticated, grants tabel termasuk migrations, RLS dan event trigger rls_auto_enable. Baseline membatasi EXECUTE ke authenticated dan memakai search_path kosong; admin RPC memeriksa role dari profiles. Izin live harus ditinjau sebelum klaim aman.

Draft 202611260001_https_transition.sql menambahkan wrapper booking+fasilitas, trigger profil aman, private inbox baru, trigger notifikasi dan RPC inbox. Prasyarat: baseline dan migration fasilitas sudah diterapkan, trigger campus_profile_after_auth ada, tipe notifiable lama cocok. Tidak boleh menjalankan ulang baseline terhadap schema existing. Draft bersifat sekali jalan dan belum diuji dengan PostgreSQL; wajib review definisi aktual, ownership, ACL dan dependency terlebih dahulu. Tidak ada grant SELECT anon, pemadaman RLS atau exposure private schema baru.

## Konfigurasi .env yang diperlukan

SUPABASE_URL=https://<project-development>.supabase.co dan SUPABASE_PUBLISHABLE_KEY=<publishable key>. SUPABASE_SECRET_KEY opsional dan tidak pernah digunakan oleh alur normal. Jangan awali secret dengan VITE_. APP_KEY production harus dipertahankan. Production menggunakan APP_ENV=production, APP_DEBUG=false, APP_URL=https://rkky.my.id, SESSION_DRIVER=file, SESSION_ENCRYPT=true, SESSION_SECURE_COOKIE=true, CACHE_STORE=file, QUEUE_CONNECTION=sync. DB_* lama tidak digunakan oleh request aplikasi; jangan menghapus nilai production secara otomatis. Email verification mengikuti Supabase; CAMPUSSPACE_VERIFY_EMAIL dan CAMPUSSPACE_DEMO_MODE tidak dipakai.

## Pengujian lokal dan security audit

- 29 tests, 117 assertions lulus pada PHP 8.4.27, termasuk saat pdo_pgsql dan pgsql dinonaktifkan melalui ini khusus task. HTTP tests melarang request di luar fake dan koneksi DB.
- Cakupan: homepage/guest protection; register tanpa role input; login; token rotation dan invalid refresh; logout; konfirmasi email; admin authorization; katalog ruangan; seluruh halaman fitur pada data kosong; detail booking/notifikasi berisi data; penolakan akses booking pengguna lain; satu request atomic booking+fasilitas; RPC review approve/reject, pickup, return, complete; notifikasi read; monitoring mahasiswa tanpa metadata booking; error konflik; penolakan REST tanpa fallback secret; URL tidak aman ditolak. Unit tests aturan interval/peak allocation dan estimasi planner dipertahankan.
- Tes Eloquent dan demo lama diganti dengan suite HTTP. Ini tidak berarti pengujian konkurensi database/RLS nyata telah lulus: belum dijalankan, dan cakupan SQL test lama perlu dibangun kembali di project terisolasi.
- Composer validate, Composer audit, npm audit, build Vite, route cache, compile Blade dan formatting diperiksa. Lima advisori pada http-kernel/mailer/routing diselesaikan dengan lockfile baru; audit Composer dan npm melaporkan nol advisory/vulnerability pada saat pemeriksaan.
- Tidak ada secret yang dicetak. Tidak ada .env yang ditambahkan ke perubahan Git. Client tidak memakai service secret atau meneruskan raw error backend. Tautan email membutuhkan konfigurasi logging server agar token_hash tidak dicatat (lihat deployment.md).

## Risiko dan verifikasi yang belum selesai

1. SQL draft belum dieksekusi/diuji parser PostgreSQL; signature, foreign key embed PostgREST (bookings_user_id_fkey) dan computed relation equipment_loans harus cocok dengan live schema.
2. Tidak ada akun lama yang perlu diimpor; registrasi baru perlu smoke test pada Supabase development.
3. RLS nyata, anon denial, dua pengguna berbeda, role escalation, race approval booking bersamaan, rollback facility validation, serta loss/return stock harus diuji di project development terisolasi.
4. Email delivery/SMTP, allowed URLs, verifikasi dan kebijakan password Supabase perlu diuji manual.
5. Monitoring melakukan request schedule per ruangan; scheduling mengecek beberapa window secara berurutan. Uji latensi/rate limit dengan volume nyata. Filter whereHas memakai daftar ID dan perlu perhatian untuk katalog sangat besar. ReadQuery pagination/count memakai server; bulk reads untuk planner tetap perlu skala realistis.
6. Visual mobile/desktop belum diperiksa melalui browser; automated render Blade dan CSS build sudah lulus.
7. Sintaks Bash deployment sudah lulus bash -n; workflow belum dijalankan di GitHub atau server; readiness HTTPS tidak membuktikan schema/RPC lengkap. Jangan merge/deploy sebelum seluruh gerbang diselesaikan.

## Checklist deployment

- [x] Branch development terpisah; tidak ada push main/deploy/migration production.
- [x] Runtime HTTP/Auth/RPC; session terenkripsi; role dari database.
- [x] Demo source/seed dilepas tanpa perubahan data asli.
- [x] Tests lokal tanpa driver PostgreSQL dan audit dependency lulus.
- [ ] DBA memverifikasi identitas lama, RPC live, policies, grants migrations dan rls_auto_enable.
- [ ] Backup/snapshot privat dan rencana pemulihan ditinjau.
- [ ] Review SQL dan latihan migration pada Supabase development terisolasi.
- [ ] Import identitas disetujui dan semua UUID/role/relasi diverifikasi.
- [ ] Integration RLS dan konkurensi booking/approval/stok lulus; SQL rollback diuji.
- [ ] Email template, allowed URLs, SMTP dan logging callback diperiksa.
- [ ] UI mobile/desktop dan flow student/admin diterima.
- [ ] CloudPanel PHP-FPM/CLI, cURL, ownership storage, HTTPS dan .env diperiksa.
- [ ] Persetujuan migration production terpisah, lalu pelaksanaan manual oleh DBA.
- [ ] Review PR/merge disetujui; CI dan build lulus pada GitHub.
- [ ] Sesudah deployment yang disetujui: periksa release health, homepage, login, booking, approval, pickup/return dan notifikasi.

## Sumber teknis

Auth email token exchange mengikuti dokumentasi resmi Supabase: https://supabase.com/docs/guides/auth/passwords . Definisi RPC CampusSpace diaudit dari SQL repository, bukan diasumsikan dari dokumentasi generik.

## Inventaris file lokal

### Ditambahkan

- `app/Models/HttpReadModel.php`
- `app/Services/Supabase/AuthSession.php`
- `app/Services/Supabase/Client.php`
- `app/Services/Supabase/ReadQuery.php`
- `config/supabase.php`
- `docs/SUPABASE-REFACTOR.md`
- `resources/views/home.blade.php`
- `supabase/review/202611260001_https_transition.sql`
- `supabase/review/identity_rpc_audit.sql`
- `tests/Http/SupabaseTest.php`

### Diubah

- `.env.example`
- `.github/scripts/deploy-campusspace.sh`
- `.github/scripts/provision-production-env.php`
- `.github/workflows/deploy.yml`
- `.gitignore`
- `README.md`
- `app/Http/Controllers/AdminController.php`
- `app/Http/Controllers/AuthController.php`
- `app/Http/Controllers/BookingController.php`
- `app/Http/Controllers/CatalogController.php`
- `app/Http/Controllers/DashboardController.php`
- `app/Http/Controllers/MonitoringController.php`
- `app/Http/Controllers/NotificationController.php`
- `app/Http/Controllers/PlannerController.php`
- `app/Http/Controllers/SchedulingController.php`
- `app/Http/Requests/StoreBookingRequest.php`
- `app/Models/Booking.php`
- `app/Models/BookingEquipment.php`
- `app/Models/CampusNotification.php`
- `app/Models/Equipment.php`
- `app/Models/EquipmentLoan.php`
- `app/Models/Profile.php`
- `app/Models/Room.php`
- `app/Models/RoomFacility.php`
- `app/Models/User.php`
- `app/Providers/AppServiceProvider.php`
- `app/Services/Availability.php`
- `app/Services/Inventory.php`
- `app/Services/ProductionReadiness.php`
- `app/Services/Reservations.php`
- `composer.json`
- `composer.lock`
- `config/auth.php`
- `config/campusspace.php`
- `config/session.php`
- `database/seeders/DatabaseSeeder.php`
- `docs/deployment.md`
- `phpunit.xml`
- `resources/views/admin/dashboard.blade.php`
- `resources/views/bookings/admin-controls.blade.php`
- `resources/views/components/live-monitoring.blade.php`
- `resources/views/components/sidebar.blade.php`
- `resources/views/dashboard.blade.php`
- `resources/views/layouts/shell.blade.php`
- `routes/console.php`
- `routes/web.php`
- `tests/TestCase.php`

### Dihapus

- `app/Http/Controllers/DemoController.php`
- `app/Notifications/ReservationUpdated.php`
- `app/Services/Accounts.php`
- `app/Services/DatabaseActor.php`
- `app/Services/DemoWorkspace.php`
- `database/seeders/DemoCatalogSeeder.php`
- `resources/views/auth/demo.blade.php`
- `routes/demo.php`
- `supabase/seed.sql`
- `tests/Demo/BladeFeedbackTest.php`
- `tests/Demo/PresentationTest.php`
- `tests/Demo/SchedulingMonitoringTest.php`
- `tests/Feature/AdminCatalogTest.php`
- `tests/Feature/AuthenticationTest.php`
- `tests/Feature/ReservationsTest.php`
- `tests/Feature/SchedulingMonitoringTest.php`

