<?php

namespace App\Support;

use App\Models\SnmpOlt;
use App\Services\SmartOltSnmpServiceResolver;

class SmartOltSupport
{
    public const DRIVER_ZTE = 'zte';

    public const DRIVER_CDATA_EPON = 'cdata-epon-17409';

    public const DRIVER_CDATA_GPON = 'cdata-gpon-34592';

    public const DRIVER_HIOSO_EPON = 'hioso-epon-25355';

    /**
     * HSGQ asli (Shenzhen HS Fiber, enterprise IANA 50224) — EPON & GPON satu driver; varian PON
     * dibaca dari snapshot ({@see self::hsgqPonType()}). BUKAN OEM 12170 yang juga berlabel HSGQ.
     */
    public const DRIVER_HSGQ = 'hsgq-50224';

    public const DRIVER_UNKNOWN = 'unknown';

    public static function driverKey(?SnmpOlt $olt, ?string $sysDescr = null, ?string $sysObjectId = null): string
    {
        $haystack = strtolower(implode(' ', array_filter([
            $olt?->vendor,
            $olt?->name,
            $sysDescr,
            $sysObjectId,
        ])));

        // ZTE diperiksa lebih dulu (prioritas; "epon" milik C-Data hanya berlaku tanpa "zte").
        foreach (['zte', '3902', 'c300', 'c320', 'c600'] as $needle) {
            if (str_contains($haystack, $needle)) {
                return self::DRIVER_ZTE;
            }
        }

        // HiOSO EPON (enterprise 25355) — vendor distinct, diperiksa sebelum needle "epon" C-Data.
        // V-Sol sengaja TIDAK dikenali di sini: firmware-nya beda dan driver ini hanya teruji di
        // HiOSO HA7304 (4 PON) & HA7302 (2 PON).
        foreach (['hioso', 'ha7304', '25355'] as $needle) {
            if (str_contains($haystack, $needle)) {
                return self::DRIVER_HIOSO_EPON;
            }
        }

        // HSGQ (HS Fiber 50224) — sebelum needle "epon"/"gpon" C-Data: nama/model OLT HSGQ hampir selalu
        // memuat kata itu ("HSGQ EPON", "HSGQ-G04L GPON"). sysObjectID-nya `.1.3.6.1.4.1.50224.…`; sysDescr
        // = model (`HSGQ-G02ID`). OEM 12170 berlabel HSGQ sengaja tak dikenali (driver lamanya dihapus).
        if (! str_contains($haystack, '12170')) {
            foreach (['hsgq', 'hs fiber', '.4.1.50224', 'enterprises.50224'] as $needle) {
                if (str_contains($haystack, $needle)) {
                    return self::DRIVER_HSGQ;
                }
            }
        }

        // C-Data GPON — hint spesifik menang atas "cdata"/"epon" generik. FD160xS = seri GPON ringkas
        // (1/2/4 PON); sysObjectID-nya 17409 seperti EPON, jadi model harus dikenali dari teks.
        foreach (['34592', 'cdata native', 'c-data native', 'cdata gpon', 'c-data gpon', 'fd-onu', 'fd-olt', 'fd1601', 'fd1602', 'fd1604', 'fd1608', 'fd1216', 'fd1616'] as $needle) {
            if (str_contains($haystack, $needle)) {
                return self::DRIVER_CDATA_GPON;
            }
        }

        // C-Data / ODM EPON 17409.
        foreach (['17409', 'nscrtv', 'fd1108', 'fd1208', 'fd1504', 'epon'] as $needle) {
            if (str_contains($haystack, $needle)) {
                return self::DRIVER_CDATA_EPON;
            }
        }

        // "cdata"/"c-data" polos tanpa hint family → default EPON (sesuai guide §1; sysObjectID saat Test akan mengoreksi).
        foreach (['cdata', 'c-data'] as $needle) {
            if (str_contains($haystack, $needle)) {
                return self::DRIVER_CDATA_EPON;
            }
        }

        return self::DRIVER_UNKNOWN;
    }

    public static function isCData(string $driver): bool
    {
        return in_array($driver, [self::DRIVER_CDATA_EPON, self::DRIVER_CDATA_GPON], true);
    }

    public static function isHioso(string $driver): bool
    {
        return $driver === self::DRIVER_HIOSO_EPON;
    }

    public static function isHsgq(string $driver): bool
    {
        return $driver === self::DRIVER_HSGQ;
    }

    /**
     * Family non-ZTE yang digerakkan {@see SmartOltSnmpServiceResolver} + scanner
     * (C-Data EPON/GPON, HiOSO & HSGQ). Dipakai untuk routing/pengelompokan (tab inventory, halaman
     * `cdata-olt.*`, jalur polling scanner, link search/monitoring/peta) — bukan gating write,
     * yang tetap memakai {@see self::isCData()} karena CLI write masih spesifik C-Data.
     */
    public static function isNonZte(string $driver): bool
    {
        return self::isCData($driver) || self::isHioso($driver) || self::isHsgq($driver);
    }

    /**
     * Prefix nama rute inventori untuk sebuah driver: `hioso-olt` (HiOSO), `hsgq-olt` (HSGQ),
     * `cdata-olt` (C-Data), atau `smartolt` (ZTE + unknown). Sumber tunggal pemilihan rute
     * detail/port-onus lintas halaman (global search, peta, ONU monitoring) sehingga tiap family
     * memakai controller-nya sendiri.
     */
    public static function inventoryRoutePrefix(string $driver): string
    {
        if (self::isHioso($driver)) {
            return 'hioso-olt';
        }

        if (self::isHsgq($driver)) {
            return 'hsgq-olt';
        }

        if (self::isCData($driver)) {
            return 'cdata-olt';
        }

        return 'smartolt';
    }

    /**
     * Deteksi firmware FlashV3.x (inventory/SN/MAC/optical hanya via CLI) dari hasil probe yang di-cache tombol Test.
     */
    public static function isCDataGponV3(?SnmpOlt $olt): bool
    {
        if ($olt === null) {
            return false;
        }

        return (bool) data_get($olt->last_test_result, 'cdata.firmware_v3', false)
            || str_contains(strtolower((string) data_get($olt->last_test_result, 'cdata.firmware_variant', '')), 'v3');
    }

    /**
     * CLI C-Data generasi V3, GPON maupun EPON (`show vlan all`, `show port info|state|ddm-info|statistics`,
     * `vlan trunk|hybrid`). Beda dari {@see isCDataGponV3()} yang menandai tabel SNMP GPON `34592…18.12`:
     * FD1601S/FD1602S tak punya tabel itu, padahal firmware & CLI-nya sama-sama V3. Diuji live 29 Sep 2026:
     * FD1608S `V3.3.86`, FD1601S `V3.2.5`, EPON FD1304E `V3.4.53`. Versi dibaca dari faceplate
     * (`panel.device.sw_version`).
     */
    public static function hasCDataV3Cli(?SnmpOlt $olt): bool
    {
        if ($olt === null) {
            return false;
        }

        return self::isCDataGponV3($olt)
            || (bool) preg_match('/^V3\./i', trim((string) data_get($olt->last_test_result, 'panel.device.sw_version', '')));
    }

    public static function isC600(?SnmpOlt $olt): bool
    {
        if ($olt === null) {
            return false;
        }

        $haystack = strtolower(implode(' ', array_filter([
            $olt->vendor,
            $olt->name,
            data_get($olt->last_test_result, 'system.sys_descr'),
        ])));

        if (str_contains($haystack, 'c600')) {
            return true;
        }

        // sysObjectID is the only self-describing marker before the first Test writes
        // sys_descr; a C600 reports .1.3.6.1.4.1.3902.1082.1001.600.1.1 (verified live).
        return str_contains(
            (string) data_get($olt->last_test_result, 'system.sys_object_id', ''),
            '3902.1082.1001.600',
        );
    }

    public static function isC300OrC320(string $model): bool
    {
        return preg_match('/\bC(?:300|320)\b/i', $model) === 1;
    }

    /**
     * Label teknologi PON milik OLT untuk teks alarm/notifikasi: 'GPON' atau 'EPON'
     * (C-Data EPON & HiOSO EPON → 'EPON'; ZTE & C-Data GPON → 'GPON'). Default 'GPON'.
     * Memakai pemilih family yang sama dengan jalur polling ({@see self::driverKey()}).
     */
    public static function ponLabel(?SnmpOlt $olt): string
    {
        $driver = self::driverKey($olt);

        return (string) (self::capabilities($driver, $olt)['pon_label'] ?? 'GPON');
    }

    /**
     * Nama interface CLI. C600 memakai eja `gpon_onu-` + **3-tier** `1/{slot}/{port}` — bukan
     * `gpon-onu_1/1/{slot}/{port}` 4-tier seperti dugaan awal. Terbukti dari running-config C600 asli
     * (`interface gpon_olt-1/3/13`, `pon-onu-mng gpon_onu-1/3/13:8`) dan cocok dgn ifName SNMP-nya.
     */
    public static function onuInterfaceId(int $slot, int $port, int $onuId, bool $isC600 = false): string
    {
        return $isC600
            ? sprintf('gpon_onu-1/%d/%d:%d', $slot, $port, $onuId)
            : sprintf('gpon-onu_1/%d/%d:%d', $slot, $port, $onuId);
    }

    public static function gponOltInterface(int $slot, int $port, bool $isC600 = false): string
    {
        return $isC600
            ? sprintf('gpon_olt-1/%d/%d', $slot, $port)
            : sprintf('gpon-olt_1/%d/%d', $slot, $port);
    }

    /**
     * @return array<string, mixed>
     */
    public static function capabilities(string $driver, ?SnmpOlt $olt = null): array
    {
        if ($driver === self::DRIVER_CDATA_EPON) {
            return self::cdataEponCapabilities($olt);
        }

        if ($driver === self::DRIVER_CDATA_GPON) {
            return self::cdataGponCapabilities($olt);
        }

        if ($driver === self::DRIVER_HIOSO_EPON) {
            return self::hiosoEponCapabilities($olt);
        }

        if ($driver === self::DRIVER_HSGQ) {
            return self::hsgqCapabilities($olt);
        }

        if ($driver !== self::DRIVER_ZTE) {
            return [
                'driver' => self::DRIVER_UNKNOWN,
                'vendor_family' => 'Unknown',
                'supports_provisioning' => false,
                'supports_cli_onu_detail' => false,
                'supports_cli_onu_configure' => false,
                'supports_snmp_rx' => false,
                'supports_reboot' => false,
                'supports_onu_toggle' => false,
                'supports_onu_info_write' => false,
                'supports_config_save' => false,
            ];
        }

        $isC600 = self::isC600($olt);

        return [
            'driver' => self::DRIVER_ZTE,
            'vendor_family' => $isC600 ? 'ZTE GPON (C600)' : 'ZTE GPON',
            'pon_label' => 'GPON',
            'port_label' => 'GPON Port',
            'port_name_prefix' => $isC600 ? 'gpon_olt-1' : 'gpon-olt_1',
            'onu_interface_pattern' => $isC600 ? 'gpon_onu-1/%d/%d:%d' : 'gpon-onu_1/%d/%d:%d',
            'is_c600' => $isC600,
            // C600: OID tulis nama/admin-state belum ditemukan di perangkat asli (lihat
            // docs/SMARTOLT_ZTE_C600_GUIDE.md), jadi rename & enable/disable ditutup sampai
            // kolomnya terbukti — jangan dibuka dengan OID tebakan. Rx ONU sudah terpetakan.
            'supports_snmp_rx' => true,
            'supports_cli_rx' => true,
            'supports_cli_onu_detail' => true,
            'supports_cli_onu_configure' => true,
            // Menulis ulang config ONU (preview/apply) — MATI untuk C600 karena builder
            // delta masih gaya C300 (tcont/gemport/service-port), sedang C600 pakai model
            // vport (vport-mode/vport-map). Configure C600 = lihat-saja sampai builder C600 ada.
            'supports_onu_config_write' => ! $isC600,
            'supports_reboot' => true,
            'reboot_mode' => 'cli',
            // Provisioning C600 = Model B / SmartOLT TR069 (ZteC600ProvisioningScriptBuilder), struktur
            // direproduksi PERSIS dari running-config ONU asli di lapangan (dua-service internet+mgmt,
            // mgmt-ip in-band, VEIP/ACS, tr069-mgmt tergabung `tag pri`). Berbeda dari C300 (dipisah
            // via OnuRegistrationService::c600Rules + buildFor). WAN pppoe/dhcp/static tetap ditolak.
            'supports_provisioning' => true,
            'supports_onu_delete' => true,
            // "Bind ONU" gaya NetNumen: ganti SN slot ONU lama (`registration-method sn …` di
            // interface gpon-onu) supaya ONU pengganti mewarisi seluruh config. Sintaks itu baru
            // terdokumentasi untuk C300/C320; C600 ditutup sampai dicek `?` di perangkat asli.
            'supports_onu_replace' => ! $isC600,
            // Pre-Register ONU: SN yang belum tersambung didaftarkan sebagai ONU offline — OLT menyimpan
            // seluruh config (termasuk pon-onu-mng) dan mendorongnya via OMCI saat ONU ber-SN itu
            // tersambung. Terverifikasi live di C320 V2.1 (13 Okt 2026); C600 ditutup sampai diuji.
            'supports_onu_preregister' => ! $isC600,
            'supports_separate_description' => ! $isC600,
            'supports_onu_info_write' => ! $isC600,
            'description_mode' => 'snmp',
            'supports_onu_toggle' => ! $isC600,
            // Simpan running-config ke memori via CLI `write` (bisa ~30 detik di C300 config besar).
            'supports_config_save' => true,
            'supports_system_name_write' => $olt !== null && ! $olt->is_demo && ! $isC600
                && self::isC300OrC320(implode(' ', [$olt->vendor, $olt->name, data_get($olt->last_test_result, 'system.sys_descr')])),
            // Edit deskripsi port PON via CLI `interface … / description …` — jalan di ketiga
            // family ZTE (C300/C320/C600), penamaan interface via gponOltInterface(). Bukan SNMP.
            'supports_port_description_write' => true,
            // Matikan/nyalakan port PON via CLI `interface gpon-olt_… / shutdown | no shutdown`.
            // Perintahnya terlihat di context-help C300 & C320 asli (30 Sep 2026); C600 belum dicek.
            'supports_port_admin_write' => ! $isC600,
            // Status fan: C300/C320 lewat SNMP `zxAnEnvFan`, C600 hanya CLI `show fan`
            // (firmware V1.2.2 tidak mengekspos tabel fan di SNMP — lihat
            // docs/SMARTOLT_ZTE_FAN_CONTROL.md). Tulis fan belum dibuka untuk C600.
            'supports_fan_read' => true,
            'supports_fan_write' => ! $isC600,
            'fan_speed_unit' => $isC600 ? 'percent' : 'rpm',
            'rx_source_label' => 'Rx ONU (SNMP)',
        ];
    }

    /**
     * C-Data EPON 17409 — v1 read-only (semua write dimatikan, disiapkan untuk fase berikutnya).
     *
     * @return array<string, mixed>
     */
    private static function cdataEponCapabilities(?SnmpOlt $olt = null): array
    {
        $v3Cli = self::hasCDataV3Cli($olt);

        return [
            'driver' => self::DRIVER_CDATA_EPON,
            'vendor_family' => 'C-Data EPON',
            'pon_label' => 'EPON',
            'port_label' => 'EPON Port',
            'port_name_prefix' => 'epon 0',
            'onu_interface_pattern' => 'epon 0/%d/%d onu %d',
            'is_c600' => false,
            'read_only' => false,
            'supports_snmp_rx' => true,
            'supports_cli_rx' => false,
            'supports_cli_onu_detail' => false,
            'supports_cli_onu_configure' => false,
            'supports_reboot' => true,
            'reboot_mode' => 'cli_cdata',
            'supports_provisioning' => false,
            'supports_onu_delete' => true,
            'supports_separate_description' => false,
            'supports_onu_info_write' => true,
            'description_mode' => 'cli_cdata',
            'supports_onu_toggle' => true,
            // Simpan running-config via CLI: enable → config → save.
            'supports_config_save' => true,
            // Halaman VLAN & detail port via CLI V3 (lihat cdataGponCapabilities). Beda EPON: port PON &
            // uplink umumnya Hybrid dan port PON tak otomatis ikut VLAN baru — terverifikasi live FD1304E.
            'supports_cli_vlan' => $v3Cli,
            'supports_cli_port_detail' => $v3Cli,
            // Label port PON disimpan di NMS (tabel olt_port_labels) — perangkat ini tak punya
            // perintah deskripsi port yang terverifikasi, beda dari ZTE yang menulis ke OLT.
            'supports_port_label' => true,
            'rx_source_label' => 'Rx ONU (SNMP)',
        ];
    }

    /**
     * C-Data GPON (FD16xxS). Inventory/status/SN/Rx via SNMP tabel NSCRTV `17409.2.8.4` di semua
     * varian; `is_v3` (probe `34592…18.12`) hanya membuka fitur CLI yang terverifikasi di FD1608S
     * (Rx CLI sebagai sumber utama, Remote ONT). FD1601S/FD1602S tak punya tabel itu → Rx SNMP.
     *
     * @return array<string, mixed>
     */
    private static function cdataGponCapabilities(?SnmpOlt $olt): array
    {
        $isV3 = self::isCDataGponV3($olt);
        $v3Cli = self::hasCDataV3Cli($olt);

        return [
            'driver' => self::DRIVER_CDATA_GPON,
            'vendor_family' => $isV3 ? 'C-Data GPON (FlashV3)' : 'C-Data GPON',
            'pon_label' => 'GPON',
            'port_label' => 'GPON Port',
            'port_name_prefix' => 'gpon 0',
            'onu_interface_pattern' => 'gpon 0/%d/%d:%d',
            'is_c600' => false,
            'is_v3' => $isV3,
            'read_only' => false,
            'supports_snmp_rx' => ! $isV3,
            'supports_cli_rx' => $isV3,
            'supports_cli_onu_detail' => false,
            'supports_cli_onu_configure' => false,
            'supports_reboot' => true,
            'reboot_mode' => 'cli_cdata',
            'supports_provisioning' => false,
            'supports_onu_delete' => true,
            'supports_separate_description' => false,
            'supports_onu_info_write' => true,
            'description_mode' => 'cli_cdata',
            'supports_onu_toggle' => true,
            // Simpan running-config via CLI: enable → config → save.
            'supports_config_save' => true,
            // Buka/tutup akses remote web ONT via `ont security-mgmt` (klon sintaks ZTE, tak ada di
            // manual resmi — terverifikasi live FD1608S-B1 V3 Jul 2026, efektif juga utk ONT merk ZTE).
            'supports_onu_remote_access' => $isV3,
            // Halaman VLAN (lihat + buat + tag uplink) & detail port GPON/GE/XGE via CLI
            // (`show vlan all`, `show port info|ddm-info|statistics`) — firmware V3.x, terverifikasi live
            // FD1608S (8 PON) & FD1601S (1 PON) 29 Sep 2026; FD1602S (2 PON) memakai firmware yang sama.
            'supports_cli_vlan' => $v3Cli,
            'supports_cli_port_detail' => $v3Cli,
            // Label port PON sisi-NMS (lihat catatan di cdataEponCapabilities()).
            'supports_port_label' => true,
            'rx_source_label' => $isV3 ? 'Rx ONU (CLI)' : 'Rx ONU (SNMP DDM)',
        ];
    }

    /**
     * HiOSO EPON 25355 — inventory + Rx via SNMP; aksi tulis ONU (rename, reboot & delete) via
     * CLI telnet `conf t` → `interface epon 0/{port}` → `onu {id} name|reboot` / `no onu {id}`
     * (rename/reboot guide §5.5; delete `no onu {id}` guide §5.6 — verifikasi live via UI). Provisioning belum ada.
     *
     * **Varian HA7302** (mis. HA7302CSM v7.76, terverifikasi live Jul 2026): SNMP menyajikan ONU sebagai
     * satu ruang LLID datar (index `{oltId=1}.{onu}`, `onu` 1..128 per PON) tanpa `Pon-Nni` di IF-MIB,
     * tapi OID nama/MAC/Rx kanonik sama → inventory + Rx terbaca. CLI-nya login **3-lapis** dan dialek beda
     * (node `epon`→`pon 1/{pon}`→`set onu {onu} reboot`; `delete onu 1/{pon}/{onu}`;
     * `set pon 1/{pon} onu {onu} auth-mode pass|deny`), TAK ada `interface epon` maupun rename CLI.
     * Pemetaan LLID-datar→CLI onuId **terverifikasi 1:1** via `search mac-address` (flat index == CLI onuId,
     * PON = index SNMP; 4/4 MAC cocok) → reboot/enable-disable/delete/save **AKTIF**. Rename tetap lewat
     * **SNMP SET** (OID nama writable, `description_mode='snmp'`) karena CLI HA7302 tak punya rename.
     *
     * @return array<string, mixed>
     */
    private static function hiosoEponCapabilities(?SnmpOlt $olt = null): array
    {
        $isHa7302 = self::isHiosoHa7302($olt);

        return [
            'driver' => self::DRIVER_HIOSO_EPON,
            'vendor_family' => $isHa7302 ? 'HiOSO EPON (HA7302)' : 'HiOSO EPON',
            'pon_label' => 'EPON',
            'port_label' => 'EPON Port',
            'port_name_prefix' => 'epon 0',
            'onu_interface_pattern' => 'epon 0/%d/%d:%d',
            'is_c600' => false,
            'is_ha7302' => $isHa7302,
            'read_only' => false,
            'supports_snmp_rx' => true,
            'supports_cli_rx' => false,
            'supports_cli_onu_detail' => false,
            'supports_cli_onu_configure' => false,
            'supports_reboot' => true,
            'reboot_mode' => 'cli_hioso',
            'supports_provisioning' => false,
            'supports_onu_delete' => true,
            'supports_separate_description' => false,
            // HA7302: rename hanya via SNMP SET (CLI tak punya rename); HA7304: rename via CLI.
            'supports_onu_info_write' => true,
            'description_mode' => $isHa7302 ? 'snmp' : 'cli_hioso',
            'supports_onu_toggle' => true,
            'supports_config_save' => true,
            // Label port PON sisi-NMS (lihat catatan di cdataEponCapabilities()).
            'supports_port_label' => true,
            'rx_source_label' => 'Rx ONU (SNMP)',
        ];
    }

    /**
     * HSGQ asli (HS Fiber 50224). ⚠️ BELUM TERVERIFIKASI DI PERANGKAT: dibangun 23 Okt 2026 tanpa OLT
     * uji dari peta OID komunitas (G02ID, dicocokkan ke web UI) dan klien API web pihak ketiga — lihat
     * `docs/SMARTOLT_HSGQ_GUIDE.md`. Baca via SNMP; reboot, ganti nama/deskripsi, dan simpan config via
     * API JSON web OLT (target ONU dicari lewat SN/MAC, bukan nomor port/ONU). Hapus, enable/disable,
     * registrasi, dan ONU belum terdaftar MATI: payload-nya tak punya sumber.
     *
     * @return array<string, mixed>
     */
    private static function hsgqCapabilities(?SnmpOlt $olt = null): array
    {
        $epon = self::hsgqPonType($olt) === 'epon';

        return [
            'driver' => self::DRIVER_HSGQ,
            'vendor_family' => $epon ? 'HSGQ EPON' : 'HSGQ GPON',
            'pon_label' => $epon ? 'EPON' : 'GPON',
            'port_label' => $epon ? 'EPON Port' : 'GPON Port',
            'port_name_prefix' => 'PON',
            'onu_interface_pattern' => 'PON%02d/%d',
            'is_c600' => false,
            'is_hsgq_epon' => $epon,
            // Penanda UI "belum terverifikasi di perangkat" (lencana di halaman HSGQ).
            'hsgq_unverified' => true,
            'read_only' => false,
            'supports_snmp_rx' => true,
            'supports_cli_rx' => false,
            'supports_cli_onu_detail' => false,
            'supports_cli_onu_configure' => false,
            'supports_reboot' => true,
            'reboot_mode' => 'web_hsgq',
            'supports_provisioning' => false,
            'supports_onu_delete' => false,
            // Web HSGQ menulis nama & deskripsi ONU sebagai dua field (`ont_name`/`ont_description`,
            // EPON `onu_name`/`onu_desc`).
            'supports_separate_description' => true,
            'supports_onu_info_write' => true,
            'description_mode' => 'web_hsgq',
            'supports_onu_toggle' => false,
            'supports_config_save' => true,
            'supports_port_label' => true,
            'rx_source_label' => 'Rx ONU (SNMP)',
        ];
    }

    /**
     * Teknologi PON OLT HSGQ: 'epon' | 'gpon'. Sumber utama = hasil scan (`system.pon_type`, dari
     * model sysDescr atau jenis identitas ONU di tabel SNMP); sebelum scan pertama ditebak dari
     * vendor/nama/sysDescr (`HSGQ-E04`, `XE08`, "EPON" → epon). Bawaan GPON.
     */
    public static function hsgqPonType(?SnmpOlt $olt): string
    {
        if ($olt === null) {
            return 'gpon';
        }

        $scanned = data_get($olt->last_test_result, 'system.pon_type');
        if (in_array($scanned, ['epon', 'gpon'], true)) {
            return $scanned;
        }

        return self::hsgqPonTypeFromText(implode(' ', array_filter([
            data_get($olt->last_test_result, 'system.sys_descr'),
            $olt->vendor,
            $olt->name,
        ]))) ?? 'gpon';
    }

    /**
     * Tebak teknologi PON dari teks model HSGQ: `HSGQ-G04L`/`G02ID` → gpon, `HSGQ-E04I`/`XE08R` → epon;
     * kata "epon"/"gpon" dipakai bila model tak berpola. Null bila tak ada petunjuk.
     */
    public static function hsgqPonTypeFromText(?string $text): ?string
    {
        $text = strtolower((string) $text);

        if (preg_match('/hsgq[\s_-]*x?([eg])\d/', $text, $m)) {
            return $m[1] === 'e' ? 'epon' : 'gpon';
        }

        if (str_contains($text, 'epon')) {
            return 'epon';
        }

        if (str_contains($text, 'gpon')) {
            return 'gpon';
        }

        return null;
    }

    /**
     * Apakah OLT HiOSO ini varian **HA7302** (mis. HA7302CSM/HA7302CST) — dibedakan dari HA7304 karena
     * layout SNMP (LLID datar) & dialek CLI-nya berbeda. Sinyal utama: string firmware OID
     * `.25355.3.1.8.1.1.2.1` (mis. `v7.76/HA7302CSM/…`) yang discan ke `last_test_result.system.firmware`;
     * juga menerima hint dari vendor/name/sysDescr bila operator menandainya manual.
     */
    public static function isHiosoHa7302(?SnmpOlt $olt): bool
    {
        if ($olt === null) {
            return false;
        }

        $haystack = strtolower(implode(' ', array_filter([
            data_get($olt->last_test_result, 'system.firmware'),
            data_get($olt->last_test_result, 'system.sys_descr'),
            $olt->vendor,
            $olt->name,
        ])));

        return str_contains($haystack, 'ha7302');
    }

    /**
     * @param  array<string, mixed>  $onu
     */
    public static function customerNameFromOnu(array $onu): ?string
    {
        $serial = (string) ($onu['serial_number'] ?? '');

        return self::cleanCustomerName($onu['name'] ?? null, $serial)
            ?? self::cleanCustomerName($onu['description'] ?? null, $serial);
    }

    public static function cleanCustomerName(mixed $value, string $serial = ''): ?string
    {
        $name = trim((string) $value);

        if ($name === '') {
            return null;
        }

        if (preg_match('/\$\$(.*?)\$\$/', $name, $matches)) {
            $name = trim($matches[1]);
        }

        $lower = strtolower($name);

        if (
            $name === ''
            || in_array($lower, ['-', 'n/a', 'na', 'null', 'none'], true)
            || ($serial !== '' && strcasecmp($name, $serial) === 0)
            || str_starts_with($lower, 'gpon-onu_')  // C300/C320
            || str_starts_with($lower, 'gpon_onu-')  // C600
            || str_starts_with($lower, 'epon-onu_')  // kartu EPON C300/C320
        ) {
            return null;
        }

        return $name;
    }
}
