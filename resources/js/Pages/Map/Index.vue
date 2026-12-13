<script setup>
import AddPinModal from '@/Components/Map/AddPinModal.vue';
import CableCorePicker from '@/Components/Map/CableCorePicker.vue';
import CableDetailCard from '@/Components/Map/CableDetailCard.vue';
import CableModal from '@/Components/Map/CableModal.vue';
import SpliceDetailCard from '@/Components/Map/SpliceDetailCard.vue';
import SpliceModal from '@/Components/Map/SpliceModal.vue';
import FtthRecordDetailCard from '@/Components/Map/FtthRecordDetailCard.vue';
import KmlToolbar from '@/Components/Map/KmlToolbar.vue';
import NodeDetailCard from '@/Components/Ftth/NodeDetailCard.vue';
import OdpDetailCard from '@/Components/Map/OdpDetailCard.vue';
import PinDetailCard from '@/Components/Map/PinDetailCard.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { AlertTriangle, Boxes, Cable, Crosshair, FileText, Layers, Link2, MapPin, Network, Search, Server, Undo2, Waypoints, Wifi, X } from '@lucide/vue';
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

// Lazy-load peta Leaflet (chunk async) agar key manifest Inertia tidak hilang saat build.
const OnuMap = defineAsyncComponent(() => import('@/Components/Map/OnuMap.vue'));

const props = defineProps({
    pins: { type: Array, default: () => [] },
    odps: { type: Array, default: () => [] },
    ftth_records: { type: Array, default: () => [] },
    ftth_nodes: { type: Array, default: () => [] },
    ftth_node_links: { type: Array, default: () => [] },
    ftth_cables: { type: Array, default: () => [] },
    ftth_splices: { type: Array, default: () => [] },
    olts: { type: Array, default: () => [] },
    onus: { type: Array, default: () => [] },
    default_center: { type: Object, default: () => ({ lat: -6.7559, lng: 111.0381, zoom: 11 }) },
    placement: { type: Object, default: null },
    focus_pin_id: { type: [Number, null], default: null },
    focus_odp_id: { type: [Number, null], default: null },
    focus_ftth_id: { type: [Number, null], default: null },
    focus_node_id: { type: [Number, null], default: null },
    focus_cable_id: { type: [Number, null], default: null },
    // Dibuka dari halaman Kabel dengan «Gambar kabel baru» → langsung mode gambar.
    start_cable_draw: { type: Boolean, default: false },
    // Kode warna serat standar (TIA-598) dari server — jangan diduplikasi di klien.
    fiber_palette: { type: Array, default: () => [] },
    // Palet warna pin ODP (sumber: App\Support\OdpColors di server).
    odp_color_palette: { type: Array, default: () => [] },
    // Impor KML = penulisan massal → hanya admin (rute `map.kml.*` bergerbang `role:admin`).
    can_import_kml: { type: Boolean, default: false },
    // Menggambar kabel = penulisan koordinat massal → peran lapangan, akun demo ditolak.
    can_draw_cables: { type: Boolean, default: false },
});

const page = usePage();
const flash = computed(() => page.props.flash ?? {});

const mapRef = ref(null);
const addMode = ref(false);
const draftCoords = ref(null);
const addModalOpen = ref(false);
const presetForModal = ref(null);
const selectedPinId = ref(null);
const cardPos = ref(null); // posisi piksel pin terpilih (untuk menempel kartu detail di atasnya)
const selectedOdpId = ref(null);
const odpCardPos = ref(null);
const selectedFtthId = ref(null);
const ftthCardPos = ref(null);
const selectedNodeId = ref(null);
const nodeCardPos = ref(null);
// Kabel FTTH: gambar rute di peta → modal atribut; klik garis → kartu detail.
const cableDrawMode = ref(false);
const cableDraft = ref([]);
const cableModalOpen = ref(false);
const cableEditing = ref(null);
const selectedCableId = ref(null);
const cableCardPos = ref(null);

// Mode «Hubungkan»: klik kabel A → pilih core → klik kabel/perangkat tujuan → simpan sambungan.
const connectMode = ref(false);
const connectA = ref(null);
const connectB = ref(null);
const connectPoint = ref(null);
const corePicker = ref({ show: false, side: 'a', cable: null });
const spliceModalOpen = ref(false);
const selectedSpliceId = ref(null);
const spliceCardPos = ref(null);
const editingSplice = ref(null);

const selectedPin = computed(() => props.pins.find((p) => p.id === selectedPinId.value) ?? null);
const selectedOdp = computed(() => props.odps.find((o) => o.id === selectedOdpId.value) ?? null);
const selectedFtth = computed(() => props.ftth_records.find((r) => Number(r.id) === Number(selectedFtthId.value)) ?? null);
const selectedNode = computed(() => props.ftth_nodes.find((n) => Number(n.id) === Number(selectedNodeId.value)) ?? null);
const selectedCable = computed(() => props.ftth_cables.find((c) => Number(c.id) === Number(selectedCableId.value)) ?? null);
const selectedSplice = computed(() => props.ftth_splices.find((item) => Number(item.id) === Number(selectedSpliceId.value)) ?? null);

// Jumlah ODP se-PON-port dgn ODP terpilih — dipakai label saklar "terapkan ke satu port"
// di modal warna (warna ODP normalnya seragam per port).
const selectedOdpPortCount = computed(() => {
    const odp = selectedOdp.value;
    if (!odp || odp.slot == null || odp.port == null) return 1;

    return props.odps.filter(
        (o) => o.snmp_olt_id === odp.snmp_olt_id && o.slot === odp.slot && o.port === odp.port,
    ).length;
});

// Kartu detail diposisikan absolut di atas pin; ikut bergeser saat peta dipan/zoom.
const cardStyle = computed(() =>
    cardPos.value
        ? { left: `${cardPos.value.x}px`, top: `${cardPos.value.y}px` }
        : {},
);
const odpCardStyle = computed(() =>
    odpCardPos.value
        ? { left: `${odpCardPos.value.x}px`, top: `${odpCardPos.value.y}px` }
        : {},
);
const ftthCardStyle = computed(() =>
    ftthCardPos.value
        ? { left: `${ftthCardPos.value.x}px`, top: `${ftthCardPos.value.y}px` }
        : {},
);
const nodeCardStyle = computed(() =>
    nodeCardPos.value
        ? { left: `${nodeCardPos.value.x}px`, top: `${nodeCardPos.value.y}px` }
        : {},
);
const cableCardStyle = computed(() =>
    cableCardPos.value
        ? { left: `${cableCardPos.value.x}px`, top: `${cableCardPos.value.y}px` }
        : {},
);
const spliceCardStyle = computed(() =>
    spliceCardPos.value
        ? { left: `${spliceCardPos.value.x}px`, top: `${spliceCardPos.value.y}px` }
        : {},
);

// Ujung bawah kartu berjarak 34 px di atas ujung pin (lihat .kv-pin-popup). Saat pin dipilih
// peta digeser supaya kartu + pin tampil utuh di tengah area peta, bukan terpotong di atas.
const POPUP_GAP = 34;
const EDGE = 12;

const mapBox = ref(null);
const pinCardEl = ref(null);
const odpCardEl = ref(null);
const ftthCardEl = ref(null);
const nodeCardEl = ref(null);
const boxHeight = ref(0);

// Kartu tak boleh lebih tinggi dari peta; sisanya di-scroll di dalam kartu.
const cardMaxHeight = computed(() =>
    boxHeight.value ? `${Math.max(160, boxHeight.value - POPUP_GAP - EDGE * 2)}px` : null,
);

const waitFor = async (getter, tries = 5) => {
    for (let i = 0; i < tries && !getter(); i++) await nextTick();

    return getter();
};

const lastCardHeight = new WeakMap();
let centeringAt = 0;

// Pin ditaruh di bawah pusat peta sejauh setengah (tinggi kartu + jarak) → blok kartu+pin di tengah.
const centerOnCard = async (item, cardEl) => {
    centeringAt = Date.now();
    await nextTick(); // isi kartu pin/ODP baru sudah dirender sebelum diukur
    const map = await waitFor(() => mapRef.value);
    const el = await waitFor(() => cardEl.value);
    if (!map || !item) return;

    const h = el?.offsetHeight ?? 0;
    if (el) lastCardHeight.set(el, h);
    map.flyTo(item.latitude, item.longitude, 16, h ? (h + POPUP_GAP) / 2 : 130);
};

// Kartu yang membesar selagi terbuka (mis. form ubah nama) digeser turun seperlunya agar tak
// keluar dari atas peta. Ukuran awal & perubahan selama animasi pemusatan diabaikan — itu urusan
// centerOnCard (panBy di tengah flyTo membatalkan animasinya).
const keepCardInView = (el) => {
    if (Date.now() - centeringAt < 1500) return;

    const pos = el === pinCardEl.value ? cardPos.value : el === odpCardEl.value ? odpCardPos.value : el === ftthCardEl.value ? ftthCardPos.value : el === nodeCardEl.value ? nodeCardPos.value : null;
    if (!pos || !mapRef.value) return;

    const top = pos.y - POPUP_GAP - el.offsetHeight;
    if (top < EDGE) mapRef.value.panBy(0, top - EDGE);
};

let resizeObserver = null;
onMounted(() => {
    resizeObserver = new ResizeObserver((entries) => {
        for (const { target } of entries) {
            if (target === mapBox.value) {
                boxHeight.value = target.clientHeight;
                continue;
            }
            const prev = lastCardHeight.get(target);
            lastCardHeight.set(target, target.offsetHeight);
            if (prev != null && target.offsetHeight > prev) keepCardInView(target);
        }
    });
    if (mapBox.value) resizeObserver.observe(mapBox.value);
    document.addEventListener('mousedown', onDocumentMouseDown);
});
onBeforeUnmount(() => {
    resizeObserver?.disconnect();
    document.removeEventListener('mousedown', onDocumentMouseDown);
});
watch([pinCardEl, odpCardEl, ftthCardEl, nodeCardEl], ([pinEl, odpEl, ftthEl, nodeEl], [oldPin, oldOdp, oldFtth, oldNode]) => {
    if (!resizeObserver) return;
    const current = [pinEl, odpEl, ftthEl, nodeEl];
    for (const el of [oldPin, oldOdp, oldFtth, oldNode]) if (el && !current.includes(el)) resizeObserver.unobserve(el);
    for (const el of current) if (el) resizeObserver.observe(el);
});

// Fokus dari halaman lain ("Lihat di Peta"): dipusatkan begitu kartunya pertama kali muncul.
let pendingCenter = null;
watch(cardPos, (pos) => {
    if (pos && pendingCenter === 'pin') {
        pendingCenter = null;
        centerOnCard(selectedPin.value, pinCardEl);
    }
});
watch(odpCardPos, (pos) => {
    if (pos && pendingCenter === 'odp') {
        pendingCenter = null;
        centerOnCard(selectedOdp.value, odpCardEl);
    }
});
watch(ftthCardPos, (pos) => {
    if (pos && pendingCenter === 'ftth') {
        pendingCenter = null;
        centerOnCard(selectedFtth.value, ftthCardEl);
    }
});
watch(nodeCardPos, (pos) => {
    if (pos && pendingCenter === 'node') {
        pendingCenter = null;
        centerOnCard(selectedNode.value, nodeCardEl);
    }
});

const closeDetail = () => {
    selectedPinId.value = null;
    cardPos.value = null;
};

const closeOdpDetail = () => {
    selectedOdpId.value = null;
    odpCardPos.value = null;
};

const closeFtthDetail = () => {
    selectedFtthId.value = null;
    ftthCardPos.value = null;
};

const closeNodeDetail = () => {
    selectedNodeId.value = null;
    nodeCardPos.value = null;
};

const closeCableDetail = () => {
    selectedCableId.value = null;
    cableCardPos.value = null;
};

const closeSpliceDetail = () => {
    selectedSpliceId.value = null;
    spliceCardPos.value = null;
};

const onSelectSplice = (id) => {
    closeDetail();
    closeOdpDetail();
    closeFtthDetail();
    closeNodeDetail();
    closeCableDetail();
    selectedSpliceId.value = id;
};

// Ubah titik temu dari kartunya (bentuk ujung disamakan dengan yang dipakai modal).
const editSplice = (splice) => {
    editingSplice.value = {
        ...splice,
        a: {
            cable_id: splice.a_cable_id,
            core_no: splice.a_core_no,
            node_id: splice.a_node_id,
            node_port_no: splice.a_node_port_no,
        },
        b: {
            cable_id: splice.b_cable_id,
            core_no: splice.b_core_no,
            node_id: splice.b_node_id,
            node_port_no: splice.b_node_port_no,
        },
    };
    spliceModalOpen.value = true;
};

const onSpliceModalSaved = () => {
    spliceModalOpen.value = false;
    editingSplice.value = null;
    onSpliceSaved();
};

/*
 * Kabel FTTH: menggambar rute di peta (klik = simpul, dobel-klik = selesai), lalu mengisi
 * atributnya di modal. Rute yang sudah ada bisa diubah lewat tombol «Ubah» di kartu detail:
 * simpulnya dimuat ke draft, digeser/ditambah di peta, lalu disimpan.
 */
const cableFormGeometry = computed(() => {
    if (cableEditing.value) {
        return (cableEditing.value.geometry ?? []).map(([lng, lat]) => ({ lat, lng }));
    }

    return cableDraft.value;
});

const startCableDraw = () => {
    if (!['all', 'cable'].includes(activeFilter.value)) activeFilter.value = 'all';
    closeDetail();
    closeOdpDetail();
    closeFtthDetail();
    closeNodeDetail();
    closeCableDetail();
    cableEditing.value = null;
    cableDraft.value = [];
    cableDrawMode.value = true;
};

const cancelCableDraw = () => {
    cableDrawMode.value = false;
    cableDraft.value = [];
    cableEditing.value = null;
    cableModalOpen.value = false;
};

const onCableClick = ({ lat, lng }) => {
    // Dobel-klik (selesai) ikut memicu satu klik lagi; titik yang hampir sama dibuang.
    const last = cableDraft.value[cableDraft.value.length - 1];
    if (last && Math.abs(last.lat - lat) < 1e-7 && Math.abs(last.lng - lng) < 1e-7) return;
    cableDraft.value = [...cableDraft.value, { lat, lng }];
};

const onCableVertexMoved = ({ index, lat, lng }) => {
    const next = [...cableDraft.value];
    if (!next[index]) return;
    next[index] = { lat, lng };
    cableDraft.value = next;
};

const onCableVertexInsert = ({ index, lat, lng }) => {
    const next = [...cableDraft.value];
    // `index` = posisi sisip (setelah simpul ke-index-1) dari segmen yang diklik.
    next.splice(Math.max(0, Math.min(index, next.length)), 0, { lat, lng });
    cableDraft.value = next;
};

const onCableVertexRemove = ({ index }) => {
    const next = [...cableDraft.value];
    next.splice(index, 1);
    cableDraft.value = next;
};

const undoLastCablePoint = () => {
    cableDraft.value = cableDraft.value.slice(0, -1);
};

const finishCableDraw = () => {
    if (cableDraft.value.length < 2) return;
    cableModalOpen.value = true;
};

const editCable = (cable) => {
    cableEditing.value = cable;
    cableDraft.value = (cable.geometry ?? []).map(([lng, lat]) => ({ lat, lng }));
    cableDrawMode.value = true;
    cableModalOpen.value = true;
};

// Menutup modal saat mengubah rute = membatalkan perubahan rute (draft dibuang), supaya
// simpul hasil suntingan tak tertinggal di peta tanpa tersimpan.
const closeCableModal = () => {
    cableModalOpen.value = false;
    if (cableEditing.value) cancelCableDraw();
};

const onCableSaved = () => {    cableModalOpen.value = false;
    cableDrawMode.value = false;
    cableDraft.value = [];
    cableEditing.value = null;
    router.reload({
        only: ['ftth_cables', 'flash'],
        preserveScroll: true,
        preserveState: true,
    });
};

const onSelectCable = (id) => {
    closeDetail();
    closeOdpDetail();
    closeFtthDetail();
    closeNodeDetail();
    closeSpliceDetail();
    selectedCableId.value = id;
};

/*
 * Menghubungkan kabel (titik temu fiber). Alur di peta:
 *  1. «Hubungkan» → klik garis kabel pertama → pilih core (kisi warna serat),
 *  2. klik kabel kedua → pilih core-nya, ATAU klik perangkat OTB/ODC/ODP (port opsional),
 *  3. modal sambungan: jenis, nama closure, redaman, dan (opsional) catatan FTTH di titik itu.
 * Koordinat titik temu diambil dari klik pada kabel kedua / perangkat.
 */
const spliceCables = computed(() => props.ftth_cables.map((cable) => ({
    id: cable.id,
    code: cable.code,
    core_count: cable.core_count,
})));

const spliceNodes = computed(() => [
    ...props.ftth_nodes.map((node) => ({
        id: node.id,
        name: node.name,
        type: node.type,
        type_label: node.type_label,
        port_count: node.port_count ?? null,
    })),
    ...props.odps.map((odp) => ({
        id: odp.id,
        name: odp.name,
        type: 'odp',
        type_label: t('nav.odp'),
        port_count: null,
    })),
]);

const SPLICE_POINT_KINDS = [
    { value: 'closure', label: 'Closure gantung' },
    { value: 'handhole', label: 'Handhole / manhole' },
    { value: 'rack', label: 'Rak / ODF di POP' },
    { value: 'splitter_box', label: 'Kotak splitter' },
    { value: 'pole', label: 'Tiang' },
    { value: 'other', label: 'Lainnya' },
];

const SPLICE_KINDS = [
    { value: 'splice', label: 'Sambungan (fusion)' },
    { value: 'connector', label: 'Konektor mekanik' },
    { value: 'splitter', label: 'Splitter' },
    { value: 'patch', label: 'Patch / terminasi' },
];

const startConnect = () => {
    // Garis kabel hanya digambar pada saringan «Semua» / «Kabel»; kalau peta sedang
    // disaring ke jenis lain, klik kabel tak akan pernah kena.
    if (!['all', 'cable'].includes(activeFilter.value)) activeFilter.value = 'all';
    closeDetail();
    closeOdpDetail();
    closeFtthDetail();
    closeNodeDetail();
    closeCableDetail();
    cancelCableDraw();
    connectA.value = null;
    connectB.value = null;
    connectPoint.value = null;
    connectMode.value = true;
};

const cancelConnect = () => {
    connectMode.value = false;
    connectA.value = null;
    connectB.value = null;
    connectPoint.value = null;
    corePicker.value = { show: false, side: 'a', cable: null };
    spliceModalOpen.value = false;
};

const onCableClicked = ({ id, lat, lng }) => {
    if (!connectMode.value) {
        onSelectCable(id);

        return;
    }

    const cable = props.ftth_cables.find((item) => Number(item.id) === Number(id));
    if (!cable) return;

    if (!connectA.value) {
        connectPoint.value = { lat, lng };
        corePicker.value = { show: true, side: 'a', cable };

        return;
    }

    // Kabel yang sama tidak bisa disambung ke dirinya sendiri.
    if (Number(connectA.value.cableId) === Number(cable.id)) return;

    connectPoint.value = { lat, lng };
    corePicker.value = { show: true, side: 'b', cable };
};

const onCorePicked = ({ core, color }) => {
    const picker = corePicker.value;
    if (!picker.cable) return;

    const chosen = {
        cableId: picker.cable.id,
        code: picker.cable.code,
        core,
        color,
    };

    corePicker.value = { show: false, side: 'a', cable: null };

    if (picker.side === 'a') {
        connectA.value = chosen;

        return;
    }

    connectB.value = { type: 'cable', ...chosen };
    spliceModalOpen.value = true;
};

// Perangkat tujuan (OTB/ODC/ODP) — hanya saat mode hubungkan & kabel pertama sudah dipilih.
const onConnectNode = (id) => {
    const node = spliceNodes.value.find((item) => Number(item.id) === Number(id));
    if (!node) return;

    connectB.value = { type: 'node', nodeId: node.id, name: node.name, port_count: node.port_count };
    connectPoint.value = null;
    spliceModalOpen.value = true;
};

const onSpliceSaved = () => {
    spliceModalOpen.value = false;
    cancelConnect();
    router.reload({
        only: ['ftth_cables', 'ftth_splices', 'flash'],
        preserveScroll: true,
        preserveState: true,
    });
};

// Ujung yang dikirim ke modal (bentuk API: cable_id/core_no atau node_id/node_port_no).
const spliceEndA = computed(() => (connectA.value
    ? { type: 'cable', cable_id: connectA.value.cableId, core_no: connectA.value.core }
    : null));
const spliceEndB = computed(() => {
    if (!connectB.value) return null;

    return connectB.value.type === 'cable'
        ? { type: 'cable', cable_id: connectB.value.cableId, core_no: connectB.value.core }
        : { type: 'node', node_id: connectB.value.nodeId };
});

const connectHint = computed(() => {
    if (!connectA.value) return t('map.splice_connect_step1');

    const label = `${connectA.value.code} #${connectA.value.core}`;

    return connectB.value
        ? t('map.splice_connect_ready', { a: label })
        : t('map.splice_connect_step2', { a: label });
});

/*
 * Pencarian cepat ODP & ONU di peta. Data pin/ODP sudah dimuat penuh untuk peta, jadi
 * pencocokan dilakukan di browser (tanpa request): nama, interface, serial, OLT, alamat,
 * telepon, dan catatan. Hasil diklik → peta terbang ke titiknya dan kartu detailnya dibuka
 * lewat jalur yang sama dengan klik pin (onSelectPin / onSelectOdp).
 */
const searchBox = ref(null);
const searchQuery = ref('');
const searchOpen = ref(false);
const searchActive = ref(0);

const normalizeText = (value) => String(value ?? '').toLocaleLowerCase('id');

const searchMatches = computed(() => {
    const q = normalizeText(searchQuery.value.trim());
    if (q.length < 2) return [];

    const rows = [];

    for (const odp of props.odps) {
        const name = odp.name ?? '';
        const fields = [name, odp.olt_name, odp.notes, `odp ${name}`, odp.slot != null && odp.port != null ? `${odp.slot}/${odp.port}` : null];
        if (!fields.some((field) => normalizeText(field).includes(q))) continue;

        const normalizedName = normalizeText(name);
        const port = odp.slot != null && odp.port != null ? `Port ${odp.slot}/${odp.port}` : null;
        const connected = (odp.onus ?? []).length;

        rows.push({
            key: `odp-${odp.id}`,
            type: 'odp',
            id: odp.id,
            rank: normalizedName === q ? 0 : normalizedName.startsWith(q) ? 1 : 2,
            name: name || `ODP #${odp.id}`,
            meta: [odp.olt_name, port, connected ? `${connected} ONU` : null].filter(Boolean).join(' · '),
            online: null,
        });
    }

    for (const node of props.ftth_nodes) {
        const name = node.name ?? '';
        const fields = [name, node.code, node.olt_name, node.notes, node.type_label, node.upstream_label];
        if (!fields.some((field) => normalizeText(field).includes(q))) continue;

        const normalizedName = normalizeText(name);
        const port = node.slot != null && node.port != null ? `Port ${node.slot}/${node.port}` : node.upstream_label;

        rows.push({
            key: `node-${node.id}`,
            type: 'node',
            typeCode: node.type,
            id: node.id,
            rank: normalizedName === q ? 0 : normalizedName.startsWith(q) ? 1 : 2,
            name: name || `${node.type_label} #${node.id}`,
            meta: [node.type_label, node.olt_name, port, node.parent?.name ? `induk ${node.parent.name}` : null].filter(Boolean).join(' · '),
            online: null,
        });
    }

    for (const pin of props.pins) {
        const name = pin.customer_name || pin.onu_name || pin.interface || pin.serial_number || `ONU #${pin.onu_id}`;
        const fields = [name, pin.customer_name, pin.onu_name, pin.interface, pin.serial_number, pin.olt_name, pin.address, pin.phone, pin.notes];
        if (!fields.some((field) => normalizeText(field).includes(q))) continue;

        const normalizedName = normalizeText(name);

        rows.push({
            key: `pin-${pin.id}`,
            type: 'pin',
            id: pin.id,
            rank: normalizedName === q ? 0 : normalizedName.startsWith(q) ? 1 : 2,
            name,
            meta: [pin.interface, pin.olt_name].filter(Boolean).join(' · '),
            online: Boolean(pin.online),
        });
    }

    for (const record of props.ftth_records) {
        const title = record.title ?? '';
        const fields = [title, record.description, record.address, record.category, record.creator_name, `ftth ${title}`];
        if (!fields.some((field) => normalizeText(field).includes(q))) continue;

        const normalizedTitle = normalizeText(title);

        rows.push({
            key: `ftth-${record.id}`,
            type: 'ftth',
            id: record.id,
            rank: normalizedTitle === q ? 0 : normalizedTitle.startsWith(q) ? 1 : 2,
            name: title || `Catatan FTTH #${record.id}`,
            meta: [record.category, record.creator_name, record.record_date].filter(Boolean).join(' · '),
            online: null,
        });
    }

    // Nama yang persis/berawalan sama naik; pada peringkat sama ODP tampil lebih dulu.
    rows.sort((a, b) => a.rank - b.rank || a.type.localeCompare(b.type));

    return rows;
});

// Batasi baris yang dirender (pencarian 2 huruf bisa mencocokkan ribuan ONU); jumlah total
// tetap ditampilkan di kepala daftar.
const SEARCH_RENDER_LIMIT = 25;
const searchResults = computed(() => searchMatches.value.slice(0, SEARCH_RENDER_LIMIT));

watch(searchQuery, () => {
    searchActive.value = 0;
    searchOpen.value = searchQuery.value.trim().length >= 2;
});

const moveSearch = (step) => {
    if (!searchResults.value.length) return;
    searchOpen.value = true;
    searchActive.value = (searchActive.value + step + searchResults.value.length) % searchResults.value.length;
};

const pickSearchResult = (result) => {
    searchOpen.value = false;

    // Saringan dikembalikan ke «Semua» lebih dulu supaya hasil pencarian yang tadinya
    // tersembunyi (beda OLT/jenis) langsung tampil saat peta terbang ke titiknya.
    activeFilter.value = 'all';
    oltFilter.value = 'all';

    if (result.type === 'odp') onSelectOdp(result.id);
    else if (result.type === 'ftth') onSelectFtth(result.id);
    else if (result.type === 'node') onSelectNode(result.id);
    else onSelectPin(result.id);
};

const onSearchEnter = () => {
    const result = searchResults.value[searchActive.value];
    if (result) pickSearchResult(result);
};

const clearSearch = () => {
    searchQuery.value = '';
    searchOpen.value = false;
    searchActive.value = 0;
};

// Klik di luar kotak pencarian menutup daftar hasil.
const onDocumentMouseDown = (event) => {
    if (searchBox.value && !searchBox.value.contains(event.target)) searchOpen.value = false;
};

const onlineCount = computed(() => props.pins.filter((p) => p.online).length);

// Pilihan perangkat untuk menautkan catatan penjaluran: OTB/ODC (payload `ftth_nodes`)
// digabung dengan ODP (payload `odps`, dikirim terpisah).
const nodeOptions = computed(() => [
    ...props.ftth_nodes.map((node) => ({ id: node.id, name: node.name, type: node.type, type_label: node.type_label })),
    ...props.odps.map((odp) => ({ id: odp.id, name: odp.name, type: 'odp', type_label: t('nav.odp') })),
].sort((a, b) => a.name.localeCompare(b.name, 'id')));

// Rute `otb.store`/`odc.store` dibatasi admin/operator/partner dan tertutup di mode demo.
const canAddNode = computed(() => {
    const user = page.props.auth?.user;
    if (!user || page.props.auth?.can?.is_demo) return false;

    return ['admin', 'operator', 'partner'].includes(user.role);
});

/*
 * Saringan tampilan peta — mencakup jenis objek (Semua,
 * Gangguan saja, ODP saja, ONU saja, Penjaluran saja), dengan OTB dan ODC dipisah karena
 * peta web menampilkan keduanya. Penyaringan dikerjakan di browser: payload server tetap
 * utuh, jadi kartu detail ODP tetap memuat SELURUH ONU-nya, bukan hanya yang lolos
 * saringan. Garis kabel ODP→ONU ikut tergambar dari payload yang sama.
 */
const MAP_FILTERS = [
    { key: 'all', label: 'map.filter_all', icon: Layers },
    { key: 'problems', label: 'map.filter_problems', icon: AlertTriangle },
    { key: 'otb', label: 'map.filter_otb', icon: Server },
    { key: 'odc', label: 'map.filter_odc', icon: Boxes },
    { key: 'odp', label: 'map.filter_odp', icon: Waypoints },
    { key: 'onu', label: 'map.filter_onu', icon: Wifi },
    { key: 'cable', label: 'map.filter_cable', icon: Cable },
    { key: 'ftth', label: 'map.filter_ftth', icon: FileText },
];

const activeFilter = ref('all');
const oltFilter = ref('all');

// Setelah impor KML menulis koordinat/pin/perangkat baru, muat ulang titik peta saja.
const onKmlApplied = () => router.reload({
    only: ['pins', 'odps', 'ftth_nodes', 'ftth_node_links', 'ftth_cables', 'ftth_records', 'flash'],
    preserveScroll: true,
    preserveState: true,
});

// Saringan OLT: titik tanpa OLT (OTB berdiri sendiri, catatan lapangan) tetap tampil di
// semua pilihan OLT — sama dengan perilaku aplikasi Android.
const inOltScope = (item) => oltFilter.value === 'all'
    || item.snmp_olt_id == null
    || Number(item.snmp_olt_id) === Number(oltFilter.value);

// «Gangguan» = ONU yang sedang tidak online (LOS, listrik padam, atau nonaktif). Sama
// dengan warna merah pin di peta.
const isProblemOnu = (onu) => ! onu.online;
const odpHasProblem = (odp) => (odp.onus ?? []).some(isProblemOnu);

const scopedPins = computed(() => props.pins.filter(inOltScope));
const scopedOdps = computed(() => props.odps.filter(inOltScope));
const scopedNodes = computed(() => props.ftth_nodes.filter(inOltScope));
const scopedRecords = computed(() => props.ftth_records.filter(inOltScope));
const scopedCables = computed(() => props.ftth_cables.filter(inOltScope));

// Pin OTB dan ODC berbagi satu payload (`ftth_nodes`), jadi disaring per `type`.
const nodesOfType = (type) => scopedNodes.value.filter((node) => node.type === type);

const filteredPins = computed(() => {
    if (!['all', 'problems', 'onu'].includes(activeFilter.value)) return [];

    return activeFilter.value === 'problems' ? scopedPins.value.filter(isProblemOnu) : scopedPins.value;
});

const filteredOdps = computed(() => {
    if (!['all', 'problems', 'odp'].includes(activeFilter.value)) return [];

    return activeFilter.value === 'problems' ? scopedOdps.value.filter(odpHasProblem) : scopedOdps.value;
});

const filteredNodes = computed(() => {
    if (activeFilter.value === 'all') return scopedNodes.value;
    if (activeFilter.value === 'otb' || activeFilter.value === 'odc') return nodesOfType(activeFilter.value);

    return [];
});

const filteredRecords = computed(() => (['all', 'ftth'].includes(activeFilter.value) ? scopedRecords.value : []));

// Kabel ikut tampil di «Semua» dan pada saringannya sendiri. Saat menyaring jenis lain
// (mis. ODP saja) rutenya disembunyikan supaya peta tidak penuh garis.
const filteredCables = computed(() => (['all', 'cable'].includes(activeFilter.value) ? scopedCables.value : []));

// Angka di tiap tombol saringan — dihitung pada cakupan OLT yang sedang dipilih.
const filterCounts = computed(() => ({
    all: scopedPins.value.length + scopedOdps.value.length + scopedNodes.value.length + scopedRecords.value.length + scopedCables.value.length,
    problems: scopedPins.value.filter(isProblemOnu).length + scopedOdps.value.filter(odpHasProblem).length,
    otb: nodesOfType('otb').length,
    odc: nodesOfType('odc').length,
    odp: scopedOdps.value.length,
    onu: scopedPins.value.length,
    cable: scopedCables.value.length,
    ftth: scopedRecords.value.length,
}));

const visiblePoints = computed(() =>
    filteredPins.value.length + filteredOdps.value.length + filteredNodes.value.length + filteredRecords.value.length + filteredCables.value.length,
);

// Titik yang sedang dibuka bisa tersembunyi setelah saringan diganti — tutup kartunya.
const setFilter = (key) => {
    if (activeFilter.value === key) return;
    activeFilter.value = key;
    closeDetail();
    closeOdpDetail();
    closeFtthDetail();
    closeNodeDetail();
    closeCableDetail();
};

const setOltFilter = () => {
    closeDetail();
    closeOdpDetail();
    closeFtthDetail();
    closeNodeDetail();
};

const resetFilters = () => {
    activeFilter.value = 'all';
    oltFilter.value = 'all';
    setOltFilter();
};


// Daftar ONU (prop optional di server, ±4.500 baris) tidak ikut saat peta dibuka — baru
// diambil begitu pengguna masuk mode tambah pin, supaya halaman peta ringan.
const onusLoading = ref(false);
const ensureOnus = () => {
    if (props.onus.length || onusLoading.value) return;
    onusLoading.value = true;
    router.reload({ only: ['onus'], onFinish: () => (onusLoading.value = false) });
};

// Mode placement dari Port ONUs ("klik langsung di map") — buka peta siap tempel pin ONU tsb.
// Atau fokus ke pin/ODP/FTTH tertentu ("Lihat di Peta") — langsung buka kartu detailnya.
const applyInitialFocus = () => {
    // Fokus dari halaman lain ("Lihat di Peta") selalu membuka saringan penuh supaya
    // titik yang dituju tidak tersembunyi oleh saringan yang sedang aktif.
    activeFilter.value = 'all';
    oltFilter.value = 'all';

    if (props.placement) {
        presetForModal.value = props.placement;
        addMode.value = true;
        ensureOnus();
    } else if (props.focus_pin_id && props.pins.some((p) => Number(p.id) === Number(props.focus_pin_id))) {
        closeOdpDetail();
        closeFtthDetail();
        closeNodeDetail();
        pendingCenter = 'pin';
        selectedPinId.value = Number(props.focus_pin_id);
        if (cardPos.value) {
            pendingCenter = null;
            centerOnCard(selectedPin.value, pinCardEl);
        }
    } else if (props.focus_odp_id && props.odps.some((o) => Number(o.id) === Number(props.focus_odp_id))) {
        closeDetail();
        closeFtthDetail();
        closeNodeDetail();
        pendingCenter = 'odp';
        selectedOdpId.value = Number(props.focus_odp_id);
        if (odpCardPos.value) {
            pendingCenter = null;
            centerOnCard(selectedOdp.value, odpCardEl);
        }
    } else if (props.focus_ftth_id && props.ftth_records.some((r) => Number(r.id) === Number(props.focus_ftth_id))) {
        closeDetail();
        closeOdpDetail();
        closeNodeDetail();
        pendingCenter = 'ftth';
        selectedFtthId.value = Number(props.focus_ftth_id);
        if (ftthCardPos.value) {
            pendingCenter = null;
            centerOnCard(selectedFtth.value, ftthCardEl);
        }
    } else if (props.focus_cable_id && props.ftth_cables.some((c) => Number(c.id) === Number(props.focus_cable_id))) {
        closeDetail();
        closeOdpDetail();
        closeFtthDetail();
        closeNodeDetail();
        selectedCableId.value = Number(props.focus_cable_id);
    } else if (props.focus_node_id && props.ftth_nodes.some((n) => Number(n.id) === Number(props.focus_node_id))) {
        closeDetail();
        closeOdpDetail();
        closeFtthDetail();
        pendingCenter = 'node';
        selectedNodeId.value = Number(props.focus_node_id);
        if (nodeCardPos.value) {
            pendingCenter = null;
            centerOnCard(selectedNode.value, nodeCardEl);
        }
    }
};

onMounted(() => {
    applyInitialFocus();
    // Dibuka dari halaman Kabel: langsung siap menggambar rute baru.
    if (props.start_cable_draw) startCableDraw();
});

watch(
    () => [props.focus_pin_id, props.focus_odp_id, props.focus_ftth_id, props.focus_node_id, props.focus_cable_id],
    () => {
        applyInitialFocus();
    },
);

const toggleAddMode = () => {
    addMode.value = !addMode.value;
    if (addMode.value) {
        ensureOnus();
        // Dua mode gambar tak boleh aktif bersamaan: klik peta hanya punya satu arti.
        cancelCableDraw();
    }
    if (!addMode.value) {
        presetForModal.value = null;
        draftCoords.value = null;
    }
    closeDetail();
    closeOdpDetail();
    closeFtthDetail();
    closeNodeDetail();
    closeCableDetail();
};

const onMapClick = ({ lat, lng }) => {
    draftCoords.value = { lat, lng };
    ensureOnus();
    addModalOpen.value = true;
};

const onSelectPin = (id) => {
    closeOdpDetail();
    closeFtthDetail();
    closeNodeDetail();
    closeCableDetail();
    closeSpliceDetail();
    selectedPinId.value = id;
    centerOnCard(props.pins.find((p) => p.id === id), pinCardEl);
};

const onSelectOdp = (id) => {
    if (connectMode.value && connectA.value) {
        onConnectNode(id);

        return;
    }

    closeDetail();
    closeFtthDetail();
    closeNodeDetail();
    closeCableDetail();
    closeSpliceDetail();
    selectedOdpId.value = id;
    centerOnCard(props.odps.find((o) => o.id === id), odpCardEl);
};

const onSelectFtth = (id) => {
    closeDetail();
    closeOdpDetail();
    closeNodeDetail();
    closeCableDetail();
    selectedFtthId.value = id;
    centerOnCard(props.ftth_records.find((r) => r.id === id), ftthCardEl);
};

const onSelectNode = (id) => {
    // Saat menghubungkan kabel, klik perangkat = ujung tujuan sambungan, bukan buka kartu.
    if (connectMode.value && connectA.value) {
        onConnectNode(id);

        return;
    }

    closeDetail();
    closeOdpDetail();
    closeFtthDetail();
    closeCableDetail();
    closeSpliceDetail();
    selectedNodeId.value = id;
    centerOnCard(props.ftth_nodes.find((n) => n.id === id), nodeCardEl);
};

const closeModal = () => {
    addModalOpen.value = false;
    draftCoords.value = null;
};

const onSaved = () => {
    addModalOpen.value = false;
    addMode.value = false;
    draftCoords.value = null;
    presetForModal.value = null;
};

// Pin yang sedang terbuka (unlocked) langsung menyimpan koordinat begitu dilepas, supaya
// posisi tak hilang bila halaman ditutup sebelum sempat dikunci. Tombol Lock hanya mengunci.
// `only` menahan server agar hanya menghitung prop yang berubah — tanpa itu tiap geser pin
// membangun ulang seluruh payload peta (ODP + ONU semua OLT) dan terasa seperti reload.
const onPinMoved = ({ id, latitude, longitude }) => {
    router.put(
        route('map.pins.update', id),
        { latitude, longitude },
        { preserveScroll: true, preserveState: true, only: ['pins'] },
    );
};

const onOdpMoved = ({ id, latitude, longitude }) => {
    router.put(
        route('map.odps.update', id),
        { latitude, longitude },
        { preserveScroll: true, preserveState: true, only: ['odps'] },
    );
};

// Geser pin OTB/ODC — rute yang sama dengan form perangkat (hanya koordinat).
const onNodeMoved = ({ id, latitude, longitude }) => {
    router.put(
        route('ftth.update', id),
        { latitude, longitude },
        { preserveScroll: true, preserveState: true, only: ['ftth_nodes'] },
    );
};

// Geser pin catatan penjaluran FTTH.
const onFtthMoved = ({ id, latitude, longitude }) => {
    router.put(
        route('ftth-records.update', id),
        { latitude, longitude },
        { preserveScroll: true, preserveState: true, only: ['ftth_records'] },
    );
};
</script>

<template>
    <Head :title="$t('map.title')" />

    <AuthenticatedLayout>
        <template #header>
            <!-- Header dua baris yang boleh membungkus: satu baris berisi judul + pencarian + alat
                 KML + 3 tombol mode terlalu lebar untuk laptop kecil (sidebar 256 px ikut memakan
                 ruang). Dengan flex-wrap, monitor lebar tetap satu baris dan laptop melipat rapi
                 ke baris berikutnya, bukan meluber keluar header. -->
            <div class="flex flex-col gap-4 lg:flex-row lg:flex-wrap lg:items-center lg:justify-between">
                <div class="min-w-0">
                    <h2 class="text-lg font-semibold leading-tight text-white sm:text-xl">{{ $t('map.title') }}</h2>
                    <p class="mt-0.5 text-xs text-slate-400">
                        {{ $t('map.stats', { pins: pins.length, online: onlineCount }) }}
                    </p>
                </div>
                <div class="flex w-full min-w-0 flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center lg:w-auto lg:justify-end">
                    <!-- Pencarian ODP/ONU — hasil langsung memusatkan peta ke titiknya -->
                    <div ref="searchBox" class="relative w-full sm:w-80 sm:shrink-0">
                        <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-cyan-400" />
                        <input
                            v-model="searchQuery"
                            type="text"
                            spellcheck="false"
                            :placeholder="$t('map.search_map_placeholder')"
                            :aria-label="$t('map.search_map_placeholder')"
                            autocomplete="off"
                            class="h-11 w-full rounded-xl border border-white/10 bg-slate-900/60 pl-10 pr-10 text-sm text-slate-200 placeholder:text-slate-500 transition-colors focus:border-cyan-500/40 focus:outline-none focus-visible:ring-2 focus-visible:ring-cyan-400/60"
                            @focus="searchOpen = searchQuery.trim().length >= 2"
                            @keydown.down.prevent="moveSearch(1)"
                            @keydown.up.prevent="moveSearch(-1)"
                            @keydown.enter.prevent="onSearchEnter"
                            @keydown.esc.prevent="searchOpen = false"
                        />
                        <button
                            v-if="searchQuery"
                            type="button"
                            class="absolute right-2 top-1/2 flex h-7 w-7 -translate-y-1/2 items-center justify-center rounded-lg text-slate-400 transition-colors hover:bg-white/10 hover:text-white"
                            :aria-label="$t('map.search_map_clear')"
                            :title="$t('map.search_map_clear')"
                            @click="clearSearch"
                        >
                            <X class="h-4 w-4" />
                        </button>

                        <div
                            v-if="searchOpen && searchQuery.trim().length >= 2"
                            class="absolute left-0 right-0 top-full z-[600] mt-2 overflow-hidden rounded-xl border border-white/10 bg-slate-900/95 shadow-2xl shadow-black/50 backdrop-blur-xl"
                        >
                            <div class="border-b border-white/10 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-slate-500">
                                {{ $t('map.search_map_results', { count: searchMatches.length }) }}
                            </div>

                            <ul v-if="searchResults.length" class="max-h-80 overflow-y-auto py-1" role="listbox" :aria-label="$t('map.search_map_placeholder')">
                                <li v-for="(result, index) in searchResults" :key="result.key">
                                    <button
                                        type="button"
                                        role="option"
                                        :aria-selected="index === searchActive ? 'true' : 'false'"
                                        class="flex w-full items-center gap-3 px-3 py-2.5 text-left transition-colors"
                                        :class="index === searchActive ? 'bg-cyan-500/15' : 'hover:bg-white/5'"
                                        @mouseenter="searchActive = index"
                                        @click="pickSearchResult(result)"
                                    >
                                        <span
                                            class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg"
                                            :class="result.type === 'odp'
                                                ? 'bg-amber-500/15 text-amber-300'
                                                : result.type === 'ftth'
                                                    ? 'bg-violet-500/15 text-violet-300'
                                                    : result.type === 'node'
                                                        ? 'bg-indigo-500/15 text-indigo-300'
                                                        : result.online
                                                            ? 'bg-emerald-500/15 text-emerald-300'
                                                            : 'bg-rose-500/15 text-rose-300'"
                                        >
                                            <Waypoints v-if="result.type === 'odp'" class="h-4 w-4" />
                                            <FileText v-else-if="result.type === 'ftth'" class="h-4 w-4" />
                                            <Network v-else-if="result.type === 'node'" class="h-4 w-4" />
                                            <Wifi v-else class="h-4 w-4" />
                                        </span>
                                        <span class="min-w-0 flex-1">
                                            <span class="flex items-center gap-2">
                                                <span class="truncate text-sm font-semibold text-slate-100">{{ result.name }}</span>
                                                <span
                                                    class="flex-shrink-0 rounded-md px-2 py-0.5 text-xs font-semibold ring-1"
                                                    :class="result.type === 'odp'
                                                        ? 'bg-amber-500/10 text-amber-300 ring-amber-500/30'
                                                        : result.type === 'ftth'
                                                            ? 'bg-violet-500/10 text-violet-300 ring-violet-500/30'
                                                            : result.type === 'node'
                                                                ? 'bg-indigo-500/10 text-indigo-300 ring-indigo-500/30'
                                                                : 'bg-cyan-500/10 text-cyan-300 ring-cyan-500/30'"
                                                >
                                                    {{ result.type === 'odp'
                                                        ? $t('nav.odp')
                                                        : result.type === 'ftth'
                                                            ? $t('map.type_ftth')
                                                            : result.type === 'node'
                                                                ? String(result.typeCode || '').toUpperCase()
                                                                : $t('map.type_onu') }}
                                                </span>
                                            </span>
                                            <span v-if="result.meta" class="mt-0.5 block truncate text-xs text-slate-400">{{ result.meta }}</span>
                                        </span>
                                        <span
                                            v-if="result.type === 'pin'"
                                            class="h-2 w-2 flex-shrink-0 rounded-full"
                                            :class="result.online ? 'bg-emerald-400' : 'bg-rose-400'"
                                            :title="result.online ? $t('map.legend_online') : $t('map.legend_offline')"
                                        ></span>
                                    </button>
                                </li>
                            </ul>

                            <p v-else class="px-3 py-4 text-sm text-slate-400">{{ $t('map.search_map_empty') }}</p>

                            <p
                                v-if="searchMatches.length > searchResults.length"
                                class="border-t border-white/10 px-3 py-2 text-xs text-slate-500"
                            >
                                {{ $t('map.search_map_more', { count: searchMatches.length - searchResults.length }) }}
                            </p>
                        </div>
                    </div>

                    <!-- Ekspor KML untuk semua pengguna; impor hanya dirender untuk admin. -->
                    <KmlToolbar :olts="olts" :can-import="can_import_kml" :olt="oltFilter" @applied="onKmlApplied" />

                    <button
                        type="button"
                        class="inline-flex min-h-11 items-center justify-center gap-2 whitespace-nowrap rounded-xl border px-4 py-2 text-sm font-semibold transition"
                        :class="addMode ? 'border-cyan-500/40 bg-cyan-500/15 text-cyan-300' : 'border-white/10 bg-white/5 text-slate-200 hover:bg-white/10'"
                        @click="toggleAddMode"
                    >
                        <Crosshair class="h-4 w-4" />
                        {{ addMode ? $t('map.add_mode_active') : $t('map.add_pin') }}
                    </button>

                    <button
                        v-if="can_draw_cables"
                        type="button"
                        class="inline-flex min-h-11 items-center justify-center gap-2 whitespace-nowrap rounded-xl border px-4 py-2 text-sm font-semibold transition"
                        :class="cableDrawMode ? 'border-cyan-500/40 bg-cyan-500/15 text-cyan-300' : 'border-white/10 bg-white/5 text-slate-200 hover:bg-white/10'"
                        :title="$t('map.cable_draw_title')"
                        @click="cableDrawMode ? cancelCableDraw() : startCableDraw()"
                    >
                        <Cable class="h-4 w-4" />
                        {{ cableDrawMode ? $t('map.cable_draw_cancel') : $t('map.cable_draw') }}
                    </button>

                    <button
                        v-if="can_draw_cables"
                        type="button"
                        class="inline-flex min-h-11 items-center justify-center gap-2 whitespace-nowrap rounded-xl border px-4 py-2 text-sm font-semibold transition"
                        :class="connectMode ? 'border-cyan-500/40 bg-cyan-500/15 text-cyan-300' : 'border-white/10 bg-white/5 text-slate-200 hover:bg-white/10'"
                        :title="$t('map.splice_connect_title')"
                        @click="connectMode ? cancelConnect() : startConnect()"
                    >
                        <Link2 class="h-4 w-4" />
                        {{ connectMode ? $t('map.splice_connect_cancel') : $t('map.splice_connect') }}
                    </button>
                </div>
            </div>
        </template>

        <div class="flex flex-col gap-3 px-4 pb-6 pt-5 sm:px-6 sm:pt-8 lg:px-8">
            <!-- Umpan balik simpan pin/perangkat (mis. Tambah OTB dari peta) -->
            <div v-if="flash.success" class="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-4 py-2.5 text-sm text-emerald-200">
                {{ flash.success }}
            </div>
            <div v-if="flash.error" class="rounded-lg border border-rose-500/30 bg-rose-500/10 px-4 py-2.5 text-sm text-rose-200">
                {{ flash.error }}
            </div>

            <!-- Saringan peta menurut jenis objek dan OLT -->
            <div class="flex flex-col gap-2 lg:flex-row lg:items-center">
                <div class="-mx-4 overflow-x-auto px-4 [scrollbar-width:none] sm:mx-0 sm:px-0 lg:min-w-0 lg:flex-1 [&::-webkit-scrollbar]:hidden">
                    <div
                        role="tablist"
                        :aria-label="$t('map.filter_label')"
                        class="flex w-max min-w-full gap-1 rounded-xl border border-white/10 bg-slate-900/60 p-1 backdrop-blur-xl"
                    >
                        <button
                            v-for="item in MAP_FILTERS"
                            :key="item.key"
                            type="button"
                            role="tab"
                            :aria-selected="activeFilter === item.key"
                            class="flex min-h-9 shrink-0 items-center justify-center gap-2 rounded-lg px-3 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cyan-400/60"
                            :class="activeFilter === item.key
                                ? 'bg-cyan-500/15 text-cyan-200 ring-1 ring-cyan-500/40'
                                : 'text-slate-400 hover:bg-white/5 hover:text-slate-200'"
                            @click="setFilter(item.key)"
                        >
                            <component :is="item.icon" class="h-4 w-4 shrink-0" />
                            <span class="whitespace-nowrap">{{ $t(item.label) }}</span>
                            <span class="rounded-md bg-white/5 px-1.5 text-xs tabular-nums text-slate-400">{{ filterCounts[item.key] }}</span>
                        </button>
                    </div>
                </div>
                <select
                    v-model="oltFilter"
                    class="kv-filter-control w-full lg:w-56"
                    :aria-label="$t('map.filter_olt')"
                    @change="setOltFilter"
                >
                    <option value="all">{{ $t('map.filter_all_olts') }}</option>
                    <option v-for="olt in olts" :key="olt.id" :value="olt.id">{{ olt.name }}</option>
                </select>
            </div>

            <!-- Banner mode placement -->
            <div v-if="addMode && presetForModal" class="flex items-center gap-3 rounded-lg border border-cyan-500/30 bg-cyan-500/10 px-4 py-2.5 text-sm text-cyan-200">
                <Crosshair class="h-4 w-4" />
                {{ $t('map.placement_hint') }}
            </div>

            <!-- Peta + panel detail -->
            <div ref="mapBox" class="relative h-[78vh] min-h-[420px] overflow-hidden rounded-xl border border-white/10">
                <OnuMap
                    ref="mapRef"
                    :pins="filteredPins"
                    :odps="filteredOdps"
                    :ftth-records="filteredRecords"
                    :ftth-nodes="filteredNodes"
                    :ftth-node-links="ftth_node_links"
                    :ftth-cables="filteredCables"
                    :ftth-splices="ftth_splices"
                    :center="default_center"
                    :add-mode="addMode"
                    :cable-draw-mode="cableDrawMode"
                    :cable-draft="cableDraft"
                    :selected-id="selectedPinId"
                    :selected-odp-id="selectedOdpId"
                    :selected-ftth-id="selectedFtthId"
                    :selected-node-id="selectedNodeId"
                    :selected-cable-id="selectedCableId"
                    :selected-splice-id="selectedSpliceId"
                    :draft="draftCoords"
                    @map-click="onMapClick"
                    @select-pin="onSelectPin"
                    @select-odp="onSelectOdp"
                    @select-ftth="onSelectFtth"
                    @select-node="onSelectNode"
                    @cable-clicked="onCableClicked"
                    @select-splice="onSelectSplice"
                    @splice-position="spliceCardPos = $event"
                    @cable-click="onCableClick"
                    @cable-finish="finishCableDraw"
                    @cable-vertex-moved="onCableVertexMoved"
                    @cable-vertex-insert="onCableVertexInsert"
                    @cable-vertex-remove="onCableVertexRemove"
                    @pin-position="cardPos = $event"
                    @odp-position="odpCardPos = $event"
                    @ftth-position="ftthCardPos = $event"
                    @node-position="nodeCardPos = $event"
                    @cable-position="cableCardPos = $event"
                    @pin-moved="onPinMoved"
                    @odp-moved="onOdpMoved"
                    @node-moved="onNodeMoved"
                    @ftth-moved="onFtthMoved"
                />

                <!-- Panel menggambar kabel: jumlah simpul + selesai/batal.
                     `z-[1100]` wajib: kontainer kontrol Leaflet (legenda Status & atribusi)
                     ber-z-index 1000, jadi panel ber-z 450 TERTUTUP legenda dan tombol
                     Selesai/Batal tak bisa diklik. Di layar lebar lebarnya dibatasi supaya
                     legenda di kanan bawah tetap terlihat. -->
                <div
                    v-if="cableDrawMode"
                    class="absolute inset-x-3 bottom-3 z-[1100] flex flex-wrap items-center gap-2 rounded-xl border border-cyan-500/30 bg-slate-900/95 px-3 py-2 text-xs text-cyan-100 sm:right-auto sm:max-w-md"
                >
                    <Cable class="h-4 w-4 flex-shrink-0 text-cyan-300" />
                    <span class="min-w-0 flex-1">{{ $t('map.cable_draw_hint', { count: cableDraft.length }) }}</span>
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-white/10 bg-white/5 px-2.5 font-semibold text-slate-200 transition hover:bg-white/10 disabled:opacity-40"
                            :disabled="!cableDraft.length"
                            @click="undoLastCablePoint"
                        >
                            <Undo2 class="h-3.5 w-3.5" /> {{ $t('map.cable_undo') }}
                        </button>
                        <button
                            type="button"
                            class="inline-flex min-h-9 items-center gap-1.5 rounded-lg bg-cyan-500 px-3 font-semibold text-slate-950 transition hover:bg-cyan-400 disabled:opacity-40"
                            :disabled="cableDraft.length < 2"
                            @click="finishCableDraw"
                        >
                            {{ $t('map.cable_finish') }}
                        </button>
                        <button
                            type="button"
                            class="inline-flex min-h-9 items-center rounded-lg border border-white/10 px-2.5 font-semibold text-slate-300 transition hover:bg-white/10"
                            @click="cancelCableDraw"
                        >
                            {{ $t('common.cancel') }}
                        </button>
                    </div>
                </div>

                <!-- Panel menghubungkan kabel: petunjuk langkah + batal -->
                <div
                    v-if="connectMode"
                    class="absolute inset-x-3 bottom-3 z-[1100] flex flex-wrap items-center gap-2 rounded-xl border border-cyan-500/30 bg-slate-900/95 px-3 py-2 text-xs text-cyan-100 sm:right-auto sm:max-w-md"
                >
                    <Link2 class="h-4 w-4 flex-shrink-0 text-cyan-300" />
                    <span class="min-w-0 flex-1">{{ connectHint }}</span>
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-lg border border-white/10 px-2.5 font-semibold text-slate-300 transition hover:bg-white/10"
                        @click="cancelConnect"
                    >
                        {{ $t('common.cancel') }}
                    </button>
                </div>

                <!-- Kartu detail kabel — menempel di titik tengah rute -->
                <div
                    v-if="selectedCable && cableCardPos"
                    class="kv-pin-popup absolute z-[500] w-80 max-w-[calc(100vw-1.5rem)]"
                    :style="cableCardStyle"
                >
                    <div class="overflow-y-auto overscroll-contain rounded-2xl" :style="{ maxHeight: cardMaxHeight }">
                        <CableDetailCard :cable="selectedCable" :can-edit="can_draw_cables" @close="closeCableDetail" @edit="editCable" />
                    </div>
                    <span class="kv-pin-popup__arrow"></span>
                </div>

                <!-- Kartu detail titik temu (closure) — dibuka dari penanda di peta -->
                <div
                    v-if="selectedSplice && spliceCardPos"
                    class="kv-pin-popup absolute z-[500] w-80 max-w-[calc(100vw-1.5rem)]"
                    :style="spliceCardStyle"
                >
                    <div class="overflow-y-auto overscroll-contain rounded-2xl" :style="{ maxHeight: cardMaxHeight }">
                        <SpliceDetailCard
                            :splice="selectedSplice"
                            :can-edit="can_draw_cables"
                            :fiber-palette="fiber_palette"
                            @close="closeSpliceDetail"
                            @edit="editSplice"
                        />
                    </div>
                    <span class="kv-pin-popup__arrow"></span>
                </div>

                <!-- Kartu detail pin ONU — menempel tepat di atas pin, maks setinggi peta -->
                <div
                    v-if="selectedPin && cardPos"
                    class="kv-pin-popup absolute z-[500] w-72"
                    :style="cardStyle"
                >
                    <div ref="pinCardEl" class="overflow-y-auto overscroll-contain rounded-2xl" :style="{ maxHeight: cardMaxHeight }">
                        <PinDetailCard :pin="selectedPin" @close="closeDetail" />
                    </div>
                    <span class="kv-pin-popup__arrow"></span>
                </div>

                <!-- Kartu detail pin ODP — sedikit lebih lebar dari kartu ONU karena memuat
                     daftar ONU anggota; dibatasi lebar layar supaya tak meluber di ponsel. -->
                <div
                    v-if="selectedOdp && odpCardPos"
                    class="kv-pin-popup absolute z-[500] w-80 max-w-[calc(100vw-1.5rem)]"
                    :style="odpCardStyle"
                >
                    <div ref="odpCardEl" class="overflow-y-auto overscroll-contain rounded-2xl" :style="{ maxHeight: cardMaxHeight }">
                        <OdpDetailCard
                            :odp="selectedOdp"
                            :palette="odp_color_palette"
                            :port-count="selectedOdpPortCount"
                            @close="closeOdpDetail"
                        />
                    </div>
                    <span class="kv-pin-popup__arrow"></span>
                </div>

                <!-- Kartu detail pin Catatan FTTH — menempel tepat di atas pin -->
                <div
                    v-if="selectedFtth && ftthCardPos"
                    class="kv-pin-popup absolute z-[500] w-80 max-w-[calc(100vw-1.5rem)]"
                    :style="ftthCardStyle"
                >
                    <div ref="ftthCardEl" class="overflow-y-auto overscroll-contain rounded-2xl" :style="{ maxHeight: cardMaxHeight }">
                        <FtthRecordDetailCard
                            :record="selectedFtth"
                            @close="closeFtthDetail"
                        />
                    </div>
                    <span class="kv-pin-popup__arrow"></span>
                </div>

                <!-- Kartu detail OTB/ODC -->
                <div
                    v-if="selectedNode && nodeCardPos"
                    class="kv-pin-popup absolute z-[500] w-80 max-w-[calc(100vw-1.5rem)]"
                    :style="nodeCardStyle"
                >
                    <div ref="nodeCardEl" class="overflow-y-auto overscroll-contain rounded-2xl" :style="{ maxHeight: cardMaxHeight }">
                        <NodeDetailCard :node="selectedNode" @close="closeNodeDetail" />
                    </div>
                    <span class="kv-pin-popup__arrow"></span>
                </div>

                <!-- Empty hint — dibedakan antara peta yang memang kosong dan saringan
                     yang menyembunyikan semua titik (pola aplikasi Android). -->
                <div v-if="!visiblePoints && !addMode && !cableDrawMode" class="pointer-events-none absolute inset-x-0 bottom-6 z-[400] flex justify-center px-4">
                    <div class="pointer-events-auto flex flex-wrap items-center justify-center gap-2 rounded-full border border-white/10 bg-slate-900/85 px-4 py-2 text-sm text-slate-300 backdrop-blur">
                        <template v-if="activeFilter !== 'all' || oltFilter !== 'all'">
                            <MapPin class="h-4 w-4 text-cyan-400" />
                            {{ $t('map.filter_empty') }}
                            <button type="button" class="font-semibold text-cyan-300 underline" @click="resetFilters">{{ $t('map.filter_reset') }}</button>
                        </template>
                        <template v-else>
                            <MapPin class="h-4 w-4 text-cyan-400" />
                            {{ $t('map.empty_before') }} <button type="button" class="font-semibold text-cyan-300 underline" @click="toggleAddMode">{{ $t('map.add_pin') }}</button> {{ $t('map.empty_after') }}
                        </template>
                    </div>
                </div>
            </div>
        </div>

        <AddPinModal
            :show="addModalOpen"
            :olts="olts"
            :onus="onus"
            :nodes="nodeOptions"
            :can-add-node="canAddNode"
            :coords="draftCoords"
            :preset="presetForModal"
            :loading="onusLoading"
            @close="closeModal"
            @saved="onSaved"
        />

        <CableCorePicker
            :show="corePicker.show"
            :cable="corePicker.cable"
            :side="corePicker.side"
            :exclude-core="corePicker.side === 'b' && connectA ? connectA.core : null"
            :exclude-cable-id="corePicker.side === 'b' && connectA ? connectA.cableId : null"
            @close="corePicker = { show: false, side: 'a', cable: null }"
            @pick="onCorePicked"
        />

        <SpliceModal
            :show="spliceModalOpen"
            :splice="editingSplice"
            :a-end="spliceEndA"
            :b-end="spliceEndB"
            :point="connectPoint"
            :cables="spliceCables"
            :nodes="spliceNodes"
            :kinds="SPLICE_KINDS"
            :point-kinds="SPLICE_POINT_KINDS"
            @close="spliceModalOpen = false; editingSplice = null"
            @saved="onSpliceModalSaved"
        />

        <CableModal
            :show="cableModalOpen"
            :geometry="cableFormGeometry"
            :cable="cableEditing"
            :olts="olts"
            :fiber-palette="fiber_palette"
            :default-olt="oltFilter"
            @close="closeCableModal"
            @saved="onCableSaved"
        />
    </AuthenticatedLayout>
</template>

<style scoped>
/* Kartu detail melayang tepat di atas pin (titik = ujung bawah pin). */
.kv-pin-popup {
    transform: translate(-50%, calc(-100% - 34px));
    filter: drop-shadow(0 10px 25px rgb(var(--kv-black) / 0.45));
}

/* Panah penunjuk ke pin — diamond serasi kaca kartu. */
.kv-pin-popup__arrow {
    position: absolute;
    left: 50%;
    bottom: -6px;
    width: 12px;
    height: 12px;
    margin-left: -6px;
    /* Sewarna kartu (bg-canvas-3/95) — ikut tema. */
    background: rgb(var(--kv-canvas-3) / 0.95);
    border-right: 1px solid rgb(var(--kv-white) / 0.1);
    border-bottom: 1px solid rgb(var(--kv-white) / 0.1);
    transform: rotate(45deg);
    backdrop-filter: blur(16px);
}
</style>
