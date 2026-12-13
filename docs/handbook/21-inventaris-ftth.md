# 21 — Inventaris FTTH: OTB, ODC, ODP & Jalur

Dokumen ini menjelaskan fitur **inventaris perangkat FTTH** yang dibangun di atas tabel node
bertipe (`ftth_nodes`). Fitur ini melengkapi Peta ONU, ODP, dan Catatan Penjaluran FTTH yang sudah
ada.

> Status: Fase A (16 Nov 2026) — OTB/ODC, port, induk fleksibel, peta, dan halaman detail.
> **Fase B selesai 25 Nov 2026**: kabel bergeometri (`ftth_cables`), penandaan core & warna serat,
> titik temu/splice (`ftth_splices`), dan telusur jalur — lihat
> [22 — Kabel FTTH, Core & Titik Temu](22-kabel-splice-ftth.md).

---

## 1. Konsep

NMS memakai **satu tabel node** untuk semua perangkat pasif FTTH:

| Tipe | Peran | Catatan |
|---|---|---|
| `otb` | Optical Termination Box/ODF — terminasi feeder & patch | **berdiri sendiri** (tanpa satu OLT acuan); sumber fiber diatur **per port** |
| `odc` | Optical Distribution Cabinet — splitter distribusi | port keluar + rasio splitter, induk OTB |
| `odp` | Optical Distribution Point — titik drop ke pelanggan | perilaku lama tidak berubah |

Kelas model: `App\Models\FtthNode` (dasar), `Odp`, `Odc`, `Otb` (subclass dengan scope `type`).
**Nama tabel lama `odps` di-rename menjadi `ftth_nodes`** (migrasi
`2026_11_16_100000_generalize_odps_to_ftth_nodes`). Kolom lama tidak diubah — `onu_odp_links.odp_id`
kini berarti "id node FTTH".

## 2. Data

| Tabel | Isi |
|---|---|
| `ftth_nodes` | identitas, OLT acuan (opsional untuk OTB), pemilik partner, kapasitas, splitter, koordinat, foto, warna, status |
| `ftth_ports` | port fisik per node: nomor, nama (`label`), deskripsi, status (`free/used/reserved/broken`), splitter |
| `ftth_links` | edge jalur: sumber (OLT PON/port node) → port tujuan, jenis feeder/distribution/drop/patch |
| `ftth_records.ftth_node_id` | catatan lapangan menempel ke perangkat mana pun |

**Induk tidak disimpan sebagai `parent_id`.** Induk dihitung dari `ftth_links` agar satu node bisa
punya lebih dari satu sumber (mis. OTB dengan dua kabel feeder) dan urutan boleh dilewati.

### Aturan validasi

- OLT acuan **wajib untuk ODP/ODC**; **OTB boleh tanpa OLT** (standalone). Bila tanpa OLT,
  kepemilikan memakai `owner_user_id` (partner) dan `is_demo`.
- **Visibilitas node tanpa OLT** (`PartnerOltScope::applyFtthNode`): admin **dan operator Pusat**
  (termasuk operator ber-penugasan OLT) melihat node Pusat (`owner_user_id` NULL); partner melihat
  node miliknya sendiri. Untuk node dengan OLT, akses mengikuti penugasan dan kepemilikan OLT
  pada edisi publik.
  Jangan memakai subquery OLT saja untuk tabel ini — node tanpa OLT akan hilang bagi semua
  pengguna ber-scope. Baris "OLT" tidak ditampilkan
  di Device information OTB karena OTB tidak memakai satu OLT.
- Sumber fiber OTB dicatat **per port** dan **opsional**, dengan empat jenis
  (`ftth_ports.source_label` + `ftth_links`):
  1. `none` — belum punya sumber;
  2. `olt_pon` — PON OLT (OLT + slot + port);
  3. `node_port` — port perangkat lain (OTB/ODC/ODP), untuk cascade/patch;
  4. `label` — teks bebas (SFP switch/router, interkoneksi).
  Jadi satu OTB 24 port boleh menerima beberapa PON OLT (atau sumber lain). Satu port = satu inlet.
- Kandidat anak (ODP/ODC) **disaring per port**: hanya perangkat dengan OLT & PON yang sama
  dengan sumber port itu yang ditawarkan (sumber `none`/`label` tidak membatasi). Aturan yang
  sama ditegakkan server saat menyimpan.
- Untuk ODC/ODP, PON port wajib bila `upstream_kind = olt_pon`; sumber switch/interkoneksi
  memakai `upstream_label`.
- Kapasitas port wajib untuk OTB/ODC; port dibuat otomatis 1..N.
- **Link Google Maps di form:** tempel link (termasuk link pendek `maps.app.goo.gl`) langsung
  memicu `POST map.resolve-link` saat tempel/blur, dan **klik Simpan juga mengambilkan koordinat
  dulu** bila link terisi tapi koordinat masih kosong. Permintaan yang sedang jalan DITUNGGU
  (`inFlight`), jadi klik Simpan tepat setelah menempel tidak gagal.
- **Aturan validasi UPDATE wajib ber-`nullable`.** Form browser mengirim field opsional
  sebagai string kosong → middleware mengubahnya menjadi `null`, dan `['sometimes','string']`
  menolaknya sehingga SELURUH form gagal simpan tanpa jejak audit. Untuk form perangkat FTTH
  jangan memakai `sometimes` tanpa `nullable`.
- **OTB tidak memakai induk perangkat.** Sumbernya per port (`ftth_links.to_port_no` terisi),
  dan tautan itu tidak boleh dihapus oleh mekanisme induk (`attachParent` hanya menyentuh
  tautan `to_port_no IS NULL`). Setiap port punya
  **Nama** (`label`), **Deskripsi** (`description`), status, dan sumber opsional.
- **Status port**: `used` naik otomatis saat ada tautan; pilihan manual operator
  (mis. menandai port terpakai tanpa mencatat sumbernya) TIDAK diturunkan oleh
  sinkronisasi. Status hanya turun ke `free` saat sebuah tautan memang dilepas
  (`FtthPortService::refresh(..., downgrade: true)`) — jangan memakai `downgrade: true`
  pada penyimpanan atribut port.
- Induk tidak boleh ODP, harus satu OLT, tidak boleh membentuk siklus, dan satu port induk hanya
  boleh ditempati satu anak. Port `reserved`/`broken` harus dibebaskan dulu.
- Kapasitas tidak boleh menyusut di bawah port yang masih terpakai/cadangan.

## 3. Halaman & rute

| Method | URI | Nama | Keterangan |
|---|---|---|---|
| GET | `/otb` | `otb.index` | daftar OTB |
| GET | `/odc` | `odc.index` | daftar ODC |
| POST | `/otb`, `/odc` | `otb.store`, `odc.store` | tambah (role tulis + anti-demo) |
| GET | `/ftth/{node}` | `ftth.show` | detail semua tipe |
| PUT | `/ftth/{node}` | `ftth.update` | ubah + pindah/lepas induk |
| DELETE | `/ftth/{node}` | `ftth.destroy` | hapus (anak dilepas, tidak dihapus) |
| PUT | `/ftth/{node}/ports/{port}` | `ftth.ports.update` | status/nama/deskripsi/catatan + sumber OLT port |
| GET | `/ftth/{node}/children` | `ftth.children.index` | JSON anak + kandidat + port |
| POST | `/ftth/{node}/children` | `ftth.children.store` | tambahkan anak (ODP di bawah ODC/OTB) |
| DELETE | `/ftth/links/{link}` | `ftth.links.destroy` | lepaskan anak dari induk |
| GET | `/ftth/{node}/trace` | `ftth.trace` | JSON jalur hulu |
| POST/DELETE | `/ftth/{node}/photo` | `ftth.photo.*` | foto privat (WebP) |
| GET | `/ftth/{node}/photo` | `ftth.photo` | sajikan foto ber-auth |

Halaman Vue:

- `Pages/Ftth/NodeIndex.vue` — daftar OTB/ODC (satu komponen, prop `type`).
- `Pages/Ftth/NodeShow.vue` — detail: tab Ringkasan/Port/Topologi/ONU/Catatan. Tab Port punya
  grid + tabel semua port (nama & deskripsi per port). Tombol **Kelola ODP/anak** membuka modal
  dua panel: kiri anak + kandidat (ODC/OTB), kanan ONU ODP terpilih (pasang/lepas langsung).
- Komponen: `NodeFormModal`, `PortGrid`, `PortEditorModal`, `TopologyChain`, `NodeDetailCard`,
  `FtthPhotoField`, `ChildNodeManager` (ODP/anak + ONU).

## 4. Peta ONU

- Payload web/API mendapat prop baru `ftth_nodes` (hanya OTB/ODC; ODP tetap di `odps`) dan
  `ftth_node_links`.
- Marker OTB (kotak cyan) dan ODC (kotak indigo) dapat diklik → kartu detail.
- Garis jalur antarperangkat (OTB→ODC→ODP) memakai aliran animasi yang sama dengan
  ODP→ONU (`.kv-flow`): putus-putus cyan bergerak dari hulu ke hilir, dan menebal saat
  salah satu perangkatnya dipilih. Garis ODP→ONU tetap hijau/merah status.
- Fokus dari halaman detail memakai `GET /map?focus_node_id={id}`.

## 5. Kinerja

- `FtthTopologyService` memuat tautan/node sekali per request lalu menghitung induk, anak, dan
  agregat ONU di PHP (memo). Jangan menambah query di dalam loop pemanggil.
- `OnuMapPayloadService::nodes()` menerima koleksi node yang sudah di-`withCount` port terpakai.
- Payload peta tetap memakai closure/`Inertia::optional()` agar partial reload tidak berat.

## 6. Catatan pengembangan

- Migrasi harus kompatibel sqlite (test memakai sqlite `:memory:`).
- Setelah deploy, **wajib** `php artisan route:cache` — rute baru 404 tanpa itu.
- Jangan mengganti `snmp_olt_id` node yang sudah punya tautan; lepaskan tautan dulu.
- Hapus node tidak menghapus anak (tautannya dilepas). Semua aksi OTB/ODC (tambah/ubah/hapus,
  port, foto, induk) dicatat di `audit_logs`; penghapusan ODP lewat `OdpController` lama masih
  belum tercatat — perbaiki saat menyentuh alur itu.
