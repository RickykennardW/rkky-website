# Deployment CampusSpace melalui HTTPS

Dokumen ini menggantikan prosedur PDO/Demo Mode. Tidak ada deployment yang dilakukan dalam pekerjaan refactor lokal ini.

## Konfigurasi server

Pertahankan .env dan APP_KEY production yang sudah ada. Isi SUPABASE_URL dan SUPABASE_PUBLISHABLE_KEY yang valid. Gunakan APP_ENV=production, APP_DEBUG=false, APP_URL=https://rkky.my.id, SESSION_DRIVER=file, SESSION_ENCRYPT=true, SESSION_SECURE_COOKIE=true, CACHE_STORE=file, QUEUE_CONNECTION=sync. SUPABASE_SECRET_KEY tidak diperlukan oleh request aplikasi; biarkan kosong jika tidak ada tooling administratif yang ditinjau.

PHP 8.4 memerlukan ekstensi Laravel dan cURL; pdo_pgsql tidak diperlukan. Folder storage dan bootstrap/cache harus dapat ditulis oleh site user dengan ownership yang benar. Jangan gunakan chmod 777. Node hanya dipakai pada CI untuk membangun Vite.

## Gerbang sebelum merge

Selesaikan checklist terbaru dalam SUPABASE-SQL-TRANSITION.md, termasuk audit definisi RPC live, review SQL, registrasi akun baru dengan role Student, pengujian integrasi terisolasi, template email dan konfigurasi session. Administrator database menjalankan SQL secara terpisah hanya sesudah persetujuan. Script PHP tidak menjalankan migration.

Jangan mengaktifkan atau menjalankan script provisioning lama: sekarang script tersebut berhenti dengan instruksi review dan tidak menyentuh .env.

## Alur workflow setelah disetujui

Push main / PR menjalankan CI dengan ekstensi PostgreSQL dinonaktifkan: validasi Composer, tests HTTP dan Unit, compile Blade dan build Vite. Deployment hanya dari main setelah CI berhasil. Tidak ada push atau merge pada pekerjaan lokal ini.

SSH memakai secrets yang sudah ada dan verified known hosts, StrictHostKeyChecking, timeout dan tiga upaya koneksi awal. Jangan mengganti SSL verification atau menambahkan echo credentials. Deployment terkunci, memeriksa tip main dan ancestry, memasang dependency di temporary worktree, memeriksa Supabase HTTPS serta aset, lalu fast-forward checkout. Tidak ada migrate, reset DB atau key generation production. Health check memvalidasi release SHA, aset, endpoint Auth dan homepage HTTPS.

Endpoint health bukan bukti bahwa seluruh RPC/RLS benar. Pemeriksaan schema dan skenario authorization harus lulus di development sebelum persetujuan merge. Pada kegagalan setelah checkout berubah, inspeksi langkah gagal; jangan otomatis mengulang transaksi booking atau migration. Rollback aplikasi melalui revert yang ditinjau, bukan rollback data.

## Logging callback email

Template konfirmasi Supabase menggunakan `{{ .SiteURL }}/auth/confirm?token_hash={{ .TokenHash }}&type=email`. Daftarkan Site URL yang tepat. Endpoint menukar hash di server, menyimpan token di session terenkripsi lalu redirect ke dashboard. Untuk mencegah hash verifikasi masuk log URL, konfigurasikan CloudPanel/Nginx agar query pada `/auth/confirm` tidak dicatat, dan jangan pasang analytics pada endpoint tersebut. Uji email di development sebelum produksi.
