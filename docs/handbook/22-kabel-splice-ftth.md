# 22 — Kabel FTTH, Core & Titik Temu (Splice)

Bab ini menjelaskan lapisan **fisik** jaringan FTTH yang melengkapi peta: kabel beserta rutenya,
pemakaian core, dan sambungan di closure. Bab [16](16-peta-onu.md) menjelaskan titik (pin ONU, ODP,
OTB/ODC) dan tautan topologi antar perangkat; bab ini menjelaskan **jalur dan seratnya**.

Untuk cara pakai dari sisi pengguna (langkah demi langkah), lihat panduan pengguna bab
*Mapping FTTH: Kabel, Core, dan Titik Temu* (`docs/panduan/sumber/{id,en}/07b-*`).

## Tiga lapis data

| Lapis | Tabel | Isi | Kode |
|:--|:--|:--|:--|
| Perangkat | `ftth_nodes` (+`ftth_ports`) | OTB/ODC/ODP: titik fisik | `FtthNode`, `FtthNodeService` |
| Tautan logis | `ftth_links` | port → node, sumber PON OLT, relasi induk/anak | `FtthLink`, `FtthTopologyService` |
| **Kabel fisik** | `ftth_cables` | rute (GeoJSON LineString), core, panjang | `FtthCable`, `FtthCableService` |
| **Titik temu** | `ftth_splices` | dua ujung fiber bertemu (core↔core / core↔port) | `FtthSplice`, `FtthSpliceService` |

Urutan pemakaian di lapangan: perangkat → kabel → penandaan core → titik temu → telusur. Data boleh
tidak lengkap; setiap fitur melaporkan bagian yang belum tercatat, bukan gagal.

## `ftth_cables`

Migrasi `2026_11_25_100000_create_ftth_cables_table` (+ `2026_11_25_110000` untuk `core_marks`).

- **`geometry`** = GeoJSON `LineString` `[[lng, lat], …]`. Urutan **bujur dulu** (GeoJSON), berbeda
  dari `latitude, longitude` milik node — `FtthCableService::normalizeGeometry()` menerima
  `{lat,lng}` (Leaflet) maupun `[lng,lat]` (KML/GeoJSON) dan menolak lat>85 / lng>180 supaya
  lat-lng tertukar tidak menghasilkan kabel di kutub.
- **`length_m`** dihitung haversine antar simpul × `(1 + slack_percent/100)`, disimpan agar peta dan
  ekspor tak menghitung ulang. Dihitung ulang setiap rute/slack berubah.
- **`core_marks`** (json) = penanda per core: `{"3": {"status": "used", "label": "…", "onu": {…}}}`.
  JSON dipilih karena hanya penanda ringan yang selalu dibaca bersama kabelnya.
- Cakupan data mengikuti pola node: `snmp_olt_id` (nullable), `owner_user_id`, `is_demo`.
  `PartnerOltScope` memperlakukan `FtthCable`/`FtthSplice` seperti `FtthNode` (boleh tanpa OLT).

## `ftth_splices`

Migrasi `2026_11_25_120000` (+ `2026_11_25_130000` untuk `point_kind` & `photo_path`).

- Dua sisi: `a_*` dan `b_*`. Tiap sisi **core kabel** (`*_cable_id` + `*_core_no`) **atau** **port
  perangkat** (`*_node_id` + `*_node_port_no`).
- `kind` = `splice|connector|splitter|patch`; `point_kind` = `closure|handhole|rack|splitter_box|pole|other`;
  `loss_db` (redaman hasil ukur), `closure_name`, `notes`, `record_id` (tautan catatan FTTH).
- `photo_path` = satu foto dokumentasi di disk **privat** (`storage/app/private/splice-photos/…`),
  disajikan rute ber-auth `map.splices.photo` (`FtthSplicePhotoService`, WebP via `cwebp`).

### Aturan yang ditegakkan `FtthSpliceService`

1. Tiap sisi tepat satu bentuk (core **atau** port) — `splice_end_ambiguous` / `splice_end_missing`.
2. Minimal satu sisi berupa core kabel — hubungan antar dua perangkat milik `ftth_links`
   (`splice_needs_cable`).
3. Kedua sisi tidak boleh ujung yang sama (`splice_same_end`); pasangan ujung dobel ditolak
   (`splice_duplicate`, dibandingkan tanpa urutan A/B).
4. Satu core maksimal **dua** sambungan (`MAX_SPLICES_PER_CORE`, `splice_core_full`) — serat hanya
   punya dua ujung fisik.
5. Core ≤ kapasitas kabel, port ≤ kapasitas perangkat.
6. Koordinat diturunkan bila tak dikirim: port perangkat → koordinat perangkat; kabel↔kabel → titik
   tengah pasangan simpul **terdekat** kedua rute.
7. `create_record` membuat `FtthRecord` kategori `sambungan` di titik itu lalu menautkannya; foto
   pekerjaan (`record_photo`, multipart) disimpan `FtthRecordPhotoService`.

Core yang **sudah** tersambung lewat splice tidak bisa diubah dari penanda manual
(`markCore()` menolak `core_connected`, 409) — sambungan nyata hanya dilepas dari sisi splice.

## Penandaan core

`FtthCableService::cores()` menggabungkan tiga sumber per nomor core:

| Sumber | `source` | Menang atas |
|:--|:--|:--|
| Tautan topologi (`ftth_links.cable_id` + `core_no`) | `link` | semua |
| Titik temu (`ftth_splices`) | `splice` | penanda manual |
| Penanda manual (`core_marks[n]`) | `manual` | — |

`markCore()` menerima `status` (`used|reserved|free`), `label`, dan `onu` (+`touchOnu`). Menautkan
pelanggan menaikkan status `reserved` → `used`; tanpa `onu`/`clear_onu`, menyimpan status/keterangan
**tidak** menghapus tautan. OLT pelanggan divalidasi lewat model (kena `PartnerOltScope`).

`customerOptions()` menyusun kandidat pelanggan dari `onu_odp_links` di **ODP ujung kabel** (tabel
berindeks, bukan snapshot OLT) ditambah `onu_map_pins` yang cocok kata kunci — murah dan tidak
menyentuh SNMP.

## Telusur jalur

`FtthPathTraceService::trace($cable, $core)` — dipakai `GET map.cables.trace` dan modal
`CableTraceModal`:

- **Hulu** mengikuti `cable.from_node` → `ftth_links` induk → PON OLT.
- **Hilir** mengikuti titik temu core→core lalu `ftth_links` anak sampai perangkat ujung.
- Dibatasi `MAX_HOPS` (24) dan `visited` per core/perangkat → data melingkar tidak menggantung.
- Percabangan dihitung (`branches`), hanya satu cabang diikuti agar rantai tetap terbaca.
- ONU di ODP ujung didaftar lewat `onu_odp_links`.
- Tautan menuju OLT didahulukan (`orderByRaw CASE WHEN from_olt_id IS NULL`) karena sumber port bisa
  berupa PON OLT maupun port perangkat induk.

## Peta & UI

- `OnuMapPayloadService::cables()` & `splices()` mengisi prop `ftth_cables` / `ftth_splices`
  (dipakai bersama halaman peta dan API v1).
- `OnuMap.vue`: garis kabel (`L.polyline`, tebal/warna per jenis, putus-putus untuk `planned`),
  penanda closure belah ketupat, dan mode gambar rute. **Segmen draft** bisa diklik untuk menyisipkan
  simpul (`nearestSegment()`), klik-kanan untuk menghapus simpul terdekat.
- Komponen: `CableModal` (atribut + pratinjau panjang), `CableCoreGrid` (kisi core bersama),
  `CableCorePicker` (pilih core saat menghubungkan), `CableDetailCard`, `SpliceModal`,
  `SpliceDetailCard`, `CableTraceModal`.
- Halaman `/kabel` (`FtthCableController@index` + `Pages/Cable/Index.vue`): ringkasan, filter,
  tabel desktop + kartu HP, aksi lihat-di-peta / isi core / konektivitas / telusur / hubungkan /
  ubah / hapus. Filter & paginasi di klien (payload puluhan–ratusan baris).

## Kode warna serat

`App\Support\FiberColors` = satu sumber kebenaran 12 warna TIA-598 (biru, oranye, hijau, coklat, abu,
putih, merah, hitam, kuning, violet, rose, aqua), berulang tiap 12 core (`forCore()` mengembalikan
grup binder). Dikirim ke klien sebagai prop `fiber_palette`; **jangan** menduplikasi daftar warna di
JS/Dart.

## Ekspor & impor KML/KMZ

`MapKmlExporter` menambahkan folder **Kabel** berisi `Placemark` `LineString` dengan `ExtendedData`
`kv_type=cable`, `kv_cable_id`, `kv_code`, `kv_kind`, `kv_core_count`, `kv_length_m`, `kv_status`.
`MapKmlImporter` membaca `LineString` dan **memulihkan rute utuh** (bukan satu titik); Placemark
garis tanpa data NMS bisa membuat kabel baru (`create_cables`). Deteksi memakai elemen `<LineString>`,
bukan jumlah titik, supaya `Polygon` tidak diperlakukan sebagai kabel.

Jalankan **Pratinjau** untuk memeriksa kabel yang akan dibuat, diperbarui, atau dilewati.
Kabel hasil ekspor NMS dicocokkan dengan ID atau kode yang terlihat oleh pengguna.
Saat admin menekan **Terapkan**, server membaca ulang berkas dan memeriksa lagi hasil pencocokan.

## Jebakan yang sudah menggigit

- **`watch` tak diimpor** di `Pages/Cable/Index.vue` → seluruh halaman blank (`ReferenceError`), dan
  `npm run build` **tidak** menangkapnya. Dijaga `tests/js/CablePage.spec.js` (uji asap render).
- **Fungsi render dipanggil tanpa definisi** (`renderSplices`) → peta gagal dibuka; test PHP hijau
  karena tidak menyentuh JS. Dijaga `tests/js/OnuMapSplice.spec.js`.
- **Kunci core membandingkan nomor saja** → core biru di kabel lain ikut terkunci. Larangan hanya
  berlaku bila kabelnya sama (`excludeCableId`); core 1 feeder ↔ core 1 distribution itu normal.
- **Payload splice tanpa `a_core_no`/`b_core_no`** → chip warna core di kartu closure tidak muncul.
- **Panel mode gambar ber-z 450** tertutup kontrol Leaflet (z 1000) → tombol Selesai tak bisa diklik;
  panel mode memakai `z-[1100]`.
- **Garis kabel tak bisa diklik saat peta penuh titik** (25 Nov 2026): garis sempat memakai
  `lineRenderer` (pane `overlayPane`, z 400) sementara pin mode-ribuan memakai kanvas `kvDots`
  (z 450) yang menutupi seluruh peta. Klik mendarat di kanvas titik lalu "tembus" ke peta, jadi
  `cable-clicked` tak pernah terpancar. Garis kabel **wajib** memakai `dotRenderer` (kanvas yang
  sama dengan titik) — kanvas baru di pane tersendiri di atas `kvDots` akan menelan klik titik.
  Dijaga `tests/js/OnuMapSplice.spec.js`.
- **`selectedCableId` berubah tanpa `emitCablePosition()`** (25 Nov 2026): kartu kabel hanya
  dirender bila induk punya `cableCardPos`; posisi dikirim saat peta bergerak/zoom, bukan saat
  seleksi. Akibatnya klik kabel terasa mati walau event-nya terpancar. Watcher seleksi kabel
  sekarang ikut mengirim posisi (sama seperti pin/ODP/titik temu).
- **Header halaman `backdrop-blur` = stacking context** (25 Nov 2026): daftar hasil pencarian peta
  (`z-600`) terkurung di dalamnya sehingga tertutup `<main class="relative z-10">` — hanya terlihat
  di tema **gelap**, karena tema terang mematikan `backdrop-filter` (stacking context hilang).
  Page header kini `relative z-20`. Jangan menghapus kelas itu.
- **Header peta di laptop kecil** (25 Nov 2026): pencarian + KML + tiga tombol mode tak muat satu
  baris pada `lg` (sidebar 256 px ikut memakan lebar); grup kanan kini boleh `flex-wrap` sehingga
  melipat rapi, bukan meluber.
- **Saringan peta** ke jenis lain menyembunyikan garis kabel → mode gambar/hubungkan mengembalikan
  saringan ke **Semua**.

## Test

- `tests/Feature/MapCableTest.php` — CRUD, panjang, GeoJSON, rute, ekspor/impor.
- `tests/Feature/CablePageTest.php` — halaman `/kabel`, cakupan partner, warna serat.
- `tests/Feature/CableCoreMarkTest.php` — penandaan core, batas, core tersambung 409.
- `tests/Feature/CableCoreCustomerTest.php` — tautan pelanggan, kandidat, foto catatan.
- `tests/Feature/FtthSpliceTest.php` — aturan splice, catatan FTTH, konektivitas, cakupan partner.
- `tests/Feature/FtthPathTraceTest.php` — telusur hulu/hilir, data melingkar, foto closure.
- `tests/js/CablePage.spec.js`, `tests/js/OnuMapSplice.spec.js` — uji asap render (JS).
