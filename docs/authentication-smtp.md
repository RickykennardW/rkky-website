# Authentication dan SMTP — persiapan Phase 2B

Audit 4 Desember 2026. Tidak ada konfigurasi Auth/SMTP production, akun, role, atau UI yang diubah dalam fase ini. Realtime tetap nonaktif.

## Implementasi yang tersedia

| Area | Hasil audit repository |
| --- | --- |
| Login/Register | `AuthSession` menggunakan Supabase Auth `/auth/v1/token` dan `/auth/v1/signup`. Signup mengirim nama, bukan role pilihan pengguna. |
| Identitas/role | JWT diperiksa melalui `/auth/v1/user`; profil dibaca melalui REST dengan JWT yang sama. Role hanya dari profil database, bukan metadata yang bisa diedit pengguna. |
| Email verification | `User` menjalankan `MustVerifyEmail`, memakai `email_confirmed_at` Supabase. Halaman inti memiliki middleware `auth` dan `verified`; Admin juga memerlukan policy/gate. |
| Session | Access/refresh token disimpan di session server. ID diregenerasi saat login; refresh dilakukan menjelang kedaluwarsa. Logout menginvalidasi session dan token CSRF. Production wajib file session terenkripsi dan cookie Secure/HttpOnly. |
| Akun Laravel lama | Mapping model legacy masih ada, tetapi `HttpReadModel` menolak koneksi SQL; runtime login tidak memeriksa password tabel Laravel lama. Akun perlu identitas Supabase Auth dan profil yang cocok. |
| Email | Supabase Auth mengirim email verifikasi. Mengubah `MAIL_*` Laravel saja tidak mengonfigurasi SMTP Supabase. |
| Callback | `GET /auth/confirm` menerima `token_hash` dan `type=signup` atau `email`, memverifikasi melalui Supabase, membuang token session yang dikembalikan, lalu redirect ke Login untuk login dengan password. |

## Fitur inti tanpa Realtime

| Fitur | Sumber data dan pembaruan |
| --- | --- |
| Katalog, dashboard, profil | REST dengan JWT pengguna, baca kembali saat request halaman. Tidak ada fallback diam-diam ke demo ketika upstream gagal. |
| Booking dan proses Admin | RPC dengan JWT pengguna, validasi role/RLS di server; redirect setelah operasi memuat data terbaru. |
| Pinjaman/pengembalian equipment | RPC dengan JWT pengguna dan pembacaan ulang setelah operasi. |
| Monitoring | Polling HTTP setiap 45 detik; tab tersembunyi melewati polling dan refresh saat kembali terlihat. Timer dibersihkan ketika komponen dihancurkan. |
| Notifikasi | RPC inbox memakai otorisasi pengguna. Trigger notifikasi existing tetap ada; tambahan notifikasi dari migration signal yang sudah di-rollback tidak tersedia. |
| Realtime session | Endpoint session ditolak 404 saat flag false; halaman tidak memasang atribut bootstrap Realtime. |

Audit CloudPanel membuktikan konektivitas HTTPS dan penolakan REST/RPC anonim. Tes SQL identitas Student existing membuktikan akses profil sendiri/RPC sesuai RLS, tetapi **bukan** pengujian signed JWT lewat HTTPS. Belum tersedia sesi JWT Student/Admin; belum ada profil Admin production. Katalog production masih kosong, dan tidak diisi data simulasi.

## Langkah manual yang masih diperlukan

Langkah ini disiapkan untuk operator; **belum dijalankan**. Jangan mengirim password SMTP atau token ke chat/Git.

1. Buka project production di **Supabase Dashboard → Authentication → Email → SMTP Settings** (atau [halaman SMTP project](https://supabase.com/dashboard/project/_/auth/smtp)). Aktifkan **Enable Custom SMTP**, isi host, port, username/password provider, sender email dan sender name, lalu **Save changes**. Gunakan sender/domain yang sudah diverifikasi provider. SMTP bawaan Supabase dibatasi untuk alamat tim dan tidak sesuai untuk registrasi publik. [Dokumentasi SMTP](https://supabase.com/docs/guides/auth/auth-smtp).
2. Buka **Authentication → URL Configuration**. Isi **Site URL** `https://rkky.my.id`; tambahkan **Redirect URLs** persis `https://rkky.my.id/auth/confirm`, lalu **Save**. Jangan memakai wildcard production. [Dokumentasi redirect](https://supabase.com/docs/guides/auth/redirect-urls).
3. Buka **Authentication → Email → Templates → Confirm signup**. Gunakan tautan server berikut pada template, lalu **Save**. Token dikonsumsi oleh callback Laravel; jangan memakai URL contoh localhost. [Dokumentasi email templates](https://supabase.com/docs/guides/auth/auth-email-templates).

   ```html
   <p>Konfirmasi alamat email untuk CampusSpace:</p>
   <p><a href="https://rkky.my.id/auth/confirm?token_hash={{ .TokenHash }}&amp;type=email">Verifikasi email</a></p>
   ```

4. Buka **Authentication → Sign In / Providers → Email**. Pertahankan signup/email provider aktif dan nyalakan **Confirm email**, lalu **Save**. Hasil yang harus diperiksa oleh readiness: `mailer_autoconfirm=false`, `disable_signup=false`. Jangan mematikan middleware verification untuk mengatasi email yang belum tiba.
5. Periksa konfigurasi log CloudPanel/Nginx, proxy dan APM: query string `/auth/confirm` mengandung token sekali pakai, sehingga harus disembunyikan dari log/analytics. Jika diperlukan, minta operator mengatur masking pada layanan yang benar; jangan menempelkan contoh token nyata. Audit ini belum mengubah atau membuktikan masking semua lapisan tersebut.
6. Push commit Phase 2B yang terverifikasi ke `main` dan tunggu CI/deploy. Pastikan health `mode=normal` dan SHA cocok sebelum uji registrasi pada aplikasi baru. Release lama dalam mode demo tidak membuktikan alur ini.

## Uji registrasi dengan email asli sesudah konfigurasi dan deployment

1. Gunakan alamat email yang Anda miliki/diizinkan untuk pengujian. Daftar melalui `/register`. Periksa bahwa aplikasi meminta verifikasi dan halaman inti belum bisa diakses sebelum konfirmasi.
2. Pastikan email benar-benar diterima, sender benar, tautan menunjuk HTTPS domain production. Klik sekali; hasilnya halaman Login dengan pesan email terverifikasi dan URL akhir tanpa token. Masuk menggunakan password setelahnya. Di Dashboard Supabase periksa user terkonfirmasi dan profil default Student.
3. Login; Student dapat membaca data yang diizinkan dan ditolak pada halaman Admin. Tautan kedaluwarsa/dipakai ulang tidak boleh memberikan session baru.
4. Tes dua Student dan satu Admin memerlukan akun serta data uji yang diotorisasi. Periksa penolakan baca/mutasi milik pengguna lain, booking, persetujuan dan pengembalian. Jangan mengklaim selesai hanya karena health atau CI lulus; CI menggunakan fixture, bukan pengiriman email production.

## Membuat Admin dengan aman (pekerjaan terpisah)

Buat akun melalui alur Student dan selesaikan konfirmasi email terlebih dahulu. Setelah pemilik menyetujui **UUID dan email target**, DBA dapat mempromosikan tepat satu profil melalui SQL Editor. Tidak ada promosi role dari browser, form signup atau user metadata. Contoh berikut **belum dijalankan**; ganti kedua placeholder dan review target sebelum menjalankannya:

```sql
begin;
do $$
declare
    target_id uuid := '00000000-0000-0000-0000-000000000000';
    expected_email text := 'REPLACE_WITH_APPROVED_EMAIL';
    changed integer;
begin
    if not exists (
        select 1 from auth.users u join public.profiles p on p.id = u.id
        where u.id = target_id and u.email = expected_email
          and u.email_confirmed_at is not null and p.role = 'student'
    ) then
        raise exception 'Approved confirmed Student target not found';
    end if;
    update public.profiles set role = 'admin' where id = target_id and role = 'student';
    get diagnostics changed = row_count;
    if changed <> 1 then
        raise exception 'Expected exactly one profile change';
    end if;
end $$;
commit;
```

Catat perubahan role dalam audit privat, login ulang dan uji akses Admin serta penolakan untuk Student biasa. Jangan memakai service role sebagai pengganti JWT pengguna. Tidak ada perubahan role/Auth/SMTP yang diperlukan untuk menjalankan regression tests lokal Phase 2B.

## Koreksi alur Authentication setelah audit production

- Form POST `/register` memanggil Supabase Auth signup. Respons harus memuat UUID user yang valid; respons kosong/rusak dan session signup otomatis ditolak. Error validasi, rate limit, SMTP, dan server tidak menghasilkan flash sukses.
- Pesan penerimaan signup sengaja bersyarat: Supabase dapat menyamarkan akun existing untuk mencegah enumerasi. HTTP 200 tidak menjamin akun baru dibuat atau email tiba. Pembuktian row `auth.users` dilakukan melalui audit administratif read-only, bukan service role dalam aplikasi.
- `/auth/confirm` hanya menerima hash dengan tipe `signup` atau `email`. Token invalid/kedaluwarsa diarahkan ke Login dengan error aman, tanpa token di session flash atau URL redirect. Respons sukses harus memiliki identitas terkonfirmasi. Tidak ada auto-login sesudah konfirmasi.
- Alamat yang benar untuk uji privat telah dikonfirmasi pemilik. Audit menemukan Auth user terkonfirmasi tanpa profil, yang menyebabkan guard menolak akses. Satu profil Student dipulihkan sesudah snapshot privat; profil existing lain tidak berubah. Penyebab historis hilangnya profil belum terbukti. Trigger `campus_profile_after_auth` aktif; SQL terisolasi menguji pembuatan profil default Student dan penolakan eskalasi role via metadata.
- Sesudah perbaikan profil, login production dengan JWT pengguna berhasil; enam endpoint Student mengembalikan 200 dan Admin ditolak 403. Tidak ada RLS yang dinonaktifkan atau perubahan role menjadi Admin.
- Purelymail sebelumnya membatasi outbound. Jangan mengirim ulang sampai provider/pemulihan delivery dipastikan. Keberhasilan signup/API bukan bukti penerimaan email di inbox.
