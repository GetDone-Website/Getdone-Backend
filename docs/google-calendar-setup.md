# Panduan Google Calendar untuk GetDone

Google dipakai **hanya untuk sinkronisasi kalender** (disambungkan dari halaman Profil). Login/daftar tetap email + password.

## 1. Setup Google Cloud (sekali, ±15 menit)
1. Buka https://console.cloud.google.com → buat proyek baru (mis. `GetDone`).
2. **APIs & Services → Library** → cari **Google Calendar API** → **Enable**. (Lupa langkah ini = error "Calendar API belum diaktifkan".)
3. **APIs & Services → OAuth consent screen** (Google Auth Platform):
   - User type: **External**; isi nama aplikasi, email dukungan, email developer.
   - Publishing status biarkan **Testing**.
   - **Test users**: tambahkan SEMUA email Google yang akan dipakai demo (maks. 100). Akun yang tidak terdaftar akan ditolak Google.
   - Scopes: `openid`, `email`, `.../auth/calendar.app.created`, `.../auth/calendar.events.readonly`.
4. **Credentials → Create credentials → OAuth client ID** → Application type **Web application**:
   - **Authorized redirect URIs** (harus SAMA PERSIS, termasuk http/https, port, tanpa garis miring akhir):
     `http://127.0.0.1:4000/api/google/callback`
     (sesuaikan bila backend dijalankan di alamat lain; nilai yang dipakai backend tampil di `GET /api/google/status` → `redirect_uri`).
5. Salin **Client ID** dan **Client secret**.

## 2. Backend
Tambahkan ke `Getdone-Backend/.env` (jangan di-commit):
```
GOOGLE_CLIENT_ID=...
GOOGLE_CLIENT_SECRET=...
# opsional bila berbeda dari default
GOOGLE_REDIRECT_URI=http://127.0.0.1:4000/api/google/callback
FRONTEND_URL=http://localhost:5173
```
Lalu jalankan:
```
php artisan migrate
php artisan config:clear
php artisan test
```

## 3. Cara memakai
Profil → **Google Calendar → Hubungkan Google** → pilih akun (klik "Lanjutan → Buka GetDone (tidak aman)" pada peringatan *unverified app*; ini normal untuk mode Testing) → **centang semua izin**.
Setelah itu tugas muncul di kalender "GetDone" di Google dan sebaliknya (sinkron ±5 menit atau tombol "Sinkronkan sekarang"). Dashboard → kalender → **Impor dari Google** untuk mengambil acara dari kalender utama.

## 4. Batasan mode Testing (wajib diketahui)
- Token berlaku **7 hari**, lalu koneksi berakhir → tombol **Hubungkan ulang** muncul di Profil.
- Maksimal 100 test user; muncul peringatan "aplikasi belum diverifikasi".
- Sinkronisasi berbasis polling (bukan real-time instan).

## 5. Checklist sebelum demo
- [ ] Email semua penampil demo ada di Test users.
- [ ] Koneksi Google dibuat/diperbarui **≤ 7 hari** sebelum demo (cek status di Profil).
- [ ] `php artisan migrate` sudah dijalankan; `.env` terisi; backend & frontend hidup.
- [ ] Google Calendar API **Enabled**; redirect URI cocok persis.
- [ ] Uji alur penuh sekali: hubungkan → tambah tugas di web → cek di Google → ubah di Google → "Sinkronkan sekarang".
- [ ] Izin notifikasi browser sudah diberikan.
- [ ] Cadangan bila internet bermasalah: rekaman video alur demo; aplikasi tetap berfungsi tanpa Google.

## 6. Menjalankan project (urutan)
1. Backend (terminal 1): `cd Getdone-Backend` → `php artisan migrate` (sekali) → `php artisan config:clear` → `php artisan serve --port=4000`
2. Frontend (terminal 2): `cd Getdone-Frontend` → `npm install` (sekali) → `npm run dev`
3. Buka **http://localhost:5173** (jangan campur dengan 127.0.0.1:5173: login tersimpan per alamat, sehingga setelah kembali dari Google Anda tampak "logout").
4. Daftar/login → Profil → Hubungkan Google.

Masalah umum:
- "Google belum dikonfigurasi" → isi GOOGLE_CLIENT_ID/SECRET lalu `php artisan config:clear`, restart `serve`.
- `redirect_uri_mismatch` → URI di Google Cloud ≠ nilai `redirect_uri` di `GET /api/google/status`.
- `access_denied` / "belum diverifikasi" → email belum masuk Test users.
- "Calendar API belum diaktifkan" → Enable Google Calendar API di proyek yang sama dengan Client ID.
- Tombol "Hubungkan ulang" → masa uji 7 hari habis atau akses dicabut; klik lalu setujui lagi.
