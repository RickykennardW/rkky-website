# CampusSpace

CampusSpace mengelola ruangan, peralatan dan peminjaman kegiatan kampus. Laravel 13 / PHP 8.4 melayani Blade, Alpine dan Tailwind. Node digunakan saat membangun aset Vite.

## Menjalankan lokal

Pasang dependensi dengan Composer dan npm ci. Salin .env.example ke .env pada instalasi baru, buat APP_KEY khusus lokal, isi URL dan publishable key Supabase. Gunakan npm run build dan php artisan serve. Pertahankan session terenkripsi dan cache file. Jangan memakai .env.local dari frontend lama.

Guest dapat melihat homepage. Student mendaftar melalui Supabase Auth, melihat katalog, membuat booking, mengikuti status dan membaca notifikasi. Admin mengelola fasilitas, approval, pickup dan return. Smart Room Planner memberi rekomendasi berbasis aturan.

Profil database menentukan role. Laravel meneruskan JWT user ke PostgREST. RPC dan RLS menjaga otorisasi serta transaksi. Live Monitoring menggunakan sinyal perubahan Supabase dan memuat ulang data menurut izin akun.

Lihat [deployment](docs/deployment.md) dan [laporan finalisasi](CAMPUSSPACE_FINALIZATION_REPORT.md) untuk kesiapan release dan pengujian.
