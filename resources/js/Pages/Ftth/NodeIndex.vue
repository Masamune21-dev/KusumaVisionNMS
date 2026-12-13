<script setup>
/**
 * Halaman daftar OTB / ODC (satu komponen, prop `type`).
 *
 * Kerangka, tabel, kartu HP, dan urutan aksi SAMA dengan halaman ODP
 * (`Pages/Odp/Index.vue`). Kolom: Nama · OLT · Port · Jumlah ODP · Jumlah ONU ·
 * Koordinat · Aksi. ONU = agregat ODP di bawahnya (OTB/ODC tak menautkan ONU langsung).
 */
import ConfirmModal from '@/Components/ConfirmModal.vue';
import ChildNodeManager from '@/Components/Ftth/ChildNodeManager.vue';
import FtthPhotoField from '@/Components/Ftth/FtthPhotoField.vue';
import NodeColorModal from '@/Components/Ftth/NodeColorModal.vue';
import NodeFormModal from '@/Components/Ftth/NodeFormModal.vue';
import IconButton from '@/Components/IconButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import Modal from '@/Components/Modal.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import ClientPagination from '@/Components/Shell/ClientPagination.vue';
import FilterCard from '@/Components/Shell/FilterCard.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { usePagination } from '@/Composables/usePagination';
import { FTTH_TYPE_META, ftthColor } from '@/lib/ftth';
import { Head, Link, router } from '@inertiajs/vue3';
import { Boxes, Camera, Network, Palette, Pencil, Plus, Search, Server, Trash2, Waypoints, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    type: { type: String, required: true },
    type_label: { type: String, default: '' },
    nodes: { type: Array, default: () => [] },
    olts: { type: Array, default: () => [] },
    parent_candidates: { type: Array, default: () => [] },
    port_presets: { type: Array, default: () => [] },
    splitter_ratios: { type: Array, default: () => [] },
    connector_types: { type: Array, default: () => [] },
    upstream_kinds: { type: Array, default: () => [] },
    link_kinds: { type: Array, default: () => [] },
    color_palette: { type: Array, default: () => [] },
    color_default: { type: String, default: '#94a3b8' },
});

const { confirmState, confirm, handleConfirm, handleCancel } = useConfirm();

const typeLabel = computed(() => props.type_label || (props.type === 'odc' ? t('ftthnode.type_odc') : t('ftthnode.type_otb')));
const TypeIcon = computed(() => (props.type === 'odc' ? Boxes : Server));

const search = ref('');
const oltFilter = ref('all');
// Filter PON port (ODC terikat satu PON) — sama seperti halaman ODP.
const portFilter = ref('all');

const portOptions = computed(() => {
    const seen = new Map();
    props.nodes
        .filter((node) => oltFilter.value === 'all' || node.snmp_olt_id === Number(oltFilter.value))
        .filter((node) => node.slot !== null && node.port !== null)
        .forEach((node) => seen.set(`${node.slot}/${node.port}`, { slot: node.slot, port: node.port }));

    return [...seen.values()].sort((a, b) => a.slot - b.slot || a.port - b.port);
});

const onOltChange = () => {
    portFilter.value = 'all';
};

// ODC wajib punya OLT acuan (server menolak tanpa OLT) → tombol Tambah mati bila belum ada OLT.
const canCreate = computed(() => props.type === 'otb' || props.olts.length > 0);
const statusFilter = ref('all');
const sourceFilter = ref('all');

const sourceLabel = (node) => {
    if (node.type === 'otb' || node.snmp_olt_id == null) {
        return nodeSourceCount(node) > 0
            ? t('ftthnode.source_count', { count: nodeSourceCount(node) })
            : t('ftthnode.no_source_yet');
    }
    if (node.slot !== null && node.port !== null) return `${node.slot}/${node.port}`;
    if (node.upstream_label) return node.upstream_label;

    return t('ftthnode.no_source');
};

// OTB tidak punya satu `upstream_kind`; filter sumber memakai jumlah sumber per port.
const nodeSourceCount = (node) => Number(node.source_count ?? 0) + Number(node.labeled_source_count ?? 0);
const nodeSourceKind = (node) =>
    node.type === 'otb' ? (nodeSourceCount(node) > 0 ? 'olt_pon' : 'none') : (node.upstream_kind || 'none');

// Opsi filter sumber untuk OTB: hanya ada dua keadaan nyata (ada sumber per port / belum ada).
const sourceFilterOptions = computed(() =>
    props.type === 'otb'
        ? [
              { value: 'all', label: t('ftthnode.all_sources') },
              { value: 'olt_pon', label: t('ftthnode.col_source') },
              { value: 'none', label: t('ftthnode.no_source_yet') },
          ]
        : [{ value: 'all', label: t('ftthnode.all_sources') }, ...props.upstream_kinds],
);

const filtered = computed(() => {
    const term = search.value.trim().toLowerCase();

    return props.nodes.filter((node) => {
        // OTB tidak punya OLT acuan → filter OLT dilewati.
        if (props.type !== 'otb' && oltFilter.value !== 'all' && node.snmp_olt_id !== Number(oltFilter.value)) return false;
        if (props.type !== 'otb' && portFilter.value !== 'all') {
            const key = node.slot !== null && node.port !== null ? `${node.slot}/${node.port}` : 'none';
            if (key !== portFilter.value) return false;
        }
        if (statusFilter.value !== 'all' && node.status !== statusFilter.value) return false;
        if (sourceFilter.value !== 'all' && nodeSourceKind(node) !== sourceFilter.value) return false;
        if (!term) return true;

        return [node.name, node.code, node.olt_name, node.notes, node.upstream_label]
            .filter(Boolean)
            .join(' ')
            .toLowerCase()
            .includes(term);
    });
});

const hasFilter = computed(
    () =>
        search.value.trim() !== '' ||
        oltFilter.value !== 'all' ||
        portFilter.value !== 'all' ||
        statusFilter.value !== 'all' ||
        sourceFilter.value !== 'all',
);

const clearFilters = () => {
    search.value = '';
    oltFilter.value = 'all';
    portFilter.value = 'all';
    statusFilter.value = 'all';
    sourceFilter.value = 'all';
};

const { page, pageSize, total, pageCount, pageItems, rangeStart, rangeEnd } = usePagination(filtered);

// Kolom "Port": PON OLT (ODC) atau ringkasan sumber per port (OTB).
const portLabel = (node) => sourceLabel(node);
const detailHref = (node) => route('ftth.show', node.id);

const coordsLabel = (node) =>
    node.latitude != null && node.longitude != null ? `${Number(node.latitude).toFixed(5)}, ${Number(node.longitude).toFixed(5)}` : '—';

// Peta internal (fokus ke pin perangkat) — seperti tombol peta di halaman ODP.
const mapHref = (node) =>
    node.latitude != null && node.longitude != null ? route('map.index', { focus_node_id: node.id }) : null;

// --- form ---
const formOpen = ref(false);
const editing = ref(null);

const openCreate = () => {
    if (!canCreate.value) return;
    editing.value = null;
    formOpen.value = true;
};

const openEdit = (node) => {
    editing.value = node;
    formOpen.value = true;
};

const remove = async (node) => {
    const ok = await confirm({
        title: t('ftthnode.delete_title', { type: node.type_label }),
        message: t('ftthnode.delete_msg'),
        confirmLabel: t('ftthnode.delete'),
        variant: 'danger',
    });
    if (!ok) return;

    router.delete(route('ftth.destroy', node.id), { preserveScroll: true });
};

// --- aksi cepat per baris (sama seperti halaman ODP): kelola anak, foto, warna ---
const childrenOpen = ref(false);
const childrenNode = ref(null);

const openChildren = (node) => {
    childrenNode.value = node;
    childrenOpen.value = true;
};

// Simpan id lalu cari ulang dari prop: `nodes` diganti utuh oleh reload, objek langsung bisa basi.
const photoNodeId = ref(null);
const photoNode = computed(() => props.nodes.find((node) => node.id === photoNodeId.value) ?? null);

const colorNodeId = ref(null);
const colorNode = computed(() => props.nodes.find((node) => node.id === colorNodeId.value) ?? null);
const nodeColor = (node) => ftthColor(node);
// Kolom "Jumlah ODP": ODC membawahi ODP; OTB bisa membawahi ODC & ODP.
const childCountLabel = computed(() => (props.type === 'odc' ? t('ftthnode.col_odp_count') : t('ftthnode.col_child_count')));
const typeDefaultColor = computed(() => FTTH_TYPE_META[props.type]?.color ?? props.color_default);

// Angka anak/ONU/port di daftar ikut segar setelah anak atau ONU diubah di modal.
const reloadNodes = () => router.reload({ only: ['nodes', 'flash'] });

const openColor = (node) => {
    colorNodeId.value = node.id;
};
</script>

<template>
    <Head :title="typeLabel" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-lg font-semibold leading-tight text-white sm:text-xl">{{ typeLabel }}</h2>
                    <p class="mt-0.5 text-xs text-slate-400">{{ $t('ftthnode.typed_subtitle', { count: nodes.length, type: typeLabel }) }}</p>
                </div>
                <PrimaryButton class="w-full sm:w-auto" :disabled="!canCreate" @click="openCreate">
                    <Plus class="mr-2 h-4 w-4" />
                    {{ type === 'odc' ? $t('ftthnode.add_odc') : $t('ftthnode.add_otb') }}
                </PrimaryButton>
            </div>
        </template>

        <div class="min-h-[60vh] pt-5 pb-16 sm:pt-8">
            <div class="w-full space-y-4 px-4 sm:px-6 lg:px-8">
                <FilterCard :title="$t('ftthnode.filter_title')" :subtitle="$t('ftthnode.filter_subtitle')" :icon="Search">
                    <template #actions>
                        <button v-if="hasFilter" type="button" class="kv-filter-reset" @click="clearFilters">
                            <X class="h-4 w-4" /> {{ $t('common.reset') }}
                        </button>
                    </template>

                    <div class="flex flex-wrap items-center gap-2">
                        <div class="relative w-full sm:w-72">
                            <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-cyan-400" />
                            <input
                                v-model="search"
                                type="search"
                                class="kv-filter-control w-full !pl-9 !pr-9"
                                :placeholder="$t('ftthnode.search_placeholder')"
                                :aria-label="$t('ftthnode.search_placeholder')"
                            />
                            <button
                                v-if="search"
                                type="button"
                                class="absolute right-2 top-1/2 -translate-y-1/2 rounded p-1 text-slate-400 hover:text-slate-200"
                                :title="$t('common.clear_search')"
                                :aria-label="$t('common.clear_search')"
                                @click="search = ''"
                            >
                                <X class="h-4 w-4" />
                            </button>
                        </div>
                        <select
                            v-if="type !== 'otb'"
                            v-model="oltFilter"
                            class="kv-filter-control w-full sm:w-auto"
                            :aria-label="$t('ftthnode.all_olts')"
                            @change="onOltChange"
                        >
                            <option value="all">{{ $t('ftthnode.all_olts') }}</option>
                            <option v-for="olt in olts" :key="olt.id" :value="olt.id">{{ olt.name }}</option>
                        </select>
                        <select v-if="type !== 'otb'" v-model="portFilter" class="kv-filter-control w-full sm:w-auto" :aria-label="$t('odp.all_ports')">
                            <option value="all">{{ $t('odp.all_ports') }}</option>
                            <option value="none">{{ $t('odp.no_port') }}</option>
                            <option v-for="p in portOptions" :key="`${p.slot}/${p.port}`" :value="`${p.slot}/${p.port}`">{{ p.slot }}/{{ p.port }}</option>
                        </select>
                        <select v-model="sourceFilter" class="kv-filter-control w-full sm:w-auto" :aria-label="$t('ftthnode.all_sources')">
                            <option v-for="kind in sourceFilterOptions" :key="kind.value" :value="kind.value">{{ kind.label }}</option>
                        </select>
                        <select v-model="statusFilter" class="kv-filter-control w-full sm:w-auto" :aria-label="$t('ftthnode.all_status')">
                            <option value="all">{{ $t('ftthnode.all_status') }}</option>
                            <option value="planned">{{ $t('ftthnode.status_planned') }}</option>
                            <option value="active">{{ $t('ftthnode.status_active') }}</option>
                            <option value="maintenance">{{ $t('ftthnode.status_maintenance') }}</option>
                            <option value="retired">{{ $t('ftthnode.status_retired') }}</option>
                        </select>
                    </div>
                </FilterCard>

                <div class="kv-surface overflow-hidden rounded-lg border border-white/10 bg-slate-900/40 shadow-lg shadow-black/30 backdrop-blur-xl">
                    <div class="flex items-center gap-3 border-b border-white/10 px-4 py-4 sm:px-6">
                        <div class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-sky-500/15 ring-1 ring-cyan-500/30">
                            <component :is="TypeIcon" class="h-5 w-5 text-cyan-400" />
                        </div>
                        <div>
                            <h3 class="text-base font-semibold text-white">{{ $t('ftthnode.list_title', { type: typeLabel }) }}</h3>
                            <p class="mt-0.5 text-xs text-slate-500">{{ $t('ftthnode.list_sub', { count: filtered.length, type: typeLabel }) }}</p>
                        </div>
                    </div>

                    <div v-if="!nodes.length" class="px-6 py-12 text-center">
                        <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-slate-800/60 ring-1 ring-slate-500/30">
                            <component :is="TypeIcon" class="h-7 w-7 text-slate-400" />
                        </div>
                        <h3 class="text-sm font-semibold text-white">{{ $t('ftthnode.empty_title', { type: typeLabel }) }}</h3>
                        <p class="mt-1 text-sm text-slate-500">{{ $t('ftthnode.empty_desc') }}</p>
                        <div class="mt-5">
                            <PrimaryButton :disabled="!canCreate" @click="openCreate">
                                <Plus class="mr-2 h-4 w-4" />
                                {{ type === 'odc' ? $t('ftthnode.add_odc') : $t('ftthnode.add_otb') }}
                            </PrimaryButton>
                        </div>
                    </div>

                    <div v-else-if="!filtered.length" class="px-6 py-12 text-center">
                        <p class="text-sm font-semibold text-slate-200">{{ $t('ftthnode.no_match_title', { type: typeLabel }) }}</p>
                        <p class="mt-1 text-sm text-slate-500">{{ $t('odp.no_match_sub') }}</p>
                        <button type="button" class="mt-4 rounded-lg border border-white/10 px-4 py-2 text-sm text-slate-300 transition-colors hover:bg-white/5" @click="clearFilters">
                            {{ $t('common.reset') }}
                        </button>
                    </div>

                    <template v-else>
                        <!-- Mobile -->
                        <div class="kv-mobile-list">
                            <article v-for="node in pageItems" :key="node.id" class="kv-mobile-card">
                                <div class="kv-mobile-card-header">
                                    <div class="min-w-0">
                                        <h4 class="kv-mobile-card-title flex items-center gap-1.5">
                                            <span class="inline-block h-2.5 w-2.5 shrink-0 rounded-sm ring-1 ring-slate-400/70" :style="{ background: nodeColor(node) }"></span>
                                            {{ node.name }}
                                        </h4>
                                        <p class="kv-mobile-card-subtitle">
                                            <template v-if="type !== 'otb'">{{ node.olt_name || '—' }} · {{ $t('odp.col_port') }} </template>{{ portLabel(node) }}
                                        </p>
                                    </div>
                                </div>
                                <div class="kv-mobile-field">
                                    <span>{{ childCountLabel }}</span>
                                    <span class="tabular-nums text-slate-200">{{ node.children_count }}</span>
                                </div>
                                <div class="kv-mobile-field">
                                    <span>{{ $t('odp.col_onu_count') }}</span>
                                    <span class="tabular-nums text-slate-200">{{ node.onu_total }}</span>
                                </div>
                                <div class="kv-mobile-field">
                                    <span>{{ $t('odp.col_coords') }}</span>
                                    <a v-if="mapHref(node)" :href="mapHref(node)" class="text-cyan-300 hover:underline">{{ coordsLabel(node) }}</a>
                                    <span v-else class="text-slate-500">{{ $t('ftthnode.no_coords') }}</span>
                                </div>
                                <div class="mt-3 flex flex-wrap gap-2 border-t border-white/10 pt-3">
                                    <IconButton :href="detailHref(node)" variant="info" :title="$t('ftthnode.view_detail')">
                                        <Waypoints class="h-4 w-4" />
                                    </IconButton>
                                    <IconButton :title="$t(type === 'odc' ? 'ftthnode.manage_children_odc' : 'ftthnode.manage_children_otb')" @click="openChildren(node)">
                                        <Network class="h-4 w-4" />
                                    </IconButton>
                                    <IconButton :title="$t('ftthnode.photo_title')" @click="photoNodeId = node.id">
                                        <Camera class="h-4 w-4" :class="node.photo_url ? 'text-cyan-300' : ''" />
                                    </IconButton>
                                    <IconButton :title="$t('ftthnode.color_title')" @click="openColor(node)">
                                        <span class="relative inline-flex">
                                            <Palette class="h-4 w-4" />
                                            <span class="absolute -bottom-0.5 -right-1 h-2 w-2 rounded-full ring-1 ring-slate-400/80" :style="{ background: nodeColor(node) }"></span>
                                        </span>
                                    </IconButton>
                                    <IconButton :title="$t('common.edit')" @click="openEdit(node)">
                                        <Pencil class="h-4 w-4" />
                                    </IconButton>
                                    <IconButton variant="danger" :title="$t('common.delete')" @click="remove(node)">
                                        <Trash2 class="h-4 w-4" />
                                    </IconButton>
                                </div>
                            </article>
                        </div>

                        <!-- Desktop -->
                        <div class="kv-table-desktop">
                            <table class="w-full min-w-[820px] text-xs">
                                <thead>
                                    <tr class="border-b border-white/10 bg-canvas-3/40">
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $t('ftthnode.f_name_typed', { type: typeLabel }) }}</th>
                                        <th v-if="type !== 'otb'" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $t('odp.col_olt') }}</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">{{ type === 'otb' ? $t('ftthnode.col_source') : $t('odp.col_port') }}</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">{{ childCountLabel }}</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $t('odp.col_onu_count') }}</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $t('odp.col_coords') }}</th>
                                        <th class="px-4 py-3 text-center text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $t('common.actions') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-white/5">
                                    <tr v-for="node in pageItems" :key="node.id" class="transition-colors duration-150 hover:bg-white/[0.03]">
                                        <td class="px-4 py-3 font-medium text-white">
                                            <span class="flex items-center gap-2">
                                                <!-- Titik warna = warna pin perangkat ini di peta. -->
                                                <span class="inline-block h-2.5 w-2.5 shrink-0 rounded-sm ring-1 ring-slate-400/70" :style="{ background: nodeColor(node) }"></span>
                                                <img
                                                    v-if="node.photo_url"
                                                    :src="node.photo_url"
                                                    :alt="node.name"
                                                    class="h-8 w-8 shrink-0 cursor-pointer rounded-md object-cover ring-1 ring-white/15"
                                                    loading="lazy"
                                                    @click="photoNodeId = node.id"
                                                />
                                                {{ node.name }}
                                            </span>
                                        </td>
                                        <td v-if="type !== 'otb'" class="px-4 py-3 text-xs text-slate-300">{{ node.olt_name || '—' }}</td>
                                        <td class="px-4 py-3 text-xs tabular-nums text-slate-300">{{ portLabel(node) }}</td>
                                        <td class="px-4 py-3 text-xs tabular-nums text-slate-300">{{ node.children_count }}</td>
                                        <td class="px-4 py-3 text-xs tabular-nums text-slate-300">{{ node.onu_total }}</td>
                                        <td class="px-4 py-3 text-xs">
                                            <a v-if="mapHref(node)" :href="mapHref(node)" class="text-cyan-300 hover:underline">{{ coordsLabel(node) }}</a>
                                            <span v-else class="text-slate-500">{{ $t('ftthnode.no_coords') }}</span>
                                        </td>
                                        <td class="px-4 py-3">
                                            <div class="flex justify-center gap-1.5">
                                                <IconButton :href="detailHref(node)" variant="info" :title="$t('ftthnode.view_detail')">
                                                    <Waypoints class="h-4 w-4" />
                                                </IconButton>
                                                <IconButton :title="$t(type === 'odc' ? 'ftthnode.manage_children_odc' : 'ftthnode.manage_children_otb')" @click="openChildren(node)">
                                                    <Network class="h-4 w-4" />
                                                </IconButton>
                                                <IconButton :title="$t('ftthnode.photo_title')" @click="photoNodeId = node.id">
                                                    <Camera class="h-4 w-4" :class="node.photo_url ? 'text-cyan-300' : ''" />
                                                </IconButton>
                                                <IconButton :title="$t('ftthnode.color_title')" @click="openColor(node)">
                                                    <span class="relative inline-flex">
                                                        <Palette class="h-4 w-4" />
                                                        <span class="absolute -bottom-0.5 -right-1 h-2 w-2 rounded-full ring-1 ring-slate-400/80" :style="{ background: nodeColor(node) }"></span>
                                                    </span>
                                                </IconButton>
                                                <IconButton :title="$t('common.edit')" @click="openEdit(node)">
                                                    <Pencil class="h-4 w-4" />
                                                </IconButton>
                                                <IconButton variant="danger" :title="$t('common.delete')" @click="remove(node)">
                                                    <Trash2 class="h-4 w-4" />
                                                </IconButton>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Selalu tampil bila ada data (info rentang + jumlah per halaman), bukan hanya saat > 1 halaman. -->
                        <ClientPagination
                            v-if="filtered.length"
                            :page="page"
                            :page-size="pageSize"
                            :page-count="pageCount"
                            :total="total"
                            :range-start="rangeStart"
                            :range-end="rangeEnd"
                            :label="typeLabel"
                            @update:page="page = $event"
                            @update:page-size="pageSize = $event"
                        />
                    </template>
                </div>
            </div>
        </div>

        <NodeFormModal
            :show="formOpen"
            :node="editing"
            :type="type"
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

        <!-- Kelola ODP/perangkat anak — modal yang sama dengan halaman detail. -->
        <ChildNodeManager
            :show="childrenOpen"
            :node="childrenNode ?? {}"
            @close="childrenOpen = false"
            @changed="reloadNodes"
        />

        <!-- Foto perangkat — komponen generik OTB/ODC/ODP (rute ftth.photo.*). -->
        <Modal :show="photoNode !== null" max-width="lg" @close="photoNodeId = null">
            <div v-if="photoNode" class="p-6">
                <h3 class="mb-1 truncate text-lg font-semibold text-white">{{ photoNode.name }}</h3>
                <p class="mb-4 text-xs text-slate-400">{{ photoNode.type_label }}<template v-if="photoNode.olt_name"> · {{ photoNode.olt_name }}</template></p>
                <FtthPhotoField :node="photoNode" />
                <div class="mt-6 flex justify-end">
                    <SecondaryButton @click="photoNodeId = null">{{ $t('common.close') }}</SecondaryButton>
                </div>
            </div>
        </Modal>

        <!-- Warna pin perangkat — palet dikirim server. -->
        <NodeColorModal
            :show="colorNode !== null"
            :node="colorNode"
            :palette="color_palette"
            :default-color="typeDefaultColor"
            @close="colorNodeId = null"
        />

        <ConfirmModal :state="confirmState" @confirm="handleConfirm" @cancel="handleCancel" />
    </AuthenticatedLayout>
</template>
