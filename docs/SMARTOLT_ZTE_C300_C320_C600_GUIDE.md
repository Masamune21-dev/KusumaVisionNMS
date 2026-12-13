# Panduan SmartOLT ZTE C300 / C320 / C600 (ZXA10) — KusumaVision NMS

Terakhir diperbarui: 1 Oktober 2026

> **Status per 1 Okt 2026.** Disesuaikan ulang dengan kode: C600 kini **provisioning AKTIF** (Model B / SmartOLT
> TR069) dan membaca nama/admin-state/phase/unconfigured lewat SNMP (§4.3, §4.5, §12); fitur baru C300/C320:
> kolom Deskripsi saat registrasi (§5.3), Bind ONU terverifikasi live (§5.6a), matikan/nyalakan port PON (§5.6b);
> matriks capability (§11) mengikuti `SmartOltSupport::capabilities()`.

Dokumen ini adalah **referensi otoritatif** integrasi OLT ZTE GPON ZXA10 (C300, C320, **dan C600 Titan**) di dalam **KusumaVision NMS** (Laravel 12 + Vue 3/Inertia). Berisi spec SNMP, OID map, CLI command, encoding ifIndex composite, parser value, transport telnet, flow provisioning/reconfigure/reboot/profile, capability matrix, data model, route, dan halaman UI — **sesuai kode yang benar-benar berjalan di repo ini**.

> **Catatan sumber.** Versi lama dokumen ini disalin dari project web lain yang berbasis Blade + kelas `ZteSnmpService`/`ZteCliSessionService`/`ZteCliProvisionService`. **Kelas-kelas itu tidak ada di repo ini.** Isi sekarang sudah dipetakan ulang ke arsitektur nyata KusumaVision NMS: SNMP read `OltSnmpClient` (+ poller Go `GoSnmpPoller`), CLI executor `ZteCliProvisioningExecutor`, script builder `ZteProvisioningScriptBuilder`, aksi ONU `ZteRemoteOnuService`, registrasi `Zte\OnuRegistrationService`, dan halaman **Vue/Inertia** (`resources/js/Pages/SmartOlt/*.vue`).

Companion docs:
- [SMARTOLT_CDATA_GUIDE.md](SMARTOLT_CDATA_GUIDE.md) — OLT non-ZTE C-Data EPON/GPON
- [SMARTOLT_HIOSO_GUIDE.md](SMARTOLT_HIOSO_GUIDE.md) — OLT non-ZTE HiOSO EPON
- [handbook/08-snmp-polling.md](handbook/08-snmp-polling.md) — SNMP + engine polling (Go)
- [handbook/09-cli-telnet.md](handbook/09-cli-telnet.md) — CLI/telnet & terminal browser
- [handbook/07-modul-fitur.md](handbook/07-modul-fitur.md) — overview modul SmartOLT

---

## 1. Identifikasi Device

OLT ZXA10 diidentifikasi dari kombinasi:

- `sysObjectID` (`1.3.6.1.2.1.1.2.0`) → mengandung `iso.3.6.1.4.1.3902`
- `sysDescr` (`1.3.6.1.2.1.1.1.0`) → contoh: `"ZXA10 C320 V2.x"`, `"ZXA10 C300"`, `"ZXA10 C600"`, `"ZXAN..."`
- CLI prompt setelah login: `ZXAN>` (user) → `ZXAN#` (enable/privileged) → `ZXAN(config)#` → `ZXAN(config-if)#` → `ZXAN(gpon-onu-mng)#`
- ifTable `ifDescr` mengandung `gpon-olt_1/…` / `gpon_olt-1/…` untuk port PON, `gpon-onu_1/…:z` untuk ONU

Deteksi family memakai [`SmartOltSupport::driverKey()`](../app/Support/SmartOltSupport.php) — substring case-insensitive terhadap gabungan `vendor` + `name` + `sysDescr` + `sysObjectID`:

```
zte | 3902 | c300 | c320 | c600      → DRIVER_ZTE
```

ZTE diperiksa **paling dulu** (sebelum family non-ZTE) supaya needle `epon` milik C-Data tidak salah menangkap OLT ZTE. Bila tidak ada family lain yang match, driver = `DRIVER_UNKNOWN` (semua capability mati).

### 1.1 Deteksi C600 (Titan)

C600 adalah platform Titan dengan **subtree SNMP modern `.1082` (zxAccessNode)**. Deteksinya terpisah dari `driverKey()`, memakai [`SmartOltSupport::isC600()`](../app/Support/SmartOltSupport.php) — substring `c600` pada `vendor` + `name` + `last_test_result.system.sys_descr`, **atau** `sysObjectID` mengandung `3902.1082.1001.600` (jalur kedua ini yang menyelamatkan C600 baru yang belum di-Test dan namanya tak mengandung "C600"). Jadi:

- driver tetap `DRIVER_ZTE` (C600 berbagi seluruh jalur ZTE),
- `isC600()` menyalakan cabang khusus C600 di dalam driver (OID `.1082`, ifIndex 4-komponen, nama/deskripsi & state ONU dari tabel terpisah — §4.3), dan dipakai juga oleh poller Go (`isC600()` di `cmd/kv-snmp-poller/main.go`, dari sysDescr/sysObjectID).

> **Baca [`SMARTOLT_ZTE_C600_GUIDE.md`](SMARTOLT_ZTE_C600_GUIDE.md) untuk apa pun yang menyangkut C600.** Dokumen ini otoritatif untuk C300/C320; bagian C600-nya dulu berisi OID yang tak pernah diuji ke perangkat dan sudah dikoreksi.

Ringkas perbedaan interface (lihat [`gponOltInterface()`](../app/Support/SmartOltSupport.php) / [`onuInterfaceId()`](../app/Support/SmartOltSupport.php)):

| | C300 / C320 | C600 |
|---|---|---|
| Port PON | `gpon-olt_1/{slot}/{port}` | `gpon_olt-1/{slot}/{port}` |
| ONU | `gpon-onu_1/{slot}/{port}:{onuId}` | `gpon_onu-1/{slot}/{port}:{onuId}` |
| Uplink | `xgei_1/{slot}/{port}` | `xgei-1/{slot}/{port}` |
| `port_name_prefix` capability | `gpon-olt_1` | `gpon_olt-1` |

**Keduanya 3-tier** — yang beda hanya ejaannya. C600 **tidak** memakai 4-tier `gpon-olt_1/1/…`; klaim itu (versi lama dokumen ini) terbantah oleh running-config C600 asli.

---

## 2. Spesifikasi Koneksi

### 2.1 SNMP (read + write)

| Parameter | Value | Catatan |
|---|---|---|
| Version | **v1 / v2c saja** | `snmp_version` di `snmp_olts`; **v3 melempar exception** di `OltSnmpClient` |
| Community read | per-device (`public` default operator) | terenkripsi at-rest di `snmp_olts.snmp_read_community` (`encrypted` cast + `$hidden`) |
| Community write | beda dari read (`private`/custom) | dipakai `setActiveState`, `setInfo` (nama/deskripsi) |
| UDP port | 161 default; non-standar via `snmp_port` | host call: `IP` atau `IP:PORT` (`SnmpOlt::getHostAddress()`) |
| Timeout | detik-an per call; override untuk walk besar | |
| Enterprise root | `1.3.6.1.4.1.3902` | semua tabel ZTE-specific |

Implementasi SNMP read: [`app/Services/Snmp/OltSnmpClient.php`](../app/Services/Snmp/OltSnmpClient.php) — `systemInfo()`, `snapshot()` (system + boards + ports + ONU + Rx), `getRegisteredOnusByPort()`, `getPortRxMap()`, `getUnconfiguredOnus()`. SNMP write per-ONU: [`app/Services/ZteRemoteOnuService.php`](../app/Services/ZteRemoteOnuService.php) (`setActiveState`, `setInfo`).

**Engine polling terjadwal = Go.** `bin/kv-snmp-poller` (source [`cmd/kv-snmp-poller/main.go`](../cmd/kv-snmp-poller/main.go)) di-shell-out lewat [`GoSnmpPoller`](../app/Services/Snmp/GoSnmpPoller.php) (Symfony Process → JSON). Aktif bila `SNMP_POLLER_DRIVER=go` (`config/services.php`) dan binary ada. [`PollOltJob`](../app/Jobs/PollOltJob.php) memakai poller Go dan **fallback ke `OltSnmpClient`** bila gagal. Refresh on-demand (tombol UI, per-port RX, provisioning) tetap PHP sinkron via `OltSnmpClient`/executor. Detail: [handbook/08-snmp-polling.md](handbook/08-snmp-polling.md).

### 2.2 CLI Telnet

| Parameter | Value |
|---|---|
| Transport | **Telnet saja** — `ZteCliProvisioningExecutor` **menolak SSH** (phpseclib terpasang tapi driver SSH belum diwire) |
| TCP port | `cli_port` (default 23) |
| Line ending | `\n` (ZTE toleran; beda dengan HiOSO yang wajib CRLF) |
| Login | landing **langsung di privileged EXEC `#`** pada banyak firmware ZXA10 |
| Prompt | `ZXAN>` (user) · `ZXAN#` (enable) · `ZXAN(config)#` · `ZXAN(config-if)#` · `ZXAN(gpon-onu-mng)#` |

Implementasi CLI: [`app/Services/ZteCliProvisioningExecutor.php`](../app/Services/ZteCliProvisioningExecutor.php) — sesi telnet, auto-continue pager `--More--`, masking password CLI di output tertangkap, `readUntilIdle()` untuk command yang bisa hening lama (mis. `write`). Terminal browser interaktif (xterm.js) juga **telnet-only**, lewat proxy WebSocket↔telnet [`TelnetProxyServer`](../app/Services/Telnet/TelnetProxyServer.php) (`php artisan telnet:proxy`) + tiket terenkripsi [`TelnetSessionController`](../app/Http/Controllers/TelnetSessionController.php). Lihat [handbook/09-cli-telnet.md](handbook/09-cli-telnet.md).

---

## 3. Encoding ifIndex Composite ZTE (kritikal)

ONU-table ZTE di-index `{ifIndex}.{onuId}` dengan ifIndex composite. Encoding **beda antara C300/C320 dan C600** — lihat [`OltSnmpClient::zteEncodeIfIndex()`](../app/Services/Snmp/OltSnmpClient.php) / [`decodeIfIndex()`](../app/Services/Snmp/OltSnmpClient.php).

### 3.1 C300 / C320 — Type-1 composite

```
ifIndex = 0x10000000 | (slot << 16) | (port << 8)
slot = (ifIndex >> 16) & 0xFF ;  port = (ifIndex >> 8) & 0xFF
```

| Slot | Port | ifIndex (hex) | ifIndex (dec) |
|---|---|---|---|
| 1 | 1 | `0x10010100` | `268501760` |
| 1 | 2 | `0x10010200` | `268501952` |
| 2 | 1 | `0x10020100` | `268567296` |

### 3.2 C600 — composite 4-komponen (type|rack|shelf|slot|port)

> Ini soal **ifIndex**, bukan nama CLI. ifIndex C600 memang berkomponen 4, tapi nama interface-nya tetap **3-tier** (`gpon_olt-1/{slot}/{port}`) — shelf tak muncul di nama. Jangan campur keduanya.

```
ifIndex = (1<<28) | (1<<24) | (1<<16) | (slot << 8) | port     # type|rack|shelf|slot|port
slot = (ifIndex >> 8) & 0xFF ;  port = ifIndex & 0xFF
```

> **Gotcha yang sudah ditambal (C320).** Prefix-index tabel ONU C320 bertabrakan dengan ifIndex IF-MIB port di slot+1 → ONU slot 1 bisa "nyasar" ke slot 2. Fix ada di `buildPortMap`/`decodeIfIndex` + walk ONU **per-port** (scoped by prefix ifIndex). C600 **tidak** punya collision ini (tabel ONU-nya di-index ifIndex IF-MIB asli), dan sejak Juli 2026 ikut jalur scoped — full-walk C600 sempat terukur ~151 detik per port.

Parse slot/port dari nama port lebih andal daripada bit-decode murni; parser IF-MIB mencocokkan pola **4-tier lebih dulu** baru 3-tier ([`OltSnmpClient::parseSlotPort()`](../app/Services/Snmp/OltSnmpClient.php)). Perhatikan sumber namanya beda per-family: C320 memakai `ifName` = `gpon_1/2/1`, C600 memakai `ifName` = `gpon_olt-1/3/1` (**3-tier**, sedangkan `ifDescr` C600 berisi nama area pelanggan, bukan nama interface) — detail di [`SMARTOLT_ZTE_C600_GUIDE.md` §3](SMARTOLT_ZTE_C600_GUIDE.md).

---

## 4. OID Reference (ZTE 3902.*)

### 4.1 System & Chassis

| Objek | OID | Catatan |
|---|---|---|
| `sysDescr` / `sysUptime` / `sysName` | `1.3.6.1.2.1.1.{1,3,5}.0` | identitas standar |
| Board name/status | `1.3.6.1.4.1.3902.1015.2.1.1.3.1.{4,5}` | index `rack.shelf.slot` |
| Board CPU / Mem / PhyMem | `…1015.2.1.1.3.1.{9,11,19}` | per-board (cache `smartolt_card_statuses`), cermin CLI `show processor` |
| `ifDescr` / `ifOperStatus` | `1.3.6.1.2.1.2.2.1.{2,8}` | port PON (`1=up`, `2=down`) |

### 4.2 Tabel ONU — C300 / C320 (`.1012.3.28.*` & `.1012.3.50.*`)

| Kolom | OID | Akses | Catatan |
|---|---|---|---|
| ONU type | `…3902.1012.3.28.1.1.1` | RO | tipe (mis. `F660`, `ALL-ONT`) |
| ONU name | `…3902.1012.3.28.1.1.2` | **RW** | nama tampilan (SNMP write) |
| ONU description | `…3902.1012.3.28.1.1.3` | **RW** | deskripsi (SNMP write) |
| ONU SN | `…3902.1012.3.28.1.1.5` | RO | 8-byte, format `ZTEG12345678` |
| ONU admin state | `…3902.1012.3.28.1.1.17` | **RW** | `1=active`, `2=disabled` |
| ONU phase state | `…3902.1012.3.28.2.1.4` | RO | `3=Working` = online |
| ONU last-down cause | `…3902.1012.3.28.2.1.7` | RO | penyebab down terakhir |
| ONU Rx (per-port) | `…3902.1012.3.50.12.1.1.10` | RO | index `{ifIndex}.{onuId}` |

Phase state enum ([`decodePhaseState`](../app/Services/Snmp/OltSnmpClient.php)):

```
0 Logging · 1 LOS · 2 Sync MIB · 3 Working(online) · 4 DyingGasp · 5 Auth Failed · 6 Offline
```

Last-down-cause enum ([`decodeLastDownCause`](../app/Services/Snmp/OltSnmpClient.php)):

```
0 Normal · 1 LOS · 2 LOSi · 3 LOFi · 4 SFi · 5 LOAi · 6 LOAMi · 7 Deactivated · 8 Manual · 9 DyingGasp
```

Interpretasi `last_down_cause` ke bahasa Indonesia di UI: [`resources/js/lib/onu.js`](../resources/js/lib/onu.js) (`lastDownCauseLabel`).

### 4.3 Tabel ONU — C600 → lihat guide terpisah

> **Seluruh OID C600 yang pernah ada di section ini SALAH** — dijawab *No Such Object* oleh C600 asli
> (cabang `1082.500.10.2.3/.2.8/.2.11` tidak ada di perangkat), sehingga C600 mana pun terbaca **0 ONU**.
> Sudah ditambal 15 Juli 2026 setelah pemetaan live.

Tabel ONU C600 yang benar ada di basis **`.1082.500.20.2.1.2.1.*`** (index `{ifIndex}.{onuId}`), dengan
`.3` = SN, `.8` = model (gerbang walk). Kolom lain yang dipakai kode (PHP `OltSnmpClient` **dan** poller Go),
semuanya ber-index `{ifIndex}.{onuId}` yang sama dan terverifikasi live Juli 2026:

| Data | OID | Catatan |
|---|---|---|
| Phase / status | `…1082.500.10.2.3.8.1.4` | `2` LOS · `4` Working (= online) · `5` DyingGasp · `7` OffLine. Menggantikan flag biner `.20.2.1.2.1.7` (set online identik 1343/1343 ONU) |
| Admin-state | `…1082.500.10.2.3.8.1.1` | `1` enable · `2` disable (**baca saja**) |
| Nama ONU | `…1082.500.10.2.3.3.1.2` | nama pelanggan asli, walau CLI `detail-info` menyensornya `********` (**baca saja**) |
| Deskripsi ONU | `…1082.500.10.2.3.3.1.3` | metadata SmartOLT mentah `zone_…_[extid_…_]authd_…` |
| Rx ONU | `…1082.500.20.2.2.2.1.10` | §4.4 |
| Last-down cause | — | tak ada tabelnya; saat ONU offline diisi dari phase (LOS/DyingGasp/OffLine) |

**Referensi lengkap:** [`SMARTOLT_ZTE_C600_GUIDE.md`](SMARTOLT_ZTE_C600_GUIDE.md) +
[`ZTE_C600_Configured_ONU_Name_SNMP_Discovery.md`](ZTE_C600_Configured_ONU_Name_SNMP_Discovery.md). Tabel §4.2 hanya berlaku untuk C300/C320.

### 4.4 Konversi Rx Power (multi-scale)

`OltSnmpClient::convertOnuRxPowerToDbm()` auto-detect scale berdasarkan magnitude raw (C300/C320): sentinel no-signal → `null`; milli-dBm (`-50000..-3000` → `/1000`); 0.1-dBm (`-500..-5` → `/10`); legacy positif (`raw>0 → raw*0.002-30`). Scale dipilih dari magnitude, bukan flag firmware — terbukti benar di C320 live (`5635 → -18.73 dBm`, cocok CLI `-18.762 dBm`).

**C600 punya Rx via SNMP** di `…1082.500.20.2.2.2.1.10` — kembaran OID C300 (`.1012.3.50.12.1.1.10`): kolom akhir `.10`, index `{ifIndex}.{onuId}.{onuPort}`, dan skala raw yang sama, jadi `onuRxPowers()` memakai jalur parsing yang sama untuk kedua family. Sentinel C600 = `65535`. Metrik lain yang **jangan tertukar**: `…500.1.2.4.2.1.2` = Rx **OLT-side** (upstream, milli-dBm, sentinel `-80000`), belum dipakai. Detail: [`SMARTOLT_ZTE_C600_GUIDE.md` §4.0](SMARTOLT_ZTE_C600_GUIDE.md).

### 4.5 ONU Unconfigured / Auto Discovery

OID kandidat (`OltSnmpClient::ZTE_UNCFG_OIDS` untuk C300/C320, `C600_UNCFG_OIDS` untuk C600):

| Firmware | OID |
|---|---|
| C320 V1.2.x | `…3902.1012.3.13.3.1.2` |
| v2.x SN/MAC/alt | `…3902.1082.500.10.2.1.1` · `…10.2.1.2` · `…10.1.1.1` |
| **C600** | **`…3902.1082.500.2.2.11.2.1.2`** (serial 8 byte, index `{PON-ifIndex}.{entry}`) + model `.8` & firmware `.10` sebagai pelengkap — terverifikasi live Juli 2026 (`C600_UNCFG_OIDS`, [`ZTE_C600_Unconfigured_ONU_SNMP_Discovery.md`](ZTE_C600_Unconfigured_ONU_SNMP_Discovery.md)). OID lama `…10.2.2.1.2` tak ada di perangkat |

Halaman Unconfigured (`Pages/SmartOlt/Unconfigured.vue`) + cross-OLT `Pages/SmartOlt/UnconfiguredGlobal.vue`; tombol **Refresh Discovery** (`smartolt.unconfigured.refresh`, juga API `api.olts.unconfigured.refresh`) memakai SNMP lewat [`Zte\UnconfiguredOnuDiscovery`](../app/Services/Zte/UnconfiguredOnuDiscovery.php), yang juga mencatat waktu "pertama terlihat" per SN (OLT tak menyimpannya). CLI `show gpon onu uncfg` ([`ZteUncfgOnuService`](../app/Services/ZteUncfgOnuService.php)) hanya dipakai bot Telegram `/uncfg`.

---

## 5. CLI Reference ZTE

### 5.1 Mode Navigation

```text
> [telnet cli_port]
ZXAN#                              # ZXA10 sering langsung mendarat di privileged EXEC
ZXAN# configure terminal           # → ZXAN(config)#  (alias: conf t)
ZXAN(config)# interface gpon-olt_1/{slot}/{port}          # C300/C320
ZXAN(config)# interface gpon_olt-1/{slot}/{port}          # C600 (3-tier, eja `gpon_olt-`)
ZXAN(config)# interface gpon-onu_1/{slot}/{port}:{onuId}  # (C600: gpon_onu-1/{slot}/{port}:{onuId})
ZXAN(config)# pon-onu-mng gpon-onu_1/…:{onuId}
ZXAN(config)# end
```

Interface string di-generate lewat helper `SmartOltSupport::gponOltInterface()` / `onuInterfaceId()` yang memilih ejaan menurut `isC600()` — **keduanya 3-tier**; C600 hanya beda eja (`gpon_olt-` / `gpon_onu-` vs `gpon-olt_` / `gpon-onu_`). Klaim "C600 = 4-tier" di versi lama dokumen ini **salah**, lihat [`SMARTOLT_ZTE_C600_GUIDE.md` §3.1](SMARTOLT_ZTE_C600_GUIDE.md). Executor mengirim `terminal length 0` bila perlu dan meng-handle pager `--More--` otomatis.

### 5.2 Show Commands (read-only)

| Kebutuhan | Command |
|---|---|
| State ONU per port | `show gpon onu state gpon-olt_1/…/{port}` |
| Rx per ONU | `show pon power onu-rx gpon-olt_1/…/{port}` — dipakai [`ZteOnuRxPowerService`](../app/Services/ZteOnuRxPowerService.php) |
| Detail per ONU | `show gpon onu detail-info gpon-onu_1/…:{onuId}` — [`ZteOnuDetailService`](../app/Services/ZteOnuDetailService.php) (§6) |
| Atenuasi up/down | `show pon power attenuation gpon-onu_1/…:{onuId}` |
| Running-config ONU | `show running-config interface gpon-onu_1/…:{onuId}` — [`ZteOnuRunningConfigService`](../app/Services/ZteOnuRunningConfigService.php) (§7) |
| Profile TCONT/VLAN/IP/ONU-type | `show gpon profile tcont` · `show gpon onu profile vlan` · `show gpon onu profile ip` · `show onu-type` — [`ZteProfileCatalogService`](../app/Services/ZteProfileCatalogService.php) |
| Backup running-config | `show running-config` — [`Zte\OltConfigBackupService`](../app/Services/Zte/OltConfigBackupService.php) (§13) |

> **C600 beda sintaks** (terverifikasi live Juli 2026, dipakai kode): running-config per-ONU lewat
> `show running-config xpon | begin interface {iface}` atau — bila ONU sudah ada di cache — config-mode
> `interface {iface}` → `show this` (`ZteOnuRunningConfigService`); optik port `show optical-module-info {iface}`
> (tanpa kata `interface`); detail port `show interface gpon_olt-…` / `xgei-…`; CPU/memori kartu `show processor`.
> `show running-config interface …` dan `show onu running config …` ditolak C600. Lihat
> [`SMARTOLT_ZTE_C600_GUIDE.md` §11a](SMARTOLT_ZTE_C600_GUIDE.md).

> `SMARTOLT_ZTE_C300_C320_C600_GUIDE.md` (dokumen ini) adalah **referensi CLI otoritatif** — konsultasikan sebelum menebak sintaks command.

### 5.3 Provisioning ONU Baru

Script C300/C320 dibangun [`ZteProvisioningScriptBuilder`](../app/Services/ZteProvisioningScriptBuilder.php), dijalankan via [`Zte\OnuRegistrationService`](../app/Services/Zte/OnuRegistrationService.php) → `ZteCliProvisioningExecutor`. Setiap registrasi menulis baris audit ke `smartolt_onu_registrations` (script dibuat dulu, dieksekusi belakangan/opsional). **C600 memakai builder terpisah** ([`ZteC600ProvisioningScriptBuilder`](../app/Services/ZteC600ProvisioningScriptBuilder.php), Model B / SmartOLT TR069) — lihat §12 dan [`SMARTOLT_ZTE_C600_GUIDE.md` §11](SMARTOLT_ZTE_C600_GUIDE.md).

```
conf t
interface gpon-olt_1/…/{port}
  onu {onuId} type {ONU_TYPE} sn {SN}
  exit
interface gpon-onu_1/…:{onuId}
  name {NAME}
  description {DESKRIPSI}                # kolom Deskripsi; kosong → {onuId}$${NAME}$$
  tcont 1 name 1 profile {TCONT_PROFILE}
  gemport 1 name 1 tcont 1
  encrypt 1 enable downstream
  service-port 1 vport 1 user-vlan {VLAN} vlan {VLAN}
  exit
pon-onu-mng gpon-onu_1/…:{onuId}
  service {SERVICE_NAME} gemport 1 cos 0 vlan {VLAN}
  [tr069-mgmt 1 state unlock] [tr069-mgmt 1 acs {ACS_URL} validate basic username {U} password {P}]
  wan-ip 1 mode {pppoe|dhcp|static} …
  [security-mgmt {ID} state enable mode {…} protocol {…}]   # Remote ONT
  wan-ip 1 ping-response enable traceroute-response enable
  exit
```

| WAN mode | Command |
|---|---|
| PPPoE | `wan-ip 1 mode pppoe username {U} password {P}` (username auto dari `name` bila kosong) |
| DHCP | `wan-ip 1 mode dhcp` |
| Static | `wan-ip 1 mode static ip-profile {P} ip-address {IP} mask {255.255.255.0}` |
| Bridge | tanpa baris `wan-ip`; tambah `switchport mode hybrid vport 1` + `service … type internet …` |

Mode service `transparent` menghasilkan `service {SERVICE_NAME} gemport 1` (tanpa cos/vlan).

**Mode service-port (`service_ports[].mode`, sejak 15 Nov 2026).** Baris `service-port` di editor ONU
(Configure ONU & Register ONU · mode Lanjutan) punya kolom **Mode** — satu baris form bisa berarti
tiga bentuk CLI berbeda (dibangun [`ZteOnuReconfigureScriptBuilder::servicePortDesc()`](../app/Services/ZteOnuReconfigureScriptBuilder.php),
diparse kembali oleh [`ZteOnuRunningConfigService::parse()`](../app/Services/ZteOnuRunningConfigService.php)):

| Mode | Baris CLI | Arti |
|---|---|---|
| `tag` (default) | `service-port 1 vport 1 user-vlan 125 vlan 125` | Tag/teruskan satu VLAN; `user-vlan` = `vlan` untuk lewat apa adanya, beda nilai untuk **translation** (`user-vlan 10 vlan 1010`) |
| `transparent` | `service-port 1 vport 1 user-vlan 1114 transparent` | VLAN pengguna (angka **wajib**) diteruskan apa adanya, tanpa translasi & tanpa VLAN tujuan |
| `untagged` | `service-port 1 vport 1 user-vlan untagged vlan 100` | Selipkan VLAN ke trafik polos pelanggan (tanpa `user-vlan`) |

`mode` kosong dari klien lama dianggap `tag`. Firmware di lapangan (C300 V2.1.0) menolak
`user-vlan transparent` tanpa angka, jadi angka tetap wajib untuk `transparent`; bentuk tanpa angka
yang mungkin tersisa dari konfigurasi lama tetap dibaca (user-vlan kosong) agar bisa diisi ulang.
Kolom `user-vlan` muncul untuk `tag` dan `transparent`, disembunyikan untuk `untagged`; kolom `vlan`
disembunyikan untuk `transparent`. Builder membuang token yang tak dipakai mode terpilih di jalur
target dan melewati baris yang token wajibnya belum lengkap. Jalur mobile (`KusumanetOne` →
`POST /api/v1/olts/{olt}/register/advanced`) memakai bentuk `config` yang sama.

**Kolom Deskripsi (sejak 30 Sep 2026).** Form Register ONU punya kolom Deskripsi opsional di samping Nama:

| Form | Diisi | Kosong |
|---|---|---|
| Sederhana (C300/C320) | `description {teks}` | konvensi SmartOLT `{onuId}$${name}$$` (onuId bisa di-parse balik dari running-config) |
| Lanjutan (C300/C320) | `context.description` → `ZteOnuReconfigureScriptBuilder::buildForRegistration()` | sama dengan Name |
| C600 | deskripsi eksplisit menang | `zone_{zona}_authd_{YYYYMMDD}` bila ada zona, selain itu nama (`ZteC600ProvisioningScriptBuilder`) |

Validasi C300/C320: opsional, maks **80 karakter**, tanpa karakter kontrol (`SmartOltController::ONU_DESCRIPTION_RULES`);
C600 maks 191 (`OnuRegistrationService::c600Rules()`). Builder tetap membuang CR/LF (anti-injeksi baris CLI).
Deskripsi hanya masuk `cli_script` (tak ada kolom baru di audit). Salin ONU & Configure ONU tidak memakai kolom ini, dan
API/mobile C300/C320 belum punya field-nya (tetap `{id}$$nama$$`). Nama pelanggan yang dibaca NMS tetap dari `name`
(`SmartOltSupport::customerNameFromOnu()`), deskripsi hanya cadangan.

ACS default dari `AcsSetting::resolved()` (Pengaturan → ACS; cadangan `config('services.acs')` = `ACS_URL`/`ACS_USERNAME`/`ACS_PASSWORD` di `.env`, tak ada kredensial di repo; password tak pernah dikirim ke props). Form register lanjutan (`Pages/SmartOlt/RegisterOnu.vue`) punya jalur preview+store (`smartolt.register.*`, `…register.advanced.*`) dengan default dari [`Zte\OnuRegistrationFormDefaults`](../app/Services/Zte/OnuRegistrationFormDefaults.php).

### 5.3a Pre-Register ONU (ONU belum tersambung) — C300/C320

Skrip registrasi §5.3 **diterima OLT walau ONU ber-SN itu belum pernah tersambung**. OLT menyimpan seluruh config
dan mendorongnya via OMCI begitu ONU dengan SN tersebut tersambung ke port itu. Dasar fitur **Pre-Register ONU**
(`OnuPreregisterService`, `smartolt.register?pre=1`).

**Terverifikasi live 13 Okt 2026** di OLT C320 firmware V2.1 (OLT uji, port kosong, SN fiktif `TEST08000001`,
dihapus lagi dengan `no onu 1` tanpa `write`):

- `onu 1 type ALL-ONT sn TEST08000001` → `[Successful]`.
- Seluruh baris `interface gpon-onu_…` (name, description, tcont, gemport, encrypt, service-port) dan
  `pon-onu-mng` (service, `wan-ip 1 mode pppoe … vlan-profile … host 1`, ping-response) diterima tanpa galat.
- `show gpon onu state` → `enable  disable  OffLine`. `show gpon onu detail-info` → `Phase state: OffLine`,
  `Config state: success`, `SN Bind: enable with SN check`, dan tabel `Authpass Time` kosong (belum pernah online).
- `show running-config interface gpon-onu_…` dan `show onu running config gpon-onu_…` memuat config utuh.

Yang belum diuji: ONU fisik dengan SN tersebut dicolok lalu PPPoE naik tanpa sentuhan (uji akhir dengan ONU
cadangan), dan C600 (capability `supports_onu_preregister` ditutup).

### 5.4 Reconfigure ONU Existing (delta)

[`ZteOnuReconfigureScriptBuilder::build()`](../app/Services/ZteOnuReconfigureScriptBuilder.php): baca running-config live (`ZteOnuRunningConfigService`), bandingkan dengan payload form, emit hanya baris yang berubah (name/tcont/gemport/service-port, tr069 lock/unlock, security-mgmt enable/disable, wan-ip per-index). `buildForCopy()` dipakai fitur **copy ONU ke port lain**; `buildForRegistration()` dipakai register mode Lanjutan. Semua jalur tulis builder ini digerbang `supports_onu_config_write`, yang **mati di C600** (builder masih gaya C300 tcont/gemport/service-port, sedangkan C600 memakai model vport) — Configure C600 = baca-saja, dan Copy ONU, TR069 Massal, serta register Lanjutan ikut tersembunyi di C600. Bila tak ada perubahan → script kosong → "Tidak ada perubahan config untuk di-apply".

### 5.5 Reboot ONU (CLI)

[`ZteRemoteOnuService::reboot()`](../app/Services/ZteRemoteOnuService.php) → `pon-onu-mng gpon-onu_1/…:{onuId}` → `reboot`, auto-konfirmasi bila muncul prompt `yes/no|are you sure|confirm|…`. Route `smartolt.onu.reboot`.

### 5.6 Enable / Disable & Edit Nama-Deskripsi ONU (SNMP)

Toggle & edit info ZTE lewat **SNMP SET** (lebih cepat dari CLI) di [`ZteRemoteOnuService`](../app/Services/ZteRemoteOnuService.php):

```
# enable/disable  (admin-state OID)
SET .1012.3.28.1.1.17.{ifIndex}.{onuId}  i  1|2      # C300/C320
# nama / deskripsi
SET .1012.3.28.1.1.2/.3.{ifIndex}.{onuId}  s  "…"    # C300/C320
```

> **C600: kedua write ini TERTUTUP.** OID C600 yang dulu tertulis di sini (`.1082.500.10.2.8.1.1` untuk
> admin-state, `.1082.500.10.2.3.1.2` untuk nama) **tidak ada di perangkat asli** — SET ke sana berarti
> menulis ke OID sembarang di OLT. `supports_onu_toggle` & `supports_onu_info_write` = `false` untuk C600,
> dan `ZteRemoteOnuService` melempar `RuntimeException` bila tetap dipanggil. Jangan dibuka dengan OID
> tebakan; lihat [`SMARTOLT_ZTE_C600_GUIDE.md` §5](SMARTOLT_ZTE_C600_GUIDE.md).
>
> Sejak Juli 2026 OID **baca** C600 yang benar sudah terpetakan (nama `.1082.500.10.2.3.3.1.2`, admin-state
> `.1082.500.10.2.3.8.1.1`, §4.3), tetapi SNMP SET ke kolom itu **belum pernah diuji** — konstanta tulis C600 di
> `ZteRemoteOnuService` sengaja tetap `null`, capability tetap `false`.

Route: `smartolt.onu.state` (setState), `smartolt.onu.info` (updateOnuInfo). Delete ONU (CLI `conf t` → `interface {gpon-olt}` → `no onu {id}` → `exit`, gated `supports_onu_delete`) via route `smartolt.onu.delete`; hapus banyak ONU sekaligus dalam **satu sesi CLI** via `smartolt.port-onus.delete` (`ZteRemoteOnuService::deleteMany`, kegagalan dipetakan per ONU dari error CLI).

### 5.6a Bind ONU / Ganti ONU (`registration-method sn`) — C300/C320

Padanan fitur "bind ONU" NetNumen: ONU pelanggan rusak diganti unit baru **di port yang sama** tanpa
register ulang. Hanya SN slot ONU lama yang diganti; type, T-CONT, GEM port, service-port, dan
`pon-onu-mng` tetap di OLT dan dikirim ulang lewat OMCI begitu ONU baru terdaftar.

```
conf t
interface gpon-onu_1/{slot}/{port}:{onuId}
registration-method sn {SN-baru}
exit
write            # opsional, dari checkbox modal (ZteCliProvisioningExecutor::saveConfig, sesi terpisah)
```

- Sumber sintaks: catatan komunitas C300/C320 (repo `denniseptian/ZTE-C300`, tembolok.id) —
  **terverifikasi live 29 Sep 2026**: ONU pelanggan berhasil diganti lewat tombol Bind NMS di OLT
  produksi. Kalau suatu firmware menolak, executor memunculkan `%Error …` sebagai flash error dan cache
  tak diubah.
- **C600 ditutup** (`supports_onu_replace = false`): interface-nya `gpon_onu-1/…`, dan belum ada bukti
  `registration-method` ada di sana. Buka hanya setelah dicek `?` di perangkat asli.
- Yang TIDAK ikut: pengaturan yang tersimpan di ONU lama sendiri (web ONU, WiFi yang diatur lewat ACS).
  Bila ONU dikelola ACS (TR-069), ONU baru terlihat sebagai perangkat baru di sana.
- Tipe ONU di OLT tidak berubah — paling aman bila ONU baru bermodel sama.

Alur NMS: tombol ikon **Bind** di halaman Unconfigured (global & per-OLT) → modal
[`BindOnuModal.vue`](../resources/js/Components/SmartOlt/BindOnuModal.vue) memuat kandidat dari
`smartolt.onu.replace-candidates` (SNMP live satu port, fallback cache; ONU mati di atas) → tinjau
perintah → `smartolt.onu.replace` ([`SmartOltController::replaceOnu`](../app/Http/Controllers/SmartOltController.php),
[`ZteRemoteOnuService::replaceSerial`](../app/Services/ZteRemoteOnuService.php)). Server menolak SN yang
tidak ada di cache unconfigured **port yang sama**, ONU target yang tak ada di cache port, dan SN non-alfanumerik
(injeksi baris CLI). Sukses: SN di cache port + kolom `serial_number` `onu_odp_links`/`onu_map_pins`
(berkunci posisi) diperbarui, SN dibuang dari cache unconfigured, audit `onu.replaced` / `onu.replace_failed`.

### 5.6b Matikan / Nyalakan Port PON (`shutdown` / `no shutdown`) — C300/C320

Tombol **"Matikan Port" / "Nyalakan Port"** di halaman Port Detail (`Pages/SmartOlt/PortDetail.vue`) →
`POST smartolt.port.admin-state` ([`SmartOltController::storePortAdminState`](../app/Http/Controllers/SmartOltController.php))
→ [`ZteCardUplinkService::setGponPortAdminState()`](../app/Services/ZteCardUplinkService.php):

```
configure terminal
interface gpon-olt_1/{slot}/{port}
shutdown            # matikan   |   no shutdown   # nyalakan
exit
end
```

- **Tanpa `write`** (keputusan desain): port yang dimatikan akan menyala lagi bila OLT reboot. Sesudahnya status port
  dibaca ulang (`refreshGponInterface`).
- Sumber sintaks: context-help `interface gpon-olt_…` di C300 & C320 asli memuat `shutdown`, running-config port memuat
  `no shutdown` (baca-saja, 30 Sep 2026); **uji live pertama** berhasil di port kosong (0 ONU) sebuah C300 produksi,
  30 Sep/1 Okt 2026 (matikan lalu nyalakan).
- Gerbang: capability `supports_port_admin_write` (= C300/C320; **C600 mati**, perintahnya belum dicek di C600 —
  service juga menolak nama interface selain `gpon-olt_N/N/N`) + `User::canSetPonPortAdminState()`: admin
  atau partner pemilik OLT; operator dan partner yang sekadar di-assign → 403.
  `throttle:olt-refresh`; konfirmasi `useConfirm` (danger saat mematikan, menyebut jumlah ONU yang terputus).
- Audit `port.disabled` / `port.enabled` / `port.disable_failed` / `port.enable_failed`.
- **Alarm `port_disabled`** (`AlarmEvent::TYPE_PORT_DISABLED`, major): dinaikkan langsung saat port dimatikan
  (`AlarmEvaluator::raisePortDisabled()`, ACTIVE tanpa debounce, **satu** notifikasi). Selama terbuka ia menahan
  `port_down` serta alarm ONU & ODP di port itu (apa pun saklar korelasi). Menyalakan port menutupnya dengan **satu**
  notifikasi pulih (`clearPortDisabled()`, sejak 1 Okt 2026). Port yang terbaca UP lewat tenggang 10 menit dianggap
  dinyalakan di luar NMS → penanda dilepas (juga dengan notifikasi pulih). Penanda dipertahankan saat OLT tak terjangkau.

> ⚠️ **Jangan uji perintah tulis lewat context-help berargumen.** `ZteCliProvisioningExecutor` mengirim **setiap baris
> diikuti Enter** (`$command."\n"`), jadi baris `shutdown ?` akan **menjalankan** `shutdown`. Yang aman hanya `?` polos
> (atau lewat terminal telnet interaktif, bukan executor).

### 5.6c Deskripsi Port PON (CLI) — C300/C320/C600

`smartolt.port.description` → `ZteCardUplinkService::setGponPortDescription()`, gated `supports_port_description_write`
(true di ketiga family): `configure terminal` → `interface {gpon-olt_1/s/p | gpon_olt-1/s/p}` → `description {teks}` (kosong
→ `no description`) → `exit` → `end` → `write`. Teks dibersihkan dari CR/LF/kontrol dan dipotong 64 karakter. Beda dari
C-Data/HiOSO yang labelnya disimpan di NMS (`supports_port_label`).

### 5.7 Simpan Konfigurasi OLT (`write`)

Aksi OLT-level (bukan per-ONU): persist running-config ke memori. Tombol **"Save Config"** di daftar OLT → [`ZteCliProvisioningExecutor::saveConfig`](../app/Services/ZteCliProvisioningExecutor.php), route `smartolt.config.save`, gated `supports_config_save` + `throttle:olt-refresh`.

```
> write
```

ZXA10 landing di `#` sehingga `write` langsung jalan. **`write` hanya valid di privileged EXEC `ZXAN#`** — dari mode config C600 menjawab `%Error 140303 Invalid input` (terbukti di registrasi C600 live pertama), jadi skrip yang menyertakan `write` (registrasi C600, deskripsi port) selalu `end` dulu; registrasi C300/C320 tidak menulis `write` sendiri. **C300 config besar bisa hening ~30 detik**; `saveConfig` membaca `readUntilIdle(quiet=75s, cap=120s)` — berhenti hanya saat prompt CLI kembali, bukan patokan output sunyi. Berbeda dari **backup config** (§13) yang menyalin `show running-config` terenkripsi ke DB.

#### Hostname perangkat C300/C320

Di **Ringkasan → System Info**, klik ikon edit di samping `sysName`, isi nama, lalu pilih **Terapkan sysName**. Aksi ini
tersedia untuk staf pusat dan mitra pemilik OLT. Perangkat memerlukan koneksi Telnet
dengan kredensial tersimpan dan akses baca SNMP. NMS memeriksa model melalui `sysDescr`, menjalankan
`hostname <nama>` di mode konfigurasi global, lalu membaca ulang `sysName` melalui SNMP.
Nama di inventori NMS dikelola lewat form identitas OLT.

Setelah terverifikasi, gunakan **Simpan Config** di daftar OLT untuk menyimpan konfigurasi
ke memori perangkat, atau gunakan auto-save yang sudah aktif untuk OLT itu. Rujukan sintaks
ada di bagian Hostname pada [ZTE C300/C320 Command Reference](https://www.scribd.com/doc/295723385/SJ-20130118100307-010-ZXA10-C300-C320-V1-2-5-Optical-Access-Convergence-Equipment-Command-Reference-pdf).

### 5.8 Profile Management

Katalog profil (ONU type, TCONT, VLAN, IP) di [`SmartOltProfileController`](../app/Http/Controllers/SmartOltProfileController.php) + [`ZteProfileCatalogService`](../app/Services/ZteProfileCatalogService.php); disimpan ke tabel **`smartolt_profiles`** (unique `snmp_olt_id + profile_type + name`, fallback global `snmp_olt_id = null`). Sinkron dari OLT jalankan 4 command `show …` lalu parse & upsert. Route: `smartolt.profiles.{index,store,sync,update,destroy}`, halaman `Pages/SmartOlt/Profiles.vue`.

### 5.9 Error Patterns

`ZteCliProvisioningExecutor::extractCliError()` menandai command gagal bila output mengandung (case-insensitive): `invalid input`, `unknown command`, `ambiguous command`, `incomplete command`, `command rejected`, `permission denied`, `authorization failed`, `not support`, `operation failed`, `failure:`, `error:`, `% bad`, `% invalid`. Baris yang berakhir prompt `(config-…)#` di-skip.

---

## 6. Parsing `show gpon onu detail-info`

[`ZteOnuDetailService`](../app/Services/ZteOnuDetailService.php) — `parse()`, `applyAttenuation()`, `applySessionHistory()`. Dual-pass: (1) split tiap `Key: Value` → `snake_case`, skip echo command & prompt; (2) bucket ke grup **identity / state / optical / last_event / all** dengan exact-key-match dulu lalu substring fallback (toleran beda spelling firmware). Suplemen `show pon power attenuation` mengisi Rx/Tx bila `detail-info` tak mencantumkannya (sering di C320 V2.x). Halaman: `Pages/SmartOlt/OnuDetail.vue` (route `smartolt.onu.detail`, gated `supports_cli_onu_detail`).

---

## 7. Parsing Running-Config (pre-fill Configure)

[`ZteOnuRunningConfigService`](../app/Services/ZteOnuRunningConfigService.php) — `parse()`, `normalizeLines()`. Jalankan `show running-config interface gpon-onu_1/…:{onuId}` (+ `show onu running config …` bila ada). `normalizeLines` merapikan line-wrap ZTE (repair token split khas firmware), lalu recognize `name`, `description`, `tcont`, `gemport` (bentuk pendek **dan** panjang `gemport 1 name 1 unicast tcont 1 dir both`), `service-port`, `service … type …`, `vlan port`, `wan-ip`, `wan N service …`, `tr069-mgmt`, `security-mgmt`. Field mask (`static_mask_length` ↔ `static_netmask`) saling konversi. Halaman: `Pages/SmartOlt/ConfigureOnu.vue` + komponen editor `Components/SmartOlt/OnuConfigEditor.vue` (route `smartolt.onu.configure`, gated `supports_cli_onu_configure`).

> **Gotcha line-wrap.** Running-config ZTE char-wrap bisa memotong nilai di tengah token; `normalizeLines` harus menggabungkan verbatim (tanpa spasi).

---

## 8. Data Model Lokal

### 8.1 `snmp_olts` (inventory OLT)

Model [`SnmpOlt`](../app/Models/SnmpOlt.php). Kolom sensitif (`snmp_read_community`, `snmp_write_community`, `cli_password`) pakai `encrypted` cast + `$hidden`; saat edit, field secret kosong **mempertahankan nilai lama** (`withoutEmptySecrets`). Kolom penting: `vendor`, `ip`, `snmp_port`, `snmp_version` (v1/v2c/v3), `cli_transport` (telnet/ssh), `cli_username`, `cli_port`, `polling_enabled`, `alarms_enabled`, `config_backup_enabled`, `owner_user_id`, `last_test_result` (JSON cache snapshot — system/ports/`port_onus`). Per-OLT live state di-cache di `last_test_result` (tidak ada tabel `onus`).

### 8.2 `smartolt_profiles`

`id`, `snmp_olt_id` (FK cascade, nullable = global), `profile_type` (`onu_type|tcont|vlan|ip`), `name`, `source` (default `manual`), `vlan`, `params` (JSON), `is_active`, `notes`, `last_synced_at`, timestamps; unique `(snmp_olt_id, profile_type, name)`.

### 8.3 `smartolt_onu_registrations`

Audit trail provisioning + reconfigure: `snmp_olt_id`, `serial_number`, `slot`, `port`, `onu_id`, `pon_port`, `oid_index`, `customer_name`, `onu_type`, `tcont_profile`, `vlan`, `vlan_profile`, `service_name`, `wan_mode` (enum pppoe/dhcp/static/bridge/tr069 — `tr069` = registrasi C600), `pppoe_username`, `pppoe_password` (⚠ text/plaintext — batasi akses), `ip_profile`, `static_ip`, `static_netmask`, `cli_script` (longtext), `status` (`generated|executed|failed|reconfigured|…`), `preregistered` (boolean, Pre-Register ONU §5.3a), `created_by`; + eksekusi (`execution_output`, `execution_error`, `executed_at`, `executed_by`); + TR069/Remote ONT (`tr069_enabled`, `acs_url/username/password`, `remote_ont_enabled/id/mode/protocol`).

### 8.4 Tabel pendukung

`onu_rx_samples` (history RX per-ONU, disampel `PollOltJob`, di-chart `RxTrendCard`/`PortDetail`/`OnuDetail`), `alarm_events` (+ `alarm_settings`), `polling_events`, `smartolt_card_statuses` / `smartolt_interface_statuses` (hardware cache), `copy_onu_tasks` (§13), `tr069_bulk_tasks` (§13), `olt_config_backups` (§13), `onu_map_pins` (peta ONU), `olt_user` (assignment partner + `alarms_enabled` pivot).

---

## 9. HTTP Routes & Controllers

Controller utama: [`SmartOltController`](../app/Http/Controllers/SmartOltController.php) + [`SmartOltProfileController`](../app/Http/Controllers/SmartOltProfileController.php) + [`OltConfigBackupController`](../app/Http/Controllers/OltConfigBackupController.php). Semua di `routes/web.php`, auth-protected; write digated `role:admin,operator,partner` + kepemilikan (`PartnerOltScope`).

### 9.1 Web Routes (Inertia)

| Method | URI | Route name |
|---|---|---|
| GET | `/smartolt` | `smartolt.index` |
| GET/POST | `/smartolt/create` · `/smartolt` | `smartolt.create` · `smartolt.store` |
| GET/PUT/DELETE | `/smartolt/{olt}/edit` · `/smartolt/{olt}` | `smartolt.edit/update/destroy` |
| POST | `/smartolt/{olt}/test` · `/smartolt/{olt}/refresh` | `smartolt.test` · `smartolt.refresh` |
| GET | `/smartolt/{olt}/detail` · `/gpon-ports` · `/port-detail` | `smartolt.detail` · `smartolt.gpon-ports` · `smartolt.port.detail` |
| POST | `/smartolt/{olt}/port-detail/{refresh,vlan,description,admin-state}` (+ GET `/traffic`) | `smartolt.port.{refresh,vlan,description,admin-state}` · `smartolt.port.traffic` |
| GET | `/smartolt/{olt}/ports/{slot}/{port}/onus` | `smartolt.port-onus` |
| POST | `…/ports/{slot}/{port}/onus/refresh` · `…/delete` · `…/copy` | `smartolt.port-onus.refresh` · `smartolt.port-onus.delete` · `smartolt.port-onus.copy` |
| GET/POST | `/smartolt/{olt}/unconfigured` (+ `/refresh`) · `/smartolt/unconfigured` | `smartolt.unconfigured` · `smartolt.unconfigured.refresh` · `smartolt.unconfigured-all` |
| GET/POST | `/smartolt/{olt}/register` (+ `/preview`, `/advanced…`, GET `/mgmt-pool` C600) | `smartolt.register*` · `smartolt.register.mgmt-pool` |
| GET/POST | `…/ports/{slot}/{port}/replace-candidates` · `…/onus/{onuId}/replace` | `smartolt.onu.replace-candidates` · `smartolt.onu.replace` (Bind ONU) |
| GET/POST/DELETE | `/smartolt/{olt}/registrations…` | `smartolt.registrations*` |
| GET…DELETE | `/smartolt/{olt}/profiles…` | `smartolt.profiles*` |
| POST | `…/onus/{onuId}/{reboot,delete,state,info}` | `smartolt.onu.{reboot,delete,state,info}` |
| GET | `…/onus/{onuId}/detail` · `/configure` | `smartolt.onu.detail` · `smartolt.onu.configure` |
| POST | `…/onus/{onuId}/configure/preview` · `/configure` · `/configure/item` · `/configure/unbind-profile` | `smartolt.onu.configure.{preview,apply,item,unbind-profile}` |
| POST | `/smartolt/{olt}/config/save` | `smartolt.config.save` |
| GET…GET | `/smartolt/{olt}/config-backups…` | `smartolt.config-backups.{index,store,toggle,content,download}` |
| POST | `…/tr069-bulk` · `…/copy-tasks/{task}` · `…/tr069-bulk/{task}` | `smartolt.tr069-bulk*` · `smartolt.copy-task.status` |
| POST | `/smartolt/{olt}/alarms/toggle` · `/telnet/token` | `smartolt.alarms.toggle` · `smartolt.telnet.token` |
| GET/POST | `/onu-monitoring` · `/onu-monitoring/{olt}/refresh` | `monitoring.onu` · `monitoring.onu.refresh` |

### 9.2 REST API v1 (mobile / programmatic)

`routes/api.php`, prefix `v1`, Sanctum bearer + `throttle:api`. Read: `api.summary`, `api.olts.index/show`, `api.olts.port-onus`, `api.olts.onu.show`, `api.olts.unconfigured`, `api.olts.register.options`, `api.onus.index`, `api.alarms.index`, `api.search`. Write (`role:admin,operator,partner` + `BlockDemoWrites`): `api.olts.register.preview` · `api.olts.register` (store), `api.olts.unconfigured.refresh`, `api.olts.port.refresh`, `api.olts.onu.reboot/name/delete`. Registrasi lewat API memakai `OnuRegistrationService::rules()` (mode dasar; C300/C320 tanpa field `description`, jadi selalu `{id}$$nama$$`). Controller di [`app/Http/Controllers/Api/V1/`](../app/Http/Controllers/Api/V1/). Docs: [API.md](API.md).

---

## 10. Flow Lengkap (User Journey)

```
/smartolt (Index.vue)  → daftar OLT (scoped assignment), badge vendor+capability, tombol per family
  → Detail.vue         → chassis + grid PON port (Up/Down + online/total ONU)
  → PortDetail.vue     → status/optik/VLAN port · edit deskripsi · Matikan/Nyalakan Port (C300/C320)
  → PortOnus.vue       → tabel ONU (SN, type, phase, admin, Rx, Tx, model, last-down, LAN)
       per-row: Edit Info · Reboot · Enable/Disable · Delete · Detail (CLI) · Configure (CLI)
       tools: Hapus massal · Copy ONU ke port · TR069 Massal · Refresh per-port · Add Map
       (C600: Edit Info, Enable/Disable, Copy, TR069 Massal tersembunyi; Configure baca-saja)
  → OnuDetail.vue / ConfigureOnu.vue
Unconfigured.vue       → discovery SN → Register · Bind (C300/C320, ganti ONU rusak)
RegisterOnu.vue        → provisioning Sederhana/Lanjutan (C300/C320) atau form C600 Model B (preview → store, opsional execute)
Registrations.vue      → riwayat audit (execute/hapus baris)
Profiles.vue           → katalog ONU type/TCONT/VLAN/IP (+ sync dari OLT)
ConfigBackups.vue      → riwayat backup, toggle harian, backup manual, diff versi
```

---

## 11. Capabilities Matrix (ZTE)

Dari [`SmartOltSupport::capabilities(DRIVER_ZTE, $olt)`](../app/Support/SmartOltSupport.php) — beberapa nilai bergantung `isC600()`:

```json
{
  "driver": "zte",
  "vendor_family": "ZTE GPON",            // C600 → "ZTE GPON (C600)"
  "pon_label": "GPON", "port_label": "GPON Port",
  "port_name_prefix": "gpon-olt_1",       // C600 → "gpon_olt-1"
  "onu_interface_pattern": "gpon-onu_1/%d/%d:%d",   // C600 → "gpon_onu-1/%d/%d:%d" (3-tier)
  "is_c600": false,
  "supports_snmp_rx": true, "supports_cli_rx": true,
  "supports_cli_onu_detail": true, "supports_cli_onu_configure": true,
  "supports_onu_config_write": true,      // C600 → false (builder delta gaya C300; C600 model vport)
  "supports_reboot": true, "reboot_mode": "cli",
  "supports_provisioning": true,          // C600 juga true (Model B / SmartOLT TR069)
  "supports_onu_delete": true,
  "supports_onu_replace": true,           // C600 → false (registration-method belum dicek di C600)
  "supports_separate_description": true,  // C600 → false
  "supports_onu_info_write": true, "description_mode": "snmp",   // C600 → false (OID tulis belum diuji)
  "supports_onu_toggle": true,            // C600 → false (OID tulis belum diuji)
  "supports_config_save": true,
  "supports_port_description_write": true,  // C600 juga true (CLI `description`)
  "supports_port_admin_write": true,      // C600 → false (shutdown belum dicek di C600)
  "rx_source_label": "Rx ONU (SNMP)"
}
```

ZTE adalah **satu-satunya driver dengan `supports_provisioning`, `supports_cli_onu_detail`, `supports_cli_onu_configure`** — itulah kenapa tombol Register/Configure/Detail-CLI hanya muncul untuk OLT ZTE (bandingkan dengan C-Data/HiOSO di companion guide). ZTE juga satu-satunya yang menulis deskripsi port ke perangkat; `supports_port_label` (label port sisi-NMS) sengaja **tidak** ada di ZTE.

---

## 12. Perbedaan C600 (ringkasan)

| Aspek | C300 / C320 | C600 |
|---|---|---|
| Deteksi | `isC600()` false | `isC600()` true (substring `c600` **atau** sysObjectID `3902.1082.1001.600`) |
| Interface | `gpon-olt_1/{s}/{p}` | `gpon_olt-1/{s}/{p}` (**3-tier**, beda eja saja) |
| ifIndex ONU | `0x10000000\|slot<<16\|port<<8` | `1<<28\|1<<24\|1<<16\|slot<<8\|port` |
| Subtree ONU | `.1012.3.28.*` / `.50.*` | `.1082.500.20.2.1.2.1.*` (SN `.3`, model `.8`) + tabel state/nama `.1082.500.10.2.3.{8,3}.1.*` |
| Phase enum | mulai 0 (`3=Working`) | `.10.2.3.8.1.4`: `2` LOS · `4` Working · `5` DyingGasp · `7` OffLine |
| Last-down cause | `.28.2.1.7` | tak ada tabel; diisi dari phase saat ONU offline |
| Rx ONU | `.1012.3.50.12.1.1.10`, multi-scale auto | `.1082.500.20.2.2.2.1.10` — skala & parsing sama dgn C300, sentinel `65535` |
| Nama / deskripsi ONU | `.28.1.1.2` / `.3` (baca + tulis SNMP) | `.10.2.3.3.1.2` / `.3` (**baca saja**) |
| Unconfigured | 4 OID kandidat | `.1082.500.2.2.11.2.1.2` (+ model `.8`, firmware `.10`) |
| Kartu | CLI `show card` | SNMP `zxAnCardTable` `.1082.10.1.2.4.1` ([ZTE_C600_Card_PON_Uplink_SNMP_Inventory.md](ZTE_C600_Card_PON_Uplink_SNMP_Inventory.md)); CPU/mem kartu CLI `show processor` |
| Uplink | `xgei_1/{slot}/{port}` | `xgei-1/{slot}/{port}` (3-tier, [`ZteCardUplinkService`](../app/Services/ZteCardUplinkService.php)) |
| Provisioning | ✅ `ZteProvisioningScriptBuilder` (PPPoE/DHCP/static/bridge) | ✅ `ZteC600ProvisioningScriptBuilder` — Model B / SmartOLT TR069 saja, `end` → `write`; WAN pppoe/dhcp/static/bridge **ditolak** |
| Configure / Copy / TR069 Massal / register Lanjutan | ✅ | ❌ (`supports_onu_config_write=false`; Configure baca-saja) |
| Reboot · Detail ONU CLI · Save Config · deskripsi port | ✅ | ✅ capability on (Detail ONU & `write` terbukti live; reboot & deskripsi port belum tercatat diuji di C600) |
| Enable/disable & rename ONU (SNMP SET) | ✅ | ❌ (OID tulis belum diuji) |
| Bind ONU (`registration-method sn`) | ✅ terverifikasi live 29 Sep 2026 | ❌ belum dicek |
| Matikan/nyalakan port PON | ✅ (§5.6b) | ❌ belum dicek |

Referensi vendor C600 (PDF di `docs/`, **tak terverifikasi — jangan dipakai sebagai sumber OID**, lihat C600 guide §7): *C600 SNMP OID Management Guide*, *SNMP ifIndex Structure and Calculation*, *SNMP OIDs for ONU Optical Power*, *ONU Admin Status SNMP Configuration*, *Line Card Identification and CLI Codes*, *C600 vs C300 CLI Command Migration Guide*, *SNMP Discovery Guide for C600 Unconfigured ONUs*.

---

## 13. Fitur Modul Khas Repo Ini

- **Copy ONU ke port** (batch) — baca running-config tiap ONU sumber (1 sesi telnet), rebuild registrasi penuh via `ZteOnuReconfigureScriptBuilder::buildForCopy()`, dijalankan queued [`CopyOnusToPortJob`](../app/Jobs/CopyOnusToPortJob.php) + tabel `copy_onu_tasks`, progress modal (route `smartolt.port-onus.copy`, status `smartolt.copy-task.status`).
- **TR069 Massal per-port** — aktifkan TR069/ACS di **semua ONU satu PON port** ([`ZteTr069BulkService`](../app/Services/ZteTr069BulkService.php), queued [`Tr069BulkConfigJob`](../app/Jobs/Tr069BulkConfigJob.php) + `tr069_bulk_tasks`), dua fase dry-run→execute, skip ONU yang TR069+ACS-nya sudah benar. Modal `Components/SmartOlt/Tr069BulkModal.vue`, gated `supports_onu_config_write` (mati di C600; Copy ONU juga).
- **Backup konfigurasi OLT** — [`Zte\OltConfigBackupService`](../app/Services/Zte/OltConfigBackupService.php) ambil `show running-config`, simpan ke `olt_config_backups` (`content` encrypted + `$hidden`, `sha256` dedup, `trigger` manual/scheduled). Terjadwal harian (`config_backup_enabled` → `BackupOltConfigsCommand` `olts:backup-config` di `routes/console.php`, `dailyAt 02:30` → `BackupOltConfigJob`); manual sinkron. Halaman `Pages/SmartOlt/ConfigBackups.vue` (diff via `resources/js/lib/linediff.js`). Scope v1 = ZTE.
- **Delete ONU** — `no onu {onuId}`, gated `supports_onu_delete`, route `smartolt.onu.delete`; hapus massal satu sesi CLI via `smartolt.port-onus.delete`.
- **Bind ONU** (§5.6a) dan **matikan/nyalakan port PON** (§5.6b) — C300/C320 saja.
- **Terminal telnet browser** — xterm.js via `TelnetProxyServer` + tiket (§2.2).
- **Peta ONU** — pin lintas OLT ([`OnuMapController`](../app/Http/Controllers/OnuMapController.php), `Pages/Map/Index.vue`), reboot/rename pin punya cabang per family.
- **Alarm** — [`AlarmEvaluator`](../app/Services/AlarmEvaluator.php) selalu evaluasi (debounce 2-poll, korelasi root-cause); pengiriman notif Telegram/FCM digated saklar per-OLT (`alarms_enabled`) & per-partner (pivot `olt_user.alarms_enabled`).

---

## 14. Quirk & Known Issues

| # | Quirk | Solusi di repo |
|---|---|---|
| 1 | Board status firmware lama vs C320 V2.x (`0` vs `1`) | terima keduanya sebagai "Online" |
| 2 | `ifDescr` GPON kadang kosong | fallback synthesize port dari tabel ONU |
| 3 | Rx scale beda per firmware | auto-detect by magnitude (`convertOnuRxPowerToDbm`) |
| 4 | Pager `--More--` memotong `show` | executor auto-continue + `terminal length 0` |
| 5 | Running-config char-wrap potong token | `normalizeLines` gabung verbatim (tanpa spasi) |
| 6 | if-index tabel ONU C320 tabrakan slot+1 | fix `buildPortMap`/`decodeIfIndex` + walk per-port |
| 7 | `write` C300 config besar hening ~30 s | `readUntilIdle(quiet=75s, cap=120s)` — berhenti saat prompt kembali |
| 8 | Reboot kadang minta konfirmasi | scan output → auto-`y` |
| 9 | `Test SNMP` menimpa `last_test_result` → ONU jadi 0 | **wajib `array_merge`** ke `last_test_result` |
| 10 | Akun CLI privilege rendah mendarat di `ZXAN>` → `terminal length 0` ditolak `%Error 20200` | `login()` kirim `enable` bila prompt `>`; `enable` & `terminal length 0` best-effort (tak menggagalkan sesi) |
| 11 | C600: `write` dari mode config → `%Error 140303 Invalid input` | skrip `end` dulu, baru `write` (§5.7) |
| 12 | Executor mengirim tiap baris + Enter → context-help berargumen (`shutdown ?`) ikut **dieksekusi** | verifikasi sintaks hanya dengan `?` polos / terminal interaktif (§5.6b) |

---

## 15. Sample Data Live

OLT live untuk regression: sebuah C320 (ZXAN V2.x) dan satu OLT ZTE lain. ONU sample `gpon-onu_1/2/2:1`: SN `ZTEG…`, Type `F660`, phase `3 (Working)`, admin `1 (Active)`, Rx raw `5635 → -18.73 dBm` (cocok CLI `-18.762`).

---

## 16. Verifikasi Lab Sebelum Production

```bash
snmpget  -v2c -c public HOST 1.3.6.1.2.1.1.2.0    # expect iso.3.6.1.4.1.3902
snmpget  -v2c -c public HOST 1.3.6.1.2.1.1.1.0    # expect ZXA10 C300/C320/C600
snmpwalk -v2c -c public HOST 1.3.6.1.4.1.3902.1012.3.28.1.1.1     # ONU table (C300/C320)
snmpbulkwalk -v2c -c public HOST 1.3.6.1.4.1.3902.1082.500.20.2.1.2.1.8 # ONU table/model (C600; OID lama .10.2.3.1.1 tidak ada)
snmpwalk -v2c -c public HOST 1.3.6.1.2.1.2.2.1.2 | grep -i gpon   # ifDescr port
# CLI: telnet HOST → (langsung #) → show gpon onu state gpon-olt_1/… → show pon power onu-rx …
```

Di dashboard: **Tambah OLT → Test SNMP** (menyimpan `driver` + `sys_descr` ke `last_test_result`, memicu deteksi C600), lalu **Refresh** untuk isi `port_onus`.

---

### 16.1 onu-profile C300 dan `%Code 64007`

Sebagian ONU C300 didaftarkan dengan onu-profile (mis. dari NetNumen): di `interface gpon-olt_1/S/P`
ada baris `onu {id} profile VLAN2100`, dan running-config ONU-nya memuat blok
`==Configured by profile: VLAN2100==` … `==End==` (di interface: tcont/gemport; di pon-onu-mng:
`service …`). Selama profile terpasang, menambah/mengubah/menghapus baris di dalam blok itu
ditolak `%Code 64007-GPONRM : Operation is forbidden for conflicting with some applied onu-profile`
— termasuk `no service X` (terbukti live 25 Sep 2026 di OLT C300 produksi). `service-port`,
`wan-ip`, dan baris lain di luar blok tetap bisa diubah.

Pelepasan: di `interface gpon-olt_1/S/P` jalankan `no onu {id} profile` (`<cr>`; opsi lain `line` /
`remote`) — terverifikasi dari context-help live 25 Sep 2026. ⚠️ `no onu {id}` TANPA `profile`
menghapus registrasi ONU. Setelah profile dilepas, tcont/gemport/service dari profile ikut hilang
dan harus ditulis ulang manual
(contoh sukses di OLT live: `tcont 1 name 1 profile SERVER` … `service PPPOE gemport 1 cos 0
vlan 2101`). NMS: parser `ZteOnuRunningConfigService` mengisi `onu_profile` + `profile_lines`;
`ZteOnuReconfigureScriptBuilder::profileConflicts()` memblokir baris yang pasti ditolak;
`SmartOltController::configureOnuUnbindProfile()` melepas profile + menulis ulang + memulihkan selisih.

## 17. File Driver di Repo (referensi cepat)

| File | Peran |
|---|---|
| [`app/Services/Snmp/OltSnmpClient.php`](../app/Services/Snmp/OltSnmpClient.php) | SNMP read + helper ifIndex/decode (C300/C320 **& C600**) |
| [`app/Services/Snmp/GoSnmpPoller.php`](../app/Services/Snmp/GoSnmpPoller.php) | shell-out ke `bin/kv-snmp-poller` (polling terjadwal) |
| [`cmd/kv-snmp-poller/main.go`](../cmd/kv-snmp-poller/main.go) | engine SNMP Go |
| [`app/Services/ZteCliProvisioningExecutor.php`](../app/Services/ZteCliProvisioningExecutor.php) | sesi telnet, pager, `saveConfig`, error patterns |
| [`app/Services/ZteProvisioningScriptBuilder.php`](../app/Services/ZteProvisioningScriptBuilder.php) | builder script provisioning C300/C320 |
| [`app/Services/ZteC600ProvisioningScriptBuilder.php`](../app/Services/ZteC600ProvisioningScriptBuilder.php) | builder provisioning C600 (Model B / SmartOLT TR069) |
| [`app/Services/ZteOnuReconfigureScriptBuilder.php`](../app/Services/ZteOnuReconfigureScriptBuilder.php) | delta reconfigure + `buildForCopy` |
| [`app/Services/ZteRemoteOnuService.php`](../app/Services/ZteRemoteOnuService.php) | reboot, delete/deleteMany, Bind `replaceSerial` (CLI) + enable/disable & nama/deskripsi (SNMP) |
| [`app/Services/ZteOnuDetailService.php`](../app/Services/ZteOnuDetailService.php) | parse `detail-info` |
| [`app/Services/ZteOnuRunningConfigService.php`](../app/Services/ZteOnuRunningConfigService.php) | parse running-config (pre-fill Configure) |
| [`app/Services/ZteOnuRxPowerService.php`](../app/Services/ZteOnuRxPowerService.php) | Rx per-port via CLI |
| [`app/Services/ZteProfileCatalogService.php`](../app/Services/ZteProfileCatalogService.php) | sync/parse profil |
| [`app/Services/ZteTr069BulkService.php`](../app/Services/ZteTr069BulkService.php) | TR069 massal per-port |
| [`app/Services/ZteCardUplinkService.php`](../app/Services/ZteCardUplinkService.php) | kartu + uplink (3-tier di kedua family, beda eja), deskripsi port, `setGponPortAdminState` (shutdown) |
| [`app/Services/Zte/OnuRegistrationService.php`](../app/Services/Zte/OnuRegistrationService.php) · [`OltConfigBackupService.php`](../app/Services/Zte/OltConfigBackupService.php) · [`OnuRegistrationFormDefaults.php`](../app/Services/Zte/OnuRegistrationFormDefaults.php) | registrasi, backup, default form |
| [`app/Services/Zte/C600MgmtPoolService.php`](../app/Services/Zte/C600MgmtPoolService.php) · [`UnconfiguredOnuDiscovery.php`](../app/Services/Zte/UnconfiguredOnuDiscovery.php) | alokasi mgmt-IP & preset TR069 C600 · Refresh Discovery unconfigured |
| [`app/Support/SmartOltSupport.php`](../app/Support/SmartOltSupport.php) | deteksi family + `isC600()` + capability matrix + helper interface |
| [`app/Http/Controllers/SmartOltController.php`](../app/Http/Controllers/SmartOltController.php) · [`SmartOltProfileController.php`](../app/Http/Controllers/SmartOltProfileController.php) · [`OltConfigBackupController.php`](../app/Http/Controllers/OltConfigBackupController.php) | HTTP handler |
| `resources/js/Pages/SmartOlt/*.vue` | UI Inertia (Index/Detail/PortOnus/OnuDetail/ConfigureOnu/RegisterOnu/Registrations/Profiles/Unconfigured/ConfigBackups/OnuMonitor/PortDetail/GponPorts) |
| `resources/js/Components/SmartOlt/*` | OltChassis · OnuConfigEditor · RxTrendCard · Tr069BulkModal · BindOnuModal |

---

## 18. Security & Guard

1. **Encrypt at-rest**: SNMP communities + CLI password (`encrypted` cast + `$hidden`); `.env` `640 root:www-data`.
2. **Confirm ONU ID** di apply Configure (`confirm_onu_id` harus match URL).
3. **Re-read live config** sebelum build delta (jangan trust snapshot client).
4. **Role + kepemilikan**: write digated `role:admin,operator,partner` + `PartnerOltScope` (partner hanya OLT miliknya).
5. **Tiket terminal short-lived** (encrypted, URL-safe).
6. **Audit**: registrasi/reconfigure → `smartolt_onu_registrations`; aksi write → `AuditLogger`.
7. **PPPoE password plaintext** di `smartolt_onu_registrations.pppoe_password` — batasi akses.

---

## 18a. Kartu EPON ZTE C300/C320 (ETGO/ETGH/ETTO) — SNMP, CLI BACA, GANTI NAMA, REBOOT & HAPUS TERVERIFIKASI

> ✅ **Okt 2026 — jalur SNMP terverifikasi** di C300 V2.1.0 berkartu ETGO milik seorang penguji (2 kartu ETGO, ±130 ONU).
> Kartu, port, daftar ONU, MAC, model, dan status kini dibaca lewat SNMP (`App\Services\Zte\Epon\ZteEponSnmpReader`,
> tabel OID di bawah).
>
> ✅ **Perintah CLI BACA terverifikasi** di OLT yang sama (tabel «CLI terverifikasi» di bawah), dan **ganti nama, reboot, &
> hapus ONU sudah diuji — berhasil.** **Registrasi belum pernah dijalankan.**
>
> ⚠️ Awalnya **dibangun Okt 2026 TANPA OLT ETG untuk diuji** — OLT ZTE yang dimiliki pengembang hanya berkartu GTGO/GTGH.
> Seluruh sintaks di bawah berasal dari sumber pihak lain dan **belum pernah dijalankan ke OLT ETG asli** —
> pengecualian sadar atas aturan "OID/CLI hanya dari perangkat asli".
> Fitur di belakang saklar **`ZTE_EPON_ENABLED`** (`config('services.zte_epon.enabled')`, bawaan **false**).
>
> **Dicari penguji** untuk yang belum terbukti: kartu **ETGH 16-port** dan **ETTO** (indeks ONU SNMP baru terbukti untuk
> kartu 8-port — kartu > 8 port otomatis memakai jalur CLI), **C320**, firmware selain V2.1, serta **registrasi
> ONU**. Nyalakan saklarnya, ikuti langkah verifikasi di akhir bagian ini, lalu laporkan hasilnya lewat GitHub Issues —
> sertakan keluaran CLI yang diminta (samarkan MAC/nama pelanggan), sysDescr dari halaman Detail OLT, dan bagian mana yang
> jalan atau gagal.

**Sumber** (fixture-nya di `tests/Unit/ZteEponCliParserTest.php`):

| Sumber | Isi yang dipakai |
|---|---|
| Forum operator C300 V1.2.5P3, kartu ETGO (local.com.ua topik 88003, 2016) | keluaran asli `show epon onu state`, running-config `interface epon-olt_…`/`epon-onu_…`/`pon-onu-mng epon-onu_…` |
| Manual awal C300 EPON (V1.2.3P3, renrendoc 87264815) | `show card` (ETGO/ETGOD 8 port), blok `show onu unauthentication`, `onu N type T mac M`, `sla-profile`, `switchport vlan V tag`, `vlan port eth_0/1 mode tag vlan V priority 0`, `show onu-type epon` |
| Repo MIT s4lfanet/nms-ztec320 (catatan lapangan C320 V2.1) | MAC wajib bertitik (`%Error 20202` bila tidak), `ALL-EPON`, `property description $$nama$$desk`, `sla-profile X vport 1`, `service-port 1 vport 1 user-vlan V vlan V` |

**OID SNMP EPON (dibaca dari C300 V2.1.0 berkartu ETGO, Okt 2026)** — `ZteEponSnmpReader`:

| Data | OID | Catatan |
|---|---|---|
| Kartu | `1015.2.1.1.3.1.4` (nama) / `.5` (kode status) | indeks `rack.shelf.slot`; ETGO slot 8 = 1, slot 17 (tanpa ONU) = 4 — arti kode belum dipetakan |
| Port EPON | IF-MIB `ifName` `1.3.6.1.2.1.31.1.1.1.1` + `ifOperStatus` `…2.2.1.8` | nama **`epon_1/{slot}/{port}`** (bukan `epon-olt_…`), ifIndex `0x1101SSPP`; port ber-ONU up, sisanya down |
| ONU: model / MAC | `1015.1010.1.1.1.1.1.3` / `.4` | `.3` mis. `F663`, `.4` 6 byte mentah; `.2` vendor, `.6` sw, `.7` equipment-id (tak dipakai) |
| ONU: status | `1015.1010.1.2.1.1.1` | **1 = online, 2 = offline** — dibuktikan trafik: dua sampel `1015.1010.1.9.1.3.1.2` → 117/117 berstatus 1 naik, 15/15 berstatus 2 diam |
| Indeks ONU | `0x3<<28 \| slot<<19 \| (port-1)<<16 \| onuId<<8` | dicek silang dgn indeks gaya GPON `{ifIndex port}.{onu}` di `1015.1010.11.2.1.2`: 132/132 posisi cocok. Hanya 3 bit port → **kartu > 8 port (ETGH) belum terbukti**: pembaca menyerah, jalur CLI dipakai |

Yang **tidak** ada di SNMP: RX ONU (tabel RX GPON `.1012.3.50.12.1.1.10` tak memuat ONU EPON; `1015.1010.11.2.1.2` =
RX **sisi OLT**/upstream — median −3,5 dB dari RX ONU di ONU GPON yang sama — dan untuk EPON hanya terisi di 1 dari 4
port; kolom kandidat optik `1015.1010.1.1.1.23.1.1` menjawab genError) dan nama/deskripsi ONU → keduanya tetap lewat
CLI. Walk penuh `1015.1010` berhenti genError setelah kolom `.1.1.1.18` — baca per kolom.

**CLI terverifikasi (C300 V2.1.0, ETGO/ETGOB, Okt 2026 — baca saja):**

| Perintah | Hasil |
|---|---|
| `show card` | `1 1 8 ETGO ETGOB 8 V1.0.0 V2.1.0 INSERVICE`; kartu kosong `1 1 17 ETGO  8  OFFLINE` (RealType kosong) — cocok dgn SNMP (kode status 4 = OFFLINE) |
| `show epon onu state` | kolom `OnuIndex OnlineStatus OamStatus RegMac`; status **`Online` / `Offline` / `Power Off` (dua kata!)** — dulu parser membuang `Power Off` (121 dari 132 terbaca), diperbaiki. 132/132 posisi & status cocok dgn SNMP |
| `show running-config interface epon-olt_1/8/4` | `onu N type EPON mac xxxx.xxxx.xxxx ip-cfg static` — onu-type di OLT ini **`EPON`** (bukan `ALL-EPON`); port juga memuat `description …`, `p2p mode group`, `linktrap disable`. MAC 21/21 cocok dgn SNMP |
| `show pon power onu-rx epon-olt_1/8/4` | `epon-onu_1/8/4:1    -18.153(dbm)` / `N/A` — 20 nilai, semuanya di ONU online (dulu «paling meragukan») |
| `show running-config interface epon-onu_1/8/4:1` | `property description $$nama$$`, `sla-profile default vport 1`, `encrypt direction downstream enable vport 1`, **`service-port 1 vport 1 user-vlan 1120 transparent`** (tanpa `vlan V`, kini terbaca) |
| `show onu unauthentication epon-olt_1/8/p` | diterima; tanpa ONU baru menjawab **`%Code 70529: No related information to show.`** → hasil kosong, bukan galat |

Catatan: bila OLT punya konfigurasi yang belum disimpan, saat logout ia bertanya «The configuration is changed, confirm
to logout without saving?» — executor menjawab `no` dan NMS tidak pernah menjalankan `write`.

### Alur & berkas

| Bagian | Perilaku |
|---|---|
| Penanda port | `App\Support\ZteEpon` — `isEponPort()` = saklar menyala + ZTE non-C600 + port ber-`pon_type=epon` di `ports[]`. Bercabang **per port** (satu chassis bisa GTG + ETG). |
| Poll (`PollOltJob`) | **Jalur SNMP (utama):** kartu dari `1015.2.1.1.3.1.4` (tanpa ETG → selesai, tanpa telnet; dicek ulang paling sering 6 jam), port + status port dari IF-MIB, ONU + MAC + model + status dari tabel `1015.1010`; CLI hanya `show pon power onu-rx` untuk port ber-ONU bila RX jatuh tempo **dan** CLI terisi (OLT tanpa CLI: RX tak dicoba, bukan galat). Tabel status kosong padahal poll lalu ada ONU → data lama dibawa. `type_name` = model asli (kolom «Type»), `onu_type` = onu-type running-config (saran form registrasi). **Jalur CLI (cadangan** bila SNMP tak bisa memetakan EPON, mis. kartu > 8 port): satu sesi telnet `show card` → kartu `ET[GT]*`, `show epon onu state`, `show running-config interface epon-olt_…` per port yang sudah dikenal (MAC & tipe tetap ONU offline — kunci alarm memakai serial/MAC), dan `show pon power onu-rx epon-olt_…` bila RX jatuh tempo. Port EPON ditulis ke `ports[]` (`pon_type=epon`, `oper_status` `up` bila ada ONU online, selain itu `unknown` — **bukan** `down`, supaya tak ada alarm port palsu) dan ONU ke `port_onus` berbentuk GPON (`serial_number` = MAC `AA:BB:…`). Gagal baca → data EPON lama dibawa (`ZteEpon::carryPorts`), `epon.ok=false`. OLT tanpa kartu ETG dicek ulang paling sering 6 jam. Saklar mati → `ZteEpon::strip()` membuang semua jejak EPON. |
| Refresh port | `ZteEponInventoryService::refreshPort()` — jalur SNMP: status/MAC/model dari SNMP, lalu (bila CLI ada) sesi 1 running-config port + RX, sesi 2 per ONU; gagal CLI tak membatalkan hasil SNMP (nama dibawa selama MAC sama). Jalur CLI: sesi 1 status/MAC/tipe/RX, sesi 2 `show running-config interface epon-onu_…` per ONU (nama, deskripsi, SLA, VLAN). Nama hanya diperbarui di sini; poll membawanya selama MAC sama. |
| Unconfigured | `show onu unauthentication epon-olt_1/s/p` per port EPON, ditempel ke daftar GPON (`UnconfiguredOnuDiscovery`). |
| Registrasi | form sendiri `SmartOlt/RegisterEponOnu` (dibuka lewat `smartolt.register?slot&port` yang sama), rute `smartolt.register-epon.{preview,store}`, builder `ZteEponProvisioningScriptBuilder`. Model bridge: otorisasi MAC + SLA + VLAN; gaya VLAN `service-port` (V2.x) atau `switchport … tag` (V1.x, default bila sys_descr memuat `V1.`); opsional `pon-onu-mng … vlan port eth_0/N`. Audit di `smartolt_onu_registrations` (`wan_mode=bridge`, MAC di `serial_number`). |
| Aksi ONU | reboot `pon-onu-mng epon-onu_… / reboot` (✅ diuji Okt 2026), ganti nama `interface epon-onu_… / property description $$nama$$desk` (nilai yang tak diubah diisi dari cache; ✅ diuji Okt 2026), hapus `interface epon-olt_… / no onu N` (✅ diuji Okt 2026) — web, API v1, dan peta. |
| Ditutup di port EPON | enable/disable (sumber bertentangan: `shutdown` vs `admin enable`), detail ONU, configure/salin ONU, TR069 massal, Bind, Pre-Register, shutdown & deskripsi port, registrasi lewat API — `ZteEpon::portCapabilities()` + `assertPortCapability()` di controller, plus pengaman di `OnuRegistrationService::prepare()` dan `PonPortAdminStateService::set()`. |

### Menyalakan & memverifikasi di OLT ETG

1. `.env`: `ZTE_EPON_ENABLED=true` → `php artisan config:cache` → `php artisan queue:restart`
   (Docker: ubah `.env` lalu `docker compose up -d` agar kontainer membaca ulang env).
2. Tunggu satu poll; cek `last_test_result.epon` (`ok`, `cards`, `source` = `snmp`, atau tanpa `source` = jalur CLI) dan
   halaman GPON Port & ONU (port `epon-olt_1/s/p`).
3. Bandingkan dengan CLI manual: `show card`, `show epon onu state`, `show running-config interface epon-olt_1/s/p`,
   `show pon power onu-rx epon-olt_1/s/p` (perintah RX ini **paling meragukan** — bila ditolak, RX EPON tampil "-").
4. Uji registrasi dengan **Simpan skrip saja** dulu, jalankan manual di terminal, lalu baru tombol eksekusi.
5. Laporkan hasilnya (GitHub Issues) — keluaran CLI asli dipakai untuk memperbaiki parser/fixture dan menandai
   baris tabel di atas yang sudah terverifikasi. Untuk mematikan lagi: `ZTE_EPON_ENABLED=false` + langkah 1.

---

## 19. Referensi

- [handbook/07-modul-fitur.md](handbook/07-modul-fitur.md) · [handbook/08-snmp-polling.md](handbook/08-snmp-polling.md) · [handbook/09-cli-telnet.md](handbook/09-cli-telnet.md) · [handbook/05-database-model.md](handbook/05-database-model.md) · [handbook/06-routing.md](handbook/06-routing.md)
- [API.md](API.md) — REST API v1
- [SMARTOLT_CDATA_GUIDE.md](SMARTOLT_CDATA_GUIDE.md) · [SMARTOLT_HIOSO_GUIDE.md](SMARTOLT_HIOSO_GUIDE.md)
- Vendor: ZTE ZXA10 C300/C320/C600 manual + MIB (restricted); enterprise OID `1.3.6.1.4.1.3902`; PDF C600 di `docs/`
- Standar: RFC 4133 Entity-MIB · RFC 2863 IF-MIB · RFC 854 Telnet · ITU-T G.984/G.988
