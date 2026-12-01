# CampusSpace — audit sistem dan analisis akar masalah

30 November 2026, sekitar 22.00–22.08 WIB (UTC+7). Repository `RickykennardW/rkky-website`. Pengamatan DNS adalah sampel menurut waktu, jaringan, dan resolver. Semua pemeriksaan production menggunakan pembacaan metadata, file atau HTTP GET. Nilai cookie, identitas pengguna, kredensial, token, dan isi mentah log tidak disertakan.

## 1. Executive Summary

Akses biasa dari komputer penguji berhenti **sebelum TCP dan Laravel**: curl gagal meresolusi nama (exit 6). Pada saat yang sama, parent `my.id` telah mendelegasikan domain, kedua nameserver DomaiNesia menjawab A yang benar dari jaringan CloudPanel, dan dua resolver melalui HTTPS memberikan IP yang benar. Perbedaan jawaban antarlintasan DNS terkonfirmasi. Cache negatif setelah gangguan delegasi/penangguhan sebelumnya merupakan penjelasan paling sesuai. Waktu dan penyebab administratif hilangnya delegasi dahulu belum terbukti dari log registry.

Production menyajikan **Demo Mode, release bc1fad3**. Browser dengan pemetaan hostname sementara berhasil merender homepage dan login, memuat JS, CSS, dan font melalui HTTPS. SHA sama di health, marker release, Git production, dan Actions. Commit tim hanya menghapus tautan “Cari Ruangan” di daftar peminjaman.

Refactor lokal memiliki masalah lain yang dapat direproduksi. Proyeksi REST dashboard meminta hubungan langsung antara pinjaman dan peralatan yang tidak tersedia. Supabase menjawab **400 PGRST200**, termasuk untuk permintaan nol baris. Menunggu DNS tidak akan memperbaiki query tersebut. **Tunda penggabungan refactor.**

## 2. Current System Status

| Lapisan / skenario | Status | Hasil yang diamati |
|---|---|---|
| Domain normal, komputer penguji | FAIL | HTTPS exit 6, HTTP 000, termasuk sampel terakhir 22.07 WIB |
| Delegasi dan A dari jaringan server | PASS | Parent merujuk nsx1/nsx2, keduanya memberi 103.103.138.174 |
| Konsistensi resolver publik/lokal | WARNING | UDP rekursif NXDOMAIN untuk A, dua layanan DoH NOERROR |
| Origin, TLS, vhost, halaman publik, aset | PASS | Host/SNI asli, sertifikat valid, konten dan aset tampil |
| Deployment terakhir | PASS | Attempt 2 berhasil, release cocok, tracked files production bersih |
| Production guest pada fitur terlindungi | PASS | /bookings, /admin, /rooms, /monitoring mengarah ke login |
| Transaksi production / fitur setelah login | NOT TESTED | Tidak ada POST atau pembuatan akun dalam audit ini |
| Refactor lokal, lint, Blade, PHPUnit, Vite | PASS | Rincian dan cakupan di bagian 10 |
| Kontrak query REST dashboard refactor | FAIL | Relasi equipment pada equipment_loans tidak ditemukan |
| Satu sesi browser Student nyata dari pendaftaran sampai login ulang | NOT TESTED | Audit hanya baca, tidak ada JWT pengguna yang digunakan |

## 3. Git and Branch Audit

Setelah `git fetch origin --quiet`, `git ls-remote --heads origin` menampilkan satu branch, main. Local main dan development/supabase-https-refactor sama-sama berada di `9500e6fbb03b6a900d69d3ac43629cb675239652`. Branch aktif adalah development, tanpa upstream. `git rev-list --left-right --count HEAD...origin/main` memberi **0 / 3**. Tidak ada commit development eksklusif yang menunggu push. Implementasi refactor berada di working tree. Perubahan awal terhadap index/HEAD: 59 modified, 16 deleted, 26 untracked, tidak ada staged. Untuk inventaris nama lengkap gunakan `git status --porcelain=v1 -uall` pada working tree ini. Termasuk service HTTPS, SQL review, tests dan dokumen lokal.

Riwayat remote mencakup `fa63267` (“Try Database”), `73d4786` (merge integrasi Supabase Realtime, Michael Mulyadi), lalu `bc1fad3` (EdsonBryan1). Dari basis lokal ke tip, 14 file berbeda, +297/−10. Realtime sebelumnya menyentuh dependency JS dan lockfile, konfigurasi, provider, migration sinyal, komponen monitoring dan tests. Itu perubahan terpisah dari commit Blade terakhir. Workflow YAML tidak berubah dalam selisih ini, script provisioning berubah.

Sembilan path yang berubah baik di upstream maupun working tree: `.env.example`, `.github/scripts/provision-production-env.php`, `README.md`, `app/Providers/AppServiceProvider.php`, `config/campusspace.php`, `docs/deployment.md`, `phpunit.xml`, `resources/views/components/live-monitoring.blade.php`, `tests/Feature/SchedulingMonitoringTest.php`. Yang terakhir dihapus secara lokal dan diubah di upstream. Ada risiko konflik tekstual dan semantik (konfigurasi Realtime dan arsitektur HTTPS baru). Tidak dilakukan percobaan merge pada working tree. Tidak ditemukan refactor development dalam checkout production.

## 4. Team Commit Analysis

Commit `bc1fad3b681ff001880e1f1f933874bebb6449fe`, parent `73d4786522b79e11f0a8e415a0cec0494f42c74f`. Satu file: `resources/views/bookings/index.blade.php`. Hunk sekitar baris 5–16 menghapus seluruh pasangan inline `@unless($admin)…@endunless` beserta link named route rooms.index dan menambah spasi antarelemen. Tidak ada penambahan PHP, JS, Alpine, import, relationship atau dependency. Komponen heading ditutup, filter foreach dan section tetap ditutup, booking-list dan pagination tetap dipanggil. Controller demo mengirim bookings, status, statuses dan admin. Controller normal juga memasok data daftar.

Dampak UI yang terkonfirmasi: Student kehilangan satu jalan pintas dari daftar ke katalog. Compile Blade, tes Demo (termasuk skenario peminjaman), serta homepage production berjalan pada SHA tersebut. Tidak ada mekanisme dalam diff yang mengubah DNS, vhost, workflow, middleware, atau homepage. Tidak ada dasar untuk revert sebagai perbaikan gangguan domain.

## 5. Full Source Code Audit

Inspeksi memisahkan snapshot `origin/main` dan source working tree development. Cakupan lint meliputi PHP non-Blade pada app, routes, bootstrap, config, database, resources, tests, public, lang dan artisan. Blade dikompilasi dengan Laravel. Composer divalidasi terhadap lockfile. JS/CSS dan Vite diuji dengan dependency lock masing-masing. Pemeriksaan route dan tes render melengkapi lint, yang sendiri tidak membuktikan kebenaran variabel atau relationship saat runtime.

| Area | main / production | development |
|---|---|---|
| Bootstrap dan routing | routes/web.php memilih routes/demo.php lalu return saat demo aktif. Dashboard bernama dashboard ada di **/**. /dashboard literal mengembalikan 404. | Homepage di /, dashboard di /dashboard dilindungi auth + verified, admin mendapat can:admin. |
| Auth, session, cache | AppServiceProvider mengatur guard demo dan koneksi demo. Session/cache file pada server. Register demo diarahkan ke login. | Guard Supabase memvalidasi identitas lalu mencari profil dengan UUID yang sama. Session menyimpan token dan melakukan refresh. Lihat bagian 9. |
| Katalog, booking, pinjam/kembali, admin | Skenario Demo session dan keputusan admin diuji di salinan sementara. Normal mode memakai akses DB. | Query katalog, detail, booking dan loans memakai REST. Operasi tulis memakai RPC. Risiko query relasi berlaku pada tiap pemanggil proyeksi yang sama. |
| Planner, scheduling, monitoring, notifikasi | Demo dan normal memiliki daftar route berbeda. Demo tidak mendefinisikan /notifications. Integrasi Realtime ada di tip upstream. | Suite mencakup planner/scheduling, interval monitoring, notifikasi dan pembatasan data pengguna. REST/RPC dalam suite ini dipalsukan. |
| URL, proxy, aset dan browser | APP_URL efektif benar. Redirect HTTP, Location login, halaman dan aset menggunakan HTTPS. Tidak terlihat mixed content/error console pada halaman yang diuji. | APP_URL lokal loopback sesuai lingkungan. Default localhost di config app/filesystems/database/mail/cache/queue tidak membuktikan hardcode production. Namespace SVG http pada planner bukan request jaringan. |
| Environment, Vite dan readiness | Marker Demo, config cache, manifest/aset tersedia, tidak ada public/hot. Public/index.php ada. | .env.local lama sudah tidak ada, APP_KEY lokal terisi. Readiness menguji auth/settings dan manifest. Query booking tidak diuji oleh readiness. |
| Navigasi guest | Halaman publik dan redirect sesuai route Demo. | home.blade.php:9,21 memilih dashboard untuk Student yang login. auth/form.blade.php:7 dan components/brand.blade.php:1 masih menautkan “Beranda” ke dashboard sehingga guest dapat kembali ke Login. |

Tidak ditemukan syntax error atau dependency frontend yang menghalangi build dua snapshot. Tes render yang lulus tidak menjamin setiap kombinasi data, pemrosesan queue, hak akses atau endpoint upstream. PHP-FPM, seluruh aturan reverse proxy dan interaksi Alpine di semua halaman anggota belum diuji secara menyeluruh.

## 6. GitHub Actions and Deployment Audit

Run [46424827898](https://github.com/RickykennardW/rkky-website/actions/runs/46424827898), event push main, SHA bc1fad3. API jobs per attempt menunjukkan:

| Attempt | Validate | Deploy | Bukti |
|---|---|---|---|
| 1 | success | failure | Checkout dan unduh artifact sukses. Langkah “Deploy the validated commit over verified SSH” gagal. |
| 2 | success (hasil validasi tercatat) | success | Checkout, download artifact dan langkah deployment SSH tercatat sukses. SHA live cocok. |

Pesan “Could not resolve hostname”, exit 255 berasal dari riwayat pengguna. Arsip log tidak dapat diakses dengan permintaan tanpa autentikasi (HTTP 403). Status langkah dapat dipastikan lewat API publik. Nama host rahasia dan detail kegagalan historis belum diverifikasi secara independen.

Satu workflow di main, `.github/workflows/deploy.yml`. Push/PR main memicu validasi. Deploy memerlukan hasil validate sukses, ref main dan push atau dispatch. Push memilih demo. Checkout event, Composer install, PHP 8.4, Postgres test service, route:list, view:cache, Laravel tests, npm ci, Vite build dan tes Demo tanpa driver PG mendahului artifact `campusspace-vite-${github.sha}`. Deploy mengunduh artifact SHA yang sama. Port SSH default 22 atau nilai secret yang divalidasi. BatchMode, IdentitiesOnly, known_hosts dan StrictHostKeyChecking aktif, alias domain didukung.

Script main `.github/scripts/deploy-campusspace.sh` memeriksa repo, branch, kebersihan tracked checkout, .env privat, izin, lock, tip remote dan ancestry. Ia membuat worktree preflight dengan .env terhubung, memasang Composer, dan hanya menjalankan migration dalam mode normal. Sesudah fast-forward, vendor/aset disalin, manifest diganti, cache lama dibersihkan, Artisan optimize dijalankan kecuali views. Tidak ada rsync seluruh situs atau penggantian APP_KEY oleh langkah ini. Marker release ditulis sekitar baris 128–131. Baris 155–167 memeriksa health/release/mode/ready dan penanda HTML lewat HTTPS dari server.

Keterbatasan operasional: setelah checkout maju (baris 103–104), kegagalan berikutnya bisa meninggalkan sebagian release terpasang. Trap melaporkan kegagalan, tidak mengembalikan live checkout secara otomatis. Sebaliknya, run hijau hanya membuktikan pemeriksaan dari jaringan deploy/server pada waktu itu. DNS yang masih negatif di ISP lain atau fitur terautentikasi yang gagal tidak tertangkap.

## 7. DNS and Network Audit

| Vantage / query | Jawaban saat audit | Interpretasi |
|---|---|---|
| Resolver Windows/jaringan lokal, UDP A/NS/SOA/DS | NXDOMAIN, authority SOA my.id, TTL tersisa sekitar 7559 dtk | Curl langsung juga gagal meresolusi. TTL ini khusus sampel tersebut. |
| UDP tujuan 8.8.8.8 dan 1.1.1.1 dari PC | A dan NS NXDOMAIN. SOA Google sudah positif, Cloudflare masih negatif. DS NOERROR tanpa DS. | Jawaban campuran. UDP lokal ke server otoritatif dan parent juga REFUSED tanpa AA, sehingga asal jawaban UDP tidak dapat dipastikan. |
| Google dan Cloudflare DoH | Keduanya NOERROR, A 103.103.138.174, TTL 3600 | Resolusi sudah berhasil melalui lintasan publik ini. |
| Dari CloudPanel ke b.dns.id dan c.dns.id, RD=0 | Referral nsx1.domainesia.com dan nsx2.domainesia.com, TTL 3600. DS NOERROR/NODATA dengan SOA parent. | Delegasi aktif pada kedua server parent. Tidak ada bukti kegagalan validasi DS. |
| Dari CloudPanel ke nsx1 (103.147.154.76) | AA=1, A 103.103.138.174, NS keduanya, SOA serial 2026112601 | Zone menjawab otoritatif. |
| Dari CloudPanel ke nsx2 (172.104.189.187) | Sebagian timeout UDP. Ulang serial: AA=1 untuk A dan NS yang sama. DS/NODATA memuat SOA serial sama. Query SOA eksplisit terakhir timeout. | Zone tersedia, respons UDP tidak seragam dari vantage ini. |
| [RDAP PANDI](https://rdap.pandi.id/rdap/domain/rkky.my.id) | Kedua NS terdaftar, kedaluwarsa 30 Okt 2027, last changed 30 Nov 14.42 UTC. Status client/server transfer prohibited. | Transfer lock bukan clientHold/serverHold. RDAP saat audit tidak mencatat hold. Last changed tidak menjelaskan jenis perubahan. |

TCP 22/80/443 ke IP berhasil. HTTP dengan Host benar memberikan 301 ke https://rkky.my.id/. HTTPS dengan SNI benar dan trust store standar berhasil; TLS 1.3, SAN rkky.my.id, penerbit Let's Encrypt YR2, berlaku sampai 10 Februari 2027 11.46 UTC. Header terpilih: Server nginx, Content-Type text/html atau application/json sesuai route. Tidak ada override file hosts atau penonaktifan validasi TLS.

NXDOMAIN rekursif bersamaan dengan A otoritatif benar mendukung **cache negatif/perbedaan jalur resolver**. “Propagasi” saja tidak menentukan cache mana atau kapan tiap pengguna akan pulih. A salah, zone hilang total, delegasi masih hilang, hold aktif, origin mati, TLS gagal dan vhost salah tidak sesuai hasil saat ini. Tidak ada pengukuran otoritatif kami pada saat suspensi awal.

## 8. CloudPanel Production Audit

SSH ke IP melalui port 22 dengan identitas deployment yang sudah dikonfigurasi, host key terverifikasi lewat alias rkky.my.id. Direktori fisik checkout **/home/rkky/htdocs/rkky.my.id**. HEAD, storage/app/campusspace-release dan health melaporkan SHA penuh pada bagian 4. Status tracked bersih dan git diff HEAD sukses tanpa beda. Pemeriksaan ini tidak mengesahkan setiap byte vendor atau file ignored. Nama bundle CSS dan JS live sama dengan hasil build main dalam salinan sementara.

CLI PHP **8.4.28**, curl, PDO, pdo_mysql, **pdo_pgsql**, pgsql dan pdo_sqlite tersedia pada CLI akun SSH saat ini. Hasil ini memperbarui audit CLI sebelumnya. Daftar extension FPM tidak diambil. Config cache aktif: production, debug false, APP_KEY ada, APP_URL https://rkky.my.id, session file dengan secure cookie, cache file, database default campusspace_demo dan flag demo true. Disk 11% terpakai, sekitar 774 GiB tersedia. public/index.php dan manifest 0644, storage dan bootstrap/cache 0770, views 0770, sessions dan logs 0775. Marker maintenance dan hot tidak ditemukan. Response nyata menunjukkan FPM dapat merender halaman yang diuji.

Laravel log terakhir termodifikasi 26 November. Sampel tail memuat production.ERROR historis termasuk 26 Nov 13.13.54 dan jejak ViewException/InvalidArgumentException. Tidak ada bukti error Laravel baru 30 Nov pada file itu. File error hari audit di logs/nginx dan logs/php berukuran nol. Sampel akhir access.log: 7×200, 1×301, 6×302, 1×404 (mencakup permintaan audit). Directive root Nginx efektif tidak terverifikasi dari file konfigurasi yang dapat dibaca, maka public/ sebagai document root hanya konsisten dengan respons. Tidak ada sudo, cache clear, restart atau deploy production.

## 9. Supabase and Authentication Audit

**Production lama.** Mode aktif mengarahkan request melalui DemoController, guard demo dan session. Health mengonfirmasi mode dan SHA. Homepage dan Login Demo berhasil dengan origin dipetakan. Jalur normal main menggunakan PostgreSQL/PDO, terpisah dari demo. Perubahan Realtime upstream terpisah dari refactor Auth/REST. Gangguan sebelum resolusi DNS tidak dapat dijelaskan oleh Auth atau database.

**Working tree development.** Signup hanya mengirim nama, email dan password; jika respons memuat token, session diregenerasi dan controller menuju dashboard. Tanpa token, pengguna dikirim ke login untuk verifikasi. Login memakai password grant dan intended redirect. AuthSession.php:49–65 melakukan refresh mendekati expiry, GET auth/user, lalu membaca profiles berdasarkan UUID. Role aplikasi berasal dari profil. Logout memanggil API dan membatalkan session dalam finally. Middleware auth/verified/can:admin tetap berlaku. Query agregat READ ONLY menemukan satu akun terkonfirmasi dengan profil Student yang cocok. Semua tujuh tabel aplikasi menunjukkan RLS aktif. GET Auth settings berhasil dengan publishable key.

**Reproduksi kontrak yang gagal.** DashboardController mengambil tiga booking milik pengguna. ReadQuery.php:150 menambahkan `loans:equipment_loans(*,equipment(*))`. Pada database aktual, FK equipment_loans adalah pasangan (booking_id,equipment_id) ke booking_equipment. Tabel booking_equipment yang memiliki FK ke equipment dan bookings. Fungsi computed relationship equipment_loans(bookings) menyediakan arah booking → loans. Ia tidak menyediakan loans → equipment. Proyeksi EquipmentLoan terpisah (baris 151) juga meminta equipment dan bookings secara langsung.

| GET REST, publishable key, limit=0, tanpa JWT pengguna | Hasil |
|---|---|
| bookings hanya id | 401 / 42501, akses anon ditolak |
| bookings dengan select persis seperti ReadQuery | 400 / PGRST200, “Could not find a relationship between 'equipment_loans' and 'equipment' in the schema cache” |
| equipment_loans dengan select persis seperti ReadQuery | 400 / PGRST200 yang sama |
| bookings dengan loans(*) dan tanpa equipment di dalam loans | 401 / 42501 |
| equipment_loans melalui booking_equipment(*,equipment(*),bookings(*)) | 401 / 42501 |

Perbandingan mengisolasi error perencanaan embed sebelum data dibaca. 401 pada kandidat menunjukkan permintaan mencapai pemeriksaan izin, belum membuktikan hasil data/hidrasi untuk Student. Keberadaan error query **terkonfirmasi**. Urutan redirect spesifik di browser akun pengguna **belum direkam**. Client.php:64–67 memperlakukan 400 sebagai ValidationException. Pada GET web hal ini dapat mengarahkan kembali ke halaman sebelumnya, termasuk login yang mengalihkan pengguna terautentikasi ke dashboard. Nav homepage sendiri memiliki URL tujuan yang benar.

Untuk 400 Auth seperti email_address_invalid, client menghasilkan pesan generik. Status 429 dan 500 dari provider masuk fallback 503, tanpa penanganan Retry-After. AuthSession.php:65–75 melupakan session untuk ValidationException maupun 401, sehingga kesalahan validasi di lookup profil dapat tampak seperti sesi berakhir. Tidak dilakukan simulasi rate limit di layanan asli.

## 10. Testing Results

| Jenis | Pelaksanaan | Hasil |
|---|---|---|
| Static analysis | php -n -l pada 80 file main, 71 dev; composer validate --strict; artisan view:cache | PASS dua snapshot. Lint PHP terpisah dari compile Blade. |
| Route inspection | artisan route:list --except-vendor --json | PASS 26 route main Demo, 44 development. |
| Frontend | npm ci dan npm run build di masing-masing snapshot | PASS. Main app-BmThRxuH.css / app-DYgiwVNl.js, dev app-Cvpm-A7w.css / app-CGg2WDa5.js. |
| Automated Demo, lokal | PHPUnit tests/Demo, PHP 8.4.27 tanpa extension PG, setelah build seperti CI | PASS **6 tests, 129 assertions**. Percobaan sebelum build gagal karena manifest belum dibuat. |
| Automated development, mock + unit | PHPUnit, services HTTP palsu, preventStrayRequests, guard DB di tes HTTP | PASS **29 tests, 117 assertions**. Tidak memvalidasi relasi live PostgREST. |
| CI main | Metadata langkah validate pada run di bagian 6 | PASS langkah Laravel tests dengan Postgres test service dan tes Demo. Jumlah assertion normal dari runner tidak tersedia. Suite normal bermigration tidak dijalankan ulang di audit lokal ini. |
| Live HTTP lokal | Proses PHP temporer di public/ masing-masing salinan, key sementara, tanpa .env production | Main / dan /login 200 dengan h1, /register 302 /login, /dashboard dan /notifications 404 sesuai route Demo. Dev /, /login, /register 200 dengan h1. /dashboard dev dan katalog, booking, planner, scheduling, monitoring, admin yang terlindungi memberi 302 /login. |
| Live HTTP production | GET dengan --resolve, tanpa mengikuti redirect awal | / dan /health 200 (path health lengkap /health/campusspace), /login 200, /register 302 /login, /dashboard 404, /bookings, /admin, /rooms, /monitoring 302 /login. |
| Live browser production | Chromium/Chrome headless profil sementara, resolver rule hostname asli → origin, validasi TLS aktif | PASS h1 “Cari ruangan untuk kegiatanmu” dan “Masuk Demo” terlihat. Klik/navigasi guest ke /bookings berakhir di /login. CSS, JS dan font 200, nol pageerror/console.error di tiga navigasi. |
| Auth & transaksi nyata | Register, password grant, refresh, logout, booking, pinjam/kembali, admin writes | NOT TESTED live. Pemeriksaan read-only atas identitas, FK, RLS, settings dan proyeksi REST berhasil dijalankan. |

**Insiden isolasi lokal selama audit.** Pada percobaan pertama, PowerShell gagal berpindah ke direktori temp dengan nama pengguna pendek Windows; perintah berikutnya sempat berjalan di repo. Cache Blade, cache hasil PHPUnit, node_modules dan public/build lokal dapat tersentuh atau dibuat ulang. Waktu manifest dan vite.cmd menunjukkan penulisan. Satu npm ci gagal saat percobaan bersamaan, satu berhasil; npm ls --depth=0 sesudahnya mengenali tujuh dependency tingkat atas. Selanjutnya pengujian dijalankan ulang dengan workdir absolut panjang dan pemeriksaan direktori. Seluruh angka kelulusan lokal di atas diambil dari salinan temp. Tidak ada snapshot byte awal untuk seluruh file ignored sehingga kesamaan file tersebut tidak diklaim. Tidak dilakukan pembersihan atau reset yang dapat menimpa pekerjaan pengguna.

## 11. Root Cause Analysis

1. **Mengapa dahulu bisa, sekarang gagal?** Dari PC penguji hostname mendapat jawaban negatif, sehingga request tidak mencapai server. Riwayat hold dan pemulihan delegasi menjelaskan peralihan ini secara masuk akal. Waktu hold/release persis hanya bisa dipastikan oleh registrar.
2. **Commit tim?** Tidak ditemukan hubungan kausal dengan gangguan akses domain. Efek aktual adalah hilangnya satu link katalog di halaman bookings.
3. **Regression PHP/Blade?** Tidak terdeteksi pada diff dan pengujian render main. Hasil ini terbatas pada rute dan skenario teruji.
4. **Actions benar deploy?** Ya. Attempt 2 sukses dan bukti independen di origin mengonfirmasi SHA.
5. **Source production terbaru?** Ya untuk checkout tracked dan marker release. Dua nama bundle cocok dengan build main.
6. **Hosting berjalan?** Ya pada port dan halaman yang diuji, termasuk TLS, aset, halaman Login dan perilaku guest.
7. **Domain dan authoritative berfungsi?** Delegasi dan A otoritatif aktif, resolusi biasa dari sebagian jalur masih gagal.
8. **Supabase penyebab?** Tidak untuk gangguan DNS production Demo. Ya, kontrak query Laravel dengan skema REST bermasalah pada dashboard refactor lokal.
9. **Lebih dari satu masalah?** Ya. Resolusi DNS yang tidak konsisten, kegagalan SSH historis pada attempt 1, dan query REST development berbeda lapisan dan waktu.
10. **Aman digabung?** Belum. Query real gagal, tes mock tidak menangkapnya, dan refactor belum direkonsiliasi dengan upstream Realtime.
11. **Tindakan pertama?** Pantau resolusi normal dari jaringan terdampak terhadap hasil otoritatif dan sisa TTL cache negatif. Gunakan bukti ini untuk tiket registrar/resolver bila kegagalan menetap. Origin sudah menyajikan release yang dituju.

## 12. Findings by Severity

| Severity | Masalah / lokasi | Reproduksi dan bukti | Dampak, kepastian dan tindakan |
|---|---|---|---|
| CRITICAL | Akses domain dari resolver terdampak, eksternal ke seluruh branch | curl biasa exit 6, A rekursif NXDOMAIN, A otoritatif benar, --resolve 200 | Pengguna terdampak kehilangan seluruh akses. Kegagalan resolusi pasti, sumber cache tertentu dan kronologi hold belum pasti. Bandingkan TTL dan vantage. |
| HIGH | Embed booking/loan tidak valid, dev basis 9500e6f, ReadQuery.php:150–151 | GET select + limit=0 menghasilkan PGRST200, katalog FK mendukung diagnosis | Memblokir pembacaan termasuk dashboard; perbaiki proyeksi dan pemetaan DTO, uji role Student/Admin dengan data dev. |
| MEDIUM | Error API menyamarkan penyebab, dev Client.php:64–67, AuthSession.php:65 | Inspeksi jalur 400→ValidationException, 429/500→503 | Form tidak memberi instruksi tepat, GET dapat redirect kembali. Mapping terkonfirmasi, rantai redirect browser Student masih hipotesis. Pisahkan error form, query, rate limit dan token kedaluwarsa. |
| MEDIUM | Readiness/tes tidak memeriksa kontrak query, dev ProductionReadiness::applicationReady | Settings dan build bisa valid sementara bookings select 400; 29 tes tetap hijau | Tambah uji kontrak staging menggunakan JWT role terkait dan proyeksi sebenarnya. |
| MEDIUM | Deployment tidak mengembalikan live release otomatis, main deploy-campusspace.sh:103–164 | Baca urutan update, marker dan verify | Risiko operasional terkonfirmasi dari script; bukan bukti release sekarang gagal. Siapkan prosedur pemulihan release terakhir yang diketahui sehat. |
| MEDIUM | Integrasi upstream vs working tree | Sembilan path overlap, termasuk modify/delete pada test monitoring | Risiko kehilangan fitur/coverage bila langsung digabung. Rekonsiliasi di lingkungan integrasi terpisah. |
| LOW | Navigasi “Beranda” pada form auth dev | auth/form.blade.php:7, components/brand.blade.php:1 → dashboard → login bagi guest | Pengguna guest tidak kembali ke homepage. Arahkan label Beranda ke named route home saat tahap perbaikan. |
| LOW | Jalan pintas katalog dihapus, main bc1fad3 | git show, bookings/index.blade.php sekitar baris 5 | Dampak UI terbatas. Konfirmasi maksud desain dengan tim. |
| INFORMATIONAL | CLI server sekarang memiliki pdo_pgsql; main memakai Demo | php -m, cached config, health | Catat perbedaan dari audit lama. Pertahankan persyaratan HTTPS untuk refactor. |

## 13. Evidence and Supporting Logs

Perintah berikut merangkum operasi aktual. Opsi dan path lokal panjang disingkat untuk keterbacaan. Pada SSH digunakan identitas lokal yang sudah tersedia, BatchMode, StrictHostKeyChecking=yes, UpdateHostKeys=no dan HostKeyAlias=rkky.my.id. Jangan menyalin header Set-Cookie atau body log mentah ke tiket.

```text
git fetch origin --quiet; git branch -avv; git ls-remote --heads origin
git rev-list --left-right --count HEAD...origin/main             → 0  3
git show -U8 bc1fad3; git diff --stat HEAD..origin/main         → 14 files
GitHub API /actions/runs/46424827898/attempts/{1,2}/jobs        → deploy failure / success
GitHub API HEAD .../attempts/{1,2}/logs                         → 403
curl.exe --noproxy "*" https://rkky.my.id/                     → curl exit 6
curl.exe --resolve rkky.my.id:443:103.103.138.174 https://rkky.my.id/health/campusspace
  → 200; app=CampusSpace; mode=demo; ready=true; release=bc1fad3…6449fe
DNS wire queries UDP A/NS/SOA/DS, RD=0 to parent and provider (via SSH)
  → referrals from b/c.dns.id; AA=1 A 103.103.138.174 on both nsx servers
GET dns.google/resolve and cloudflare-dns.com/dns-query (A)    → Status 0, correct A
GET rdap.pandi.id/rdap/domain/rkky.my.id                       → 200
SSH: git rev-parse HEAD; cat storage/app/campusspace-release; git diff --quiet HEAD
  → matching SHA, tracked clean
SSH: php -v; php -m; df -h .; stat; sanitized log-tail counts
Chrome: --host-resolver-rules="MAP rkky.my.id 103.103.138.174" → visible h1 + assets 200
php -n -l; composer validate --strict; php artisan route:list --except-vendor --json
php artisan view:cache; npm ci --no-audit --no-fund; npm run build
php -c <no-pgsql.ini> vendor/bin/phpunit [tests/Demo]          → see section 10
psql -X -qAt -v ON_ERROR_STOP=1: BEGIN READ ONLY; SELECT …; ROLLBACK;
  → confirmed matched Student=1; RLS=true on application tables
GET auth/v1/settings; GET rest/v1/bookings?select=…&limit=0    → 200; 400 PGRST200
```

Kontrol integritas repo: status awal direkam dengan `git status --porcelain=v1 -uall`. Hash perbandingan output diff tracked dengan pipeline PowerShell yang sama sebelum/sesudah adalah `c5299889f1d2a0542e17dd374d25183692823325`. Ini fingerprint **output diff**, bukan SHA release. Semua 26 file untracked awal dibandingkan byte dengan salinan temp dan cocok. Index tidak mempunyai staged diff. Batas pemeriksaan file ignored dijelaskan pada bagian 10.

## 14. Recommended Fixes in Priority Order

1. Dari jaringan pengguna, bandingkan ulang A/NS dan akses biasa sesudah TTL negatif resolver tersebut berlalu. Catat waktu, resolver, RCODE, authority SOA dan TTL. Bila NXDOMAIN tetap baru sementara parent/child konsisten positif, eskalasikan ke operator resolver/ISP dengan hasil DoH dan otoritatif. Mintakan riwayat hold/release dari DomaiNesia bila diperlukan.
2. Perbaiki select Booking/EquipmentLoan di branch dev dalam tugas terpisah. Dashboard hanya membutuhkan ringkasan booking/room. Untuk detail, ikuti booking_equipment dan sesuaikan hidrasi. Uji Student dengan JWT di staging, bookings kosong dan terisi, lalu admin loans.
3. Pisahkan error input Auth, kredensial/refresh tidak valid, error baca REST, gangguan jaringan dan 429. Tampilkan pesan aman pada halaman yang sesuai, tangani Retry-After, hindari redirect-back pada GET yang gagal dan pengulangan write.
4. Rekonsiliasi perubahan Realtime, dependency frontend, provisioning, tes dan navigasi dengan main. Verifikasi login, logout, dashboard, hak guest/Student/Admin dan seluruh RPC di development sebelum menilai kelayakan merge.
5. Tambahkan pemeriksaan DNS dari jaringan eksternal dan smoke test fitur baca terautentikasi pada staging, serta dokumentasikan pemulihan release jika pemeriksaan pascadeploy gagal.

## 15. Remaining Blockers

Arsip log GitHub mentah memerlukan akses tambahan. Log riwayat registrar, state cache tiap ISP, directive document root efektif, daftar extension PHP-FPM dan perilaku browser Student dengan JWT asli belum tersedia. SOA eksplisit nsx2 tidak konsisten dari vantage server. Tidak diuji operasi Supabase yang menulis, migration, checkout normal production dengan PostgreSQL, atau transaksi bisnis production. Akses pengujian staging dan sesi Student yang diotorisasi diperlukan untuk pembuktian end-to-end sesudah perbaikan. Tidak ada perubahan server, DNS, source aplikasi, commit, push atau deployment dari audit ini.

## 16. Final Verdict

Production menjalankan release Demo yang dimaksud. Gangguan akses biasa terkonfirmasi pada resolusi DNS dari jaringan penguji, sementara origin dan delegasi sudah merespons dengan benar dari jaringan lain. Pertahankan release saat menindaklanjuti resolver. Refactor lokal tetap kandidat terpisah dengan kegagalan query dashboard yang dapat direproduksi dan perlu diperbaiki sebelum integrasi.
