<?php

use App\Http\Controllers\AlarmController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\CDataGponPortController;
use App\Http\Controllers\CDataOltController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardSearchController;
use App\Http\Controllers\FtthCableController;
use App\Http\Controllers\FtthNodeController;
use App\Http\Controllers\FtthRecordController;
use App\Http\Controllers\GenieacsController;
use App\Http\Controllers\HiosoOltController;
use App\Http\Controllers\HsgqOltController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MapCableController;
use App\Http\Controllers\MapKmlController;
use App\Http\Controllers\MapSpliceController;
use App\Http\Controllers\NotificationsController;
use App\Http\Controllers\OdpController;
use App\Http\Controllers\OltConfigAutosaveController;
use App\Http\Controllers\OltConfigBackupController;
use App\Http\Controllers\OltPortLabelController;
use App\Http\Controllers\OnuMapController;
use App\Http\Controllers\PanduanController;
use App\Http\Controllers\Partner\TelegramBotController as PartnerTelegramBotController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SmartOltController;
use App\Http\Controllers\SmartOltProfileController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\TelnetSessionController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\BlockDemoWrites;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Health check endpoint (tanpa auth, dipakai monitoring server / uptime)
Route::get('/healthz', function () {
    $dbOk = false;
    $redisOk = false;
    try {
        DB::connection()->getPdo();
        $dbOk = true;
    } catch (Throwable) {
    }

    try {
        Redis::connection()->ping();
        $redisOk = true;
    } catch (Throwable) {
    }

    $healthy = $dbOk && $redisOk;

    return response()->json([
        'status' => $healthy ? 'ok' : 'degraded',
        'app' => config('app.name'),
        'database' => $dbOk,
        'redis' => $redisOk,
        'timestamp' => now()->toIso8601String(),
    ], $healthy ? 200 : 503);
})->name('healthz');

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
    ]);
});

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

// Ganti bahasa UI (ID/EN). Terbuka untuk tamu (halaman Welcome/Login) & user login.
Route::post('/locale', [LocaleController::class, 'update'])->name('locale.update');

// Inbound Telegram bot commands. Public (no auth) — guarded by the secret token header;
// CSRF-exempt (see bootstrap/app.php). {bot} kosong = bot global admin; {bot}=id =
// bot milik partner (webhook menyetel auth user = partner untuk membatasi query OLT).
Route::post('/telegram/webhook/{bot?}', [TelegramWebhookController::class, 'handle'])
    ->whereNumber('bot')
    ->name('telegram.webhook');

// Foto dokumentasi untuk balon Placemark KML/KMZ. Google Earth hanya menerima **URL
// eksternal** di dalam `<description>` (path relatif di dalam KMZ ditolak: "Only external
// images are currently supported in feature descriptions"), jadi fotonya disajikan lewat
// rute publik **bertanda tangan** — tanpa login, tapi URL-nya tak bisa ditebak dan kedaluwarsa.
// Berkasnya thumbnail hasil `KmlPhotoBundler` (640 px WebP), bukan foto asli.
Route::get('/map/kml/foto/{kind}/{id}', [MapKmlController::class, 'photo'])
    ->middleware('signed')
    ->whereIn('kind', ['odp', 'otb', 'odc', 'catatan'])
    ->whereNumber('id')
    ->name('map.kml.photo');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    // Preferensi tema (dark|light|system); lihat App\Support\Theme.
    Route::patch('/profile/theme', [ProfileController::class, 'updateTheme'])->name('profile.theme');

    Route::get('/dashboard/search', DashboardSearchController::class)->name('dashboard.search');
    Route::post('/notifications/read-all', [NotificationsController::class, 'markAllRead'])->name('notifications.read-all');
    // Navegación contextual de la campana: el SERVIDOR resuelve el destino (permiso al clic,
    // ONU movida/eliminada, familia del OLT). {alarm} pasa por los scopes de AlarmEvent → 404.
    Route::post('/notifications/alarms/{alarm}/open', [NotificationsController::class, 'open'])->whereNumber('alarm')->name('notifications.alarms.open');
    Route::post('/notifications/alarms/{alarm}/read', [NotificationsController::class, 'markRead'])->whereNumber('alarm')->name('notifications.alarms.read');

    Route::get('/alarms', [AlarmController::class, 'index'])->name('alarms.index');

    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/export/csv', [ReportController::class, 'exportCsv'])->name('reports.export.csv');
    Route::get('/reports/export/pdf', [ReportController::class, 'exportPdf'])->name('reports.export.pdf');

    Route::get('/panduan', PanduanController::class)->name('panduan');

    Route::middleware('role:admin')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');

        Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');

        Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
        Route::post('/settings/api-tokens', [SettingsController::class, 'createApiToken'])->name('settings.api-tokens.store');
        Route::delete('/settings/api-tokens/{token}', [SettingsController::class, 'revokeApiToken'])->whereNumber('token')->name('settings.api-tokens.destroy');
        Route::post('/settings/general', [SettingsController::class, 'updateGeneral'])->name('settings.general.update');
        Route::put('/settings/alarm', [SettingsController::class, 'updateAlarm'])->name('settings.alarm.update');
        Route::put('/settings/acs', [SettingsController::class, 'updateAcs'])->name('settings.acs.update');
        // NBI GenieACS (7557) — terpisah dari ACS di atas yang menyimpan URL CWMP.
        Route::put('/settings/genieacs', [SettingsController::class, 'updateGenieacs'])->name('settings.genieacs.update');
        Route::post('/settings/genieacs/test', [SettingsController::class, 'testGenieacs'])->name('settings.genieacs.test');
        Route::put('/settings/telegram', [SettingsController::class, 'updateTelegram'])->name('settings.telegram.update');
        Route::post('/settings/telegram/test', [SettingsController::class, 'testTelegram'])->name('settings.telegram.test');
        Route::post('/settings/telegram/webhook/register', [SettingsController::class, 'registerWebhook'])->name('settings.telegram.webhook.register');
        Route::post('/settings/telegram/webhook/delete', [SettingsController::class, 'deleteWebhook'])->name('settings.telegram.webhook.delete');
        Route::put('/settings/fcm', [SettingsController::class, 'updateFcm'])->name('settings.fcm.update');
        Route::post('/settings/fcm/send', [SettingsController::class, 'sendFcmManual'])->name('settings.fcm.send');
        Route::delete('/settings/mobile-devices/tokens/{token}', [SettingsController::class, 'revokeMobileToken'])->whereNumber('token')->name('settings.mobile-devices.token.destroy');
        Route::delete('/settings/mobile-devices/fcm/{device}', [SettingsController::class, 'deleteFcmDevice'])->whereNumber('device')->name('settings.mobile-devices.fcm.destroy');
    });

    // Bot Telegram self-service milik partner (bot sendiri, terbatas OLT yang di-assign).
    Route::middleware('role:partner')->group(function () {
        Route::get('/partner/telegram', [PartnerTelegramBotController::class, 'edit'])->name('partner.telegram.edit');
        Route::put('/partner/telegram', [PartnerTelegramBotController::class, 'update'])->name('partner.telegram.update');
        Route::post('/partner/telegram/test', [PartnerTelegramBotController::class, 'test'])->name('partner.telegram.test');
        Route::post('/partner/telegram/webhook/register', [PartnerTelegramBotController::class, 'registerWebhook'])->name('partner.telegram.webhook.register');
        Route::post('/partner/telegram/webhook/delete', [PartnerTelegramBotController::class, 'deleteWebhook'])->name('partner.telegram.webhook.delete');
    });

    // Label port PON sisi-NMS (C-Data/HiOSO). ZTE tak lewat sini — deskripsi portnya
    // ditulis ke perangkat via `smartolt.port.description`.
    Route::post('/olts/{olt}/port-label', [OltPortLabelController::class, 'store'])->name('olt.port-label.store');

    // OLT C-Data (non-ZTE: EPON 17409 & GPON 34592) — v1 read-only monitoring.
    Route::get('/cdata-olt', [CDataOltController::class, 'index'])->name('cdata-olt.index');
    // Tambah OLT = admin/operator (pool global) ATAU partner (jadi OLT privat miliknya).
    // Hapus dibatasi kepemilikan di controller (partner hanya OLT miliknya).
    Route::get('/cdata-olt/create', [CDataOltController::class, 'create'])->middleware('role:admin,operator,partner')->name('cdata-olt.create');
    Route::post('/cdata-olt', [CDataOltController::class, 'store'])->middleware('role:admin,operator,partner')->name('cdata-olt.store');
    Route::get('/cdata-olt/{olt}/edit', [CDataOltController::class, 'edit'])->name('cdata-olt.edit');
    Route::put('/cdata-olt/{olt}', [CDataOltController::class, 'update'])->name('cdata-olt.update');
    Route::delete('/cdata-olt/{olt}', [CDataOltController::class, 'destroy'])->middleware('role:admin,operator,partner')->name('cdata-olt.destroy');
    Route::post('/cdata-olt/{olt}/test', [CDataOltController::class, 'test'])->middleware('throttle:olt-refresh')->name('cdata-olt.test');
    Route::get('/cdata-olt/{olt}/detail', [CDataOltController::class, 'detail'])->name('cdata-olt.detail');
    Route::post('/cdata-olt/{olt}/refresh', [CDataOltController::class, 'refresh'])->middleware('throttle:olt-refresh')->name('cdata-olt.refresh');
    Route::post('/cdata-olt/{olt}/config/save', [CDataOltController::class, 'saveConfig'])->middleware('throttle:olt-refresh')->name('cdata-olt.config.save');
    Route::get('/cdata-olt/{olt}/pon-ports', [CDataOltController::class, 'ponPorts'])->name('cdata-olt.pon-ports');
    Route::get('/cdata-olt/{olt}/ports/{slot}/{port}/onus', [CDataOltController::class, 'portOnus'])->name('cdata-olt.port-onus');
    Route::post('/cdata-olt/{olt}/ports/{slot}/{port}/onus/refresh', [CDataOltController::class, 'refreshPortOnus'])->name('cdata-olt.port-onus.refresh');
    Route::post('/cdata-olt/{olt}/ports/{slot}/{port}/onus/{onuId}/reboot', [CDataOltController::class, 'rebootOnu'])->name('cdata-olt.onu.reboot');
    Route::post('/cdata-olt/{olt}/ports/{slot}/{port}/onus/{onuId}/state', [CDataOltController::class, 'setOnuState'])->middleware('olt.config-changed')->name('cdata-olt.onu.state');
    Route::post('/cdata-olt/{olt}/ports/{slot}/{port}/onus/{onuId}/info', [CDataOltController::class, 'updateOnuInfo'])->middleware('olt.config-changed')->name('cdata-olt.onu.info');
    Route::post('/cdata-olt/{olt}/ports/{slot}/{port}/onus/{onuId}/remote-access', [CDataOltController::class, 'setOnuRemoteAccess'])->middleware('olt.config-changed')->name('cdata-olt.onu.remote-access');
    Route::delete('/cdata-olt/{olt}/ports/{slot}/{port}/onus/{onuId}', [CDataOltController::class, 'deleteOnu'])->middleware('olt.config-changed')->name('cdata-olt.onu.delete');
    // VLAN & detail port GPON/EPON/GE/XGE C-Data firmware V3 (CLI). Tulis = staf Pusat / pemilik OLT (dicek controller).
    Route::get('/cdata-olt/{olt}/vlans', [CDataGponPortController::class, 'vlans'])->name('cdata-olt.vlans');
    Route::post('/cdata-olt/{olt}/vlans', [CDataGponPortController::class, 'storeVlan'])->middleware('throttle:olt-refresh')->middleware('olt.config-changed')->name('cdata-olt.vlans.store');
    Route::get('/cdata-olt/{olt}/port/{kind}/{slot}/{port}', [CDataGponPortController::class, 'portDetail'])
        ->whereIn('kind', ['gpon', 'epon', 'ge', 'xge'])->whereNumber(['slot', 'port'])->name('cdata-olt.port.detail');
    Route::post('/cdata-olt/{olt}/port/{kind}/{slot}/{port}/vlan', [CDataGponPortController::class, 'tagPortVlan'])
        ->whereIn('kind', ['ge', 'xge', 'epon'])->whereNumber(['slot', 'port'])->middleware('throttle:olt-refresh')->middleware('olt.config-changed')->name('cdata-olt.port.vlan');

    // OLT HiOSO EPON (enterprise 25355, mis. HA7304) — inventori + rename/reboot ONU (CLI).
    Route::get('/hioso-olt', [HiosoOltController::class, 'index'])->name('hioso-olt.index');
    Route::get('/hioso-olt/create', [HiosoOltController::class, 'create'])->middleware('role:admin,operator,partner')->name('hioso-olt.create');
    Route::post('/hioso-olt', [HiosoOltController::class, 'store'])->middleware('role:admin,operator,partner')->name('hioso-olt.store');
    Route::get('/hioso-olt/{olt}/edit', [HiosoOltController::class, 'edit'])->name('hioso-olt.edit');
    Route::put('/hioso-olt/{olt}', [HiosoOltController::class, 'update'])->name('hioso-olt.update');
    Route::delete('/hioso-olt/{olt}', [HiosoOltController::class, 'destroy'])->middleware('role:admin,operator,partner')->name('hioso-olt.destroy');
    Route::post('/hioso-olt/{olt}/test', [HiosoOltController::class, 'test'])->middleware('throttle:olt-refresh')->name('hioso-olt.test');
    Route::get('/hioso-olt/{olt}/detail', [HiosoOltController::class, 'detail'])->name('hioso-olt.detail');
    Route::post('/hioso-olt/{olt}/refresh', [HiosoOltController::class, 'refresh'])->middleware('throttle:olt-refresh')->name('hioso-olt.refresh');
    Route::post('/hioso-olt/{olt}/config/save', [HiosoOltController::class, 'saveConfig'])->middleware('throttle:olt-refresh')->name('hioso-olt.config.save');
    Route::get('/hioso-olt/{olt}/pon-ports', [HiosoOltController::class, 'ponPorts'])->name('hioso-olt.pon-ports');
    Route::get('/hioso-olt/{olt}/ports/{slot}/{port}/onus', [HiosoOltController::class, 'portOnus'])->name('hioso-olt.port-onus');
    Route::post('/hioso-olt/{olt}/ports/{slot}/{port}/onus/refresh', [HiosoOltController::class, 'refreshPortOnus'])->name('hioso-olt.port-onus.refresh');
    Route::post('/hioso-olt/{olt}/ports/{slot}/{port}/onus/{onuId}/reboot', [HiosoOltController::class, 'rebootOnu'])->name('hioso-olt.onu.reboot');
    Route::post('/hioso-olt/{olt}/ports/{slot}/{port}/onus/{onuId}/state', [HiosoOltController::class, 'setOnuState'])->middleware('olt.config-changed')->name('hioso-olt.onu.state');
    Route::post('/hioso-olt/{olt}/ports/{slot}/{port}/onus/{onuId}/info', [HiosoOltController::class, 'updateOnuInfo'])->middleware('olt.config-changed')->name('hioso-olt.onu.info');
    Route::delete('/hioso-olt/{olt}/ports/{slot}/{port}/onus/{onuId}', [HiosoOltController::class, 'deleteOnu'])->middleware('olt.config-changed')->name('hioso-olt.onu.delete');

    // OLT HSGQ asli (HS Fiber, enterprise 50224) — EPON & GPON. Baca via SNMP; reboot/ganti nama/simpan
    // via API JSON web OLT. Belum terverifikasi di perangkat (docs/SMARTOLT_HSGQ_GUIDE.md). Hapus,
    // enable/disable, dan registrasi ONU sengaja tak punya rute — payload-nya tak dikenal.
    Route::get('/hsgq-olt', [HsgqOltController::class, 'index'])->name('hsgq-olt.index');
    Route::get('/hsgq-olt/create', [HsgqOltController::class, 'create'])->middleware('role:admin,operator,partner')->name('hsgq-olt.create');
    Route::post('/hsgq-olt', [HsgqOltController::class, 'store'])->middleware('role:admin,operator,partner')->name('hsgq-olt.store');
    Route::get('/hsgq-olt/{olt}/edit', [HsgqOltController::class, 'edit'])->name('hsgq-olt.edit');
    Route::put('/hsgq-olt/{olt}', [HsgqOltController::class, 'update'])->name('hsgq-olt.update');
    Route::delete('/hsgq-olt/{olt}', [HsgqOltController::class, 'destroy'])->middleware('role:admin,operator,partner')->name('hsgq-olt.destroy');
    Route::post('/hsgq-olt/{olt}/test', [HsgqOltController::class, 'test'])->middleware('throttle:olt-refresh')->name('hsgq-olt.test');
    Route::get('/hsgq-olt/{olt}/detail', [HsgqOltController::class, 'detail'])->name('hsgq-olt.detail');
    Route::post('/hsgq-olt/{olt}/refresh', [HsgqOltController::class, 'refresh'])->middleware('throttle:olt-refresh')->name('hsgq-olt.refresh');
    Route::post('/hsgq-olt/{olt}/config/save', [HsgqOltController::class, 'saveConfig'])->middleware('throttle:olt-refresh')->name('hsgq-olt.config.save');
    Route::get('/hsgq-olt/{olt}/pon-ports', [HsgqOltController::class, 'ponPorts'])->name('hsgq-olt.pon-ports');
    Route::get('/hsgq-olt/{olt}/ports/{slot}/{port}/onus', [HsgqOltController::class, 'portOnus'])->name('hsgq-olt.port-onus');
    Route::post('/hsgq-olt/{olt}/ports/{slot}/{port}/onus/refresh', [HsgqOltController::class, 'refreshPortOnus'])->name('hsgq-olt.port-onus.refresh');
    Route::post('/hsgq-olt/{olt}/ports/{slot}/{port}/onus/{onuId}/reboot', [HsgqOltController::class, 'rebootOnu'])->middleware('throttle:olt-refresh')->name('hsgq-olt.onu.reboot');
    Route::post('/hsgq-olt/{olt}/ports/{slot}/{port}/onus/{onuId}/info', [HsgqOltController::class, 'updateOnuInfo'])->middleware('throttle:olt-refresh')->middleware('olt.config-changed')->name('hsgq-olt.onu.info');

    Route::get('/smartolt', [SmartOltController::class, 'index'])->name('smartolt.index');
    Route::get('/smartolt/create', [SmartOltController::class, 'create'])->middleware('role:admin,operator,partner')->name('smartolt.create');
    Route::post('/smartolt', [SmartOltController::class, 'store'])->middleware('role:admin,operator,partner')->name('smartolt.store');
    Route::get('/smartolt/unconfigured', [SmartOltController::class, 'unconfiguredGlobal'])->name('smartolt.unconfigured-all');
    // Halaman ONU Monitoring dihapus 9 Nov 2026 (keputusan pemilik) — daftar ONU kini per port di dalam
    // OLT. URL lama dialihkan supaya bookmark teknisi tak 404.
    Route::redirect('/onu-monitoring', '/smartolt');

    // Peta ONU — sebaran pin ONU pelanggan lintas-OLT (Leaflet + tile Google keyless).
    Route::get('/map', [OnuMapController::class, 'index'])->name('map.index');
    Route::post('/map/resolve-link', [OnuMapController::class, 'resolveLink'])->name('map.resolve-link');
    // Ekspor & impor Peta ONU dalam format KML (Google Earth/My Maps). Ekspor boleh untuk
    // semua pengguna (isinya sama dengan peta yang mereka lihat); impor = penulisan massal,
    // jadi dibatasi admin dan diblokir untuk akun demo.
    Route::get('/map/kml/export', [MapKmlController::class, 'export'])->name('map.export.kml');
    Route::middleware(['role:admin', BlockDemoWrites::class])->group(function () {
        Route::post('/map/kml/preview', [MapKmlController::class, 'preview'])->name('map.kml.preview');
        Route::post('/map/kml/import', [MapKmlController::class, 'import'])->name('map.kml.import');
    });

    Route::post('/map/pins', [OnuMapController::class, 'store'])->name('map.pins.store');
    Route::put('/map/pins/{pin}', [OnuMapController::class, 'update'])->name('map.pins.update');
    Route::delete('/map/pins/{pin}', [OnuMapController::class, 'destroy'])->name('map.pins.destroy');
    Route::post('/map/pins/{pin}/reboot', [OnuMapController::class, 'rebootPin'])->name('map.pins.reboot');
    Route::post('/map/pins/{pin}/rename', [OnuMapController::class, 'renamePin'])->name('map.pins.rename');
    // Kabel FTTH bergeometri — rute kabel fisik (feeder/distribution/drop) di peta.
    // Baca detail untuk semua pengguna peta; tulis = peran lapangan, bukan akun demo.
    Route::get('/map/cables/{cable}', [MapCableController::class, 'show'])->whereNumber('cable')->name('map.cables.show');
    // Konektivitas kabel (ujung perangkat, tautan topologi, dan titik temu per core).
    Route::get('/map/cables/{cable}/connectivity', [MapCableController::class, 'connectivity'])
        ->whereNumber('cable')->name('map.cables.connectivity');
    // Telusur satu core dari PON OLT sampai ONU (rantai hulu–hilir).
    Route::get('/map/cables/{cable}/trace', [MapCableController::class, 'trace'])
        ->whereNumber('cable')->name('map.cables.trace');
    // Kandidat pelanggan untuk ditautkan ke sebuah core (ONU di ODP ujung + pin peta).
    Route::get('/map/cables/{cable}/customers', [MapCableController::class, 'customers'])
        ->whereNumber('cable')->name('map.cables.customers');
    // Foto dokumentasi titik temu — ber-auth (bukan /storage publik), scope partner berlaku.
    Route::get('/map/splices/{splice}/photo', [MapSpliceController::class, 'photo'])
        ->whereNumber('splice')->name('map.splices.photo');
    Route::middleware(['role:admin,operator,partner', BlockDemoWrites::class])->group(function () {
        Route::post('/map/cables', [MapCableController::class, 'store'])->name('map.cables.store');
        Route::match(['put', 'patch'], '/map/cables/{cable}', [MapCableController::class, 'update'])
            ->whereNumber('cable')->name('map.cables.update');
        Route::delete('/map/cables/{cable}', [MapCableController::class, 'destroy'])
            ->whereNumber('cable')->name('map.cables.destroy');
        // Tandai core terpakai/dibooking (atau kosongkan) dari kartu kabel.
        Route::post('/map/cables/{cable}/cores', [MapCableController::class, 'markCore'])
            ->whereNumber('cable')->name('map.cables.cores.mark');

        // Titik temu fiber: kabel ↔ kabel, atau kabel ↔ port OTB/ODC/ODP. Opsional sekaligus
        // membuat catatan FTTH di titik itu supaya sambungan & riwayat lapangan saling tertaut.
        Route::post('/map/splices', [MapSpliceController::class, 'store'])->name('map.splices.store');
        Route::match(['put', 'patch'], '/map/splices/{splice}', [MapSpliceController::class, 'update'])
            ->whereNumber('splice')->name('map.splices.update');
        Route::delete('/map/splices/{splice}', [MapSpliceController::class, 'destroy'])
            ->whereNumber('splice')->name('map.splices.destroy');
        Route::post('/map/splices/{splice}/photo', [MapSpliceController::class, 'storePhoto'])
            ->whereNumber('splice')->name('map.splices.photo.store');
        Route::delete('/map/splices/{splice}/photo', [MapSpliceController::class, 'destroyPhoto'])
            ->whereNumber('splice')->name('map.splices.photo.destroy');
    });

    Route::post('/map/odps', [OdpController::class, 'store'])->name('map.odps.store');
    Route::put('/map/odps/{odp}', [OdpController::class, 'update'])->name('map.odps.update');
    Route::delete('/map/odps/{odp}', [OdpController::class, 'destroy'])->name('map.odps.destroy');
    // Warna pin ODP — rute terpisah karena bawaannya mewarnai satu PON port sekaligus.
    Route::post('/map/odps/{odp}/color', [OdpController::class, 'color'])->name('map.odps.color');
    // Foto dokumentasi ODP (1 foto/ODP, dikonversi ke WebP). Berkasnya di disk privat dan
    // hanya keluar lewat rute `odp.photo` di bawah — bukan /storage publik.
    Route::post('/map/odps/{odp}/photo', [OdpController::class, 'storePhoto'])->name('map.odps.photo.store');
    Route::delete('/map/odps/{odp}/photo', [OdpController::class, 'destroyPhoto'])->name('map.odps.photo.destroy');
    Route::get('/odp/{odp}/photo', [OdpController::class, 'photo'])->name('odp.photo');
    Route::post('/onu-odp', [OdpController::class, 'assignOnu'])->name('onu-odp.assign');

    // Perangkat terhubung pada satu ONU, dibaca dari GenieACS. Satu rute untuk
    // SEMUA family — posisi ONU sudah cukup mengenali perangkatnya. Memanggil
    // NBI, jadi hanya dipanggil saat tombol ditekan, tidak saat merender daftar.
    Route::get('/olts/{olt}/onus/{slot}/{port}/{onuId}/acs-clients', [GenieacsController::class, 'connectedDevices'])
        ->whereNumber(['slot', 'port', 'onuId'])
        ->name('genieacs.onu.clients');

    // Ubah SSID & kata sandi WiFi — SATU-SATUNYA aksi GenieACS yang menulis ke
    // perangkat pelanggan, jadi dibatasi peran tulis (lebih ketat dari aksi ONU
    // lain yang hanya ber-`auth`) dan dicatat ke audit di controller.
    Route::post('/olts/{olt}/onus/{slot}/{port}/{onuId}/acs-wifi', [GenieacsController::class, 'updateWifi'])
        ->middleware('role:admin,operator,partner')
        ->whereNumber(['slot', 'port', 'onuId'])
        ->name('genieacs.onu.wifi');
    // Penyematan manual pasangan ONU↔device ACS. Pencariannya hanya membaca
    // tabel lokal (tak memanggil NBI), tapi isinya memuat nama secret PPPoE
    // pelanggan — jadi tetap dibatasi peran tulis, sama seperti aksi menyemat.
    Route::get('/genieacs/devices', [GenieacsController::class, 'searchDevices'])
        ->middleware('role:admin,operator,partner')
        ->name('genieacs.devices.search');

    // Tarik ulang katalog ACS sekarang (ONU yang baru di-set TR069 belum ada di
    // tabel lokal sampai jadwal 15 menit berikutnya). Memanggil NBI → throttle.
    Route::post('/genieacs/devices/refresh', [GenieacsController::class, 'refreshDevices'])
        ->middleware(['role:admin,operator,partner', 'throttle:olt-refresh'])
        ->name('genieacs.devices.refresh');

    Route::post('/olts/{olt}/onus/{slot}/{port}/{onuId}/acs-pin', [GenieacsController::class, 'pin'])
        ->middleware('role:admin,operator,partner')
        ->whereNumber(['slot', 'port', 'onuId'])
        ->name('genieacs.onu.pin');

    Route::delete('/olts/{olt}/onus/{slot}/{port}/{onuId}/acs-pin', [GenieacsController::class, 'unpin'])
        ->middleware('role:admin,operator,partner')
        ->whereNumber(['slot', 'port', 'onuId'])
        ->name('genieacs.onu.unpin');
    // Halaman pengelolaan ODP — prefix rute sengaja `odp.*` (bukan `map.odps.index`) supaya
    // penanda menu aktif `map.*` milik Peta ONU tidak ikut menyala.
    Route::get('/odp', [OdpController::class, 'index'])->name('odp.index');
    Route::get('/odp/{odp}/onus', [OdpController::class, 'onus'])->name('odp.onus');
    // Inventaris FTTH — OTB & ODC. Satu tabel node bertipe dengan ODP; halaman detail
    // generik `ftth.show` dipakai ketiganya. Rute tulis dibatasi peran & demo.
    // Daftar kabel FTTH bergeometri — melengkapi peta: peta untuk menggambar, halaman ini
    // untuk membaca panjang, isi core, dan perangkat yang dilayani.
    Route::get('/kabel', [FtthCableController::class, 'index'])->name('cables.index');
    Route::get('/otb', [FtthNodeController::class, 'index'])->defaults('type', 'otb')->name('otb.index');
    Route::get('/odc', [FtthNodeController::class, 'index'])->defaults('type', 'odc')->name('odc.index');
    Route::get('/ftth/{node}', [FtthNodeController::class, 'show'])->whereNumber('node')->name('ftth.show');
    Route::get('/ftth/{node}/trace', [FtthNodeController::class, 'trace'])->whereNumber('node')->name('ftth.trace');
    Route::get('/ftth/{node}/children', [FtthNodeController::class, 'children'])->whereNumber('node')->name('ftth.children.index');
    Route::get('/ftth/{node}/photo', [FtthNodeController::class, 'photo'])->whereNumber('node')->name('ftth.photo');

    Route::middleware(['role:admin,operator,partner', BlockDemoWrites::class])->group(function () {
        Route::post('/otb', [FtthNodeController::class, 'store'])->defaults('type', 'otb')->name('otb.store');
        Route::post('/odc', [FtthNodeController::class, 'store'])->defaults('type', 'odc')->name('odc.store');
        Route::match(['put', 'patch'], '/ftth/{node}', [FtthNodeController::class, 'update'])->whereNumber('node')->name('ftth.update');
        Route::delete('/ftth/{node}', [FtthNodeController::class, 'destroy'])->whereNumber('node')->name('ftth.destroy');
        Route::put('/ftth/{node}/ports/{port}', [FtthNodeController::class, 'updatePort'])
            ->whereNumber(['node', 'port'])->name('ftth.ports.update');
        Route::post('/ftth/{node}/children', [FtthNodeController::class, 'storeChild'])->whereNumber('node')->name('ftth.children.store');
        Route::delete('/ftth/links/{link}', [FtthNodeController::class, 'destroyChild'])->whereNumber('link')->name('ftth.links.destroy');
        Route::post('/ftth/{node}/photo', [FtthNodeController::class, 'storePhoto'])->whereNumber('node')->name('ftth.photo.store');
        Route::delete('/ftth/{node}/photo', [FtthNodeController::class, 'destroyPhoto'])->whereNumber('node')->name('ftth.photo.destroy');
        // Warna pin perangkat (OTB/ODC/ODP) — satu perangkat, tanpa semantik "se-PON-port" milik ODP.
        Route::post('/ftth/{node}/color', [FtthNodeController::class, 'color'])->whereNumber('node')->name('ftth.color');
    });

    // Pencatatan Penjaluran FTTH (lapangan)
    Route::get('/ftth-records', [FtthRecordController::class, 'index'])->name('ftth-records.index');
    Route::post('/ftth-records', [FtthRecordController::class, 'store'])
        ->middleware(BlockDemoWrites::class)
        ->name('ftth-records.store');
    Route::match(['put', 'post'], '/ftth-records/{record}', [FtthRecordController::class, 'update'])
        ->middleware(BlockDemoWrites::class)
        ->whereNumber('record')
        ->name('ftth-records.update');
    Route::delete('/ftth-records/{record}', [FtthRecordController::class, 'destroy'])
        ->middleware(BlockDemoWrites::class)
        ->whereNumber('record')
        ->name('ftth-records.destroy');
    Route::get('/ftth-records/{record}/photo', [FtthRecordController::class, 'photo'])
        ->whereNumber('record')
        ->name('ftth-records.photo');
    Route::get('/smartolt/{olt}/detail', [SmartOltController::class, 'detail'])->name('smartolt.detail');
    Route::post('/smartolt/{olt}/hardware/refresh', [SmartOltController::class, 'refreshHardware'])->name('smartolt.hardware.refresh');
    // Fase baca-saja: fan dibaca dari SNMP (C300/C320) atau CLI `show fan` (C600) lalu disimpan.
    Route::post('/smartolt/{olt}/fan/refresh', [SmartOltController::class, 'refreshFan'])->middleware('throttle:olt-refresh')->name('smartolt.fan.refresh');
    Route::get('/smartolt/{olt}/gpon-ports', [SmartOltController::class, 'gponPorts'])->name('smartolt.gpon-ports');
    Route::get('/smartolt/{olt}/port-detail', [SmartOltController::class, 'portDetail'])->name('smartolt.port.detail');
    Route::post('/smartolt/{olt}/port-detail/refresh', [SmartOltController::class, 'refreshPortDetail'])->name('smartolt.port.refresh');
    Route::get('/smartolt/{olt}/port-detail/traffic', [SmartOltController::class, 'portTraffic'])->name('smartolt.port.traffic');
    Route::post('/smartolt/{olt}/port-detail/vlan', [SmartOltController::class, 'storePortVlan'])->name('smartolt.port.vlan');
    Route::post('/smartolt/{olt}/port-detail/description', [SmartOltController::class, 'storePortDescription'])->middleware('throttle:olt-refresh')->name('smartolt.port.description');
    Route::post('/smartolt/{olt}/port-detail/admin-state', [SmartOltController::class, 'storePortAdminState'])->middleware('throttle:olt-refresh')->name('smartolt.port.admin-state');
    Route::get('/smartolt/{olt}/ports/{slot}/{port}/onus', [SmartOltController::class, 'portOnus'])->name('smartolt.port-onus');
    Route::get('/smartolt/{olt}/unconfigured', [SmartOltController::class, 'unconfigured'])->name('smartolt.unconfigured');
    Route::post('/smartolt/{olt}/unconfigured/refresh', [SmartOltController::class, 'refreshUnconfigured'])->name('smartolt.unconfigured.refresh');
    Route::get('/smartolt/{olt}/register', [SmartOltController::class, 'registerOnuForm'])->name('smartolt.register');
    Route::get('/smartolt/{olt}/register/mgmt-pool', [SmartOltController::class, 'registerMgmtPool'])->middleware('throttle:olt-refresh')->name('smartolt.register.mgmt-pool');
    Route::post('/smartolt/{olt}/register/preview', [SmartOltController::class, 'registerOnuPreview'])->name('smartolt.register.preview');
    Route::post('/smartolt/{olt}/register/advanced/preview', [SmartOltController::class, 'registerOnuAdvancedPreview'])->name('smartolt.register.advanced.preview');
    Route::post('/smartolt/{olt}/register/advanced', [SmartOltController::class, 'storeOnuAdvanced'])->middleware('olt.config-changed')->name('smartolt.register.advanced.store');
    Route::post('/smartolt/{olt}/register', [SmartOltController::class, 'storeOnu'])->middleware('olt.config-changed')->name('smartolt.register.store');
    // ONU EPON (kartu ETG ZTE C300/C320, saklar ZTE_EPON_ENABLED) — form dibuka lewat smartolt.register
    // yang sama; slot/port di luar port EPON yang dikenal ditolak 422 di controller.
    Route::post('/smartolt/{olt}/register-epon/preview', [SmartOltController::class, 'registerEponPreview'])->name('smartolt.register-epon.preview');
    Route::post('/smartolt/{olt}/register-epon', [SmartOltController::class, 'storeEponOnu'])->middleware('olt.config-changed')->name('smartolt.register-epon.store');
    Route::get('/smartolt/{olt}/registrations', [SmartOltController::class, 'registrations'])->name('smartolt.registrations');
    Route::post('/smartolt/{olt}/registrations/{registration}/execute', [SmartOltController::class, 'executeRegistration'])->middleware('olt.config-changed')->name('smartolt.registrations.execute');
    Route::delete('/smartolt/{olt}/registrations/{registration}', [SmartOltController::class, 'destroyRegistration'])->name('smartolt.registrations.destroy');
    Route::get('/smartolt/{olt}/profiles', [SmartOltProfileController::class, 'index'])->name('smartolt.profiles.index');
    Route::post('/smartolt/{olt}/profiles', [SmartOltProfileController::class, 'store'])->middleware('olt.config-changed')->name('smartolt.profiles.store');
    Route::post('/smartolt/{olt}/profiles/sync', [SmartOltProfileController::class, 'syncFromOlt'])->name('smartolt.profiles.sync');
    Route::put('/smartolt/{olt}/profiles/{profile}', [SmartOltProfileController::class, 'update'])->middleware('olt.config-changed')->name('smartolt.profiles.update');
    Route::delete('/smartolt/{olt}/profiles/{profile}', [SmartOltProfileController::class, 'destroy'])->middleware('olt.config-changed')->name('smartolt.profiles.destroy');
    Route::get('/smartolt/{olt}/edit', [SmartOltController::class, 'edit'])->name('smartolt.edit');
    Route::put('/smartolt/{olt}', [SmartOltController::class, 'update'])->name('smartolt.update');
    Route::put('/smartolt/{olt}/system-name', [SmartOltController::class, 'updateSystemName'])
        ->middleware(['role:admin,operator,partner', 'throttle:olt-refresh'])->name('smartolt.system-name.update');
    Route::delete('/smartolt/{olt}', [SmartOltController::class, 'destroy'])->middleware('role:admin,operator,partner')->name('smartolt.destroy');
    Route::post('/smartolt/{olt}/telnet/token', [TelnetSessionController::class, 'token'])->name('smartolt.telnet.token');
    Route::post('/smartolt/{olt}/test', [SmartOltController::class, 'test'])->middleware('throttle:olt-refresh')->name('smartolt.test');
    // Toggle alarm per-OLT (mute) — dipakai semua family (ZTE/C-Data/HiOSO), hanya membalik flag SnmpOlt.
    Route::post('/smartolt/{olt}/alarms/toggle', [SmartOltController::class, 'toggleAlarms'])->name('smartolt.alarms.toggle');
    // Simpan running-config OLT ZTE ke memori (CLI `write`) — sinkron, bisa ~30 detik di C300.
    Route::post('/smartolt/{olt}/config/save', [SmartOltController::class, 'saveConfig'])->middleware('throttle:olt-refresh')->name('smartolt.config.save');
    // Saklar auto save config per-OLT (semua family) — penjadwal `olts:autosave-config` yang menyimpan.
    // Gerbang = canManageOlt, sama dengan tombol Save di daftar OLT.
    Route::post('/smartolt/{olt}/config/autosave', [OltConfigAutosaveController::class, 'toggle'])->middleware('role:admin,operator,partner')->name('smartolt.config.autosave');
    // Backup running-config OLT (ZTE): riwayat, backup manual, toggle backup harian, view/download versi.
    Route::get('/smartolt/{olt}/config-backups', [OltConfigBackupController::class, 'index'])->name('smartolt.config-backups.index');
    Route::post('/smartolt/{olt}/config-backups', [OltConfigBackupController::class, 'store'])->middleware('throttle:olt-refresh')->name('smartolt.config-backups.store');
    Route::post('/smartolt/{olt}/config-backups/toggle', [OltConfigBackupController::class, 'toggle'])->name('smartolt.config-backups.toggle');
    Route::get('/smartolt/{olt}/config-backups/{backup}/content', [OltConfigBackupController::class, 'content'])->name('smartolt.config-backups.content');
    Route::get('/smartolt/{olt}/config-backups/{backup}/download', [OltConfigBackupController::class, 'download'])->name('smartolt.config-backups.download');
    Route::post('/smartolt/{olt}/refresh', [SmartOltController::class, 'refresh'])->middleware('throttle:olt-refresh')->name('smartolt.refresh');
    Route::post('/smartolt/{olt}/ports/{slot}/{port}/onus/refresh', [SmartOltController::class, 'refreshPortOnus'])->name('smartolt.port-onus.refresh');
    Route::post('/smartolt/{olt}/ports/{slot}/{port}/onus/delete', [SmartOltController::class, 'deleteOnus'])->middleware('olt.config-changed')->name('smartolt.port-onus.delete');
    Route::post('/smartolt/{olt}/ports/{slot}/{port}/onus/copy', [SmartOltController::class, 'copyOnusToPort'])->middleware('olt.config-changed')->name('smartolt.port-onus.copy');
    Route::get('/smartolt/{olt}/copy-tasks/{task}', [SmartOltController::class, 'copyTaskStatus'])->name('smartolt.copy-task.status');
    Route::post('/smartolt/{olt}/ports/{slot}/{port}/tr069-bulk', [SmartOltController::class, 'tr069Bulk'])->middleware('olt.config-changed')->name('smartolt.tr069-bulk');
    Route::get('/smartolt/{olt}/tr069-bulk/{task}', [SmartOltController::class, 'tr069BulkStatus'])->name('smartolt.tr069-bulk.status');
    Route::post('/smartolt/{olt}/ports/{slot}/{port}/onus/{onuId}/reboot', [SmartOltController::class, 'rebootOnu'])->name('smartolt.onu.reboot');
    Route::post('/smartolt/{olt}/ports/{slot}/{port}/onus/{onuId}/delete', [SmartOltController::class, 'deleteOnu'])->middleware('olt.config-changed')->name('smartolt.onu.delete');
    // "Bind ONU" dari halaman unconfigured: kandidat = ONU di port yang sama (SNMP live), lalu
    // `registration-method sn` memasang SN ONU pengganti ke slot ONU lama (C300/C320).
    Route::get('/smartolt/{olt}/ports/{slot}/{port}/replace-candidates', [SmartOltController::class, 'replaceCandidates'])
        ->middleware('throttle:olt-refresh')
        ->whereNumber(['slot', 'port'])
        ->name('smartolt.onu.replace-candidates');
    Route::post('/smartolt/{olt}/ports/{slot}/{port}/onus/{onuId}/replace', [SmartOltController::class, 'replaceOnu'])
        ->whereNumber(['slot', 'port', 'onuId'])
        ->middleware('olt.config-changed')->name('smartolt.onu.replace');
    Route::post('/smartolt/{olt}/ports/{slot}/{port}/onus/{onuId}/state', [SmartOltController::class, 'setOnuState'])->middleware('olt.config-changed')->name('smartolt.onu.state');
    Route::post('/smartolt/{olt}/ports/{slot}/{port}/onus/{onuId}/info', [SmartOltController::class, 'updateOnuInfo'])->middleware('olt.config-changed')->name('smartolt.onu.info');
    Route::get('/smartolt/{olt}/ports/{slot}/{port}/onus/{onuId}/detail', [SmartOltController::class, 'onuDetail'])->name('smartolt.onu.detail');
    Route::get('/smartolt/{olt}/ports/{slot}/{port}/onus/{onuId}/configure', [SmartOltController::class, 'configureOnuForm'])->name('smartolt.onu.configure');
    Route::post('/smartolt/{olt}/ports/{slot}/{port}/onus/{onuId}/configure/preview', [SmartOltController::class, 'configureOnuPreview'])->name('smartolt.onu.configure.preview');
    Route::post('/smartolt/{olt}/ports/{slot}/{port}/onus/{onuId}/configure', [SmartOltController::class, 'configureOnuApply'])->middleware('olt.config-changed')->name('smartolt.onu.configure.apply');
    // Editor per-bagian gaya NetNumen: satu perubahan → langsung ke OLT → config dibaca ulang (JSON).
    Route::post('/smartolt/{olt}/ports/{slot}/{port}/onus/{onuId}/configure/item', [SmartOltController::class, 'configureOnuItem'])->middleware('olt.config-changed')->name('smartolt.onu.configure.item');
    // Lepas onu-profile C300 (`no onu N profile`) + tulis ulang baris profile agar layanan tetap jalan.
    Route::post('/smartolt/{olt}/ports/{slot}/{port}/onus/{onuId}/configure/unbind-profile', [SmartOltController::class, 'configureOnuUnbindProfile'])->middleware('olt.config-changed')->name('smartolt.onu.configure.unbind-profile');
});

require __DIR__.'/auth.php';
