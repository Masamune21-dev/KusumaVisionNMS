<script setup>
/**
 * Halaman daftar OTB — tampilan OTB dipertahankan (permintaan pemilik 17 Nov 2026) saat
 * halaman ODC disamakan dengan halaman ODP (`Ftth/NodeIndex.vue`).
 *
 * Kolom kapasitas port, induk, splitter, anak, dan jumlah ONU keturunan (agregat dari
 * ODP), karena OTB tidak menautkan ONU langsung. OTB berdiri sendiri: tanpa OLT acuan,
 * sumber fiber diatur per port di halaman detail.
 */
import ConfirmModal from '@/Components/ConfirmModal.vue';
import ChildNodeManager from '@/Components/Ftth/ChildNodeManager.vue';
import FtthPhotoField from '@/Components/Ftth/FtthPhotoField.vue';
import NodeColorModal from '@/Components/Ftth/NodeColorModal.vue';
import OtbFormModal from '@/Components/Ftth/OtbFormModal.vue';
import IconButton from '@/Components/IconButton.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import ClientPagination from '@/Components/Shell/ClientPagination.vue';
import FilterCard from '@/Components/Shell/FilterCard.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { usePagination } from '@/Composables/usePagination';
import { FTTH_TYPE_META, ftthColor, portUsagePercent } from '@/lib/ftth';
import { Head, Link, router } from '@inertiajs/vue3';
import { Camera, MapPin, Network, Palette, Pencil, Plus, Search, Server, Trash2, Waypoints, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    type: { type: String, default: 'otb' },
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

const typeLabel = computed(() => props.type_label || t('ftthnode.type_otb'));

const search = ref('');
const statusFilter = ref('all');
const sourceFilter = ref('all');

// OTB dinilai dari jumlah sumber per port (PON OLT / port perangkat lain / teks bebas).
const nodeSourceCount = (node) => Number(node.source_count ?? 0) + Number(node.labeled_source_count ?? 0);
const sourceLabel = (node) =>
    nodeSourceCount(node) > 0 ? t('ftthnode.source_count', { count: nodeSourceCount(node) }) : t('ftthnode.no_source_yet');

const sourceFilterOptions = computed(() => [
    { value: 'all', label: t('ftthnode.all_sources') },
    { value: 'has', label: t('ftthnode.col_source') },
    { value: 'none', label: t('ftthnode.no_source_yet') },
]);

const filtered = computed(() => {
    const term = search.value.trim().toLowerCase();

    return props.nodes.filter((node) => {
        if (statusFilter.value !== 'all' && node.status !== statusFilter.value) return false;
        if (sourceFilter.value !== 'all' && (nodeSourceCount(node) > 0 ? 'has' : 'none') !== sourceFilter.value) return false;
        if (!term) return true;

        return [node.name, node.code, node.notes].filter(Boolean).join(' ').toLowerCase().includes(term);
    });
});

const hasFilter = computed(() => search.value.trim() !== '' || statusFilter.value !== 'all' || sourceFilter.value !== 'all');

const clearFilters = () => {
    search.value = '';
    statusFilter.value = 'all';
    sourceFilter.value = 'all';
};

const { page, pageSize, total, pageCount, pageItems, rangeStart, rangeEnd } = usePagination(filtered);

const usage = (node) => portUsagePercent(node.used_ports_count, node.ports_count || node.port_count);
const usageClass = (node) => {
    const percent = usage(node);
    if (percent === null) return 'bg-slate-600';
    if (percent >= 100) return 'bg-rose-400';
    if (percent >= 80) return 'bg-amber-400';

    return 'bg-cyan-400';
};

const coordsLabel = (node) =>
    node.latitude != null && node.longitude != null ? `${Number(node.latitude).toFixed(5)}, ${Number(node.longitude).toFixed(5)}` : '—';

const mapsHref = (node) =>
    node.latitude != null && node.longitude != null ? `https://www.google.com/maps?q=${node.latitude},${node.longitude}` : null;

// --- form ---
const formOpen = ref(false);
const editing = ref(null);

const openCreate = () => {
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

// --- aksi cepat per baris: kelola anak, foto, warna ---
const childrenOpen = ref(false);
const childrenNode = ref(null);

const openChildren = (node) => {
    childrenNode.value = node;
    childrenOpen.value = true;
};

// Angka anak/ONU/port ikut segar setelah anak atau ONU diubah di modal.
const reloadNodes = () => router.reload({ only: ['nodes', 'flash'] });

// Simpan id lalu cari ulang dari prop: `nodes` diganti utuh oleh reload, objek langsung bisa basi.
const photoNodeId = ref(null);
const photoNode = computed(() => props.nodes.find((node) => node.id === photoNodeId.value) ?? null);

const colorNodeId = ref(null);
const colorNode = computed(() => props.nodes.find((node) => node.id === colorNodeId.value) ?? null);
const nodeColor = (node) => ftthColor(node);
const typeDefaultColor = FTTH_TYPE_META.otb.color;
</script>

<template>
    <Head :title="typeLabel" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-lg font-semibold leading-tight text-white sm:text-xl">{{ typeLabel }}</h2>
                    <p class="mt-0.5 text-xs text-slate-400">{{ $t('ftthnode.subtitle', { count: nodes.length }) }}</p>
                </div>
                <PrimaryButton class="w-full sm:w-auto" @click="openCreate">
                    <Plus class="mr-2 h-4 w-4" />
                    {{ $t('ftthnode.add_otb') }}
                </PrimaryButton>
            </div>
        </template>

        <div class="flex flex-col gap-3 px-4 pb-16 pt-5 sm:px-6 sm:pt-8 lg:px-8">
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
                            class="kv-filter-control w-full !pl-9"
                            :placeholder="$t('ftthnode.search_placeholder')"
                            :aria-label="$t('ftthnode.search_placeholder')"
                        />
                    </div>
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

            <div class="kv-table-card">
                <div class="flex items-center justify-between border-b border-white/10 px-4 py-4 sm:px-6">
                    <div>
                        <h3 class="text-base font-semibold text-white">{{ typeLabel }}</h3>
                        <p class="mt-0.5 text-xs text-slate-500">{{ $t('ftthnode.subtitle', { count: filtered.length }) }}</p>
                    </div>
                </div>

                <!-- Kartu HP -->
                <div class="kv-mobile-list">
                    <article v-for="node in pageItems" :key="node.id" class="kv-mobile-card">
                        <div class="kv-mobile-card-header">
                            <div class="min-w-0">
                                <h4 class="kv-mobile-card-title">{{ node.name }}</h4>
                                <p class="kv-mobile-card-subtitle">
                                    {{ [node.code, sourceLabel(node)].filter(Boolean).join(' · ') || '—' }}
                                </p>
                            </div>
                            <span class="kv-pill" :class="node.status === 'active' ? 'kv-pill-success' : 'kv-pill-muted'">
                                {{ $t(`ftthnode.status_${node.status}`) }}
                            </span>
                        </div>
                        <div class="kv-mobile-fields">
                            <div class="kv-mobile-field">
                                <span class="kv-mobile-label">{{ $t('ftthnode.col_ports') }}</span>
                                <span class="kv-mobile-value tabular-nums">{{ node.used_ports_count }}/{{ node.ports_count || node.port_count || 0 }}</span>
                            </div>
                            <div class="kv-mobile-field">
                                <span class="kv-mobile-label">{{ $t('ftthnode.col_parent') }}</span>
                                <span class="kv-mobile-value">{{ node.parent ? `${node.parent.type_label} · ${node.parent.name}` : $t('ftthnode.no_parent') }}</span>
                            </div>
                            <div class="kv-mobile-field">
                                <span class="kv-mobile-label">{{ $t('ftthnode.col_onu') }}</span>
                                <span class="kv-mobile-value tabular-nums">{{ node.onu_total }}</span>
                            </div>
                            <div class="kv-mobile-field">
                                <span class="kv-mobile-label">{{ $t('ftthnode.col_asset_code') }}</span>
                                <span class="kv-mobile-value">{{ node.code || '—' }}</span>
                            </div>
                        </div>
                        <!-- Aksi: urutan, ikon, dan warna SAMA dengan daftar ODC & ODP. -->
                        <div class="mt-3 flex flex-wrap gap-2 border-t border-white/10 pt-3">
                            <IconButton :href="route('ftth.show', node.id)" variant="info" :title="$t('ftthnode.view_detail')">
                                <Waypoints class="h-4 w-4" />
                            </IconButton>
                            <IconButton :title="$t('ftthnode.manage_children_otb')" @click="openChildren(node)">
                                <Network class="h-4 w-4" />
                            </IconButton>
                            <IconButton :title="$t('ftthnode.photo_title')" @click="photoNodeId = node.id">
                                <Camera class="h-4 w-4" :class="node.photo_url ? 'text-cyan-300' : ''" />
                            </IconButton>
                            <IconButton :title="$t('ftthnode.color_title')" @click="colorNodeId = node.id">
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

                <!-- Tabel desktop -->
                <div class="kv-table-desktop">
                    <table class="w-full min-w-[980px] text-xs">
                        <thead>
                            <tr class="border-b border-white/10 text-left text-slate-500">
                                <th class="px-4 py-3 font-semibold uppercase tracking-wider">{{ $t('ftthnode.col_name') }}</th>
                                <th class="px-4 py-3 font-semibold uppercase tracking-wider">{{ $t('ftthnode.col_pon') }}</th>
                                <th class="px-4 py-3 font-semibold uppercase tracking-wider">{{ $t('ftthnode.col_parent') }}</th>
                                <th class="px-4 py-3 font-semibold uppercase tracking-wider">{{ $t('ftthnode.col_ports') }}</th>
                                <th class="px-4 py-3 font-semibold uppercase tracking-wider">{{ $t('ftthnode.col_splitter') }}</th>
                                <th class="px-4 py-3 text-center font-semibold uppercase tracking-wider">{{ $t('ftthnode.col_children') }}</th>
                                <th class="px-4 py-3 text-center font-semibold uppercase tracking-wider">{{ $t('ftthnode.col_onu') }}</th>
                                <th class="px-4 py-3 font-semibold uppercase tracking-wider">{{ $t('ftthnode.col_coords') }}</th>
                                <th class="px-4 py-3 text-center font-semibold uppercase tracking-wider">{{ $t('common.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="node in pageItems" :key="node.id" class="border-b border-white/5 last:border-0 hover:bg-white/[0.03]">
                                <td class="px-4 py-3">
                                    <div class="flex items-center gap-2">
                                        <span class="flex h-8 w-8 flex-shrink-0 items-center justify-center overflow-hidden rounded-lg bg-cyan-500/10 ring-1 ring-cyan-500/20">
                                            <img v-if="node.photo_url" :src="node.photo_url" :alt="node.name" class="h-full w-full object-cover" loading="lazy" />
                                            <Server v-else class="h-4 w-4 text-cyan-300" />
                                        </span>
                                        <div class="min-w-0">
                                            <Link :href="route('ftth.show', node.id)" class="block truncate font-semibold text-slate-100 hover:text-cyan-300">{{ node.name }}</Link>
                                            <span class="block truncate text-xs text-slate-500">{{ node.code || '—' }}</span>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-4 py-3 tabular-nums text-slate-300">{{ sourceLabel(node) }}</td>
                                <td class="px-4 py-3 text-slate-300">
                                    <template v-if="node.parent?.id">
                                        <Link :href="route('ftth.show', node.parent.id)" class="hover:text-cyan-300">{{ node.parent.type_label }} · {{ node.parent.name }}</Link>
                                        <span v-if="node.parent.port_no" class="text-slate-500"> · P{{ node.parent.port_no }}</span>
                                    </template>
                                    <span v-else class="text-slate-500">{{ $t('ftthnode.no_parent') }}</span>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex items-center gap-2">
                                        <span class="tabular-nums text-slate-200">{{ node.used_ports_count }}/{{ node.ports_count || node.port_count || 0 }}</span>
                                        <span class="h-1.5 w-16 overflow-hidden rounded-full bg-white/10">
                                            <span class="block h-full rounded-full" :class="usageClass(node)" :style="{ width: `${usage(node) ?? 0}%` }"></span>
                                        </span>
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-slate-300">{{ node.splitter_ratio || '—' }}</td>
                                <td class="px-4 py-3 text-center tabular-nums text-slate-300">{{ node.children_count }}</td>
                                <td class="px-4 py-3 text-center tabular-nums text-slate-300">{{ node.onu_total }}</td>
                                <td class="px-4 py-3">
                                    <a v-if="mapsHref(node)" :href="mapsHref(node)" target="_blank" rel="noopener" class="tabular-nums text-slate-300 hover:text-cyan-300">
                                        {{ coordsLabel(node) }}
                                    </a>
                                    <span v-else class="text-slate-500">{{ $t('ftthnode.no_coords') }}</span>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex items-center justify-center gap-1.5">
                                        <IconButton :href="route('ftth.show', node.id)" variant="info" :title="$t('ftthnode.view_detail')">
                                            <Waypoints class="h-4 w-4" />
                                        </IconButton>
                                        <IconButton :title="$t('ftthnode.manage_children_otb')" @click="openChildren(node)">
                                            <Network class="h-4 w-4" />
                                        </IconButton>
                                        <IconButton :title="$t('ftthnode.photo_title')" @click="photoNodeId = node.id">
                                            <Camera class="h-4 w-4" :class="node.photo_url ? 'text-cyan-300' : ''" />
                                        </IconButton>
                                        <IconButton :title="$t('ftthnode.color_title')" @click="colorNodeId = node.id">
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

                <div v-if="!nodes.length" class="flex flex-col items-center gap-2 px-6 py-12 text-center">
                    <MapPin class="h-8 w-8 text-slate-600" />
                    <h3 class="text-sm font-semibold text-slate-200">{{ $t('ftthnode.empty_title', { type: typeLabel }) }}</h3>
                    <p class="max-w-md text-xs text-slate-500">{{ $t('ftthnode.empty_desc') }}</p>
                    <button type="button" class="mt-2 kv-pill kv-pill-info" @click="openCreate">+ {{ $t('ftthnode.add_otb') }}</button>
                </div>
                <div v-else-if="!filtered.length" class="flex flex-col items-center gap-2 px-6 py-12 text-center">
                    <h3 class="text-sm font-semibold text-slate-200">{{ $t('ftthnode.no_match_title', { type: typeLabel }) }}</h3>
                    <p class="max-w-md text-xs text-slate-500">{{ $t('odp.no_match_sub') }}</p>
                    <button type="button" class="kv-filter-reset mt-2" @click="clearFilters">
                        <X class="h-4 w-4" /> {{ $t('common.reset') }}
                    </button>
                </div>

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
            </div>
        </div>

        <OtbFormModal
            :show="formOpen"
            :node="editing"
            :port-presets="port_presets"
            :splitter-ratios="splitter_ratios"
            :connector-types="connector_types"
            @close="formOpen = false"
            @saved="formOpen = false"
        />

        <!-- Kelola ODC/ODP anak — modal yang sama dengan halaman detail. -->
        <ChildNodeManager
            :show="childrenOpen"
            :node="childrenNode ?? {}"
            @close="childrenOpen = false"
            @changed="reloadNodes"
        />

        <!-- Foto perangkat — komponen generik (rute ftth.photo.*). -->
        <Modal :show="photoNode !== null" max-width="lg" @close="photoNodeId = null">
            <div v-if="photoNode" class="p-6">
                <h3 class="mb-1 truncate text-lg font-semibold text-white">{{ photoNode.name }}</h3>
                <p class="mb-4 text-xs text-slate-400">{{ photoNode.type_label }}</p>
                <FtthPhotoField :node="photoNode" />
                <div class="mt-6 flex justify-end">
                    <SecondaryButton @click="photoNodeId = null">{{ $t('common.close') }}</SecondaryButton>
                </div>
            </div>
        </Modal>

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
