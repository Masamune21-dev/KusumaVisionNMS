<?php

use App\Http\Controllers\Api\V1\AlarmController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\FtthRecordController as ApiFtthRecordController;
use App\Http\Controllers\Api\V1\GenieacsController as ApiGenieacsController;
use App\Http\Controllers\Api\V1\MapController;
use App\Http\Controllers\Api\V1\OdpController;
use App\Http\Controllers\Api\V1\OltController;
use App\Http\Controllers\Api\V1\OnuActionController;
use App\Http\Controllers\Api\V1\OnuController;
use App\Http\Controllers\Api\V1\OnuRegistrationController;
use App\Http\Controllers\Api\V1\PublicStatusController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\SummaryController;
use App\Http\Controllers\Api\V1\UnconfiguredOnuController;
use App\Http\Controllers\FtthCableController;
use App\Http\Controllers\FtthNodeController;
use App\Http\Controllers\MapCableController;
use App\Http\Middleware\BlockDemoWrites;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| REST API v1 (KusumaVision NMS)
|--------------------------------------------------------------------------
| API monitoring + aksi untuk web aplikasi lain & aplikasi Android (mobile/).
| Autentikasi: Bearer token (Laravel Sanctum). Lihat docs/API.md.
| Semua rute di-prefix `/api` (bootstrap/app.php) + grup `v1` di bawah ini.
|
| SAKLAR ON/OFF — set $apiEnabled=false untuk menutup total permukaan API
| (semua /api* jadi 404). Rute API ikut di-cache bersama rute web: setelah
| mengubah, jalankan `php artisan route:cache` (lalu reload php8.3-fpm).
*/

$apiEnabled = true;

// Di environment testing, rute selalu didaftarkan agar test API tetap berjalan.
if (! $apiEnabled && ! app()->environment('testing')) {
    return;
}

Route::prefix('v1')->group(function () {
    // Publik — tukar kredensial dengan token akses (throttle ketat: anti brute-force).
    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:10,1')
        ->name('api.auth.login');

    // Publik (tanpa token) — status agregat aman untuk di-embed di web lain.
    // Hanya angka, tanpa data pelanggan / IP OLT. CORS aktif untuk `api/*`.
    Route::get('public/status', PublicStatusController::class)
        ->middleware('throttle:api')
        ->name('api.public.status');

    // Terproteksi token (Authorization: Bearer <token>). 120 req/menit per token.
    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        Route::get('me', [AuthController::class, 'me'])->name('api.me');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('api.auth.logout');

        Route::get('summary', [SummaryController::class, 'index'])->name('api.summary');
        Route::get('search', [SearchController::class, 'index'])->name('api.search');

        // Registrasi/pencabutan token perangkat untuk push FCM (aplikasi Android).
        Route::post('devices', [DeviceController::class, 'store'])->name('api.devices.store');
        Route::delete('devices', [DeviceController::class, 'destroy'])->name('api.devices.destroy');
        Route::post('devices/test', [DeviceController::class, 'test'])->name('api.devices.test');

        Route::get('olts', [OltController::class, 'index'])->name('api.olts.index');
        Route::get('olts/{olt}', [OltController::class, 'show'])->name('api.olts.show');

        Route::get('olts/{olt}/ports/{slot}/{port}/onus', [OnuController::class, 'portIndex'])
            ->whereNumber(['slot', 'port'])
            ->name('api.olts.port-onus');
        Route::get('olts/{olt}/onus/{slot}/{port}/{onuId}', [OnuController::class, 'show'])
            ->whereNumber(['slot', 'port', 'onuId'])
            ->name('api.olts.onu.show');

        // Perangkat yang terhubung ke satu ONU, dibaca dari GenieACS. Memanggil
        // NBI, jadi hanya dipanggil saat layar detail dibuka.
        Route::get('olts/{olt}/onus/{slot}/{port}/{onuId}/acs-clients', [ApiGenieacsController::class, 'connectedDevices'])
            ->whereNumber(['slot', 'port', 'onuId'])
            ->name('api.onus.acs-clients');

        Route::get('olts/{olt}/unconfigured', [UnconfiguredOnuController::class, 'index'])
            ->name('api.olts.unconfigured');
        Route::get('olts/{olt}/register/options', [OnuRegistrationController::class, 'options'])
            ->name('api.olts.register.options');

        Route::get('onus', [OnuController::class, 'index'])->name('api.onus.index');

        Route::get('alarms', [AlarmController::class, 'index'])->name('api.alarms.index');

        // ODP + Peta (baca-saja; ganti warna ODP ada di grup tulis di bawah) — pin ONU/ODP
        // untuk peta full-screen di aplikasi Android,
        // dan daftar ODP beserta ONU di dalamnya. Kepemilikan dijaga PartnerOltScope.
        Route::get('odps', [OdpController::class, 'index'])->name('api.odps.index');
        Route::get('odps/{odp}', [OdpController::class, 'show'])->name('api.odps.show');
        Route::get('odps/{odp}/onus', [OdpController::class, 'onus'])->name('api.odps.onus');
        // Berkas foto ODP (disk privat) — hanya lewat rute ber-token ini.
        Route::get('odps/{odp}/photo', [OdpController::class, 'photo'])->name('api.odps.photo');

        Route::get('ftth/odcs', [FtthNodeController::class, 'index'])->defaults('type', 'odc')->name('api.ftth.nodes.odcs');
        Route::get('ftth/otbs', [FtthNodeController::class, 'index'])->defaults('type', 'otb')->name('api.ftth.nodes.otbs');
        Route::get('ftth/nodes/{node}', [FtthNodeController::class, 'show'])->whereNumber('node')->name('api.ftth.nodes.show');
        Route::get('ftth/nodes/{node}/photo', [FtthNodeController::class, 'photo'])->whereNumber('node')->name('api.ftth.nodes.photo');
        Route::get('ftth/cables', [FtthCableController::class, 'index'])->name('api.ftth.cables.index');
        Route::get('ftth/cables/{cable}', [MapCableController::class, 'show'])->whereNumber('cable')->name('api.ftth.cables.show');
        Route::get('ftth-records', [ApiFtthRecordController::class, 'index'])->name('api.ftth-records.index');
        Route::get('ftth-records/{record}', [ApiFtthRecordController::class, 'show'])->whereNumber('record')->name('api.ftth-records.show');
        Route::get('ftth-records/{record}/photo', [ApiFtthRecordController::class, 'photo'])->whereNumber('record')->name('api.ftth-records.photo');

        Route::get('map', [MapController::class, 'index'])->name('api.map.index');

        // --- Aksi TULIS (admin, operator & partner; demo diblokir). Register/refresh ZTE-only;
        //     reboot/rename/delete bercabang per-family (ZTE, C-Data, HiOSO) di controller.
        //     Partner otomatis dibatasi ke OLT yang di-assign (PartnerOltScope → 404 di luar itu). ---
        Route::middleware(['role:admin,operator,partner', BlockDemoWrites::class])->group(function () {
            Route::post('ftth-records', [ApiFtthRecordController::class, 'store'])->name('api.ftth-records.store');
            Route::delete('ftth-records/{record}', [ApiFtthRecordController::class, 'destroy'])->whereNumber('record')->name('api.ftth-records.destroy');
            Route::match(['put', 'post'], 'ftth-records/{record}', [ApiFtthRecordController::class, 'update'])->whereNumber('record')->name('api.ftth-records.update');

            Route::post('olts/{olt}/register/preview', [OnuRegistrationController::class, 'preview'])
                ->name('api.olts.register.preview');
            Route::post('olts/{olt}/register', [OnuRegistrationController::class, 'store'])
                ->middleware('olt.config-changed')->name('api.olts.register');

            Route::put('olts/{olt}/system-name', [OltController::class, 'updateSystemName'])
                ->middleware('throttle:olt-refresh')->name('api.olts.system-name.update');

            Route::post('olts/{olt}/unconfigured/refresh', [OnuActionController::class, 'refreshUnconfigured'])
                ->name('api.olts.unconfigured.refresh');
            Route::post('olts/{olt}/ports/{slot}/{port}/refresh', [OnuActionController::class, 'refreshPort'])
                ->whereNumber(['slot', 'port'])
                ->name('api.olts.port.refresh');

            Route::post('olts/{olt}/onus/{slot}/{port}/{onuId}/reboot', [OnuActionController::class, 'reboot'])
                ->whereNumber(['slot', 'port', 'onuId'])
                ->name('api.olts.onu.reboot');
            Route::post('olts/{olt}/onus/{slot}/{port}/{onuId}/name', [OnuActionController::class, 'rename'])
                ->whereNumber(['slot', 'port', 'onuId'])
                ->middleware('olt.config-changed')->name('api.olts.onu.name');

            // Ubah SSID & kata sandi WiFi lewat GenieACS (bukan CLI OLT).
            Route::post('olts/{olt}/onus/{slot}/{port}/{onuId}/acs-wifi', [ApiGenieacsController::class, 'updateWifi'])
                ->whereNumber(['slot', 'port', 'onuId'])
                ->name('api.onus.acs-wifi');
            Route::delete('olts/{olt}/onus/{slot}/{port}/{onuId}', [OnuActionController::class, 'delete'])
                ->whereNumber(['slot', 'port', 'onuId'])
                ->middleware('olt.config-changed')->name('api.olts.onu.delete');

            // Warna pin & foto dokumentasi ODP — dua-duanya aksi tulis ODP dari aplikasi
            // (tambah/ubah/hapus ODP dan pin ONU tetap web-only).
            Route::post('odps/{odp}/color', [OdpController::class, 'color'])->name('api.odps.color');
            Route::post('odps/{odp}/photo', [OdpController::class, 'storePhoto'])->name('api.odps.photo.store');
            Route::delete('odps/{odp}/photo', [OdpController::class, 'destroyPhoto'])->name('api.odps.photo.destroy');
        });
    });
});
