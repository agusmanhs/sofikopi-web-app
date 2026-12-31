# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Gambaran Proyek

**SOFIKOPI** — Sistem Absensi & Manajemen Pegawai (SAMS) berbasis enterprise yang dibangun dengan **Laravel 12 / PHP 8.2+**. Frontend menggunakan Bootstrap 5 dengan template admin Sneat (Materialize), jQuery, DataTables, Select2, dan SweetAlert2. Vite menangani bundling aset.

---

## Perintah

```bash
# Setup pertama kali
composer setup          # instal dependensi, salin .env, migrasi, build aset

# Development (menjalankan server + queue + pail log + vite secara bersamaan)
composer dev

# Layanan individual
php artisan serve
npm run dev             # vite dev server
php artisan queue:listen --tries=1
php artisan pail --timeout=0

# Build untuk produksi
npm run build
# atau
yarn build

# Tes
composer test           # bersihkan config cache lalu jalankan phpunit
php artisan test --filter=NamaTes    # satu tes tertentu

# Code style
./vendor/bin/pint       # Laravel Pint (PSR-12)

# Dokumentasi API
php artisan l5-swagger:generate

# Migrasi
php artisan migrate
php artisan migrate:fresh --seed
```

---

## Arsitektur

### Alur Request

Semua logika bisnis mengalir secara ketat: `Controller → Service → Repository`

- **Controllers** (`app/Http/Controllers/`) — tipis; hanya mengekstrak input request dan memanggil service. Selalu gunakan class `FormRequest` untuk input yang mengubah data, dan `App\Helpers\ResponseHelper` untuk respons JSON/AJAX.
- **Services** (`app/Services/`) — berisi logika bisnis dan membungkus transaksi database. Extend dari `BaseService`.
- **Repositories** (`app/Repositories/`) — hanya query Eloquent. Extend dari `BaseRepository` dan implementasikan interface yang sesuai dari `app/Interfaces/Repositories/`.
- **Binding** — setiap pasangan repository/service baru harus didaftarkan di `App\Providers\AppServiceProvider::register()`.

### Otorisasi (RBAC)

Permission disimpan sebagai kolom pivot (`can_create`, `can_read`, `can_update`, `can_delete`) pada tabel pivot `role_menu` antara `roles` dan `menus`.

- `User::hasPermission($menuSlug, $action)` memeriksa pivot tersebut.
- `Gate::before` memberikan akses penuh untuk role `super-admin`.
- Middleware `CheckPermission` (diterapkan per route sebagai `check.permission:<slug>`) memetakan nama method route ke aksi CRUD.
- Menu sidebar dibangun secara dinamis di `AppServiceProvider` dengan query `role->menus()` berfilter `can_read`, lalu dibagikan ke semua view melalui `View::composer`.

### Activity Logging (Audit Trail)

Trait `LogsActivity` (`app/Traits/LogsActivity.php`) digunakan oleh model/controller. Panggil `$this->logActivity($action, $module, $description, $subject, $properties)` di mana pun diperlukan pencatatan audit ke tabel `activity_logs`.

### Notifikasi Telegram

`TelegramService` (`app/Services/TelegramService.php`) menangani semua pesan keluar ke Telegram. Konfigurasi `TELEGRAM_BOT_TOKEN` dan `TELEGRAM_CHAT_ID` di `.env`. Gunakan method convenience:

```php
app(TelegramService::class)->notify("JUDUL", ['Kunci' => 'Nilai'], '🔔', $optionalPhotoPath);
```

Notifier bawaan tersedia untuk absensi (`notifyAbsenMasuk`, `notifyAbsenPulang`) dan izin (`notifyIzinCreated`, `notifyIzinStatus`).

### API

REST API di bawah `/api/` menggunakan auth token Laravel Sanctum. Controller berada di `app/Http/Controllers/Api/`. Endpoint webhook Telegram bersifat publik di `POST /api/telegram/webhook`.

### Konvensi Frontend

- Semua view menggunakan `@extends('layouts/layoutMaster')`.
- DataTables harus memiliki `responsive: { details: { type: 'column' } }` dan kolom kosong di `targets: 0` untuk toggle mobile.
- Gunakan `Select2` untuk dropdown entitas dan `window.AlertHandler` (SweetAlert2) untuk konfirmasi/notifikasi.
- Tampilan template dikonfigurasi melalui `config/custom.php` dan diselesaikan saat runtime oleh `App\Helpers\ViewConfigHelper` (alias sebagai `Helper`).

### Konfigurasi Penting

| Kunci Config | Fungsi |
|---|---|
| `services.telegram.token` / `chat_id` | Kredensial bot Telegram |
| `config/custom.php` | Pengaturan layout/tema UI |
| `config/l5-swagger.php` | Dokumentasi API |
| `FILESYSTEM_DISK=google` | Penyimpanan Google Drive opsional via `masbug/flysystem-google-drive-ext` |

### Kelompok Modul

| Grup | Prefix Route | Model Utama |
|---|---|---|
| RBAC | `/user`, `/role`, `/menu`, `/permission` | `User`, `Role`, `Menu` |
| HR / Master | `/divisi`, `/shift`, `/kantor`, `/jenis-izin`, `/pegawai` | `Divisi`, `Shift`, `Kantor`, `Pegawai` |
| Absensi | `/absensi/*` | `Absensi`, `LokasiAbsenPegawai`, `HariLibur` |
| Izin | `/izin/*` | `Izin`, `JenisIzin` |
| Aktivitas | `/aktivitas/kunjungan`, `/aktivitas/produksi` | `Kunjungan`, `Produksi` |
| Master (Produk/Mitra) | `/master/*` | `Products`, `ProductCategory`, `Mitra`, `MitraCategory` |
| Wilayah | `/master/wilayah/*` | `Province`, `Regency`, `District` |

---

## Menambahkan Modul Baru

1. Buat `{Nama}Repository` yang meng-extend `BaseRepository` + `{Nama}RepositoryInterface`.
2. Buat `{Nama}Service` yang meng-extend `BaseService`.
3. Daftarkan keduanya di `AppServiceProvider::register()`.
4. Buat `{Nama}Request` yang meng-extend `BaseRequest` untuk validasi form.
5. Buat controller tipis yang meng-inject service via constructor promotion.
6. Daftarkan route di `routes/web.php` dengan middleware `check.permission:<slug>` yang sesuai.
7. Tambahkan entri menu di database (atau fallback `resources/menu/verticalMenu.json`) dan atur permission role di `/permission`.
