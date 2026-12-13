<script setup>
/**
 * Halaman detail perangkat FTTH (OTB/ODC/ODP) — dirapikan 17 Nov 2026.
 *
 * Tab per tipe (tanpa isi dobel):
 *  - OTB : Port · Catatan
 *  - ODC : Port · Jalur · Catatan
 *  - ODP : ONU · Jalur · Catatan
 * Ringkasan (kapasitas, jalur per jenis, turunan, ONU) selalu tampil di atas; panel samping
 * hanya Informasi, Foto, Lokasi. Satu tabel port memuat masuk → jalur → tujuan, dan tujuan
 * bisa diklik (OTB → ODC → ODP → ONU). Semua label status/jenis diterjemahkan dari KUNCI,
 * bukan teks Indonesia dari server.
 */
import ChildNodeManager from '@/Components/Ftth/ChildNodeManager.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import FtthPhotoField from '@/Components/Ftth/FtthPhotoField.vue';
import NodeColorModal from '@/Components/Ftth/NodeColorModal.vue';
import NodeFormModal from '@/Components/Ftth/NodeFormModal.vue';
import OtbFormModal from '@/Components/Ftth/OtbFormModal.vue';
import PortEditorModal from '@/Components/Ftth/PortEditorModal.vue';
import TopologyChain from '@/Components/Ftth/TopologyChain.vue';
import IconButton from '@/Components/IconButton.vue';
import OdpColorModal from '@/Components/Map/OdpColorModal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { FTTH_SERVICE_PILL, FTTH_SERVICES, ftthColor, ftthSourceText, manageChildrenLabel, portService } from '@/lib/ftth';
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowRight,
    Boxes,
    ExternalLink,
    FileText,
    Loader2,
    MapPin,
    Network,
    Palette,
    Pencil,
    Server,
    Trash2,
    Wifi,
    WifiOff,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    node: { type: Object, required: true },
    ports: { type: Array, default: () => [] },
    inbound: { type: Array, default: () => [] },
    outbound: { type: Array, default: () => [] },
    parent: { type: Object, default: null },
    onu_total: { type: Number, default: 0 },
    trace: { type: Array, default: () => [] },
    records: { type: Array, default: () => [] },
    parent_options: { type: Array, default: () => [] },
    parent_candidates: { type: Array, default: () => [] },
    olts: { type: Array, default: () => [] },
    port_presets: { type: Array, default: () => [] },
    splitter_ratios: { type: Array, default: () => [] },
    connector_types: { type: Array, default: () => [] },
    upstream_kinds: { type: Array, default: () => [] },
    link_kinds: { type: Array, default: () => [] },
    statuses: { type: Array, default: () => [] },
    color_palette: { type: Array, default: () => [] },
    color_default: { type: String, default: '#94a3b8' },
});

const { confirmState, confirm, handleConfirm, handleCancel } = useConfirm();

const isOtb = computed(() => props.node.type === 'otb');
const isOdp = computed(() => props.node.type === 'odp');
const typeIcon = computed(() => (props.node.type === 'odc' ? Boxes : isOtb.value ? Server : MapPin));
const color = computed(() => ftthColor(props.node));
const indexRoute = computed(() => (isOdp.value ? 'odp.index' : `${props.node.type}.index`));

// Label dari KUNCI terjemahan (server mengirim teks Indonesia mentah di *_label).
const nodeStatusText = computed(() => t(`ftthnode.status_${props.node.status}`));
const portStatusText = (status) => t(`ftthnode.port_status_${status}`);
const serviceText = (key) => (key ? t(`ftthnode.service_${key}`) : t('ftthnode.service_unset'));

// --- tab ---
const tabs = computed(() => {
    if (isOdp.value) {
        return [
            { key: 'onu', label: t('ftthnode.tab_onu') },
            { key: 'path', label: t('ftthnode.tab_path') },
            { key: 'notes', label: t('ftthnode.tab_notes') },
        ];
    }

    return [
        { key: 'ports', label: t('ftthnode.tab_ports') },
        ...(isOtb.value ? [] : [{ key: 'path', label: t('ftthnode.tab_path') }]),
        { key: 'notes', label: t('ftthnode.tab_notes') },
    ];
});
const activeTab = ref(isOdp.value ? 'onu' : 'ports');

// --- ringkasan ---
const capacity = computed(() => {
    const counts = { used: 0, free: 0, reserved: 0, broken: 0 };
    for (const port of props.ports) {
        if (counts[port.status] !== undefined) counts[port.status] += 1;
    }
    const total = props.ports.length;

    return { ...counts, total, percent: total ? Math.round((counts.used / total) * 100) : 0 };
});

// Jumlah port per jenis jalur (hanya yang terisi) — kartu ringkasan & filter tabel.
const serviceCounts = computed(() => {
    const counts = {};
    for (const port of props.ports) {
        const key = portService(port);
        if (key) counts[key] = (counts[key] ?? 0) + 1;
    }

    return FTTH_SERVICES.filter((key) => counts[key]).map((key) => ({ key, count: counts[key] }));
});

const sourceLabel = computed(() => {
    if (isOtb.value || props.node.snmp_olt_id == null) {
        const count = Number(props.node.source_count ?? 0);

        return count > 0 ? t('ftthnode.source_count', { count }) : t('ftthnode.no_source_yet');
    }
    if (props.node.slot != null && props.node.port != null) return `PON ${props.node.slot}/${props.node.port}`;

    return props.node.upstream_label || t('ftthnode.no_source');
});

// --- tabel port ---
const serviceFilter = ref('all');
const filteredPorts = computed(() =>
    serviceFilter.value === 'all'
        ? props.ports
        : props.ports.filter((port) => (portService(port) ?? 'none') === serviceFilter.value),
);

const sourceText = (source) => ftthSourceText(source);
const childSummary = (child) =>
    child.type === 'odp'
        ? t('ftthnode.onu_total', { count: child.onu_count ?? 0 })
        : t('ftthnode.child_summary', { children: child.children_count ?? 0, onu: child.onu_count ?? 0 });

const oltHref = (oltId) => {
    const prefix = props.olts.find((olt) => olt.id === Number(oltId))?.route_prefix || 'smartolt';

    return route(`${prefix}.detail`, oltId);
};

// --- lokasi ---
const coordsLabel = computed(() =>
    props.node.latitude != null && props.node.longitude != null
        ? `${Number(props.node.latitude).toFixed(6)}, ${Number(props.node.longitude).toFixed(6)}`
        : null,
);
const mapsHref = computed(() =>
    coordsLabel.value ? `https://www.google.com/maps?q=${props.node.latitude},${props.node.longitude}` : null,
);
// Peta memuat ODP di lapisan `odps` (bukan `ftth_nodes`), jadi parameter fokusnya beda.
const mapHref = computed(() =>
    route('map.index', isOdp.value ? { focus_odp_id: props.node.id } : { focus_node_id: props.node.id }),
);

// --- ONU (ODP) — dimuat saat tab dibuka, endpoint sama dengan halaman ODP ---
const onus = ref([]);
const onuLoading = ref(false);
const onuLoaded = ref(false);
const onuError = ref('');

const loadOnus = async () => {
    if (!isOdp.value) return;
    onuLoading.value = true;
    onuError.value = '';
    try {
        const { data } = await window.axios.get(route('odp.onus', props.node.id));
        onus.value = data.connected ?? [];
        onuLoaded.value = true;
    } catch (e) {
        onuError.value = e?.response?.data?.message ?? t('ftthnode.error_generic');
    } finally {
        onuLoading.value = false;
    }
};

watch(
    activeTab,
    (tab) => {
        if (tab === 'onu' && !onuLoaded.value) loadOnus();
    },
    { immediate: true },
);

const onuOnline = computed(() => onus.value.filter((onu) => onu.online).length);

// Buka ONU di halaman ONU per port milik merek OLT-nya (fokus ke ONU itu).
const onuHref = (onu) => {
    const prefix = props.olts.find((olt) => olt.id === Number(onu.snmp_olt_id))?.route_prefix || 'smartolt';

    return route(`${prefix}.port-onus`, { olt: onu.snmp_olt_id, slot: onu.slot, port: onu.port, focus: onu.onu_id });
};

// --- aksi ---
const formOpen = ref(false);
const childrenOpen = ref(false);
const portEditorOpen = ref(false);
const editingPort = ref(null);
const colorOpen = ref(false);

const openPort = (port) => {
    editingPort.value = port;
    portEditorOpen.value = true;
};

const remove = async () => {
    const ok = await confirm({
        title: t('ftthnode.delete_title', { type: props.node.type_label }),
        message: t('ftthnode.delete_msg'),
        confirmLabel: t('ftthnode.delete'),
        variant: 'danger',
    });
    if (!ok) return;

    router.delete(route('ftth.destroy', props.node.id));
};

const detachParent = async () => {
    const ok = await confirm({
        title: t('ftthnode.detach_parent'),
        message: t('ftthnode.parent_optional_hint'),
        confirmLabel: t('ftthnode.detach_parent'),
        variant: 'danger',
    });
    if (!ok) return;

    router.put(route('ftth.update', props.node.id), { detach_parent: true }, { preserveScroll: true });
};

const notesHref = computed(() => route('ftth-records.index', { q: props.node.name }));

const reloadNode = () => {
    router.reload({
        only: ['node', 'ports', 'inbound', 'outbound', 'parent', 'onu_total', 'trace', 'flash'],
        preserveScroll: true,
    });
    if (isOdp.value) loadOnus();
};
</script>

<template>
    <Head :title="node.name" />

    <AuthenticatedLayout>
        <div class="flex flex-col gap-3 px-4 py-4 sm:px-6 lg:px-8">
            <!-- Kepala halaman -->
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="flex min-w-0 items-start gap-3">
                    <Link
                        :href="route(indexRoute)"
                        class="mt-0.5 inline-flex h-11 w-11 flex-shrink-0 items-center justify-center rounded-lg bg-white/5 text-slate-300 ring-1 ring-white/10 transition hover:bg-white/10 hover:text-white"
                        :title="$t('common.back')"
                        :aria-label="$t('common.back')"
                    >
                        <ArrowLeft class="h-4 w-4" />
                    </Link>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span
                                class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold"
                                :style="{ backgroundColor: `${color}22`, color }"
                            >
                                <component :is="typeIcon" class="h-3 w-3" />
                                {{ node.type_label }}
                            </span>
                            <span class="kv-pill" :class="node.status === 'active' ? 'kv-pill-success' : 'kv-pill-muted'">{{ nodeStatusText }}</span>
                            <span v-if="node.code" class="text-xs text-slate-500">{{ node.code }}</span>
                        </div>
                        <h1 class="mt-1 truncate text-xl font-semibold text-white">{{ node.name }}</h1>

                        <!-- Rantai jalur ke hulu, bisa diklik (ODC/ODP). -->
                        <nav v-if="!isOtb && trace.length > 1" class="mt-1 flex flex-wrap items-center gap-1 text-xs" :aria-label="$t('ftthnode.trace_title')">
                            <template v-for="(step, index) in trace" :key="step.id">
                                <Link
                                    v-if="step.id !== node.id"
                                    :href="route('ftth.show', step.id)"
                                    class="text-slate-400 hover:text-cyan-300"
                                >
                                    {{ step.type_label }} {{ step.name }}
                                </Link>
                                <span v-else class="font-semibold text-slate-200">{{ step.name }}</span>
                                <span v-if="trace[index + 1]?.parent_port_no" class="text-slate-600">· P{{ trace[index + 1].parent_port_no }}</span>
                                <ArrowRight v-if="index < trace.length - 1" class="h-3 w-3 text-slate-600" />
                            </template>
                        </nav>
                        <p v-else class="mt-0.5 text-xs text-slate-400">
                            <template v-if="!isOtb">{{ node.olt_name || '—' }} · </template>{{ sourceLabel }}
                        </p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <IconButton :href="mapHref" :title="$t('ftthnode.open_map')">
                        <MapPin class="h-4 w-4" />
                    </IconButton>
                    <IconButton :title="$t('ftthnode.color_title')" @click="colorOpen = true">
                        <span class="relative inline-flex">
                            <Palette class="h-4 w-4" />
                            <span class="absolute -bottom-0.5 -right-1 h-2 w-2 rounded-full ring-1 ring-slate-400/80" :style="{ background: color }"></span>
                        </span>
                    </IconButton>
                    <IconButton variant="danger" :title="$t('ftthnode.delete')" @click="remove">
                        <Trash2 class="h-4 w-4" />
                    </IconButton>
                    <PrimaryButton @click="formOpen = true">
                        <Pencil class="mr-1.5 h-4 w-4" />
                        {{ $t('ftthnode.edit') }}
                    </PrimaryButton>
                </div>
            </div>

            <!-- Ringkasan (selalu tampil) -->
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div v-if="!isOdp" class="kv-card p-4">
                    <p class="text-xs text-slate-500">{{ $t('ftthnode.capacity_title') }}</p>
                    <p class="mt-1 text-lg font-semibold tabular-nums text-white">{{ capacity.used }}/{{ capacity.total }}</p>
                    <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-white/10">
                        <div class="h-full rounded-full bg-cyan-400" :style="{ width: `${capacity.percent}%` }"></div>
                    </div>
                    <p class="mt-1.5 text-xs text-slate-500">
                        {{ $t('ftthnode.capacity_free') }} {{ capacity.free }}
                        <template v-if="capacity.reserved"> · {{ $t('ftthnode.capacity_reserved') }} {{ capacity.reserved }}</template>
                        <template v-if="capacity.broken"> · {{ $t('ftthnode.capacity_broken') }} {{ capacity.broken }}</template>
                    </p>
                </div>
                <div v-if="!isOdp" class="kv-card col-span-2 p-4 lg:col-span-1">
                    <p class="text-xs text-slate-500">{{ $t('ftthnode.service_field') }}</p>
                    <div v-if="serviceCounts.length" class="mt-2 flex flex-wrap gap-1.5">
                        <span v-for="row in serviceCounts" :key="row.key" class="kv-pill" :class="FTTH_SERVICE_PILL[row.key]">
                            {{ serviceText(row.key) }} {{ row.count }}
                        </span>
                    </div>
                    <p v-else class="mt-2 text-xs text-slate-500">{{ $t('ftthnode.service_none_yet') }}</p>
                </div>
                <div v-if="!isOdp" class="kv-card p-4">
                    <p class="text-xs text-slate-500">{{ isOtb ? $t('ftthnode.col_child_count') : $t('ftthnode.col_odp_count') }}</p>
                    <p class="mt-1 text-lg font-semibold tabular-nums text-white">{{ outbound.length }}</p>
                    <button type="button" class="mt-1 text-xs font-semibold text-cyan-300 hover:text-cyan-200" @click="childrenOpen = true">
                        {{ manageChildrenLabel($t, node.type) }}
                    </button>
                </div>
                <div class="kv-card p-4" :class="isOdp ? 'col-span-2 lg:col-span-2' : ''">
                    <p class="text-xs text-slate-500">{{ $t('odp.col_onu_count') }}</p>
                    <p class="mt-1 text-lg font-semibold tabular-nums text-white">
                        {{ onu_total }}
                        <span v-if="isOdp && onuLoaded" class="ml-1 text-xs font-normal text-slate-400">
                            {{ $t('ftthnode.onu_online_count', { online: onuOnline, offline: onus.length - onuOnline }) }}
                        </span>
                    </p>
                    <p class="mt-1 text-xs text-slate-500">{{ isOdp ? $t('ftthnode.onu_odp_hint') : $t('ftthnode.onu_hint') }}</p>
                </div>
                <div v-if="isOdp" class="kv-card col-span-2 p-4">
                    <p class="text-xs text-slate-500">{{ $t('ftthnode.info_parent') }}</p>
                    <p class="mt-1 truncate text-sm font-semibold text-white">
                        <Link v-if="parent?.node" :href="route('ftth.show', parent.node.id)" class="hover:text-cyan-300">
                            {{ parent.node.type_label }} · {{ parent.node.name }}
                        </Link>
                        <span v-else class="text-slate-500">{{ $t('ftthnode.no_parent') }}</span>
                    </p>
                    <p class="mt-1 text-xs text-slate-500">{{ node.olt_name || '—' }} · {{ sourceLabel }}</p>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-3 lg:grid-cols-12">
                <!-- Kolom utama -->
                <div class="lg:col-span-8">
                    <div class="kv-table-card">
                        <div class="flex flex-wrap items-center gap-1 border-b border-white/10 px-3 pt-3" role="tablist">
                            <button
                                v-for="tab in tabs"
                                :key="tab.key"
                                type="button"
                                role="tab"
                                :aria-selected="activeTab === tab.key"
                                class="min-h-11 rounded-t-lg px-4 text-sm font-semibold transition"
                                :class="activeTab === tab.key ? 'bg-cyan-500/15 text-cyan-200 ring-1 ring-cyan-500/30' : 'text-slate-400 hover:text-white'"
                                @click="activeTab = tab.key"
                            >
                                {{ tab.label }}
                            </button>
                        </div>

                        <!-- Port (OTB/ODC): satu tabel masuk → jalur → tujuan -->
                        <div v-if="activeTab === 'ports'" class="p-4 sm:p-6">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="text-xs text-slate-500">{{ $t('ftthnode.ports_hint') }}</p>
                                <select v-model="serviceFilter" class="kv-filter-control w-full sm:w-auto" :aria-label="$t('ftthnode.all_services')">
                                    <option value="all">{{ $t('ftthnode.all_services') }}</option>
                                    <option v-for="key in FTTH_SERVICES" :key="key" :value="key">{{ serviceText(key) }}</option>
                                    <option value="none">{{ $t('ftthnode.service_unset') }}</option>
                                </select>
                            </div>

                            <!-- HP -->
                            <div class="kv-mobile-list mt-3">
                                <article v-for="port in filteredPorts" :key="port.id" class="kv-mobile-card">
                                    <div class="kv-mobile-card-header">
                                        <div class="min-w-0">
                                            <h4 class="kv-mobile-card-title">Port {{ port.port_no }}<span v-if="port.label" class="font-normal text-slate-400"> · {{ port.label }}</span></h4>
                                            <p v-if="port.description" class="kv-mobile-card-subtitle">{{ port.description }}</p>
                                        </div>
                                        <span class="kv-pill" :class="{
                                            'kv-pill-success': port.status === 'used',
                                            'kv-pill-warning': port.status === 'reserved',
                                            'kv-pill-danger': port.status === 'broken',
                                            'kv-pill-muted': port.status === 'free',
                                        }">{{ portStatusText(port.status) }}</span>
                                    </div>
                                    <div v-if="isOtb" class="kv-mobile-field">
                                        <span>{{ $t('ftthnode.col_in') }}</span>
                                        <span class="text-right text-slate-200">{{ sourceText(port.source) || '—' }}</span>
                                    </div>
                                    <div class="kv-mobile-field">
                                        <span>{{ $t('ftthnode.col_path') }}</span>
                                        <span v-if="portService(port)" class="kv-pill" :class="FTTH_SERVICE_PILL[portService(port)]">{{ serviceText(portService(port)) }}</span>
                                        <span v-else class="text-slate-500">—</span>
                                    </div>
                                    <div class="kv-mobile-field">
                                        <span>{{ $t('ftthnode.col_target') }}</span>
                                        <span v-if="port.children?.length" class="flex flex-col items-end gap-1">
                                            <Link v-for="child in port.children" :key="child.link_id" :href="route('ftth.show', child.id)" class="text-right text-cyan-300">
                                                {{ child.type_label }} · {{ child.name }}
                                                <span class="block text-xs text-slate-500">{{ childSummary(child) }}</span>
                                            </Link>
                                        </span>
                                        <span v-else class="text-right text-slate-200">{{ port.target_label || '—' }}</span>
                                    </div>
                                    <div class="mt-3 flex justify-end border-t border-white/10 pt-3">
                                        <IconButton :title="$t('ftthnode.port_edit_title', { port: port.port_no })" @click="openPort(port)">
                                            <Pencil class="h-4 w-4" />
                                        </IconButton>
                                    </div>
                                </article>
                            </div>

                            <!-- Desktop -->
                            <div class="kv-table-desktop mt-3">
                                <table class="w-full min-w-[720px] text-xs">
                                    <thead>
                                        <tr class="border-b border-white/10 bg-canvas-3/40">
                                            <th class="px-3 py-3 text-left font-semibold uppercase tracking-wider text-slate-500">{{ $t('ftthnode.tab_ports') }}</th>
                                            <th v-if="isOtb" class="px-3 py-3 text-left font-semibold uppercase tracking-wider text-slate-500">{{ $t('ftthnode.col_in') }}</th>
                                            <th class="px-3 py-3 text-left font-semibold uppercase tracking-wider text-slate-500">{{ $t('ftthnode.col_path') }}</th>
                                            <th class="px-3 py-3 text-left font-semibold uppercase tracking-wider text-slate-500">{{ $t('ftthnode.col_target') }}</th>
                                            <th class="px-3 py-3 text-left font-semibold uppercase tracking-wider text-slate-500">{{ $t('ftthnode.col_status') }}</th>
                                            <th class="px-3 py-3 text-center font-semibold uppercase tracking-wider text-slate-500">{{ $t('common.actions') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-white/5">
                                        <tr v-for="port in filteredPorts" :key="port.id" class="transition-colors hover:bg-white/[0.03]">
                                            <td class="px-3 py-2.5">
                                                <span class="font-semibold tabular-nums text-slate-100">{{ port.port_no }}</span>
                                                <span v-if="port.label" class="text-slate-300"> · {{ port.label }}</span>
                                                <span v-if="port.description" class="block max-w-[14rem] truncate text-slate-500" :title="port.description">{{ port.description }}</span>
                                            </td>
                                            <td v-if="isOtb" class="px-3 py-2.5">
                                                <Link
                                                    v-if="port.source?.kind === 'olt_pon' && port.source.olt_id"
                                                    :href="oltHref(port.source.olt_id)"
                                                    class="text-slate-200 hover:text-cyan-300"
                                                >{{ sourceText(port.source) }}</Link>
                                                <Link
                                                    v-else-if="port.source?.kind === 'node_port' && port.source.node_id"
                                                    :href="route('ftth.show', port.source.node_id)"
                                                    class="text-slate-200 hover:text-cyan-300"
                                                >{{ sourceText(port.source) }}</Link>
                                                <span v-else-if="sourceText(port.source)" class="text-slate-200">{{ sourceText(port.source) }}</span>
                                                <span v-else class="text-slate-500">—</span>
                                            </td>
                                            <td class="px-3 py-2.5">
                                                <span v-if="portService(port)" class="kv-pill" :class="FTTH_SERVICE_PILL[portService(port)]">{{ serviceText(portService(port)) }}</span>
                                                <span v-else class="text-slate-500">—</span>
                                            </td>
                                            <td class="px-3 py-2.5">
                                                <!-- Satu port OTB bisa membawa beberapa ODC/ODP. -->
                                                <div v-if="port.children?.length" class="flex flex-col gap-1.5">
                                                    <Link v-for="child in port.children" :key="child.link_id" :href="route('ftth.show', child.id)" class="group inline-flex flex-col">
                                                        <span class="inline-flex items-center gap-1 font-semibold text-slate-100 group-hover:text-cyan-300">
                                                            {{ child.type_label }} · {{ child.name }}
                                                            <span v-if="child.port_no" class="font-normal text-slate-500">P{{ child.port_no }}</span>
                                                            <ExternalLink class="h-3 w-3 text-slate-500" />
                                                        </span>
                                                        <span class="text-slate-500">{{ childSummary(child) }}</span>
                                                    </Link>
                                                </div>
                                                <span v-else-if="port.target_label" class="text-slate-200">{{ port.target_label }}</span>
                                                <span v-else class="text-slate-500">—</span>
                                            </td>
                                            <td class="px-3 py-2.5">
                                                <span class="kv-pill" :class="{
                                                    'kv-pill-success': port.status === 'used',
                                                    'kv-pill-warning': port.status === 'reserved',
                                                    'kv-pill-danger': port.status === 'broken',
                                                    'kv-pill-muted': port.status === 'free',
                                                }">{{ portStatusText(port.status) }}</span>
                                            </td>
                                            <td class="px-3 py-2.5 text-center">
                                                <IconButton :title="$t('ftthnode.port_edit_title', { port: port.port_no })" @click="openPort(port)">
                                                    <Pencil class="h-4 w-4" />
                                                </IconButton>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <p v-if="!ports.length" class="px-3 py-8 text-center text-xs text-slate-500">{{ $t('ftthnode.ports_empty') }}</p>
                            <p v-else-if="!filteredPorts.length" class="px-3 py-8 text-center text-xs text-slate-500">{{ $t('ftthnode.ports_none_for_filter') }}</p>
                        </div>

                        <!-- ONU (ODP) -->
                        <div v-else-if="activeTab === 'onu'" class="p-4 sm:p-6">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="text-xs text-slate-500">{{ $t('ftthnode.onu_odp_hint') }}</p>
                                <PrimaryButton @click="childrenOpen = true">
                                    <Network class="mr-1.5 h-4 w-4" />
                                    {{ $t('ftthnode.manage_onu') }}
                                </PrimaryButton>
                            </div>

                            <p v-if="onuLoading" class="mt-4 flex items-center gap-2 text-xs text-slate-400">
                                <Loader2 class="h-4 w-4 animate-spin" /> {{ $t('ftthnode.onu_loading') }}
                            </p>
                            <p v-else-if="onuError" class="mt-4 text-xs text-rose-300">{{ onuError }}</p>
                            <p v-else-if="!onus.length" class="mt-4 rounded-xl border border-dashed border-white/10 px-3 py-8 text-center text-xs text-slate-500">
                                {{ $t('ftthnode.onu_empty') }}
                            </p>
                            <ul v-else class="mt-3 divide-y divide-white/5 rounded-xl border border-white/10">
                                <li v-for="onu in onus" :key="`${onu.snmp_olt_id}-${onu.slot}-${onu.port}-${onu.onu_id}`" class="flex flex-wrap items-center gap-3 px-3 py-2.5">
                                    <component :is="onu.online ? Wifi : WifiOff" class="h-4 w-4 flex-shrink-0" :class="onu.online ? 'text-emerald-400' : 'text-rose-400'" />
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate text-sm font-semibold text-slate-100">{{ onu.name || onu.serial_number || '—' }}</p>
                                        <p class="truncate text-xs text-slate-500">{{ onu.interface || `${onu.slot}/${onu.port}:${onu.onu_id}` }} · {{ onu.serial_number || '—' }}</p>
                                    </div>
                                    <span v-if="onu.rx_power_label" class="text-xs tabular-nums text-slate-400">{{ onu.rx_power_label }}</span>
                                    <span class="kv-pill" :class="onu.online ? 'kv-pill-success' : 'kv-pill-danger'">
                                        {{ onu.online ? $t('ftthnode.onu_status_online') : $t('ftthnode.onu_status_offline') }}
                                    </span>
                                    <IconButton :href="onuHref(onu)" :title="$t('ftthnode.onu_open')">
                                        <ExternalLink class="h-4 w-4" />
                                    </IconButton>
                                </li>
                            </ul>
                        </div>

                        <!-- Jalur (ODC/ODP): rantai hulu + induk -->
                        <div v-else-if="activeTab === 'path'" class="space-y-4 p-4 sm:p-6">
                            <div>
                                <h3 class="text-sm font-semibold text-white">{{ $t('ftthnode.topology_title') }}</h3>
                                <p class="mt-0.5 text-xs text-slate-500">{{ $t('ftthnode.topology_hint') }}</p>
                                <div class="mt-3">
                                    <TopologyChain :trace="trace" :olts="olts" :node="node" />
                                </div>
                            </div>

                            <div class="rounded-xl border border-white/10 bg-white/[0.03] p-4">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <h4 class="text-xs font-semibold uppercase tracking-wide text-slate-400">{{ $t('ftthnode.info_parent') }}</h4>
                                    <div class="flex items-center gap-1.5">
                                        <button type="button" class="kv-pill kv-pill-info" @click="formOpen = true">{{ $t('ftthnode.change_parent') }}</button>
                                        <button v-if="parent?.node" type="button" class="kv-pill kv-pill-danger" @click="detachParent">{{ $t('ftthnode.detach_parent') }}</button>
                                    </div>
                                </div>
                                <p class="mt-2 text-sm text-slate-200">
                                    <Link v-if="parent?.node" :href="route('ftth.show', parent.node.id)" class="hover:text-cyan-300">
                                        {{ parent.node.type_label }} · {{ parent.node.name }}
                                        <span v-if="parent.port_no" class="text-slate-500"> · Port {{ parent.port_no }}</span>
                                    </Link>
                                    <span v-else class="text-slate-500">{{ $t('ftthnode.no_parent') }}</span>
                                </p>
                                <p class="mt-1 text-xs text-slate-500">{{ $t('ftthnode.parent_optional_hint') }}</p>
                            </div>
                        </div>

                        <!-- Catatan -->
                        <div v-else class="space-y-3 p-4 sm:p-6">
                            <div class="flex items-center justify-between gap-2">
                                <h3 class="text-sm font-semibold text-white">{{ $t('ftthnode.notes_title') }}</h3>
                                <Link :href="notesHref" class="kv-pill kv-pill-info inline-flex items-center gap-1">
                                    <FileText class="h-3.5 w-3.5" />
                                    {{ $t('ftthnode.add_note') }}
                                </Link>
                            </div>
                            <ul v-if="records.length" class="space-y-2">
                                <li v-for="record in records" :key="record.id" class="rounded-xl border border-white/10 bg-white/[0.03] p-3">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-semibold text-slate-100">{{ record.title }}</span>
                                        <span class="text-xs text-slate-500">{{ record.created_at_human }}</span>
                                    </div>
                                    <p v-if="record.description" class="mt-1 line-clamp-2 text-xs text-slate-400">{{ record.description }}</p>
                                    <div class="mt-1.5 flex items-center gap-2 text-xs text-slate-500">
                                        <span class="kv-pill kv-pill-muted">{{ $t(`ftthnode.record_cat_${record.category}`) }}</span>
                                        <span>{{ record.author_name }}</span>
                                    </div>
                                </li>
                            </ul>
                            <p v-else class="text-xs text-slate-500">{{ $t('ftthnode.notes_empty') }}</p>
                        </div>
                    </div>
                </div>

                <!-- Panel samping: informasi, foto, lokasi (masing-masing SATU kali) -->
                <aside class="space-y-3 lg:col-span-4">
                    <section class="kv-card p-4">
                        <h2 class="text-sm font-semibold text-white">{{ $t('ftthnode.info_title') }}</h2>
                        <dl class="mt-2 space-y-1.5 text-xs">
                            <div v-if="!isOtb" class="flex justify-between gap-3"><dt class="text-slate-500">{{ $t('ftthnode.info_olt') }}</dt><dd class="text-right text-slate-200">{{ node.olt_name || '—' }}</dd></div>
                            <div class="flex justify-between gap-3"><dt class="text-slate-500">{{ $t('ftthnode.info_pon') }}</dt><dd class="text-right text-slate-200">{{ sourceLabel }}</dd></div>
                            <div v-if="!isOdp" class="flex justify-between gap-3"><dt class="text-slate-500">{{ $t('ftthnode.info_splitter') }}</dt><dd class="text-slate-200">{{ node.splitter_ratio || '—' }}</dd></div>
                            <div v-if="!isOdp" class="flex justify-between gap-3"><dt class="text-slate-500">{{ $t('ftthnode.info_connector') }}</dt><dd class="text-slate-200">{{ node.connector_type || '—' }}</dd></div>
                            <div class="flex justify-between gap-3"><dt class="text-slate-500">{{ $t('ftthnode.info_code') }}</dt><dd class="text-slate-200">{{ node.code || '—' }}</dd></div>
                            <div class="flex justify-between gap-3"><dt class="text-slate-500">{{ $t('ftthnode.info_installed') }}</dt><dd class="text-slate-200">{{ node.installed_at || '—' }}</dd></div>
                            <div class="flex justify-between gap-3"><dt class="text-slate-500">{{ $t('ftthnode.info_created_by') }}</dt><dd class="text-right text-slate-200">{{ node.created_by_name || '—' }}</dd></div>
                        </dl>
                        <div v-if="node.notes" class="mt-3 rounded-lg bg-black/20 p-2 text-xs text-slate-300">
                            <span class="block text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('ftthnode.f_notes') }}</span>
                            <span class="mt-0.5 block whitespace-pre-line">{{ node.notes }}</span>
                        </div>
                    </section>

                    <section class="kv-card p-4">
                        <FtthPhotoField :node="node" compact />
                    </section>

                    <section class="kv-card p-4">
                        <h2 class="flex items-center gap-1.5 text-sm font-semibold text-white">
                            <MapPin class="h-4 w-4 text-cyan-300" />
                            {{ $t('ftthnode.col_coords') }}
                        </h2>
                        <p class="mt-2 text-xs tabular-nums text-slate-300">{{ coordsLabel || $t('ftthnode.no_coords') }}</p>
                        <p v-if="node.address" class="mt-1 text-xs text-slate-400">{{ node.address }}</p>
                        <div class="mt-2 flex flex-wrap gap-3">
                            <a v-if="mapsHref" :href="mapsHref" target="_blank" rel="noopener" class="inline-flex items-center gap-1 text-xs font-semibold text-cyan-300 hover:text-cyan-200">
                                Google Maps <ExternalLink class="h-3.5 w-3.5" />
                            </a>
                            <Link :href="mapHref" class="inline-flex items-center gap-1 text-xs font-semibold text-cyan-300 hover:text-cyan-200">
                                <Network class="h-3.5 w-3.5" /> {{ $t('ftthnode.open_map') }}
                            </Link>
                        </div>
                    </section>
                </aside>
            </div>
        </div>

        <!-- OTB memakai form OTB-nya sendiri; ODC/ODP memakai form bergaya ODP. -->
        <OtbFormModal
            v-if="isOtb"
            :show="formOpen"
            :node="node"
            :port-presets="port_presets"
            :splitter-ratios="splitter_ratios"
            :connector-types="connector_types"
            @close="formOpen = false"
            @saved="formOpen = false"
        />
        <NodeFormModal
            v-else
            :show="formOpen"
            :node="node"
            :type="node.type"
            :olts="olts"
            :parent-candidates="parent_candidates"
            :port-presets="port_presets"
            :splitter-ratios="splitter_ratios"
            :connector-types="connector_types"
            :upstream-kinds="upstream_kinds"
            :link-kinds="link_kinds"
            @close="formOpen = false"
            @saved="formOpen = false"
        />

        <PortEditorModal
            :show="portEditorOpen"
            :node="node"
            :port="editingPort"
            :splitter-ratios="splitter_ratios"
            :olts="olts"
            :source-nodes="node.source_candidates ?? []"
            @close="portEditorOpen = false"
            @saved="portEditorOpen = false"
            @changed="reloadNode"
        />

        <ChildNodeManager
            :show="childrenOpen"
            :node="node"
            :onu-total="onu_total"
            @close="childrenOpen = false"
            @changed="reloadNode"
        />

        <!-- ODP: warna mengelompokkan per PON port (modal yang sama dengan peta & halaman ODP). -->
        <OdpColorModal
            v-if="isOdp"
            :show="colorOpen"
            :odp="node"
            :palette="color_palette"
            :port-count="node.port_odp_count ?? 1"
            @close="colorOpen = false"
        />
        <NodeColorModal
            v-else
            :show="colorOpen"
            :node="node"
            :palette="color_palette"
            :default-color="ftthColor({ type: node.type })"
            @close="colorOpen = false"
        />

        <ConfirmModal :state="confirmState" @confirm="handleConfirm" @cancel="handleCancel" />
    </AuthenticatedLayout>
</template>
