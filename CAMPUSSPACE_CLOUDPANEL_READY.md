# CampusSpace — CloudPanel deployment preparation

Tanggal 1 Desember 2026, Asia/Bangkok. Branch codex/deployment-readiness-diagnostics dari main 00abb1a8544c864049669b7b59a60305a4f91137. Source siap untuk review; aktivasi production tetap menunggu persetujuan dan checklist operator/Supabase. PR #2 tidak diubah.

## Identitas dan path aktual (SSH read-only)

| Objek | Hasil |
|---|---|
| Akun deployment | rkkyweb, UID 1206, grup utama rkky GID 1205 |
| HOME SSH | /home/rkkyweb, mode 0750, owner rkkyweb:rkky |
| Site user / pool | rkky:rkky, UID 1205 |
| htdocs akun deployment | Symlink /home/rkkyweb/htdocs → /home/rkky/htdocs |
| Checkout dan baseline fisik | /home/rkky/htdocs/rkky.my.id, mode 0770 |
| Root release baru | /home/rkky/htdocs/.campusspace-releases |
| Pointer | /home/rkky/htdocs/.campusspace-releases/current |
| Root Nginx yang disiapkan | /home/rkky/htdocs/.campusspace-releases/current/public |
| Shared environment | /home/rkky/htdocs/rkky.my.id/.env, 0660 rkkyweb:rkky |
| Shared data | storage/app/public, storage/app/private, framework/sessions, framework/cache/data dan logs pada baseline |
| Cache dan compiled views | Masing-masing release sendiri; grup meniru baseline, mode 2770 |

Versi script lama menaruh root di /home/rkkyweb/campusspace-releases. Patch kini menurunkannya dari parent path checkout fisik, sehingga seluruh kode tetap di bawah area site user. Lokasi lama belum dibuat di host. Tidak perlu mengizinkan pool mengakses seluruh HOME rkkyweb.

## Kompatibilitas host dan batas audit

File /etc/php/8.4/fpm/pool.d/rkky.my.id.conf dapat dibaca. Pool user/group rkky dan listen 127.0.0.1:19014 dengan allowed_clients 127.0.0.1. Tidak ada override open_basedir atau OPcache yang terdeteksi pada pool ini. File FPM ini yang dapat dibaca menunjukkan opcache.enable=1, enable_cli=1, validate_timestamps=1, revalidate_freq=2, revalidate_path=1. Nilai efektif request masih bisa dipengaruhi PHP_VALUE/PHP_ADMIN_VALUE pada vhost atau .user.ini.

Direktori konfigurasi Nginx tidak dapat dibaca akun deployment. Proses worker juga tidak terlihat melalui akses proses akun ini. Daftar passwd mengandung nginx, www-data dan clp, tetapi keberadaannya tidak membuktikan identitas worker aktif. Operator harus memeriksa nginx -T dan user/group proses yang nyata. Jangan mengasumsikan www-data, jangan mengubah grup daemon secara global.

Parent /home/rkky memiliki 0750 dan /home/rkky/htdocs 0770, owner rkky:rkky. SSH rkkyweb berada pada grup rkky sehingga dapat menyiapkan root sebagai owner rkkyweb:rkky sesudah persetujuan. FPM rkky dapat menelusuri root/release grup 2750. Kebutuhan worker Nginx membaca aset harus diperiksa dengan identitas sebenarnya. Mekanisme yang sekarang membuat aset baseline dapat dibaca Nginx belum terlihat dari audit terbatas ini.

Kedua path berada pada filesystem ext4 yang sama. rename pointer berlangsung dalam satu direktori. Atomic rename menjaga pemilihan release; aplikasi masih memerlukan health check, readiness serta latihan pada vhost/pool yang sebenarnya. SIGTERM/INT diproses lewat EXIT rollback, tetapi SIGKILL/power loss tidak dapat ditangani trap. Operator harus memeriksa current dan health sebelum memulihkan, bukan menebak release terakhir.

## Perubahan source

- Diagnosis deployment berupa phase, source line dan exit status tanpa mencetak command/env. Artifact gagal hanya mengambil baris metadata [campusspace].
- Root release berada di area site user; direktori release setgid/grup 2750. .env serta data disymlink ke baseline, compiled views/config cache milik release.
- Aset hashed release sebelumnya disalin ke release baru sebelum aset baru diekstrak. Halaman yang sudah terbuka dapat meminta nama aset lama setelah cutover.
- Permission log Laravel 0660 mendukung penulisan oleh SSH dan FPM pada grup aplikasi yang sama.
- Readiness mendeteksi schema signal yang belum dikenal PostgREST. Tidak ada penghapusan gerbang session encryption, email, Realtime, aset, SSH host verification atau release SHA.
- Simulasi POSIX menjalankan script deployment aktual dengan Git/Composer/PHP/HTTP doubles pada direktori sementara. CI menjalankannya sebelum tes Laravel.

## Bukti dan batas pengujian

| Pemeriksaan | Status / cakupan |
|---|---|
| Local PHPUnit | Dijalankan kembali sebelum commit; HTTP difake, tanpa driver pgsql/pdo_pgsql |
| JavaScript / Vite / Blade / actionlint | Dijalankan sebelum commit |
| Simulasi cutover sukses | Memverifikasi SHA baru, pointer, shared env/sesi, aset lama+baru dan data baseline |
| Readiness gagal | Harus tetap memilih baseline |
| Health gagal sesudah switch | Harus memulihkan baseline dan menjaga .env, uploads, sesi dan marker lama |
| Lingkungan Linux lokal | WSL tersedia sebagai command, tetapi VM tidak dapat dimulai karena fitur host tidak aktif; simulasi POSIX dibuktikan lewat Ubuntu CI |
| CI PR patch | Hasil akhir dan URL dilaporkan pada Pull Request sebelum handoff |
| Nginx/PHP-FPM end-to-end | Membutuhkan operator/staging; doubles bukan pengujian pool CloudPanel |
| Live database | Tidak diubah; konfigurasi, SQL dan email dikerjakan tim Supabase |

## Baseline rollback

Audit sebelumnya dan health domain masih melayani de9bfe4ae7311ef4549b9c1bd560da7182a88d31 dalam mode demo, ready=true. Baseline harus tetap di path fisik /home/rkky/htdocs/rkky.my.id. Jangan fast-forward checkout ini sebagai bagian cutover atomik; git fetch boleh mengambil objek untuk git archive tanpa mengganti file baseline. Jangan menghapus release lama, .env, storage, config cache baseline atau APP_KEY.

Sebelum konfigurasi, simpan secara privat backup vhost dan .env dengan permission 0600 di folder owner 0700 di luar public, serta catat SHA/health baseline. Jangan masukkan backup ke Git. Uji restore backup database ditangani tim. Menyalakan enkripsi sesi dapat memerlukan login ulang. Rollback source memakai key dan storage yang sama, tetapi sesi yang formatnya berubah mungkin perlu login ulang lagi.

## Checklist manual — sesudah persetujuan, akun deployment

Perintah ini adalah prosedur yang disiapkan, belum dieksekusi pada server. Akun rkkyweb memiliki akses grup yang relevan, tidak memerlukan sudo untuk root release baru.

    id
    test "$(id -un)" = rkkyweb
    test "$(readlink -e /home/rkkyweb/htdocs/rkky.my.id)" = /home/rkky/htdocs/rkky.my.id
    test "$(cat /home/rkky/htdocs/rkky.my.id/storage/app/campusspace-release)" = de9bfe4ae7311ef4549b9c1bd560da7182a88d31
    test ! -e /home/rkky/htdocs/.campusspace-releases
    install -d -m 2750 /home/rkky/htdocs/.campusspace-releases
    ln -s /home/rkky/htdocs/rkky.my.id /home/rkky/htdocs/.campusspace-releases/current
    readlink -e /home/rkky/htdocs/.campusspace-releases/current
    stat -c '%a %U:%G' /home/rkky/htdocs/.campusspace-releases

Expected: pointer awal ke checkout baseline, root 2750 rkkyweb:rkky. Jika root/pointer sudah ada, berhenti dan tinjau; jangan menimpa dengan ln -sfn. Dampak langkah ini hanya menambah path privat sebelum vhost diarahkan. Rollback persiapan sebelum vhost diubah cukup membiarkannya tidak terpakai. Jangan menghapus path jika sudah dipakai request atau release.

## Checklist manual — operator CloudPanel / administrator bila diperlukan

1. CloudPanel → Sites → rkky.my.id → Settings → Domain Settings menyediakan Root Directory. Target final adalah /home/rkky/htdocs/.campusspace-releases/current/public. Jika field membatasi ke path relatif dalam htdocs, gunakan .campusspace-releases/current/public dan verifikasi hasil konfigurasi absolut. Jangan mengisi /home/rkkyweb sebagai root.
2. CloudPanel → site → Vhost Editor: simpan salinan lama dahulu. Pertahankan server_name, sertifikat, TLS, redirect HTTPS dan port/listen yang sudah bekerja. Ubah hanya root yang relevan pada server PHP dan server aset/proxy internal jika template menggunakan dua block. Pool tetap 127.0.0.1:19014.
3. Pada PHP location, gunakan satu definisi SCRIPT_FILENAME berbasis realpath. Hapus definisi duplikat hanya jika template memiliki keduanya. Contoh penggantian setelah meninjau block aktual:

       root /home/rkky/htdocs/.campusspace-releases/current/public;
       fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
       fastcgi_param DOCUMENT_ROOT $realpath_root;

   Pertahankan fastcgi_pass yang sudah mengarah ke pool site. Jangan menambahkan PHP handler kedua. Tinjau disable_symlinks: kebijakan if_not_owner dapat menolak pointer awal karena symlink milik rkkyweb tetapi checkout baseline milik rkky. Administrator perlu menyetujui pengecualian terarah pada path rilis atau kebijakan ownership yang kompatibel; jangan menonaktifkan kontrol symlink untuk seluruh host.
4. CloudPanel → site → Settings → PHP Settings → Additional Configuration Directives: periksa open_basedir efektif termasuk yang disuntikkan oleh Vhost Editor. Jika dibatasi ke root situs lama, tambahkan /home/rkky/htdocs/.campusspace-releases dan baseline, serta pertahankan direktori temp/session yang sudah diperlukan. Jangan mengosongkan pembatasan seluruh host. Dengan path resolved yang unik, OPcache dapat meng-cache setiap release secara terpisah. Pertahankan validate_timestamps=1 dan revalidate_path=1 yang ada, lalu buktikan FPM melayani SHA baru ketika staging berpindah. Jangan menyimpulkan reset OPcache CLI memengaruhi FPM.
5. Jika perlu administrator: identifikasi worker dengan nginx -T dan ps. Verifikasi baca aset, file index dan traverse parent dengan identitas aktual, misalnya sudo -u <worker> test -r <current>/public/campusspace.svg serta sudo -u rkky test -r <current>/.env. Jangan cat .env. Untuk cache, sudo -u rkky test -w <release>/bootstrap/cache dan storage/framework/views harus exit 0. Operator deployment juga perlu akses tulis direktori itu.
6. Jika perlu ACL traversal, administrator memberikan hanya x pada parent privat yang diperlukan dan rX pada root/release aset yang dibutuhkan, atau gunakan model grup situs CloudPanel yang sudah berlaku. Rekam getfacl sebelum perubahan dan gunakan setfacl --restore dari backup untuk rollback. Jangan memberi baca terhadap .env kepada worker aset dan jangan menggunakan chmod 777. Identitas worker yang belum diketahui tidak boleh langsung dimasukkan ke perintah ACL.
7. CloudPanel memvalidasi syntax Vhost Editor. Administrator dengan hak sesuai dapat memeriksa nginx -t sebelum reload terkontrol. Akun deployment tidak diasumsikan mampu menjalankan ini. Buktikan health, homepage dan aset masih melayani SHA baseline setelah penggantian root, sebelum rilis aplikasi baru.
8. Rollback perubahan vhost: pulihkan root dan SCRIPT_FILENAME dari salinan konfigurasi semula, validasi syntax dan lakukan reload melalui CloudPanel. Root lama /home/rkky/htdocs/rkky.my.id/public tetap tersedia. Jika ini gagal, administrator harus memakai akses server yang sah. Jangan mengubah DNS/SSL.

## Konfigurasi Laravel yang disiapkan

Setelah tim menyatakan Supabase siap dan perubahan production disetujui, operator menyunting hanya variabel yang diperlukan:

    APP_ENV=production
    APP_DEBUG=false
    APP_URL=https://rkky.my.id
    SESSION_DRIVER=file
    SESSION_ENCRYPT=true
    SESSION_SECURE_COOKIE=true
    CACHE_STORE=file
    QUEUE_CONNECTION=sync
    SUPABASE_REALTIME_ENABLED=true

APP_KEY, SUPABASE_URL dan SUPABASE_PUBLISHABLE_KEY yang valid tetap dipertahankan. Jangan menjalankan key:generate. Selama database belum siap, jangan menyalakan flag dan jangan deploy. Tim Supabase mengonfirmasi schema signal, publication dan email verification; source readiness tetap akan memblokir nilai yang belum siap. Periksa efek config cache pada baseline, jangan membersihkan cache live untuk mencoba memaksa nilai baru.

## Gate sebelum deployment

- [ ] Operator menyetujui konfigurasi dan backup baseline/vhost/env tersedia.
- [ ] Root/current, PHP location, open_basedir, permission dan OPcache diuji pada staging.
- [ ] Tim Supabase mengonfirmasi SQL/Auth/SMTP dan uji akun yang diotorisasi.
- [ ] SESSION_ENCRYPT dan flag Realtime sesuai hasil tim; APP_KEY tetap sama.
- [ ] PR patch lulus CI dan mendapat review. PR #2 tidak digabung.
- [ ] Persetujuan merge main/deploy diberikan terpisah, karena main memicu deployment otomatis.
- [ ] Health SHA lama dicek sebelum cutover dan normal/SHA baru sesudah cutover.
- [ ] Latihan rollback pool sebenarnya lulus dan release lama dipertahankan.

## Simulasi dan pemulihan

CI memverifikasi script aktual untuk success, penolakan readiness, dan health failure setelah pointer berpindah. Snapshot env, uploads, sesi dan marker baseline harus sama di semua kasus. Perubahan pointer memakai rename symlink pada filesystem sama. Aset lama dipertahankan di release baru. Simulasi memakai doubles untuk HTTP/PHP/Composer/Git; ia tidak membuktikan settings Nginx, SMTP atau delivery realtime.

Pemulihan manual sesudah cutover yang disetujui harus memakai lock root release yang sama, pointer sebelumnya yang sudah dicatat dan symlink sementara di direktori yang sama. Contoh khusus mengembalikan baseline pertama:

    root=/home/rkky/htdocs/.campusspace-releases
    (
      flock -n 9 || exit 1
      slot=$(mktemp -d "$root/.rollback.XXXXXXXX")
      ln -s /home/rkky/htdocs/rkky.my.id "$slot/current"
      mv -Tf -- "$slot/current" "$root/current"
      rmdir -- "$slot"
    ) 9>"$root/deploy.lock"
    curl -fsS https://rkky.my.id/health/campusspace

Expected SHA de9bfe4 dan mode demo untuk baseline historis ini. Pada deployment berikutnya, gunakan previous target yang kompatibel, bukan hardcode baseline pertama. Jangan rollback data/schema; tim database menangani kompatibilitas terpisah. Jangan membuang direktori rilis selama request FPM lama masih mungkin berjalan.

## Bila hak CloudPanel tidak cukup

Model ini kompatibel secara prinsip dengan SSH grup situs dan ext4 yang diamati, tetapi aktivasi memerlukan operator yang dapat menyunting vhost bila akun CloudPanel pengguna tidak memiliki hak tersebut. Alternatif pertama adalah root/current di bawah htdocs seperti patch ini, yang mengurangi kebutuhan akses lintas HOME.

Jika administrator melarang perubahan vhost/symlink, alternatif deployment langsung ke checkout memerlukan backup release privat, serialisasi lock, preflight di worktree, dan pemulihan code/vendor/manifest secara terkoordinasi. Ia dapat menimbulkan jendela file campuran dan mungkin membutuhkan maintenance. Karena pengguna mensyaratkan baseline tetap tersedia, alternatif itu belum dipilih atau diaktifkan. Jangan diam-diam beralih ke cp/rsync live. Minta operator membuka path atomic yang diisolasi, atau sepakati jendela maintenance dan prosedur rollback berbeda sebelum mengimplementasikan fallback.

## Referensi resmi

- [CloudPanel Settings](https://www.cloudpanel.io/docs/v2/frontend-area/settings/) — Root Directory dan PHP Additional Configuration Directives.
- [CloudPanel Vhost Editor](https://www.cloudpanel.io/docs/v2/frontend-area/vhost/) — editing vhost dengan pemeriksaan syntax.
- [Nginx core variables](https://nginx.org/en/docs/http/ngx_http_core_module.html#var_realpath_root) — resolved document root.
- [PHP OPcache settings](https://www.php.net/manual/en/opcache.configuration.php) — validation dan path revalidation.

## Hasil CI PR patch

[PR #3](https://github.com/RickykennardW/rkky-website/pull/3) dibuat terpisah sebagai Draft. [Run 46555622845](https://github.com/RickykennardW/rkky-website/actions/runs/46555622845) lulus kedua job validasi pada commit 01812b3. Job deploy skipped. Hasilnya mencakup tiga simulasi POSIX yang sebelumnya tidak bisa berjalan lewat WSL lokal. Pemeriksaan dan dokumen lanjutan pada branch yang sama harus tetap lulus CI terakhir sebelum merge.

## Shared permission � verifikasi dua identitas

Audit sebelumnya mencatat storage/app/public dan private 0755 dengan owner rkkyweb:rkky. Itu writable untuk SSH tetapi belum writable bagi pool rkky. Operator harus memperbaikinya hanya setelah persetujuan, tanpa mengubah konten atau APP_KEY. SSH pemilik dapat menambahkan group-write/setgid pada direktori yang dimilikinya; direktori/file milik user lain membutuhkan site user atau administrator.

    project=/home/rkky/htdocs/rkky.my.id
    for part in storage/app/public storage/app/private storage/framework/sessions storage/framework/cache/data storage/logs; do
      test -d "$project/$part" || exit 1
      chmod g+ws "$project/$part"
    done

Perintah tersebut menambah akses grup aplikasi, tidak memakai recursive chmod dan tidak mengubah permission file privat di bawah app/private. Administrator mengecek existing cache/log files yang akan ditulis kedua akun dan menyesuaikan group rkky serta group-write hanya pada scope cache/log aplikasi, bukan semua data pengguna. Config logging patch menetapkan file log aplikasi 0660 agar kedua identitas grup dapat menulis log baru.

Expected: tes berikut masing-masing exit 0 untuk setiap shared path sesudah perubahan yang disetujui. Akun deployment menjalankan test -w sendiri; administrator dapat menjalankan sudo -u rkky test -w <absolute-path> untuk pool. Tes file log existing juga harus berhasil sebagai kedua identitas. Rekam stat/getfacl semula secara privat sebelum mengubah permission. Rollback permission harus memakai metadata awal yang direkam, jangan menebak seluruh direktori perlu kembali 0755.

Default ACL setgid pada direktori hanya membantu pemilikan grup. File cache lama yang sudah group-read-only tetap memerlukan koreksi terarah. Upload privat yang dimiliki FPM tidak perlu dijadikan readable oleh semua user. Runtime uji dua identitas ini belum dilakukan karena tidak ada izin perubahan server atau sudo.

## Handoff

Tidak ada konfigurasi CloudPanel atau environment production yang diubah dalam pekerjaan ini. Main dan baseline tetap tersedia. CI terbaru serta URL PR patch dilaporkan bersama handoff; persetujuan publish patch ini tidak mengizinkan merge/deploy. Kesiapan ini menyelesaikan source serta runbook Laravel/Actions/CloudPanel dan mempertahankan blocker eksternal secara eksplisit.


## Finalisasi repository dan host � 1 Desember 2026

PR #3 sudah di-merge ke main. PR #2 ditutup tanpa merge redundan. Checkpoint runtime ada dalam main; delapan tambahan historis PR #2 serta seluruh refs disimpan dalam bundle privat terverifikasi di luar repository sebelum branch lama dihapus. Hanya branch main dipertahankan pada lokal dan remote. Working tree utama disinkronkan melalui fast-forward, .env lokal dipertahankan byte demi byte, dan worktree lama dipertahankan dalam keadaan detached agar file ignored serta data test tetap tersedia.

SESSION_ENCRYPT pada environment production kini true setelah backup privat baru diverifikasi. APP_KEY tetap sama. Direktori shared public/private/sessions/cache/logs mendapat group-write/setgid secara terarah; isi file tidak diubah. Probe singkat FPM membuktikan semua shared path tersebut writable oleh UID 1205. File probe dihapus sesudah pemeriksaan.

### Root dan baseline awal yang kompatibel

Penggantian root pertama sempat memberi 404. Root lama langsung dipulihkan dan health kembali 200. Log Nginx mencatat Too many levels of symbolic links; pointer current milik rkkyweb sementara direktori checkout baseline milik rkky. Pola ini konsisten dengan pembatasan ownership symlink, bukan loop filesystem karena readlink -e berhasil.

Solusi yang diterapkan mempertahankan pembatasan host: source SHA de9bfe4, vendor, aset dan config cache baseline disalin ke release milik rkkyweb dengan grup rkky di bawah release root, lalu .env dan storage diarahkan ke baseline asli. Direktori checkout asli tidak dipindah atau dihapus. Pointer serta target kini memiliki UID yang sama. Path baseline aktif tercatat secara privat pada backup konfigurasi server. Script deployment kini memeriksa ownership tersebut sebelum melanjutkan.

CloudPanel Root Directory sekarang .campusspace-releases/current/public. Vhost tetap memakai placeholder root untuk kedua block yang sudah ada; hanya SCRIPT_FILENAME diubah menjadi $realpath_root$fastcgi_script_name. SSL, redirect, port dan proxy tidak diubah. Template vhost awal dicadangkan privat sebelum perubahan.

Verifikasi akhir melalui probe FPM: current_docroot=true, physical_script=true, UID=1205. Homepage, dua aset terpilih dan health memberi 200. SHA aktif tetap de9bfe4 dan mode demo sebagai baseline pemulihan. Tidak ada bypass readiness, RLS atau perubahan schema/data Supabase.

### Pipeline otomatis dan blocker eksternal

Push/merge main otomatis menjalankan satu workflow: Laravel/JS/Vite dan SQL terisolasi, kemudian deploy dengan lock dan health/rollback. Tidak ada environment approval manual per push. Main run 46559952315 lulus kedua job validasi. Deploy berjalan sampai production-readiness lalu berhenti sebelum switch dengan tiga pesan: flag Realtime belum enabled, auto-confirm email masih aktif, dan schema signal belum tersedia.

Anggota tim menyelesaikan preflight/migration signal yang sudah direview, publikasi Realtime, Auth/SMTP serta verifikasi email. Setelah itu SUPABASE_REALTIME_ENABLED=true perlu ditetapkan pada .env production dan workflow pada tip main dijalankan kembali. Jangan mengulangi transition HTTPS lama. Tidak ada perubahan source yang diperlukan untuk menghapus gerbang ini. Status run pada commit akhir dapat dilihat di halaman Actions main.

Contoh rollback pada bagian sebelumnya yang menunjuk checkout langsung hanya valid untuk vhost/root awal. Setelah persiapan same-owner ini, gunakan previous release target yang dicatat dalam backup konfigurasi atau pulihkan root vhost lama dahulu. Jangan mengarahkan current ke checkout dengan owner berbeda dan menganggap pemeriksaan Nginx akan menerimanya.
