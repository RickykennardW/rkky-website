# CampusSpace

CampusSpace memakai Laravel 13 / PHP 8.4, Blade, Tailwind 4, Alpine, Supabase Auth, REST dan RPC melalui HTTPS. Node.js hanya diperlukan saat membangun aset; proses production tidak membutuhkan pdo_pgsql, MySQL, Node server, atau root.

## Development lokal

1. Jalankan `composer install` dan `npm ci`.
2. Salin `.env.example` menjadi `.env` lokal, buat APP_KEY lokal, lalu isi SUPABASE_URL dan SUPABASE_PUBLISHABLE_KEY untuk **project development terisolasi**.
3. Jangan menggunakan migration Laravel atau seed lama untuk mengubah database bersama. Baca `docs/SUPABASE-REFACTOR.md` dan review SQL di `supabase/review/` terlebih dahulu.
4. Jalankan `npm run build`, lalu `php artisan serve`.
5. Jalankan `php vendor/bin/phpunit`. Suite memakai mocked HTTP, menolak request yang tidak di-fake dan tidak menjalankan migration database.

Role berasal dari `public.profiles`, bukan metadata registrasi. Konfigurasi verifikasi email ditentukan oleh Supabase. Template email perlu memakai endpoint `/auth/confirm` sebagaimana dijelaskan dalam laporan.

## Status

Implementasi lokal tersedia di branch `development/supabase-https-refactor`. SQL transisi dan penyiapan registrasi Supabase Auth **belum diterapkan**. SQL telah lulus pengujian RLS dan konkurensi pada PostgreSQL terisolasi. Smoke test Supabase development, email dan CloudPanel masih menjadi gerbang sebelum production. Lihat laporan dan checklist, jangan langsung deploy branch ini.

Dokumentasi: `docs/SUPABASE-SQL-TRANSITION.md` (paket SQL terbaru), `docs/SUPABASE-REFACTOR.md`, `docs/deployment.md`.

## APP_KEY terisi tetapi HTTP 500 saat artisan serve

Laravel dapat memilih `.env.local` ketika APP_ENV=local. File `.env.local` peninggalan frontend lama dapat membuat server membaca environment yang berbeda dari console, sehingga APP_KEY pada `.env` utama tidak terpakai. File lama pada workspace ini sudah diarsipkan secara privat di `work/local-http-fix/legacy-frontend.env`; APP_KEY utama tetap dipertahankan.

Jika masalah berulang, periksa file environment efektif dan override `.env.<APP_ENV>` sebelum membuat key baru. Jangan menampilkan nilai key saat diagnosis. Bersihkan config cache, restart server dan verifikasi request HTTP langsung. Lihat `docs/LOCAL-HTTP-READINESS.md` untuk akar penyebab, hasil pemeriksaan dan verifikasi Supabase yang tidak mengubah data.
