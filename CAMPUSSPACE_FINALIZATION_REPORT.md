# CampusSpace — hasil integrasi dan Release Readiness

1 Desember 2026 • branch lokal development/supabase-integration • keputusan **BLOCKED untuk production**. Status ini dapat diperbarui setelah uji dengan akun yang diotorisasi. Laporan ini memisahkan bukti runtime lokal, PostgreSQL terisolasi, dan Supabase asli.

## 1. Executive Summary

Bug kontrak PostgREST diperbaiki. Query ringkasan dashboard hanya mengambil ID, status, waktu dan nama ruang. Pengujian schema/behavior lokal dan regresi tanpa driver PG lulus. Kesiapan pengguna akhir belum terpenuhi: perlu login Student nyata, identitas Admin terotorisasi, uji SMTP, subscription dan siklus transaksi pada data uji terisolasi.

## 2. Kondisi awal

Homepage dan endpoint health production aktif melalui domain biasa, mode demo, ready=true, release de9bfe4. SHA berbeda dari laporan sebelumnya karena ada commit tim baru. Refactor runtime memakai Laravel 13, PHP 8.4, Blade/Alpine dan API/RPC HTTPS. Node digunakan untuk build.

## 3. Keselamatan Git

Checkpoint fa1241f661590c15c6eb895384aeca1ebb706d00 dipertahankan pada branch development/supabase-https-refactor. Worktree integrasi terpisah. Kedua checksum backup source cocok dan bundle verify lulus. Dump pra-transisi lokal cocok dengan checksum yang sudah diverifikasi pada audit sebelumnya. Siapkan juga backup *terbaru* sebelum perubahan database. Delapan path privat dan file .env lokal tidak diikutsertakan. Server uji memakai APP_KEY sementara tersendiri. Tidak ada bukti baru yang memastikan APP_KEY produksi bocor; audit ini tidak merotasi key.

## 4. Perbaikan REST

Proyeksi booking detail memakai loans → booking_equipment → equipment. Proyeksi loan admin memakai item booking_equipment → equipment dan booking → profile. DTO mengeluarkan equipment/booking pada properti lama agar Blade tetap dapat menggunakannya. GET nol baris pada ketiga proyeksi asli yang diperbaiki menghasilkan 401 / 42501 untuk anon, sesuai privilege. Sebelumnya detail menghasilkan 400 / PGRST200 saat perencanaan. Pengujian ini membuktikan hilangnya kesalahan relationship pada request tersebut. Hidrasi data nyata terautentikasi masih perlu diuji; hidrasi fixture terisi lulus.

## 5. Authentication dan error handling

Signup hanya menerima nama dan kredensial; token disimpan dalam sesi terenkripsi pada server. Login baru meregenerasi ID sesi dan membuang ID lama. Refresh token memperbarui token dalam session yang sama agar halaman aktif mempertahankan CSRF. Auth/user dan profil harus memiliki UUID yang sama; role berasal dari profiles. Admin diarahkan ke dashboard Admin. Logout menginvalidasi session lokal. Guest dapat kembali ke homepage dari formulir. Opsi “Ingat saya” yang tidak didukung dihapus.
Kesalahan input Auth kembali ke form dengan pesan aman, invalid refresh mengakhiri sesi, kegagalan profil sementara mempertahankannya. Kesalahan query GET memberi respons HTTP tanpa redirect-back. 403/404/409, 429 dengan Retry-After, gangguan provider, timeout dan koneksi dipisahkan. Request tulis tidak diulang otomatis. Log berisi nama endpoint tetap, status dan kategori PostgREST terpilih.

## 6. Integrasi kerja tim

Origin/main de9bfe4ae7311ef4549b9c1bd560da7182a88d31 merupakan ancestor commit implementasi. Perubahan daftar booking, simplifikasi dashboard, SDK/lockfile frontend, mekanisme sinyal monitoring dan migrasi historis tim dipertahankan. Untuk Supabase nyata gunakan SQL terpisah yang direview; migration Laravel lama tidak dijalankan oleh deployment.

## 7. Penyelesaian konflik

- AppServiceProvider mempertahankan guard HTTP. Tambahan upstream pada provider adalah menonaktifkan konfigurasi realtime khusus mode lama dan tidak dibutuhkan pada runtime baru.
- config/campusspace.php dan .env.example mempertahankan flag Realtime; URL dan publishable key menggunakan config Supabase tunggal.
- README, deployment.md dan provisioner memakai prosedur HTTPS dan prasyarat Realtime. Provisioner tidak menulis .env.
- phpunit.xml mempertahankan fake Supabase dan mematikan Realtime selama tes yang tidak mengujinya.
- Komponen monitoring mempertahankan event dan status koneksi tanpa aksi “sample”. Dashboard mempertahankan perubahan tim yang menghapus CTA ketika pengguna sudah login.
- Tes DB lama SchedulingMonitoringTest mengalami modify/delete. Assertion perubahan sinyal dari ruang dan booking dipindahkan ke tests/Sql/realtime.sql, dengan kebijakan SELECT authenticated. Snapshot monitoring dan privasi Student diuji di suite HTTP.
- Perubahan UI bookings/index.blade.php diterapkan dari main. Tidak ada pemilihan seluruh versi satu sisi untuk semua konflik.

## 8. Status fitur

| Fitur | Bukti | Batas |
|---|---|---|
| Homepage, Register, Login, proteksi guest | PASS browser dan HTTP lokal | Pengiriman email dan autentikasi interaktif terpisah |
| Dashboard Student, history, ringkasan aktif/mendatang, notifikasi | PASS tes Laravel dan proyeksi REST baca-saja | Sesi Student asli menunggu login manual |
| Katalog, ruangan/fasilitas, peralatan dan admin | PASS render mock, kontrak RPC terlihat di katalog SQL | CRUD bersama BLOCKED |
| Booking, kapasitas/fasilitas, konflik, approval/reject/cancel, pickup/return/complete | PASS behavior PostgreSQL terisolasi termasuk race approval | Siklus dua akun asli BLOCKED |
| Scheduling dan Room Planner | PASS suite lokal dan route inspection | Rekomendasi berbasis aturan, belum diuji dengan jadwal akun asli |
| Notifikasi dan pembatasan akses | PASS SQL: owner inbox, read/unread, status, pickup, submission dan return | Trigger tambahan hanya terpasang di cluster uji |
| Live Monitoring | PASS pengujian sumber sinyal SQL dan lifecycle JS dengan SDK palsu | Socket cloud dua sesi NOT TESTED |

## 9. Realtime

Satu subscription per shell terautentikasi. POST same-origin dengan CSRF dan middleware auth/verified mengembalikan hanya access token dan expiry dengan no-store. SDK tidak menyimpan sesi di localStorage. Token diperbarui sebelum kedaluwarsa. Subscription mendengar UPDATE pada singleton yang hanya memuat timestamp. Browser menggabungkan sinyal berdekatan; tampilan daftar yang sesuai memuat ulang data melalui RLS, monitoring mengambil snapshot pengguna, formulir tidak dipaksa submit. Komponen melepas channel dan timer saat halaman dibongkar. Poll interval monitoring dipakai saat koneksi fallback. Status SUBSCRIBED masih memerlukan pembuktian delivery aktual dengan publication dan dua akun.
SQL baru memberi SELECT hanya kepada authenticated dan tidak mempublikasikan booking, profil, inbox atau payload DELETE. Waktu aktivitas agregat terlihat bagi pengguna berizin. Pertimbangkan volume kontensi pada singleton jika trafik meningkat.

## 10. Penghapusan Demo Mode

Checkpoint menghapus controller, routes, service, seeder dan UI demo. Integrasi mempertahankan empty states dan memakai normal mode pada health/deploy. Source historis dan fixture SQL pengujian berbeda dari runtime aplikasi. Production saat ini masih melayani release lama.

## 11. UI/UX

Homepage, login, register dan tujuan guest dashboard diuji di Chrome pada 390/820/1440 px. Ada h1, tanpa overflow horizontal atau error console pada navigasi tersebut. Tombol Beranda diperbaiki, respons kegagalan Supabase memiliki halaman dengan tindakan kembali. Review interaksi form admin, menu mobile setelah login dan notifikasi realtime dengan data asli belum selesai.

## 12. Database dan RLS

Audit live dalam transaksi READ ONLY. Tujuh tabel aplikasi: RLS aktif, satu policy per tabel, indeks tersedia, anon tidak memiliki SELECT, authenticated memiliki SELECT tanpa grant INSERT/UPDATE/DELETE langsung. FK aktual loan melalui booking_equipment. Tabel users, notifications, auth_notifications dan https_transition_state di schema privat tidak memberi hak baca/tulis langsung ke kedua role. RPC bisnis yang diperiksa bersifat SECURITY DEFINER dengan search_path kosong, EXECUTE authenticated dan tanpa EXECUTE anon. Fungsi relationship equipment_loans(bookings) invoker. Trigger sinkronisasi profil aktif. Ada satu profil Student.
Catatan platform: public.migrations memiliki table grants yang luas dengan RLS aktif dan nol policy; rls_auto_enable juga tampak executable oleh anon. Keduanya berbeda dari RPC bisnis. Review ownership dan perubahan default platform tersendiri sebelum mengubah ACL. Uji isolasi SQL mencakup pembatasan owner, role, constraint, validasi konflik, jumlah pinjaman dan rollback.
State HTTPS asli applied. Tabel signal belum ada dan belum terdaftar di publication. Publication supabase_realtime tersedia dan mengizinkan UPDATE. Paket baru 202612010000–002 memuat preflight, migration dan rollback. Rollback memutus publication, grants dan trigger baru; mempertahankan inbox dan singleton untuk audit. Jangan mengulang transition HTTPS atau menggunakan migration sinyal Laravel lama bersamaan dengan paket ini.

## 13. Email authentication

GET auth/v1/settings berhasil; mailer_autoconfirm=true dan disable_signup=false. Readiness produksi menolak auto-confirm. Custom SMTP/Purelymail, delivery, Site URL, redirect allowlist dan log redaction callback belum terverifikasi. Prosedur ada di docs/deployment.md. Registrasi publik production ditahan sampai email confirmation end-to-end dibuktikan. Tidak ditemukan alur reset password dalam route aplikasi yang diuji.

## 14. CloudPanel

Pemeriksaan SSH read-only: SHA sama dengan health, CLI PHP 8.4.28, cURL dan OpenSSL aktif, Composer 2.10.3. APP_KEY, URL Supabase dan publishable key ada (hanya presence). APP_URL HTTPS dan secure cookie efektif. Enkripsi session pada config cache release lama false. Production membutuhkan SESSION_ENCRYPT=true. Symlink current untuk release atomik belum disiapkan. Respons HTTPS membuktikan vhost berjalan, bukan daftar extension PHP-FPM atau outbound dari pool baru. Verifikasi izin dan realpath/FPM dalam latihan cutover.

## 15. GitHub Actions dan rollback

Workflow main/PR menguji Laravel tanpa driver PG, membangun frontend dan menguji JS. Job SQL terpisah memakai cluster lokal runner Windows. Job deploy bergantung pada kedua job dan event main yang diizinkan, artifact memakai SHA. SSH strict host checking. Script memeriksa tip main dua kali, membangun direktori release terpisah, memakai .env/storage persisten, memeriksa readiness lalu mengalihkan symlink current secara atomik. Jika health SHA/mode/konten gagal setelah switch, pointer dikembalikan dan health lama diperiksa. Commit baru belum dipush, jadi workflow dan rollback belum dijalankan pada runner/host produksi. Uji staging termasuk kehilangan proses di sekitar cutover sebelum approval.

## 16. Automated testing

| Status | Pemeriksaan | Hasil |
|---|---|---|
| PASS | PHPUnit PHP 8.4 tanpa pgsql/pdo_pgsql | 35 tests, 143 assertions; layanan HTTP difake, unit dan role guard ikut diuji |
| PASS | PostgreSQL portable 17, localhost privat | Preflight → transition → verification → behavior → repeat guard → concurrent approval → signal preflight/install/behavior/retire → rollback + verifikasi fingerprint |
| PASS | JS lifecycle | 1 tes dengan SDK tiruan, identity sebelum subscribe, filter, status, deduplikasi dan cleanup |
| PASS | Static/build | Lint PHP, JS syntax, Bash syntax, Composer validate, 45 route nonvendor, Blade cache, npm ci, Vite build |
| PASS | Dependency audit | Composer locked advisories/abandoned kosong setelah retry IPv4; npm audit --omit=dev tanpa vulnerability yang dilaporkan |

## 17. Live integration testing

PASS hanya untuk Auth settings, audit schema/RPC/privilege, penerimaan struktur query hingga pemeriksaan izin. Kontrak booking kosong/terisi dengan JWT asli, signup/refresh/logout asli serta transaksi Student/Admin belum dinyatakan PASS. Belum ada Admin yang diotorisasi. Tidak ada penulisan di Supabase asli selama tahap ini.

## 18. Browser testing

Guest /, /login, /register → 200; /dashboard → /login → 200. Browser nyata diuji pada server integrasi dengan session file, APP_KEY lokal sementara dan kedua driver PG nonaktif. Pengujian ini belum membuktikan autentikasi Student/Admin.

## 19. Git dan inventaris

Branch development/supabase-integration; commit implementasi 79401e2a1ba125bd757cdfdc8e9e56a98887851b, dengan parent checkpoint melalui commit perbaikan REST. Commit dokumentasi setelahnya hanya merekam bukti. Inventaris lengkap dibanding origin/main terlampir di akhir. Pemindaian staged path dan byte memeriksa material private key, token dan nilai sensitif dari environment lokal. Tidak ada file backup privat atau environment nyata dalam kandidat.

## 20. Release Readiness

| Area | Status | Keputusan |
|---|---|---|
| Kode / build lokal | PASS | Siap untuk review integrasi |
| Auth dan CRUD nyata dua peran | BLOCKED | Perlu login manual dan data uji yang diotorisasi |
| RLS dan transaksi | PASS terisolasi | Hak runtime nyata tetap perlu validasi dengan JWT |
| Realtime cloud | BLOCKED | Memerlukan pemasangan SQL dan dua sesi |
| Email | BLOCKED | Auto-confirm aktif; SMTP/delivery belum dibuktikan |
| CloudPanel | WARNING | Enkripsi session lama off, symlink belum disiapkan, latihan rollback pending |
| Migration | PASS terisolasi | Backup aktual baru dan persetujuan sebelum aplikasi SQL |
| Actions untuk SHA integrasi | NOT TESTED | Belum publish |
| Deployment | BLOCKED | Jangan push/merge main atau cutover saat ini |

## 21. Satu checklist tindakan manual

1. Masukkan akun Student yang sudah ada langsung di browser lokal. Verifikasi masuk, dashboard, katalog, logout dan guest redirect. Jangan kirim password ke chat.
2. Sediakan proyek development terisolasi dengan Student dan Admin yang disetujui. Untuk test tulis, setujui satu batch ruangan/peralatan berlabel QA, tiga booking untuk jalur approve/reject/cancel, pickup/return serta dua sesi untuk notifikasi dan subscription. Pertahankan data lama. Persetujuan ini belum diberikan.
3. DBA: buat backup terbaru dan uji restore. Review grants, SQL sinyal, dampak privilege dan rollback. Terapkan terlebih dahulu di development setelah persetujuan. Jika perlu Admin baru, tetapkan melalui DBA pada UUID akun yang dikonfirmasi dan diotorisasi, bukan metadata signup.
4. Operator Supabase: konfigurasi SMTP resmi, Site URL HTTPS dan callback; aktifkan email confirmation dan uji sekali dengan alamat yang diotorisasi. Pastikan token_hash tidak ditulis ke access log.
5. Operator CloudPanel: periksa enkripsi session, root current/public, shared directories, APP_KEY tetap dan konfigurasi realtime. Latih release/rollback di staging dan verifikasi PHP-FPM, origin serta log.
6. Setelah bukti di atas lulus, fetch dan regresi kembali. Ajukan satu persetujuan release dengan SHA tepat sebelum publikasi/PR/main dan perubahan production.

## 22. Blocker tersisa

High: SMTP/confirmation, pengujian JWT nyata dan dua peran, publication/signal asli, cutover CloudPanel serta latihan rollback. Kontrol yang membutuhkan browser pengguna, data bersama, pengaktifan Admin atau konfigurasi provider tidak dapat disimpulkan dari tes lokal.

## 23. Deployment result

Production tetap de9bfe4, Demo Mode. Tidak ada push, PR, merge main, perubahan DNS, CloudPanel atau migration production dari tahap ini.

## 24. Final verdict dan draft PR

**Tahan release.** Judul PR yang disiapkan: “Integrasikan CampusSpace dengan Supabase Auth, REST, RPC dan Realtime”. Ringkasan: ganti akses data dengan API berbasis identitas pengguna, perbaiki hubungan pinjaman alat, pertahankan monitoring tim, dan siapkan pengalihan release melalui symlink. Sertakan bukti pengujian lokal dan hasil live yang masih dibutuhkan dari tabel di atas.

### Inventaris runtime terhadap origin/main

A = dibuat, M = diubah, D = dihapus. File laporan ini ditambahkan sesudah commit runtime.


```text
M	.env.example
M	.github/scripts/deploy-campusspace.sh
M	.github/scripts/provision-production-env.php
M	.github/workflows/deploy.yml
M	.gitignore
M	README.md
M	app/Http/Controllers/AdminController.php
M	app/Http/Controllers/AuthController.php
M	app/Http/Controllers/BookingController.php
M	app/Http/Controllers/CatalogController.php
M	app/Http/Controllers/DashboardController.php
D	app/Http/Controllers/DemoController.php
M	app/Http/Controllers/MonitoringController.php
M	app/Http/Controllers/NotificationController.php
M	app/Http/Controllers/PlannerController.php
M	app/Http/Controllers/SchedulingController.php
M	app/Http/Requests/LoginRequest.php
M	app/Http/Requests/StoreBookingRequest.php
M	app/Models/Booking.php
M	app/Models/BookingEquipment.php
M	app/Models/CampusNotification.php
M	app/Models/Equipment.php
M	app/Models/EquipmentLoan.php
A	app/Models/HttpReadModel.php
M	app/Models/Profile.php
M	app/Models/Room.php
M	app/Models/RoomFacility.php
M	app/Models/User.php
D	app/Notifications/ReservationUpdated.php
M	app/Providers/AppServiceProvider.php
D	app/Services/Accounts.php
M	app/Services/Availability.php
D	app/Services/DatabaseActor.php
D	app/Services/DemoWorkspace.php
M	app/Services/Inventory.php
M	app/Services/ProductionReadiness.php
M	app/Services/Reservations.php
A	app/Services/Supabase/AuthSession.php
A	app/Services/Supabase/Client.php
A	app/Services/Supabase/ReadQuery.php
A	app/Services/Supabase/ServiceException.php
M	composer.json
M	composer.lock
M	config/auth.php
M	config/campusspace.php
M	config/session.php
A	config/supabase.php
M	database/seeders/DatabaseSeeder.php
D	database/seeders/DemoCatalogSeeder.php
M	docs/deployment.md
M	phpunit.xml
M	resources/js/app.js
A	resources/js/campus-realtime.js
M	resources/js/room-monitoring.js
M	resources/views/admin/dashboard.blade.php
D	resources/views/auth/demo.blade.php
M	resources/views/auth/form.blade.php
M	resources/views/bookings/admin-controls.blade.php
M	resources/views/components/brand.blade.php
M	resources/views/components/live-monitoring.blade.php
M	resources/views/components/sidebar.blade.php
M	resources/views/dashboard.blade.php
A	resources/views/errors/supabase.blade.php
A	resources/views/home.blade.php
M	resources/views/layouts/shell.blade.php
M	routes/console.php
D	routes/demo.php
M	routes/web.php
A	supabase/review/202611260000_preflight.sql
A	supabase/review/202611260001_https_transition.sql
A	supabase/review/202611260002_verification.sql
A	supabase/review/202611260003_rollback.sql
A	supabase/review/202611260004_reactivate.sql
A	supabase/review/202612010000_signal_preflight.sql
A	supabase/review/202612010001_signal.sql
A	supabase/review/202612010002_signal_rollback.sql
A	supabase/review/identity_rpc_audit.sql
D	supabase/seed.sql
D	tests/Demo/BladeFeedbackTest.php
D	tests/Demo/PresentationTest.php
D	tests/Demo/SchedulingMonitoringTest.php
D	tests/Feature/AdminCatalogTest.php
D	tests/Feature/AuthenticationTest.php
D	tests/Feature/ReservationsTest.php
D	tests/Feature/SchedulingMonitoringTest.php
A	tests/Http/SupabaseTest.php
A	tests/Sql/behavior.sql
A	tests/Sql/private_fixture.sql
A	tests/Sql/reactivation_structure.sql
A	tests/Sql/realtime.sql
A	tests/Sql/rollback_verify.sql
A	tests/Sql/run-isolated.ps1
A	tests/Sql/run_isolated.py
M	tests/TestCase.php
A	tests/js/realtime.test.js
```
