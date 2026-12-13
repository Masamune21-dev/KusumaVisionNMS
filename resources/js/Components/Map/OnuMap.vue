<script setup>
import { ftthColor } from '@/lib/ftth';
import { DEFAULT_ODP_COLOR, odpColor, textOn } from '@/lib/odpColors';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { onBeforeUnmount, onMounted, ref, toRaw, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t, locale } = useI18n({ useScope: 'global' });

// Warna status ONU disederhanakan: hanya hijau (online) / merah (offline/LOS/dying-gasp).
const ONLINE_COLOR = '#10b981'; // emerald-500
const OFFLINE_COLOR = '#ef4444'; // red-500
// Warna pin ODP kini per-ODP (kolom `odps.color`, biasanya seragam per PON port);
// konstanta ini hanya nilai bawaan/legenda bila ODP belum diwarnai.
const ODP_COLOR = DEFAULT_ODP_COLOR;
// Warna pin catatan penjaluran FTTH lapangan
const FTTH_COLOR = '#8b5cf6'; // violet-500
// Warna bawaan node FTTH (dipakai bila kolom `color` kosong; sumber palet tetap server).
const OTB_COLOR = '#06b6d4'; // cyan-500
const ODC_COLOR = '#6366f1'; // indigo-500

// Kabel fisik: warna & lebar garis per jenis — samakan dengan FtthCable::DEFAULT_COLORS
// (server) dan dengan ekspor KML, supaya peta, legenda, dan Google Earth seragam.
const CABLE_COLORS = {
    feeder: '#f59e0b',
    distribution: '#22d3ee',
    drop: '#10b981',
    patch: '#a78bfa',
    internal: '#94a3b8',
};
const CABLE_WIDTHS = { feeder: 4.5, distribution: 3, drop: 1.5, patch: 2, internal: 2 };
// Radius "menempel" saat menggambar kabel: klik dalam jarak ini ke perangkat dianggap tepat
// di perangkat itu, sehingga ujung kabel tak menggantung beberapa meter di sebelah ODP.
const SNAP_PX = 18;

const props = defineProps({
    pins: { type: Array, default: () => [] },
    odps: { type: Array, default: () => [] },
    ftthRecords: { type: Array, default: () => [] },
    ftthNodes: { type: Array, default: () => [] },
    ftthNodeLinks: { type: Array, default: () => [] },
    // Kabel fisik bergeometri (rute LineString) — digambar di atas garis jalur logis.
    ftthCables: { type: Array, default: () => [] },
    // Titik temu fiber (splice closure / patch) — penanda kecil di peta.
    ftthSplices: { type: Array, default: () => [] },
    center: { type: Object, default: () => ({ lat: -6.7559, lng: 111.0381, zoom: 11 }) },
    addMode: { type: Boolean, default: false },
    // Mode menggambar kabel: klik peta menambah simpul rute.
    cableDrawMode: { type: Boolean, default: false },
    // Simpul rute yang sedang digambar: [{ lat, lng }, …] (dimiliki halaman peta).
    cableDraft: { type: Array, default: () => [] },
    selectedId: { type: [Number, null], default: null },
    selectedOdpId: { type: [Number, null], default: null },
    selectedFtthId: { type: [Number, null], default: null },
    selectedNodeId: { type: [Number, null], default: null },
    selectedCableId: { type: [Number, null], default: null },
    selectedSpliceId: { type: [Number, null], default: null },
    draft: { type: Object, default: null },
});

const emit = defineEmits([
    'map-click',
    'select-pin',
    'select-odp',
    'select-ftth',
    'select-node',
    'select-cable',
    'pin-position',
    'odp-position',
    'ftth-position',
    'node-position',
    'ftth-moved',
    'node-moved',
    'pin-moved',
    'odp-moved',
    // Menggambar kabel: tambah simpul, selesai (dobel-klik), geser/hapus simpul.
    'cable-click',
    'cable-clicked',
    'cable-finish',
    'cable-vertex-moved',
    'cable-vertex-insert',
    'cable-vertex-remove',
    'cable-position',
    'splice-position',
    // Klik penanda titik temu (closure) → buka kartunya.
    'select-splice',
]);

const mapEl = ref(null);
let map = null;
let markerLayer = null;
let odpLayer = null;
let ftthLayer = null;
let nodeLayer = null;
let lineLayer = null;
let flowLayer = null;
let cableLayer = null;
let cableDraftLayer = null;
let spliceLayer = null;
let dotLayer = null;
let dotRenderer = null;
let lineRenderer = null;
let draftMarker = null;
// pin.id / odp.id / ftth.id -> { marker, sig }. Marker di-update di tempat (bukan dibuat ulang) supaya
// perubahan prop — mis. setelah pin digeser atau dikunci — tidak mengedipkan seluruh peta.
const markers = new Map();
const odpMarkers = new Map();
const ftthMarkers = new Map();
const nodeMarkers = new Map();
// id marker yang sedang diseret pengguna — posisinya jangan ditimpa oleh prop.
let draggingPinId = null;
let draggingOdpId = null;
let draggingNodeId = null;
let draggingFtthId = null;

// Kinerja (lihat WORKLOG 25 Sep 2026): tiap pin DOM = satu elemen HTML + SVG + filter
// bayangan, jadi ribuan pin sekaligus membuat peta tersendat. Maka:
//  - pin DOM (teardrop, bisa diseret) hanya dibuat untuk yang ada di layar (+ margin), dan
//    hanya bila jumlahnya ≤ DOM_LIMIT; di atas itu (zoom jauh) semua pin digambar sebagai
//    titik di SATU kanvas — ringan untuk ribuan titik, tetap bisa diklik;
//  - garis ODP→ONU digambar di kanvas tanpa animasi; aliran animasi (SVG) hanya untuk ODP
//    yang sedang dipilih / ODP induk pin yang dipilih.
const DOM_LIMIT = 350;
const VIEW_PAD = 0.25;
let domMode = true;

// Inertia membungkus prop dengan proxy reaktif dalam-dalam; loop ribuan item lewat proxy
// jauh lebih lambat, jadi iterasi memakai objek mentahnya.
const rawPins = () => toRaw(props.pins) ?? [];
const rawOdps = () => toRaw(props.odps) ?? [];
const rawFtthRecords = () => toRaw(props.ftthRecords) ?? [];
const rawFtthNodes = () => toRaw(props.ftthNodes) ?? [];
const rawCables = () => toRaw(props.ftthCables) ?? [];
const rawSplices = () => toRaw(props.ftthSplices) ?? [];
const rawCableDraft = () => toRaw(props.cableDraft) ?? [];
const rawNodeLinks = () => toRaw(props.ftthNodeLinks) ?? [];
const hasCoords = (o) => o.latitude != null && o.longitude != null;

// Tile Google keyless (tidak resmi, gratis, cocok untuk NMS internal) + OSM fallback.
const googleLayer = (lyrs) =>
    L.tileLayer(`https://mt{s}.google.com/vt/lyrs=${lyrs}&x={x}&y={y}&z={z}&hl=id`, {
        subdomains: ['0', '1', '2', '3'],
        maxZoom: 21,
        attribution: '&copy; Google',
    });

const buildIcon = (pin, selected) => {
    const color = pin.online ? ONLINE_COLOR : OFFLINE_COLOR;
    const cls = ['kv-pin'];
    if (selected) cls.push('kv-pin--selected');
    if (!pin.online) cls.push('kv-pin--offline');
    // Pin terbuka (locked=false) ditandai supaya jelas mana yang bisa digeser.
    if (pin.locked === false) cls.push('kv-pin--unlocked');
    return L.divIcon({
        className: '',
        html: `<div class="${cls.join(' ')}">
            <svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true">
                <path d="M20 10c0 4.993-5.539 10.193-7.399 11.799a1 1 0 0 1-1.202 0C9.539 20.193 4 14.993 4 10a8 8 0 0 1 16 0"
                      fill="${color}" stroke="#ffffff" stroke-width="1.5" stroke-linejoin="round" />
                <circle cx="12" cy="10" r="3" fill="#ffffff" />
            </svg>
        </div>`,
        iconSize: [26, 26],
        iconAnchor: [13, 24],
        popupAnchor: [0, -22],
    });
};

// Pin ODP — bentuk teardrop sama dgn pin ONU, warna dari kolom `odps.color` (default amber)
// + badge jumlah ONU terhubung. Warna teks badge ikut kecerahan warna pin supaya tetap terbaca.
const buildOdpIcon = (odp, selected) => {
    const count = (odp.onus ?? []).length;
    const color = odpColor(odp);
    const cls = ['kv-odp-pin'];
    if (selected) cls.push('kv-odp-pin--selected');
    if (odp.locked === false) cls.push('kv-pin--unlocked');
    return L.divIcon({
        className: '',
        html: `<div class="${cls.join(' ')}">
            <svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true">
                <path d="M20 10c0 4.993-5.539 10.193-7.399 11.799a1 1 0 0 1-1.202 0C9.539 20.193 4 14.993 4 10a8 8 0 0 1 16 0"
                      fill="${color}" stroke="#ffffff" stroke-width="1.5" stroke-linejoin="round" />
                <circle cx="12" cy="10" r="3" fill="#ffffff" />
            </svg>
            ${count ? `<span class="kv-odp-pin__badge" style="background:${color};color:${textOn(color)}">${count}</span>` : ''}
        </div>`,
        iconSize: [26, 26],
        iconAnchor: [13, 24],
        popupAnchor: [0, -22],
    });
};

// Pin node FTTH (OTB/ODC) — bentuk kotak berlabel, dibedakan dari teardrop ONU/ODP.
// OTB = kotak membulat (rak terminasi), ODC = kotak bersudut (kabinet).
const buildNodeIcon = (node, selected) => {
    const color = ftthColor(node) || (node.type === 'odc' ? ODC_COLOR : OTB_COLOR);
    const label = String(node.type ?? '').toUpperCase();
    const cls = ['kv-node-pin'];
    if (selected) cls.push('kv-node-pin--selected');
    if (node.locked === false) cls.push('kv-pin--unlocked');
    const radius = node.type === 'odc' ? 3 : 7;

    return L.divIcon({
        className: '',
        html: `<div class="${cls.join(' ')}" style="--kv-node-color:${color}">
            <svg viewBox="0 0 30 30" width="30" height="30" aria-hidden="true">
                <rect x="3" y="3" width="24" height="24" rx="${radius}" fill="${color}" stroke="#ffffff" stroke-width="1.6" />
                <text x="15" y="19" text-anchor="middle" font-size="8" font-weight="700" fill="${textOn(color)}">${label}</text>
            </svg>
        </div>`,
        iconSize: [30, 30],
        iconAnchor: [15, 15],
        popupAnchor: [0, -16],
    });
};

// Pin Catatan FTTH — bentuk teardrop ungu dengan ikon garis catatan
const buildFtthIcon = (record, selected) => {
    const cls = ['kv-ftth-pin'];
    if (selected) cls.push('kv-ftth-pin--selected');
    // Cincin "bisa digeser" — sama seperti pin ONU/ODP/OTB.
    if (record.locked === false) cls.push('kv-pin--unlocked');
    return L.divIcon({
        className: '',
        html: `<div class="${cls.join(' ')}">
            <svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true">
                <path d="M20 10c0 4.993-5.539 10.193-7.399 11.799a1 1 0 0 1-1.202 0C9.539 20.193 4 14.993 4 10a8 8 0 0 1 16 0"
                      fill="${FTTH_COLOR}" stroke="#ffffff" stroke-width="1.5" stroke-linejoin="round" />
                <path d="M9 7h6M9 10h6M9 13h4" stroke="#ffffff" stroke-width="1.5" stroke-linecap="round" />
            </svg>
        </div>`,
        iconSize: [26, 26],
        iconAnchor: [13, 24],
        popupAnchor: [0, -22],
    });
};

const onuKey = (o) => `${o.snmp_olt_id}/${o.slot}/${o.port}/${o.onu_id}`;

// Posisi marker DOM hidup dipakai lebih dulu agar garis ikut bergerak selagi pin/ODP diseret.
const liveCoords = (entry, fallback) => {
    const ll = entry?.marker.getLatLng();

    return ll ? [ll.lat, ll.lng] : fallback;
};

// ODP yang garisnya dianimasikan: ODP terpilih, atau ODP induk pin ONU yang terpilih.
const flowOdpId = () => {
    if (props.selectedOdpId != null) return props.selectedOdpId;
    if (props.selectedId == null) return null;
    const pin = rawPins().find((p) => p.id === props.selectedId);
    if (!pin) return null;
    const key = onuKey(pin);

    return rawOdps().find((o) => (o.onus ?? []).some((u) => onuKey(u) === key))?.id ?? null;
};

// Garis kabel ODP→ONU: warna ikut status ONU (hijau/merah). Koordinat ujung ONU diambil dari
// prop `pins` (sumber kebenaran yang ikut ter-update saat pin digeser); nilai bawaan di
// `odp.onus` cuma cadangan bila pin-nya tak ada di prop.
// Saat mode DOM (zoom normal, pin di layar <= DOM_LIMIT) atau untuk ODP terpilih, garis dirender
// sebagai SVG beranimasi (.kv-flow) sehingga animasi aliran langsung berjalan tanpa harus klik ONU.
// Saat zoom jauh (> DOM_LIMIT), garis non-terpilih digabung ke kanvas agar peta tetap lancar walau ribuan pin.
const renderLines = () => {
    if (!lineLayer) return;
    lineLayer.clearLayers();
    flowLayer.clearLayers();

    const pinCoords = new Map();
    for (const p of rawPins()) {
        if (hasCoords(p)) pinCoords.set(onuKey(p), liveCoords(markers.get(p.id), [p.latitude, p.longitude]));
    }

    // Garis jalur antarperangkat (OTB→ODC→ODP) — beranimasi & tetap tipis agar tak
    // tertukar dengan garis status ODP→ONU (hijau/merah).
    const nodeCoords = new Map();
    for (const node of rawFtthNodes()) {
        if (hasCoords(node)) nodeCoords.set(node.id, liveCoords(nodeMarkers.get(node.id), [node.latitude, node.longitude]));
    }
    // ODP tetap punya payload sendiri — dipakai sebagai ujung garis ODC→ODP.
    for (const odp of rawOdps()) {
        if (hasCoords(odp)) nodeCoords.set(odp.id, liveCoords(odpMarkers.get(odp.id), [odp.latitude, odp.longitude]));
    }
    for (const link of rawNodeLinks()) {
        const start = nodeCoords.get(link.from_node_id);
        const end = nodeCoords.get(link.to_node_id);
        if (!start || !end) continue;
        // Jalur antarperangkat (OTB→ODC→ODP) kini beranimasi seperti ODP→ONU, supaya
        // arah aliran dan sambungan yang sudah tercatat langsung terlihat. Tautan
        // perangkat jumlahnya puluhan (bukan ribuan seperti ONU), jadi aman selalu SVG.
        // Tautan milik perangkat yang sedang dipilih ditebalkan.
        const related = link.from_node_id === props.selectedNodeId
            || link.to_node_id === props.selectedNodeId
            || link.from_node_id === props.selectedOdpId
            || link.to_node_id === props.selectedOdpId;
        L.polyline([start, end], {
            color: '#22d3ee',
            weight: related ? 2.6 : 1.8,
            opacity: related ? 0.95 : 0.6,
            className: related ? 'kv-flow kv-flow--active' : 'kv-flow',
            interactive: false,
        }).addTo(flowLayer);
    }

    const flowId = flowOdpId();
    const online = [];
    const offline = [];

    for (const odp of rawOdps()) {
        if (!hasCoords(odp)) continue;
        const start = liveCoords(odpMarkers.get(odp.id), [odp.latitude, odp.longitude]);
        for (const onu of odp.onus ?? []) {
            const end = pinCoords.get(onuKey(onu)) ?? (hasCoords(onu) ? [onu.latitude, onu.longitude] : null);
            if (!end) continue;
            const color = onu.online ? ONLINE_COLOR : OFFLINE_COLOR;
            const isSelected = odp.id === flowId;

            if (domMode || isSelected) {
                L.polyline([start, end], {
                    color,
                    weight: isSelected ? 3.5 : 2,
                    opacity: isSelected ? 1 : 0.85,
                    className: 'kv-flow',
                    interactive: false,
                }).addTo(flowLayer);
            } else {
                (onu.online ? online : offline).push([start, end]);
            }
        }
    }

    const staticLine = (segments, color) =>
        segments.length &&
        L.polyline(segments, { color, weight: 2, opacity: 0.6, renderer: lineRenderer, interactive: false })
            .addTo(lineLayer);
    staticLine(online, ONLINE_COLOR);
    staticLine(offline, OFFLINE_COLOR);
};

// Garis kabel fisik (rute nyata). Digambar ulang penuh saat data berubah — jumlahnya puluhan,
// jadi tidak perlu mekanisme update-di-tempat seperti pin.
const cableColorOf = (cable) => cable.color || CABLE_COLORS[cable.kind] || '#22d3ee';

const renderCables = () => {
    if (!cableLayer) return;
    cableLayer.clearLayers();

    for (const cable of rawCables()) {
        const points = (cable.geometry ?? []).map(([lng, lat]) => [lat, lng]);
        if (points.length < 2) continue;

        const selected = cable.id === props.selectedCableId;
        const planned = cable.status === 'planned';
        const broken = cable.status === 'broken';

        L.polyline(points, {
            color: cableColorOf(cable),
            weight: (CABLE_WIDTHS[cable.kind] ?? 3) + (selected ? 2 : 0),
            opacity: selected ? 1 : planned ? 0.55 : 0.9,
            dashArray: planned ? '7 6' : broken ? '2 6' : null,
            // WAJIB kanvas yang SAMA dengan titik mode-ribuan (`kvDots`), bukan `lineRenderer`.
            // Pane `kvDots` ber-z 450 berada di atas kanvas garis biasa (overlayPane z 400);
            // kanvas titik menutupi seluruh peta, jadi garis di kanvas bawah tak pernah menerima
            // klik (klik "tembus" ke peta). Satu kanvas = klik garis dan klik titik sama-sama
            // dikenali Leaflet. Jangan dikembalikan ke `lineRenderer`.
            renderer: dotRenderer,
            // Klik garis = buka kartu kabel; jangan diteruskan ke peta (mode tambah/gambar).
            bubblingMouseEvents: false,
        })
            // Klik garis membawa koordinat: dipakai mode «Hubungkan» sebagai titik temu.
            .on('click', (event) => emit('cable-clicked', {
                id: cable.id,
                lat: event.latlng.lat,
                lng: event.latlng.lng,
            }))
            .addTo(cableLayer);
    }
};

// Posisi kartu kabel = titik tengah rutenya (simpul ke-⌊n/2⌋).
const emitCablePosition = () => {
    if (!map) return;
    const cable = props.selectedCableId == null ? null : rawCables().find((c) => c.id === props.selectedCableId);
    const points = cable?.geometry ?? [];
    if (!points.length) {
        emit('cable-position', null);
        return;
    }
    const mid = points[Math.floor(points.length / 2)];
    const pt = map.latLngToContainerPoint([mid[1], mid[0]]);
    emit('cable-position', { id: cable.id, x: pt.x, y: pt.y });
};

// Klik peta "menempel" ke perangkat (OTB/ODC/ODP) atau ke simpul rute terakhir bila jaraknya// ≤ SNAP_PX, supaya ujung kabel tepat di perangkat.
const snapLatLng = (latlng) => {
    if (!map) return latlng;

    const target = map.latLngToContainerPoint(latlng);
    let best = null;
    let bestDistance = SNAP_PX;

    for (const item of [...rawFtthNodes(), ...rawOdps()]) {
        if (!hasCoords(item)) continue;
        const distance = map.latLngToContainerPoint([item.latitude, item.longitude]).distanceTo(target);
        if (distance < bestDistance) {
            bestDistance = distance;
            best = [item.latitude, item.longitude];
        }
    }

    return best ? L.latLng(best[0], best[1]) : latlng;
};

// Titik temu fiber (closure/patch/splitter): belah ketupat kecil, warna per jenis sambungan.
// Klik = buka kartu closure; di mode gambar/hubungkan klik diteruskan ke peta lewat bubbling.
const SPLICE_COLORS = { splice: '#22d3ee', connector: '#a78bfa', splitter: '#f59e0b', patch: '#94a3b8' };

const renderSplices = () => {
    if (!spliceLayer) return;
    spliceLayer.clearLayers();

    for (const splice of rawSplices()) {
        if (splice.latitude == null || splice.longitude == null) continue;

        const color = SPLICE_COLORS[splice.kind] ?? SPLICE_COLORS.splice;
        const label = splice.closure_name
            ? `${splice.closure_name} · ${splice.a_label} ↔ ${splice.b_label}`
            : `${splice.a_label} ↔ ${splice.b_label}`;
        const selected = splice.id === props.selectedSpliceId;

        L.marker([splice.latitude, splice.longitude], {
            icon: L.divIcon({
                className: '',
                html: `<span class="kv-splice-mark${selected ? ' kv-splice-mark--selected' : ''}" style="border-color:${color}"></span>`,
                iconSize: [14, 14],
                iconAnchor: [7, 7],
            }),
            title: label,
            zIndexOffset: 700,
            // Klik penanda membuka kartu closure; saat mode gambar/hubungkan klik tetap
            // diteruskan ke peta supaya menambah simpul rute tidak terhalang.
            bubblingMouseEvents: true,
        })
            .on('click', () => emit('select-splice', splice.id))
            .addTo(spliceLayer);
    }
};

// Posisi kartu closure = koordinat penandanya (menempel seperti kartu pin/ODP).
const emitSplicePosition = () => {
    if (!map) return;
    const splice = props.selectedSpliceId == null
        ? null
        : rawSplices().find((item) => item.id === props.selectedSpliceId);
    if (!splice || splice.latitude == null) {
        emit('splice-position', null);
        return;
    }
    const pt = map.latLngToContainerPoint([splice.latitude, splice.longitude]);
    emit('splice-position', { id: splice.id, x: pt.x, y: pt.y });
};

// Simpul rute yang sedang digambar: garis putus-putus + titik yang bisa digeser/hapus.
// Segmen terdekat dari sebuah klik (untuk sisip/hapus simpul lewat garis rute).
// Mengembalikan indeks simpul awal segmen + jarak kuadrat ke titik klik.
const nearestSegment = (points, latlng) => {
    if (!map || points.length < 2) return null;

    const target = map.latLngToContainerPoint(latlng);
    let best = null;

    for (let index = 0; index < points.length - 1; index++) {
        const a = map.latLngToContainerPoint(points[index]);
        const b = map.latLngToContainerPoint(points[index + 1]);
        const dx = b.x - a.x;
        const dy = b.y - a.y;
        const lengthSq = dx * dx + dy * dy;

        // Proyeksi titik klik ke segmen (0..1), lalu jarak tegak lurusnya.
        let t = lengthSq === 0 ? 0 : ((target.x - a.x) * dx + (target.y - a.y) * dy) / lengthSq;
        t = Math.max(0, Math.min(1, t));
        const px = a.x + t * dx;
        const py = a.y + t * dy;
        const distance = (target.x - px) ** 2 + (target.y - py) ** 2;

        if (best === null || distance < best.distance) {
            best = { index, distance };
        }
    }

    return best;
};

const renderCableDraft = () => {
    if (!cableDraftLayer) return;
    cableDraftLayer.clearLayers();

    const points = rawCableDraft().map((p) => [p.lat, p.lng]);
    if (!points.length) return;

    if (points.length >= 2) {
        const line = L.polyline(points, {
            color: '#22d3ee',
            weight: 3,
            opacity: 0.95,
            dashArray: '8 6',
            // Klik segmen = sisipkan simpul di titik itu; klik-kanan = hapus simpul terdekat.
            interactive: true,
            className: 'kv-cable-draft-line',
        });

        line.on('click', (event) => {
            const at = nearestSegment(points, event.latlng);
            if (at === null) return;
            emit('cable-vertex-insert', {
                index: at.index + 1,
                lat: event.latlng.lat,
                lng: event.latlng.lng,
            });
        });
        line.on('contextmenu', (event) => {
            L.DomEvent.preventDefault(event);
            const at = nearestSegment(points, event.latlng);
            if (at === null) return;
            emit('cable-vertex-remove', { index: at.index });
        });

        line.addTo(cableDraftLayer);
    }

    points.forEach((point, index) => {
        const marker = L.marker(point, {
            icon: L.divIcon({
                className: '',
                html: '<span class="kv-cable-vertex"></span>',
                iconSize: [14, 14],
                iconAnchor: [7, 7],
            }),
            draggable: true,
            zIndexOffset: 1200,
        });
        marker.on('dragend', () => {
            const { lat, lng } = marker.getLatLng();
            emit('cable-vertex-moved', { index, lat, lng });
        });
        marker.on('contextmenu', (event) => {
            L.DomEvent.preventDefault(event);
            emit('cable-vertex-remove', { index });
        });
        marker.addTo(cableDraftLayer);
    });
};

// Sinkronkan posisi/tampilan/draggable marker yang sudah ada dengan data terbaru.// `sig` merangkum semua yang mempengaruhi ikon, jadi setIcon (bikin ulang elemen DOM)
// hanya dijalankan saat benar-benar berubah.
const syncMarker = (entry, sig, coords, unlocked, buildNextIcon, isDragging) => {
    const { marker } = entry;
    const pos = marker.getLatLng();
    if (!isDragging && (pos.lat !== coords[0] || pos.lng !== coords[1])) {
        marker.setLatLng(coords);
    }

    if (entry.sig !== sig) {
        marker.setIcon(buildNextIcon());
        entry.sig = sig;
    }

    marker.options.draggable = unlocked;
    if (unlocked) marker.dragging?.enable();
    else marker.dragging?.disable();
};

// Selama marker diseret, gambar ulang garis paling sering sekali per frame.
let lineFrame = null;
const scheduleLines = () => {
    if (lineFrame) return;
    lineFrame = requestAnimationFrame(() => {
        lineFrame = null;
        renderLines();
    });
};

// Batas layar (+ margin) saat terakhir dihitung; dipakai memilih pin yang layak jadi marker DOM.
let viewBounds = null;
const inView = (o) => hasCoords(o) && viewBounds != null && viewBounds.contains([o.latitude, o.longitude]);
// Marker DOM dibuat hanya bila mode DOM dan ada di layar. Yang terpilih atau sedang diseret
// selalu DOM supaya sorotan & drag-nya tetap jalan di zoom berapa pun.
const wantsDom = (o, selected, dragging) => selected || dragging || (domMode && inView(o));

const renderOdps = () => {
    if (!odpLayer) return;

    const seen = new Set();

    for (const odp of rawOdps()) {
        if (!hasCoords(odp)) continue;

        const selected = odp.id === props.selectedOdpId;
        if (!wantsDom(odp, selected, draggingOdpId === odp.id)) continue;
        seen.add(odp.id);

        const unlocked = odp.locked === false;
        // Warna ikut sig — tanpa ini marker dianggap "tak berubah" dan pin tetap warna lama
        // sampai halaman dimuat ulang.
        const sig = `${selected}|${unlocked}|${odp.name}|${(odp.onus ?? []).length}|${odpColor(odp)}`;
        const entry = odpMarkers.get(odp.id);

        if (entry) {
            entry.marker.options.title = odp.name;
            syncMarker(
                entry,
                sig,
                [odp.latitude, odp.longitude],
                unlocked,
                () => buildOdpIcon(odp, selected),
                draggingOdpId === odp.id,
            );
            continue;
        }

        const marker = L.marker([odp.latitude, odp.longitude], {
            icon: buildOdpIcon(odp, selected),
            title: odp.name,
            riseOnHover: true,
            zIndexOffset: 500,
            draggable: unlocked,
        });
        marker.on('click', () => emit('select-odp', odp.id));
        // Selama digeser, kartu detail ikut menempel; koordinat disimpan saat dilepas.
        marker.on('dragstart', () => (draggingOdpId = odp.id));
        marker.on('drag', () => {
            emitOdpPosition(marker.getLatLng());
            scheduleLines();
        });
        marker.on('dragend', () => {
            draggingOdpId = null;
            const { lat, lng } = marker.getLatLng();
            emit('odp-moved', { id: odp.id, latitude: lat, longitude: lng });
        });
        marker.addTo(odpLayer);
        odpMarkers.set(odp.id, { marker, sig });
    }

    for (const [id, entry] of odpMarkers) {
        if (seen.has(id)) continue;
        odpLayer.removeLayer(entry.marker);
        odpMarkers.delete(id);
    }
};

// Posisi piksel pin terpilih (relatif container) — dipakai induk untuk menempel kartu detail di atas pin.
// $latLng = override koordinat (dipakai saat marker sedang digeser, karena prop belum berubah).
const emitPinPosition = (latLng = null) => {
    if (!map) return;
    const pin = props.selectedId == null ? null : rawPins().find((p) => p.id === props.selectedId);
    if (!pin || !hasCoords(pin)) {
        emit('pin-position', null);
        return;
    }
    const pt = map.latLngToContainerPoint(latLng ?? [pin.latitude, pin.longitude]);
    emit('pin-position', { id: pin.id, x: pt.x, y: pt.y });
};

// Posisi piksel pin ODP terpilih — untuk menempel kartu detail ODP di atasnya.
const emitOdpPosition = (latLng = null) => {
    if (!map) return;
    const odp = props.selectedOdpId == null ? null : rawOdps().find((o) => o.id === props.selectedOdpId);
    if (!odp || !hasCoords(odp)) {
        emit('odp-position', null);
        return;
    }
    const pt = map.latLngToContainerPoint(latLng ?? [odp.latitude, odp.longitude]);
    emit('odp-position', { id: odp.id, x: pt.x, y: pt.y });
};

// Posisi piksel pin Catatan FTTH terpilih — untuk menempel kartu detail FTTH di atasnya.
const emitFtthPosition = (latLng = null) => {
    if (!map) return;
    const record = props.selectedFtthId == null ? null : rawFtthRecords().find((r) => Number(r.id) === Number(props.selectedFtthId));
    if (!record || !hasCoords(record)) {
        emit('ftth-position', null);
        return;
    }
    const pt = map.latLngToContainerPoint(latLng ?? [record.latitude, record.longitude]);
    emit('ftth-position', { id: record.id, x: pt.x, y: pt.y });
};

const renderFtthRecords = () => {
    if (!ftthLayer) return;

    const seen = new Set();

    for (const record of rawFtthRecords()) {
        if (!hasCoords(record)) continue;

        const selected = props.selectedFtthId != null && Number(record.id) === Number(props.selectedFtthId);
        const unlocked = record.locked === false;
        if (!wantsDom(record, selected, draggingFtthId === record.id)) continue;
        seen.add(record.id);

        const sig = `${selected}|${unlocked}|${record.title}|${record.category}`;
        const entry = ftthMarkers.get(record.id);

        if (entry) {
            entry.marker.options.title = record.title;
            syncMarker(
                entry,
                sig,
                [record.latitude, record.longitude],
                unlocked,
                () => buildFtthIcon(record, selected),
                draggingFtthId === record.id,
            );
            continue;
        }

        const marker = L.marker([record.latitude, record.longitude], {
            icon: buildFtthIcon(record, selected),
            title: record.title,
            riseOnHover: true,
            zIndexOffset: 400,
            draggable: unlocked,
        });
        marker.on('click', () => emit('select-ftth', record.id));
        marker.on('dragstart', () => (draggingFtthId = record.id));
        marker.on('drag', () => {
            emitFtthPosition(marker.getLatLng());
            scheduleLines();
        });
        marker.on('dragend', () => {
            draggingFtthId = null;
            const { lat, lng } = marker.getLatLng();
            emit('ftth-moved', { id: record.id, latitude: lat, longitude: lng });
        });
        marker.addTo(ftthLayer);
        ftthMarkers.set(record.id, { marker, sig });
    }

    for (const [id, entry] of ftthMarkers) {
        if (seen.has(id)) continue;
        ftthLayer.removeLayer(entry.marker);
        ftthMarkers.delete(id);
    }
};

const emitNodePosition = (latLng = null) => {
    if (!map) return;
    const node = props.selectedNodeId == null ? null : rawFtthNodes().find((n) => n.id === props.selectedNodeId);
    if (!node || !hasCoords(node)) {
        emit('node-position', null);
        return;
    }
    const pt = map.latLngToContainerPoint(latLng ?? [node.latitude, node.longitude]);
    emit('node-position', { id: node.id, x: pt.x, y: pt.y });
};

const renderNodes = () => {
    if (!nodeLayer) return;

    const seen = new Set();

    for (const node of rawFtthNodes()) {
        if (!hasCoords(node)) continue;

        const selected = node.id === props.selectedNodeId;
        if (!wantsDom(node, selected, draggingNodeId === node.id)) continue;
        seen.add(node.id);

        // Sama seperti pin ONU/ODP: hanya bisa digeser setelah posisinya dibuka.
        const unlocked = node.locked === false;
        const sig = `${selected}|${unlocked}|${node.name}|${node.type}|${ftthColor(node)}|${node.used_ports_count ?? 0}`;
        const entry = nodeMarkers.get(node.id);

        if (entry) {
            entry.marker.options.title = node.name;
            syncMarker(entry, sig, [node.latitude, node.longitude], unlocked, () => buildNodeIcon(node, selected), draggingNodeId === node.id);
            continue;
        }

        const marker = L.marker([node.latitude, node.longitude], {
            icon: buildNodeIcon(node, selected),
            title: node.name,
            riseOnHover: true,
            zIndexOffset: 550,
            draggable: unlocked,
        });
        marker.on('click', () => emit('select-node', node.id));
        marker.on('dragstart', () => (draggingNodeId = node.id));
        marker.on('drag', () => {
            emitNodePosition(marker.getLatLng());
            scheduleLines();
        });
        marker.on('dragend', () => {
            draggingNodeId = null;
            const { lat, lng } = marker.getLatLng();
            emit('node-moved', { id: node.id, latitude: lat, longitude: lng });
        });
        marker.addTo(nodeLayer);
        nodeMarkers.set(node.id, { marker, sig });
    }

    for (const [id, entry] of nodeMarkers) {
        if (seen.has(id)) continue;
        nodeLayer.removeLayer(entry.marker);
        nodeMarkers.delete(id);
    }
};

const renderPins = () => {
    if (!markerLayer) return;

    const seen = new Set();

    for (const pin of rawPins()) {
        if (!hasCoords(pin)) continue;

        const selected = pin.id === props.selectedId;
        if (!wantsDom(pin, selected, draggingPinId === pin.id)) continue;
        seen.add(pin.id);

        const unlocked = pin.locked === false;
        const title = pin.customer_name || pin.interface || `ONU #${pin.onu_id}`;
        const sig = `${selected}|${unlocked}|${pin.online}|${title}`;
        const entry = markers.get(pin.id);

        if (entry) {
            entry.marker.options.title = title;
            syncMarker(
                entry,
                sig,
                [pin.latitude, pin.longitude],
                unlocked,
                () => buildIcon(pin, selected),
                draggingPinId === pin.id,
            );
            continue;
        }

        const marker = L.marker([pin.latitude, pin.longitude], {
            icon: buildIcon(pin, selected),
            title,
            riseOnHover: true,
            draggable: unlocked,
        });
        marker.on('click', () => emit('select-pin', pin.id));
        marker.on('dragstart', () => (draggingPinId = pin.id));
        marker.on('drag', () => {
            emitPinPosition(marker.getLatLng());
            scheduleLines();
        });
        marker.on('dragend', () => {
            draggingPinId = null;
            const { lat, lng } = marker.getLatLng();
            emit('pin-moved', { id: pin.id, latitude: lat, longitude: lng });
        });
        marker.addTo(markerLayer);
        markers.set(pin.id, { marker, sig });
    }

    for (const [id, entry] of markers) {
        if (seen.has(id)) continue;
        markerLayer.removeLayer(entry.marker);
        markers.delete(id);
    }
};

// Mode titik: semua pin digambar sebagai lingkaran di satu kanvas (pane `kvDots`, di atas
// garis dan di bawah marker DOM). Dibangun ulang hanya saat data atau mode berubah — geser/
// zoom cukup digambar ulang oleh renderer kanvas.
let dotsDirty = true;
const renderDots = () => {
    if (!dotLayer) return;
    dotLayer.clearLayers();
    if (domMode) return;

    for (const pin of rawPins()) {
        if (!hasCoords(pin)) continue;
        L.circleMarker([pin.latitude, pin.longitude], {
            renderer: dotRenderer,
            radius: 4.5,
            color: '#ffffff',
            weight: 1,
            fillColor: pin.online ? ONLINE_COLOR : OFFLINE_COLOR,
            fillOpacity: 1,
            // Seperti marker DOM: klik titik tak ikut memicu klik peta (mode tambah pin).
            bubblingMouseEvents: false,
        })
            .on('click', () => emit('select-pin', pin.id))
            .addTo(dotLayer);
    }
    // ODP digambar belakangan supaya berada di atas titik ONU.
    for (const odp of rawOdps()) {
        if (!hasCoords(odp)) continue;
        L.circleMarker([odp.latitude, odp.longitude], {
            renderer: dotRenderer,
            radius: 6.5,
            color: '#ffffff',
            weight: 1.5,
            fillColor: odpColor(odp),
            fillOpacity: 1,
            // Seperti marker DOM: klik titik tak ikut memicu klik peta (mode tambah pin).
            bubblingMouseEvents: false,
        })
            .on('click', () => emit('select-odp', odp.id))
            .addTo(dotLayer);
    }
    // Catatan FTTH digambar di atas titik ONU.
    for (const record of rawFtthRecords()) {
        if (!hasCoords(record)) continue;
        L.circleMarker([record.latitude, record.longitude], {
            renderer: dotRenderer,
            radius: 5.5,
            color: '#ffffff',
            weight: 1.5,
            fillColor: FTTH_COLOR,
            fillOpacity: 1,
            bubblingMouseEvents: false,
        })
            .on('click', () => emit('select-ftth', record.id))
            .addTo(dotLayer);
    }
    // Node OTB/ODC di atas titik lain.
    for (const node of rawFtthNodes()) {
        if (!hasCoords(node)) continue;
        L.circleMarker([node.latitude, node.longitude], {
            renderer: dotRenderer,
            radius: 6,
            color: '#ffffff',
            weight: 1.5,
            fillColor: ftthColor(node),
            fillOpacity: 1,
            bubblingMouseEvents: false,
        })
            .on('click', () => emit('select-node', node.id))
            .addTo(dotLayer);
    }
};

// Hitung ulang batas layar & mode, lalu sinkronkan marker DOM (dipanggil saat `moveend` dan
// saat data berubah). Hitungan cuma perbandingan koordinat — murah walau ribuan pin.
const refreshView = () => {
    if (!map) return;
    viewBounds = map.getBounds().pad(VIEW_PAD);

    let visible = 0;
    for (const p of rawPins()) if (inView(p)) visible++;
    for (const o of rawOdps()) if (inView(o)) visible++;
    for (const f of rawFtthRecords()) if (inView(f)) visible++;
    for (const n of rawFtthNodes()) if (inView(n)) visible++;

    const nextDom = visible <= DOM_LIMIT;
    if (nextDom !== domMode) {
        domMode = nextDom;
        dotsDirty = true;
        renderLines();
    }

    renderPins();
    renderOdps();
    renderFtthRecords();
    renderNodes();
    if (dotsDirty) {
        dotsDirty = false;
        renderDots();
    }
};

const renderDraft = () => {
    if (!map) return;
    if (draftMarker) {
        map.removeLayer(draftMarker);
        draftMarker = null;
    }
    if (props.draft && props.draft.lat != null && props.draft.lng != null) {
        draftMarker = L.marker([props.draft.lat, props.draft.lng], {
            icon: L.divIcon({
                className: 'kv-onu-pin',
                html: '<span class="kv-onu-pin__draft"></span>',
                iconSize: [26, 26],
                iconAnchor: [13, 13],
            }),
            zIndexOffset: 1000,
        }).addTo(map);
    }
};

const applyCursor = () => {
    if (!mapEl.value) return;
    mapEl.value.style.cursor = props.addMode || props.cableDrawMode ? 'crosshair' : '';
};

onMounted(() => {
    const streets = googleLayer('m');
    const hybrid = googleLayer('y');
    const satellite = googleLayer('s');
    const terrain = googleLayer('p');
    const osm = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors',
    });

    map = L.map(mapEl.value, {
        center: [props.center.lat, props.center.lng],
        zoom: props.center.zoom ?? 11,
        layers: [osm],
        zoomControl: true,
        attributionControl: true,
    });

    // Kontrol layer & legenda dibuat ulang saat ganti bahasa (label Leaflet bukan reactive Vue).
    let layersControl = null;
    const addLayersControl = () => {
        if (layersControl) map.removeControl(layersControl);
        layersControl = L.control
            .layers(
                {
                    'Google Streets': streets,
                    [t('map.layer_satellite')]: satellite,
                    'Google Hybrid': hybrid,
                    'Google Terrain': terrain,
                    OpenStreetMap: osm,
                },
                {},
                { position: 'topright' },
            )
            .addTo(map);
    };
    addLayersControl();

    // Legenda status ONU (hijau/merah) + pin ODP kuning + pin FTTH ungu.
    const legendHtml = () => `
            <div class="kv-map-legend__title">${t('map.legend_title')}</div>
            <div><span style="background:${ONLINE_COLOR}"></span> ${t('map.legend_online')}</div>
            <div><span style="background:${OFFLINE_COLOR}"></span> ${t('map.legend_offline')}</div>
            <div><span class="kv-map-legend__odp" style="background:${ODP_COLOR}"></span> ${t('map.legend_odp')}</div>
            <div><span style="background:${ODC_COLOR}"></span> ${t('ftthnode.legend_odc')}</div>
            <div><span style="background:${OTB_COLOR}"></span> ${t('ftthnode.legend_otb')}</div>
            <div><span class="kv-map-legend__ftth" style="background:${FTTH_COLOR}"></span> ${t('map.legend_ftth')}</div>
            <div><span class="kv-map-legend__cable" style="background:${CABLE_COLORS.distribution}"></span> ${t('map.legend_cable')}</div>`;
    let legendDiv = null;
    const legend = L.control({ position: 'bottomright' });
    legend.onAdd = () => {
        legendDiv = L.DomUtil.create('div', 'kv-map-legend');
        legendDiv.innerHTML = legendHtml();
        return legendDiv;
    };
    legend.addTo(map);

    watch(locale, () => {
        if (legendDiv) legendDiv.innerHTML = legendHtml();
        addLayersControl();
    });

    // Urutan tambah menentukan z-order: garis kanvas → garis beranimasi → titik (pane sendiri,
    // di bawah markerPane) → pin ONU → pin ODP → pin FTTH.
    map.createPane('kvDots').style.zIndex = 450;
    lineRenderer = L.canvas({ padding: 0.5 });
    dotRenderer = L.canvas({ padding: 0.5, pane: 'kvDots' });
    lineLayer = L.layerGroup().addTo(map);
    flowLayer = L.layerGroup().addTo(map);
    // Kabel fisik di atas garis jalur logis, di bawah pin.
    cableLayer = L.layerGroup().addTo(map);
    spliceLayer = L.layerGroup().addTo(map);
    cableDraftLayer = L.layerGroup().addTo(map);
    dotLayer = L.layerGroup().addTo(map);
    markerLayer = L.layerGroup().addTo(map);
    odpLayer = L.layerGroup().addTo(map);
    ftthLayer = L.layerGroup().addTo(map);
    nodeLayer = L.layerGroup().addTo(map);

    map.on('click', (e) => {
        // Mode gambar kabel lebih dulu: klik menambah simpul, bukan menaruh pin.
        if (props.cableDrawMode) {
            const snapped = snapLatLng(e.latlng);
            emit('cable-click', { lat: snapped.lat, lng: snapped.lng });
            return;
        }
        if (props.addMode) {
            emit('map-click', { lat: e.latlng.lat, lng: e.latlng.lng });
        }
    });

    // Dobel-klik = selesai menggambar (zoom dobel dimatikan selama mode gambar).
    map.on('dblclick', (e) => {
        if (!props.cableDrawMode) return;
        L.DomEvent.preventDefault(e);
        emit('cable-finish');
    });

    // Jaga kartu detail tetap menempel di atas pin/ODP/FTTH saat peta digeser/zoom.
    map.on('move zoom resize', () => { emitPinPosition(); emitOdpPosition(); emitFtthPosition(); emitNodePosition(); emitCablePosition(); emitSplicePosition(); });
    // Marker DOM hanya untuk pin di layar — sinkronkan setiap kali geser/zoom selesai.
    map.on('moveend', refreshView);

    applyCursor();
    refreshView();
    renderLines();
    renderCables();
    renderSplices();
    renderCableDraft();
    renderDraft();
    emitPinPosition();
    emitOdpPosition();
    emitFtthPosition();
    emitNodePosition();
    emitCablePosition();
    emitSplicePosition();
    setTimeout(() => map && map.invalidateSize(), 200);
});

onBeforeUnmount(() => {
    if (lineFrame) {
        cancelAnimationFrame(lineFrame);
        lineFrame = null;
    }
    if (map) {
        map.remove();
        map = null;
    }
});

// Tanpa `deep`: Inertia selalu mengganti array prop utuh saat reload, dan watcher deep
// menelusuri ribuan objek (+ ONU di tiap ODP) di setiap pemicu.
const onDataChange = () => {
    dotsDirty = true;
    refreshView();
    renderLines();
};
watch(() => props.pins, () => { onDataChange(); emitPinPosition(); });
watch(() => props.odps, () => { onDataChange(); emitOdpPosition(); });
watch(() => props.ftthRecords, () => { onDataChange(); emitFtthPosition(); });
watch(() => props.ftthNodes, () => { onDataChange(); emitNodePosition(); });
watch(() => props.ftthNodeLinks, () => { onDataChange(); });
watch(() => props.ftthCables, () => { renderCables(); });
watch(() => props.ftthSplices, () => { renderSplices(); });
watch(() => props.selectedSpliceId, () => { renderSplices(); emitSplicePosition(); });
watch(() => props.cableDraft, () => { renderCableDraft(); }, { deep: true });
watch(() => props.cableDrawMode, (active) => {
    applyCursor();
    if (map) {
        if (active) map.doubleClickZoom.disable();
        else map.doubleClickZoom.enable();
    }
});
// Klik garis kabel mengubah `selectedCableId`. Posisi kartu detail WAJIB dikirim ulang:
// tanpanya induk tak pernah punya `cableCardPos` sehingga kartu tak dirender dan klik kabel
// terasa "tidak berfungsi" (berbeda dengan pin/ODP/titik temu yang sudah mengirim posisi).
watch(() => props.selectedCableId, () => { renderCables(); emitCablePosition(); });
watch(() => props.selectedNodeId, () => { renderNodes(); renderLines(); emitNodePosition(); });
watch(() => props.selectedId, () => { renderPins(); renderLines(); emitPinPosition(); });
watch(() => props.selectedOdpId, () => { renderOdps(); renderLines(); emitOdpPosition(); });
watch(() => props.selectedFtthId, () => { renderFtthRecords(); emitFtthPosition(); });
watch(() => props.draft, renderDraft, { deep: true });
watch(() => props.addMode, applyCursor);
watch(
    () => props.center,
    (c) => {
        if (map && c) map.setView([c.lat, c.lng], c.zoom ?? map.getZoom());
    },
    { deep: true },
);

// Diekspos agar induk bisa memusatkan peta ke pin terpilih.
defineExpose({
    // offsetY = jarak (px) pin di bawah pusat peta. Induk mengisinya setengah tinggi kartu detail,
    // jadi kartu + pin tampil utuh di tengah; 130 hanya cadangan bila tinggi kartu belum terukur.
    flyTo(lat, lng, zoom = 16, offsetY = 130) {
        if (!map) return;
        // Jangan zoom-out bila sudah lebih dekat.
        const targetZoom = Math.max(map.getZoom(), zoom);
        const pt = map.project([lat, lng], targetZoom).subtract([0, offsetY]);
        map.flyTo(map.unproject(pt, targetZoom), targetZoom);
    },
    // Geser tampilan (px, animasi) — dipakai induk agar kartu yang membesar tak keluar peta.
    panBy(dx, dy) {
        if (map) map.panBy([dx, dy]);
    },
});
</script>

<template>
    <div ref="mapEl" class="kv-onu-map"></div>
</template>

<style>
.kv-onu-map {
    height: 100%;
    width: 100%;
    border-radius: 0.75rem;
    background: rgb(var(--kv-slate-900));
}

/* Pin node FTTH (OTB/ODC) — kotak berlabel, bukan teardrop, supaya mudah dibedakan. */
.kv-node-pin {
    position: relative;
    width: 30px;
    height: 30px;
}

.kv-node-pin svg {
    display: block;
    filter: drop-shadow(0 1px 2px rgba(0, 0, 0, 0.5));
    transition: transform 0.15s ease;
}

.kv-node-pin--selected svg {
    transform: scale(1.16);
    filter: drop-shadow(0 0 6px rgba(34, 211, 238, 0.9)) drop-shadow(0 1px 2px rgba(0, 0, 0, 0.5));
}

/* Pin ONU — bentuk pin peta (teardrop) berwarna sesuai level RX. */
.kv-pin {
    position: relative;
    width: 26px;
    height: 26px;
}

.kv-pin svg {
    display: block;
    filter: drop-shadow(0 1px 2px rgba(0, 0, 0, 0.5));
    transform-origin: 50% 92%;
    transition: transform 0.15s ease;
}

.kv-pin--selected svg {
    transform: scale(1.18);
    filter: drop-shadow(0 0 5px rgba(56, 189, 248, 0.9)) drop-shadow(0 1px 2px rgba(0, 0, 0, 0.5));
}

/* Pin terbuka (bisa digeser) — cincin cyan putus-putus + kursor pindah. Dipakai
   pin ONU maupun pin ODP. */
.kv-pin--unlocked {
    cursor: move;
}

.kv-pin--unlocked::before {
    content: '';
    position: absolute;
    left: 50%;
    top: 11px;
    width: 26px;
    height: 26px;
    margin-left: -13px;
    margin-top: -13px;
    border-radius: 9999px;
    border: 2px dashed rgba(34, 211, 238, 0.9);
    animation: kv-pin-spin 6s linear infinite;
}

@keyframes kv-pin-spin {
    to {
        transform: rotate(360deg);
    }
}

/* Cincin pulsa merah di kepala pin untuk ONU offline. */
.kv-pin--offline::after {
    content: '';
    position: absolute;
    left: 50%;
    top: 11px;
    width: 16px;
    height: 16px;
    margin-left: -8px;
    margin-top: -8px;
    border-radius: 9999px;
    background: rgba(239, 68, 68, 0.55);
    z-index: -1;
    /* transform + opacity saja → dikerjakan compositor, tanpa repaint tiap frame
       (animasi box-shadow lama memaksa repaint untuk setiap pin offline). */
    animation: kv-pin-ripple 1.8s ease-out infinite;
    will-change: transform, opacity;
}

@keyframes kv-pin-ripple {
    0% {
        transform: scale(1);
        opacity: 0.8;
    }
    70%,
    100% {
        transform: scale(2.5);
        opacity: 0;
    }
}

@keyframes kv-pin-pulse {
    0% {
        box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.6);
    }
    70% {
        box-shadow: 0 0 0 12px rgba(239, 68, 68, 0);
    }
    100% {
        box-shadow: 0 0 0 0 rgba(239, 68, 68, 0);
    }
}

/* Pin ODP — teardrop (sama bentuk dgn pin ONU) + badge jumlah ONU terhubung. Warna isi
   pin & badge disuntik inline dari `odps.color`, jadi aksen di sini dijaga netral. */
.kv-odp-pin {
    position: relative;
    width: 26px;
    height: 26px;
}

.kv-odp-pin svg {
    display: block;
    filter: drop-shadow(0 1px 2px rgba(0, 0, 0, 0.55));
    transform-origin: 50% 92%;
    transition: transform 0.15s ease;
}

.kv-odp-pin--selected svg {
    transform: scale(1.18);
    filter: drop-shadow(0 0 5px rgba(255, 255, 255, 0.9)) drop-shadow(0 1px 2px rgba(0, 0, 0, 0.5));
}

.kv-odp-pin__badge {
    position: absolute;
    top: -5px;
    right: -3px;
    min-width: 15px;
    height: 15px;
    padding: 0 3px;
    border-radius: 9999px;
    /* Fallback; ditimpa inline mengikuti warna ODP + kontras teksnya. */
    background: #0f172a;
    border: 1px solid rgba(255, 255, 255, 0.75);
    color: #ffffff;
    font-size: 10px;
    font-weight: 700;
    line-height: 13px;
    text-align: center;
}

/* Pin Catatan FTTH — teardrop violet + ikon garis catatan. */
.kv-ftth-pin {
    position: relative;
    width: 26px;
    height: 26px;
    cursor: pointer;
}

.kv-ftth-pin svg {
    display: block;
    filter: drop-shadow(0 1px 2px rgba(0, 0, 0, 0.55));
    transform-origin: 50% 92%;
    transition: transform 0.15s ease;
}

.kv-ftth-pin--selected svg {
    transform: scale(1.18);
    filter: drop-shadow(0 0 5px rgba(167, 139, 250, 0.9)) drop-shadow(0 1px 2px rgba(0, 0, 0, 0.5));
}

/* Garis kabel dengan aliran animasi (arah pergerakan dash). Dipakai dua-duanya:
   ODP→ONU dan jalur perangkat OTB→ODC→ODP, supaya keduanya terbaca sebagai aliran
   yang bergerak, bukan garis mati. */
.kv-flow {
    stroke-dasharray: 7 7;
    animation: kv-flow-dash 0.9s linear infinite;
}

/* Tautan perangkat yang sedang dipilih (node/ODP aktif): aliran lebih menyala.
   Pola dash sengaja sama dengan `.kv-flow` supaya siklus animasi 14 px tetap mulus. */
.kv-flow--active {
    filter: drop-shadow(0 0 3px rgba(34, 211, 238, 0.75));
}

@keyframes kv-flow-dash {
    to {
        stroke-dashoffset: -14;
    }
}

/* Marker draft saat menempatkan pin baru. */
.kv-onu-pin__draft {
    display: block;
    width: 22px;
    height: 22px;
    border-radius: 9999px;
    background: rgba(56, 189, 248, 0.35);
    border: 2px dashed #38bdf8;
    animation: kv-pin-pulse 1.4s ease-out infinite;
}

.kv-map-legend {
    background: rgb(var(--kv-slate-900) / 0.92);
    border: 1px solid rgb(var(--kv-slate-400) / 0.25);
    border-radius: 0.5rem;
    padding: 0.5rem 0.65rem;
    font-size: 11px;
    color: rgb(var(--kv-slate-300));
    line-height: 1.6;
    backdrop-filter: blur(6px);
}

.kv-map-legend__title {
    font-weight: 600;
    color: rgb(var(--kv-slate-100));
    margin-bottom: 2px;
}

.kv-map-legend span {
    display: inline-block;
    width: 10px;
    height: 10px;
    border-radius: 9999px;
    margin-right: 5px;
    vertical-align: middle;
}

/* Penanda ODP di legend = kotak (samakan dgn bentuk pin ODP). */
.kv-map-legend__odp {
    border-radius: 2px !important;
}

/* Kabel di legend = garis pendek (bukan titik). */
.kv-map-legend__cable {
    height: 3px !important;
    border-radius: 2px !important;
}

/* Titik temu fiber (closure) — belah ketupat. */
.kv-splice-mark--selected {
    border-width: 3px;
    box-shadow: 0 0 0 3px rgba(34, 211, 238, 0.35), 0 0 10px rgba(34, 211, 238, 0.9);
}
.kv-splice-mark {
    display: block;
    width: 12px;
    height: 12px;
    margin: 1px;
    background: rgb(var(--kv-slate-900) / 0.9);
    border: 2px solid #22d3ee;
    transform: rotate(45deg);
    box-shadow: 0 0 6px rgba(34, 211, 238, 0.6);
}

/* Segmen rute yang bisa diklik untuk menyisipkan simpul (hanya garis draft, bukan semua
   elemen interaktif Leaflet). */
.kv-cable-draft-line {
    cursor: copy;
}

/* Simpul rute kabel yang sedang digambar. */
.kv-cable-vertex {
    display: block;
    width: 12px;
    height: 12px;
    border-radius: 3px;
    background: #0f172a;
    border: 2px solid #22d3ee;
    cursor: move;
    box-shadow: 0 0 6px rgba(34, 211, 238, 0.7);
}

/* Kontrol Leaflet — lewat token, jadi ikut tema (nilai gelap identik dengan
   heks lama; di tema terang jadi kartu putih bertinta gelap). */
.leaflet-control-layers,
.leaflet-bar {
    background: rgb(var(--kv-slate-900) / 0.92) !important;
    color: rgb(var(--kv-slate-200)) !important;
    border: 1px solid rgb(var(--kv-slate-400) / 0.25) !important;
}

.leaflet-control-layers-expanded {
    color: rgb(var(--kv-slate-200)) !important;
}

.leaflet-bar a {
    background: rgb(var(--kv-slate-900) / 0.92) !important;
    color: rgb(var(--kv-slate-200)) !important;
}

.leaflet-bar a:hover {
    background: rgb(var(--kv-slate-800) / 0.95) !important;
}

.leaflet-control-attribution {
    background: rgb(var(--kv-slate-900) / 0.7) !important;
    color: rgb(var(--kv-slate-400)) !important;
}

.leaflet-control-attribution a {
    color: rgb(var(--kv-sky-300)) !important;
}
</style>
