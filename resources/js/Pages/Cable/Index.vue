<script setup>
/**
 * Halaman daftar Kabel FTTH (`/kabel`).
 *
 * Peta dipakai untuk MENGGAMBAR rute; halaman ini untuk MEMBACA datanya: panjang, jenis,
 * isi core (warna serat standar TIA-598), dan perangkat yang dilayani. Kerangka, tabel,
 * kartu HP, dan urutan aksi mengikuti halaman ODP/OTB/ODC (`Pages/Odp/Index.vue`,
 * `Pages/Ftth/NodeIndex.vue`).
 */
import CableCoreGrid from '@/Components/Map/CableCoreGrid.vue';
import CableModal from '@/Components/Map/CableModal.vue';
import CableTraceModal from '@/Components/Map/CableTraceModal.vue';
import SpliceModal from '@/Components/Map/SpliceModal.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import ClientPagination from '@/Components/Shell/ClientPagination.vue';
import FilterCard from '@/Components/Shell/FilterCard.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { usePagination } from '@/Composables/usePagination';
import { Head, router } from '@inertiajs/vue3';
import { Cable, Layers, Link2, Loader2, MapPin, Network, Pencil, Plus, Route, Search, Trash2, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    cables: { type: Array, default: () => [] },
    olts: { type: Array, default: () => [] },
    kinds: { type: Array, default: () => [] },
    statuses: { type: Array, default: () => [] },
    fiber_palette: { type: Array, default: () => [] },
    // Perangkat FTTH (OTB/ODC/ODP) untuk memilih ujung sambungan.
    nodes: { type: Array, default: () => [] },
    splice_kinds: { type: Array, default: () => [] },
    can_edit: { type: Boolean, default: false },
});

const { confirmState, confirm, handleConfirm, handleCancel } = useConfirm();

const search = ref('');
const oltFilter = ref('all');
const kindFilter = ref('all');
const statusFilter = ref('all');

const hasFilter = computed(() => search.value.trim() !== ''
    || oltFilter.value !== 'all'
    || kindFilter.value !== 'all'
    || statusFilter.value !== 'all');

const clearFilters = () => {
    search.value = '';
    oltFilter.value = 'all';
    kindFilter.value = 'all';
    statusFilter.value = 'all';
};

const normalize = (value) => String(value ?? '').toLocaleLowerCase('id');

const filtered = computed(() => {
    const term = normalize(search.value.trim());

    return props.cables.filter((cable) => {
        if (oltFilter.value !== 'all') {
            const key = cable.snmp_olt_id == null ? 'none' : String(cable.snmp_olt_id);
            if (key !== String(oltFilter.value)) return false;
        }
        if (kindFilter.value !== 'all' && cable.kind !== kindFilter.value) return false;
        if (statusFilter.value !== 'all' && cable.status !== statusFilter.value) return false;
        if (!term) return true;

        return [cable.code, cable.name, cable.olt_name, cable.from_node, cable.to_node, cable.notes, cable.fiber_type]
            .some((field) => normalize(field).includes(term));
    });
});

const { page, pageSize, total, pageCount, pageItems, rangeStart, rangeEnd } = usePagination(filtered);

// Ringkasan mengikuti saringan aktif — angka di atas tabel harus sama dengan yang terlihat.
const summary = computed(() => {
    const rows = filtered.value;
    const length = rows.reduce((sum, cable) => sum + (Number(cable.length_m) || 0), 0);
    const cores = rows.reduce((sum, cable) => sum + (Number(cable.core_count) || 0), 0);
    const used = rows.reduce((sum, cable) => sum + (Number(cable.used_cores) || 0), 0);

    return {
        count: rows.length,
        lengthKm: length / 1000,
        cores,
        used,
    };
});

const lengthLabel = (meters) => (meters == null
    ? '—'
    : `${Math.round(Number(meters)).toLocaleString('id-ID')} m`);
const totalLengthLabel = computed(() => `${summary.value.lengthKm.toLocaleString('id-ID', { maximumFractionDigits: 1 })} km`);
const coreLabel = (cable) => (cable.core_count
    ? `${cable.used_cores}/${cable.core_count}`
    : `${cable.used_cores}/—`);

const mapHref = (cable) => route('map.index', { focus_cable_id: cable.id });
const drawHref = () => route('map.index', { draw_cable: 1 });

// Navigasi lewat router (bukan <a>) supaya memakai PrimaryButton yang baku di app ini.
const goDraw = () => router.visit(drawHref());
const goMap = (cable) => router.visit(mapHref(cable));

const statusClass = (status) => ({
    active: 'bg-emerald-500/10 text-emerald-300 ring-emerald-500/30',
    planned: 'bg-sky-500/10 text-sky-300 ring-sky-500/30',
    broken: 'bg-rose-500/10 text-rose-300 ring-rose-500/30',
    retired: 'bg-slate-500/10 text-slate-400 ring-slate-500/30',
}[status] ?? 'bg-slate-500/10 text-slate-400 ring-slate-500/30');

// --- ubah kabel ---
const formOpen = ref(false);
const editing = ref(null);

const openEdit = (cable) => {
    editing.value = cable;
    formOpen.value = true;
};

const formGeometry = computed(() => (editing.value?.geometry ?? []).map(([lng, lat]) => ({ lat, lng })));

const onSaved = () => {
    formOpen.value = false;
    router.reload({ only: ['cables', 'flash'], preserveScroll: true, preserveState: true });
};

const remove = async (cable) => {
    const ok = await confirm({
        title: t('map.cable_delete_title'),
        message: t('map.cable_delete_msg', { code: cable.code }),
        confirmLabel: t('common.delete'),
        variant: 'danger',
    });
    if (!ok) return;

    router.delete(route('map.cables.destroy', cable.id), { preserveScroll: true });
};

// --- detail isi core ---
const detailId = ref(null);
const detail = ref(null);
const detailLoading = ref(false);

const openDetail = async (cable) => {
    detailId.value = cable.id;
    detail.value = null;
    detailLoading.value = true;

    try {
        const { data } = await window.axios.get(route('map.cables.show', cable.id));
        detail.value = data;
    } catch {
        detail.value = null;
    } finally {
        detailLoading.value = false;
    }
};

const detailCable = computed(() => detail.value?.cable ?? props.cables.find((c) => c.id === detailId.value) ?? null);
const detailCores = computed(() => detail.value?.cores ?? []);
const savingCore = ref(null);
const coreError = ref('');

// Klik chip core = ubah penanda manual (kosong → terpakai → booking → kosong).
const toggleCore = async ({ core, status }) => {
    if (savingCore.value !== null || !detailId.value) return;

    savingCore.value = core;
    coreError.value = '';
    try {
        const { data } = await window.axios.post(route('map.cables.cores.mark', detailId.value), { core, status });
        if (detail.value) detail.value = { ...detail.value, cores: data.cores ?? detail.value.cores };
        // Angka "core terpakai" di tabel ikut segar tanpa memuat ulang seluruh halaman.
        router.reload({ only: ['cables'], preserveScroll: true, preserveState: true });
    } catch (exception) {
        coreError.value = exception?.response?.data?.message ?? t('map.cable_core_failed');
    } finally {
        savingCore.value = null;
    }
};

// --- editor deskripsi core (status + keterangan + pelanggan) ---
const coreEditor = ref({ open: false, core: '', status: 'used', label: '', onu: null });
const coreEditorBusy = ref(false);
// true = tautan pelanggan pada core ini dilepas saat disimpan.
const clearOnu = ref(false);

// Pencarian pelanggan (ONU) untuk ditautkan ke core — hasil dari ODP ujung kabel + pin peta.
const customerQuery = ref('');
const customers = ref([]);
const customersLoading = ref(false);
let customerTimer = null;

const searchCustomers = (query) => {
    if (!detailId.value) return;

    clearTimeout(customerTimer);
    customerTimer = setTimeout(async () => {
        customersLoading.value = true;
        try {
            const { data } = await window.axios.get(route('map.cables.customers', detailId.value), {
                params: { q: query },
            });
            customers.value = data.customers ?? [];
        } catch {
            customers.value = [];
        } finally {
            customersLoading.value = false;
        }
    }, 300);
};

watch(customerQuery, (value) => searchCustomers(value));

const linkCustomer = (customer) => {
    coreEditor.value.onu = customer;
    coreEditor.value.label = customer.customer_name || coreEditor.value.label;
    customerQuery.value = '';
    customers.value = [];
};

const clearCustomer = () => {
    coreEditor.value.onu = null;
    clearOnu.value = true;
};

const openCoreEditor = (core) => {
    clearOnu.value = false;
    customerQuery.value = '';
    customers.value = [];
    coreEditor.value = {
        open: true,
        core: core?.core ?? '',
        status: core?.status === 'free' ? 'used' : (core?.status ?? 'used'),
        label: core?.label ?? '',
        onu: core?.onu ?? null,
    };
};

const saveCoreEditor = async () => {
    if (coreEditorBusy.value || !detailId.value || !coreEditor.value.core) return;

    coreEditorBusy.value = true;
    coreError.value = '';
    try {
        const payload = {
            core: Number(coreEditor.value.core),
            status: coreEditor.value.status,
            label: coreEditor.value.label || null,
        };

        // Tautan pelanggan hanya dikirim bila berubah — supaya menyimpan status/keterangan
        // tidak menghapus tautan yang sudah ada.
        if (coreEditor.value.onu) {
            payload.onu = {
                snmp_olt_id: coreEditor.value.onu.snmp_olt_id,
                slot: coreEditor.value.onu.slot,
                port: coreEditor.value.onu.port,
                onu_id: coreEditor.value.onu.onu_id,
                serial_number: coreEditor.value.onu.serial_number ?? null,
                customer_name: coreEditor.value.onu.customer_name ?? null,
                interface: coreEditor.value.onu.interface ?? null,
            };
        } else if (clearOnu.value) {
            payload.clear_onu = true;
        }

        const { data } = await window.axios.post(route('map.cables.cores.mark', detailId.value), payload);
        if (detail.value) detail.value = { ...detail.value, cores: data.cores ?? detail.value.cores };
        coreEditor.value = { open: false, core: '', status: 'used', label: '', onu: null };
        clearOnu.value = false;
        router.reload({ only: ['cables'], preserveScroll: true, preserveState: true });
    } catch (exception) {
        coreError.value = exception?.response?.data?.message ?? t('map.cable_core_failed');
    } finally {
        coreEditorBusy.value = false;
    }
};

// --- konektivitas kabel: konek ke mana saja + warna core apa ---
const connectivity = ref(null);
const connectivityId = ref(null);
const connectivityLoading = ref(false);

const openConnectivity = async (cable) => {
    connectivityId.value = cable.id;
    connectivity.value = null;
    connectivityLoading.value = true;
    try {
        const { data } = await window.axios.get(route('map.cables.connectivity', cable.id));
        connectivity.value = data;
    } catch {
        connectivity.value = null;
    } finally {
        connectivityLoading.value = false;
    }
};

// --- hubungkan kabel (tanpa peta): sisi A = kabel ini, sisi B dipilih di modal ---
const spliceOpen = ref(false);
const spliceCable = ref(null);

const openSplice = (cable) => {
    spliceCable.value = cable;
    spliceOpen.value = true;
};

const onSpliceSaved = () => {
    spliceOpen.value = false;
    router.reload({ only: ['cables', 'flash'], preserveScroll: true, preserveState: true });
};

// --- telusur jalur satu core (hulu → hilir) ---
const traceOpen = ref(false);
const traceCable = ref(null);
const traceCore = ref(null);
const traceCores = ref([]);

const openTrace = async (cable, core = null) => {
    traceCable.value = cable;
    traceCore.value = core;
    traceCores.value = [];
    traceOpen.value = true;

    try {
        const { data } = await window.axios.get(route('map.cables.show', cable.id));
        traceCores.value = data.cores ?? [];
    } catch {
        traceCores.value = [];
    }
};
</script>

<template>
    <Head :title="$t('map.cables_title')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-lg font-semibold leading-tight text-white sm:text-xl">{{ $t('map.cables_title') }}</h2>
                    <p class="mt-0.5 text-xs text-slate-400">{{ $t('map.cables_subtitle', { count: cables.length }) }}</p>
                </div>
                <PrimaryButton v-if="can_edit" class="w-full sm:w-auto" @click="goDraw">
                    <Plus class="mr-2 h-4 w-4" />
                    {{ $t('map.cable_draw') }}
                </PrimaryButton>
            </div>
        </template>

        <div class="min-h-[60vh] pb-16 pt-5 sm:pt-8">
            <div class="w-full space-y-4 px-4 sm:px-6 lg:px-8">
                <!-- Ringkasan mengikuti saringan -->
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div class="kv-surface rounded-lg border border-white/10 bg-slate-900/40 px-4 py-3">
                        <p class="text-xs uppercase tracking-wide text-slate-500">{{ $t('map.cables_stat_count') }}</p>
                        <p class="mt-1 text-2xl font-semibold tabular-nums text-white">{{ summary.count }}</p>
                    </div>
                    <div class="kv-surface rounded-lg border border-white/10 bg-slate-900/40 px-4 py-3">
                        <p class="text-xs uppercase tracking-wide text-slate-500">{{ $t('map.cables_stat_length') }}</p>
                        <p class="mt-1 text-2xl font-semibold tabular-nums text-white">{{ totalLengthLabel }}</p>
                    </div>
                    <div class="kv-surface rounded-lg border border-white/10 bg-slate-900/40 px-4 py-3">
                        <p class="text-xs uppercase tracking-wide text-slate-500">{{ $t('map.cables_stat_cores') }}</p>
                        <p class="mt-1 text-2xl font-semibold tabular-nums text-white">
                            {{ summary.used }}<span class="text-base text-slate-400"> / {{ summary.cores }}</span>
                        </p>
                    </div>
                </div>

                <FilterCard :title="$t('map.cables_filter_title')" :subtitle="$t('map.cables_filter_subtitle')" :icon="Search">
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
                                :placeholder="$t('map.cables_search')"
                                :aria-label="$t('map.cables_search')"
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

                        <select v-model="oltFilter" class="kv-filter-control w-full sm:w-auto" :aria-label="$t('map.filter_olt')">
                            <option value="all">{{ $t('map.cables_all_olts') }}</option>
                            <option value="none">{{ $t('map.cable_olt_none_short') }}</option>
                            <option v-for="olt in olts" :key="olt.id" :value="olt.id">{{ olt.name }}</option>
                        </select>

                        <select v-model="kindFilter" class="kv-filter-control w-full sm:w-auto" :aria-label="$t('map.cable_kind')">
                            <option value="all">{{ $t('map.cables_all_kinds') }}</option>
                            <option v-for="kind in kinds" :key="kind.value" :value="kind.value">{{ $t(`map.cable_kind_${kind.value}`) }}</option>
                        </select>

                        <select v-model="statusFilter" class="kv-filter-control w-full sm:w-auto" :aria-label="$t('map.cable_status')">
                            <option value="all">{{ $t('map.cables_all_statuses') }}</option>
                            <option v-for="status in statuses" :key="status.value" :value="status.value">{{ $t(`map.cable_status_${status.value}`) }}</option>
                        </select>
                    </div>
                </FilterCard>

                <div class="kv-surface overflow-hidden rounded-lg border border-white/10 bg-slate-900/40 shadow-lg shadow-black/30">
                    <div class="flex items-center gap-3 border-b border-white/10 px-4 py-4 sm:px-6">
                        <div class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-cyan-500/15 ring-1 ring-cyan-500/30">
                            <Cable class="h-5 w-5 text-cyan-400" />
                        </div>
                        <div>
                            <h3 class="text-base font-semibold text-white">{{ $t('map.cables_list_title') }}</h3>
                            <p class="mt-0.5 text-xs text-slate-500">{{ $t('map.cables_list_sub', { count: filtered.length }) }}</p>
                        </div>
                    </div>

                    <div v-if="!cables.length" class="px-6 py-12 text-center">
                        <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-slate-800/60 ring-1 ring-slate-500/30">
                            <Cable class="h-7 w-7 text-slate-400" />
                        </div>
                        <h3 class="text-sm font-semibold text-white">{{ $t('map.cables_empty_title') }}</h3>
                        <p class="mt-1 text-sm text-slate-500">{{ $t('map.cables_empty_desc') }}</p>
                        <div v-if="can_edit" class="mt-5">
                            <PrimaryButton @click="goDraw">
                                <Plus class="mr-2 h-4 w-4" />
                                {{ $t('map.cable_draw') }}
                            </PrimaryButton>
                        </div>
                    </div>

                    <div v-else-if="!filtered.length" class="px-6 py-12 text-center">
                        <p class="text-sm font-semibold text-slate-200">{{ $t('map.cables_no_match') }}</p>
                        <p class="mt-1 text-sm text-slate-500">{{ $t('map.cables_no_match_sub') }}</p>
                        <button type="button" class="mt-4 rounded-lg border border-white/10 px-4 py-2 text-sm text-slate-300 transition-colors hover:bg-white/5" @click="clearFilters">
                            {{ $t('common.reset') }}
                        </button>
                    </div>

                    <template v-else>
                        <!-- HP: kartu -->
                        <div class="kv-mobile-list">
                            <article v-for="cable in pageItems" :key="cable.id" class="kv-mobile-card">
                                <div class="kv-mobile-card-header">
                                    <div class="min-w-0">
                                        <h4 class="kv-mobile-card-title flex items-center gap-1.5">
                                            <span class="inline-block h-2.5 w-2.5 shrink-0 rounded-sm ring-1 ring-slate-400/70" :style="{ background: cable.color }"></span>
                                            <span class="truncate">{{ cable.code }}</span>
                                        </h4>
                                        <p class="kv-mobile-card-subtitle">
                                            {{ cable.name || $t(`map.cable_kind_${cable.kind}`) }}
                                            <template v-if="cable.olt_name"> · {{ cable.olt_name }}</template>
                                        </p>
                                    </div>
                                </div>
                                <div class="kv-mobile-field">
                                    <span>{{ $t('map.cable_length') }}</span>
                                    <span class="tabular-nums text-slate-200">{{ lengthLabel(cable.length_m) }}</span>
                                </div>
                                <div class="kv-mobile-field">
                                    <span>{{ $t('map.cables_col_cores') }}</span>
                                    <span class="tabular-nums text-slate-200">{{ coreLabel(cable) }}</span>
                                </div>
                                <div class="kv-mobile-field">
                                    <span>{{ $t('map.cable_status') }}</span>
                                    <span class="rounded-md px-2 py-0.5 text-xs font-semibold ring-1" :class="statusClass(cable.status)">
                                        {{ $t(`map.cable_status_${cable.status}`) }}
                                    </span>
                                </div>
                                <div class="mt-3 flex flex-wrap gap-2 border-t border-white/10 pt-3">
                                    <IconButton :href="mapHref(cable)" variant="info" :title="$t('map.cables_view_map')">
                                        <MapPin class="h-4 w-4" />
                                    </IconButton>
                                    <IconButton :title="$t('map.cables_view_cores')" @click="openDetail(cable)">
                                        <Layers class="h-4 w-4" />
                                    </IconButton>
                                    <IconButton :title="$t('map.cable_connectivity')" @click="openConnectivity(cable)">
                                        <Network class="h-4 w-4" />
                                    </IconButton>
                                    <IconButton :title="$t('map.trace_title')" @click="openTrace(cable)">
                                        <Route class="h-4 w-4" />
                                    </IconButton>
                                    <IconButton v-if="can_edit" :title="$t('map.splice_connect')" @click="openSplice(cable)">
                                        <Link2 class="h-4 w-4" />
                                    </IconButton>
                                    <IconButton v-if="can_edit" :title="$t('common.edit')" @click="openEdit(cable)">
                                        <Pencil class="h-4 w-4" />
                                    </IconButton>
                                    <IconButton v-if="can_edit" variant="danger" :title="$t('common.delete')" @click="remove(cable)">
                                        <Trash2 class="h-4 w-4" />
                                    </IconButton>
                                </div>
                            </article>
                        </div>

                        <!-- Desktop: tabel -->
                        <div class="kv-table-desktop">
                            <table class="w-full min-w-[860px] text-xs">
                                <thead>
                                    <tr class="border-b border-white/10 bg-canvas-3/40">
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $t('map.cables_col_cable') }}</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $t('map.cable_kind') }}</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $t('map.cables_col_cores') }}</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $t('map.cable_length') }}</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $t('map.cable_olt') }}</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $t('map.cable_status') }}</th>
                                        <th class="px-4 py-3 text-center text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $t('common.actions') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-white/5">
                                    <tr v-for="cable in pageItems" :key="cable.id" class="transition-colors duration-150 hover:bg-white/[0.03]">
                                        <td class="px-4 py-3">
                                            <span class="flex items-center gap-2">
                                                <span class="inline-block h-2.5 w-2.5 shrink-0 rounded-sm ring-1 ring-slate-400/70" :style="{ background: cable.color }"></span>
                                                <span class="min-w-0">
                                                    <span class="block font-semibold text-white">{{ cable.code }}</span>
                                                    <span class="block truncate text-xs text-slate-400">{{ cable.name || '—' }}</span>
                                                </span>
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-slate-300">{{ $t(`map.cable_kind_${cable.kind}`) }}</td>
                                        <td class="px-4 py-3 tabular-nums text-slate-300">
                                            {{ coreLabel(cable) }}
                                            <span v-if="cable.fiber_type" class="ml-1 text-xs text-slate-500">{{ cable.fiber_type }}</span>
                                        </td>
                                        <td class="px-4 py-3 tabular-nums text-slate-300">{{ lengthLabel(cable.length_m) }}</td>
                                        <td class="px-4 py-3 text-slate-300">{{ cable.olt_name || $t('map.cable_olt_none_short') }}</td>
                                        <td class="px-4 py-3">
                                            <span class="inline-flex rounded-md px-2 py-0.5 text-xs font-semibold ring-1" :class="statusClass(cable.status)">
                                                {{ $t(`map.cable_status_${cable.status}`) }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3">
                                            <div class="flex justify-center gap-1.5">
                                                <IconButton :href="mapHref(cable)" variant="info" :title="$t('map.cables_view_map')">
                                                    <MapPin class="h-4 w-4" />
                                                </IconButton>
                                                <IconButton :title="$t('map.cables_view_cores')" @click="openDetail(cable)">
                                                    <Layers class="h-4 w-4" />
                                                </IconButton>
                                                <IconButton :title="$t('map.cable_connectivity')" @click="openConnectivity(cable)">
                                                    <Network class="h-4 w-4" />
                                                </IconButton>
                                                <IconButton :title="$t('map.trace_title')" @click="openTrace(cable)">
                                                    <Route class="h-4 w-4" />
                                                </IconButton>
                                                <IconButton v-if="can_edit" :title="$t('map.splice_connect')" @click="openSplice(cable)">
                                                    <Link2 class="h-4 w-4" />
                                                </IconButton>
                                                <IconButton v-if="can_edit" :title="$t('common.edit')" @click="openEdit(cable)">
                                                    <Pencil class="h-4 w-4" />
                                                </IconButton>
                                                <IconButton v-if="can_edit" variant="danger" :title="$t('common.delete')" @click="remove(cable)">
                                                    <Trash2 class="h-4 w-4" />
                                                </IconButton>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <ClientPagination
                            v-if="filtered.length"
                            :page="page"
                            :page-size="pageSize"
                            :page-count="pageCount"
                            :total="total"
                            :range-start="rangeStart"
                            :range-end="rangeEnd"
                            :label="$t('map.cables_label')"
                            @update:page="page = $event"
                            @update:page-size="pageSize = $event"
                        />
                    </template>
                </div>
            </div>
        </div>

        <!-- Ubah atribut kabel (rute tidak diubah di sini — rute digambar di peta). -->
        <CableModal
            :show="formOpen"
            :geometry="formGeometry"
            :cable="editing"
            :olts="olts"
            :fiber-palette="fiber_palette"
            default-olt="all"
            @close="formOpen = false"
            @saved="onSaved"
        />

        <!-- Detail kabel + isi core berwarna serat standar -->
        <Modal :show="detailId !== null" max-width="lg" @close="detailId = null">
            <div v-if="detailCable" class="p-6">
                <div class="flex items-start gap-2">
                    <span class="mt-0.5 flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-cyan-500/15 text-cyan-300">
                        <Cable class="h-5 w-5" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <h3 class="truncate text-base font-semibold text-white">{{ detailCable.code }}</h3>
                        <p class="truncate text-xs text-slate-400">{{ detailCable.name || $t(`map.cable_kind_${detailCable.kind}`) }}</p>
                    </div>
                    <IconButton :title="$t('common.close')" @click="detailId = null">
                        <X class="h-4 w-4" />
                    </IconButton>
                </div>

                <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                    <dt class="text-slate-500">{{ $t('map.cable_length') }}</dt>
                    <dd class="text-right font-semibold tabular-nums text-slate-100">{{ lengthLabel(detailCable.length_m) }}</dd>
                    <dt class="text-slate-500">{{ $t('map.cable_slack') }}</dt>
                    <dd class="text-right tabular-nums text-slate-300">{{ detailCable.slack_percent ?? 0 }}%</dd>
                    <dt class="text-slate-500">{{ $t('map.cable_olt') }}</dt>
                    <dd class="truncate text-right text-slate-300">{{ detailCable.olt_name || '—' }}</dd>
                    <dt class="text-slate-500">{{ $t('map.cables_col_endpoints') }}</dt>
                    <dd class="truncate text-right text-slate-300">
                        {{ detailCable.from_node || '—' }} → {{ detailCable.to_node || '—' }}
                    </dd>
                </dl>

                <div class="mt-4 border-t border-white/10 pt-3">
                    <p v-if="detailLoading" class="flex items-center gap-2 text-xs text-slate-400">
                        <Loader2 class="h-3.5 w-3.5 animate-spin" /> {{ $t('common.loading') }}
                    </p>
                    <p v-else-if="!detailCores.length" class="text-xs text-slate-400">{{ $t('map.cable_cores_empty') }}</p>
                    <template v-else>
                        <CableCoreGrid
                            :cores="detailCores"
                            :editable="can_edit"
                            :saving="savingCore"
                            show-labels
                            @toggle="toggleCore"
                        />
                        <p v-if="coreError" class="mt-1.5 text-xs text-rose-300">{{ coreError }}</p>

                        <!-- Edit status + keterangan core (mis. nama pelanggan / catatan lapangan) -->
                        <div v-if="can_edit" class="mt-3 rounded-lg border border-white/10 bg-white/5 p-2.5">
                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_core_edit_title') }}</p>
                            <div class="mt-1.5 grid gap-2 sm:grid-cols-3">
                                <select v-model="coreEditor.core" class="kv-input w-full">
                                    <option value="">{{ $t('map.cable_core_choose') }}</option>
                                    <option v-for="core in detailCores" :key="core.core" :value="core.core">#{{ core.core }}</option>
                                </select>
                                <select v-model="coreEditor.status" class="kv-input w-full">
                                    <option value="used">{{ $t('map.cable_core_used') }}</option>
                                    <option value="reserved">{{ $t('map.cable_core_reserved') }}</option>
                                    <option value="free">{{ $t('map.cable_core_free') }}</option>
                                </select>
                                <input
                                    v-model="coreEditor.label"
                                    type="text"
                                    maxlength="120"
                                    class="kv-input w-full"
                                    :placeholder="$t('map.cable_core_label_placeholder')"
                                />
                            </div>

                            <!-- Tautkan pelanggan (ONU) langsung ke core, bukan keterangan bebas -->
                            <div class="relative mt-2">
                                <div v-if="coreEditor.onu" class="flex flex-wrap items-center gap-2 rounded-lg border border-cyan-500/30 bg-cyan-500/10 px-2.5 py-1.5">
                                    <span class="min-w-0 flex-1 text-xs">
                                        <span class="block truncate font-semibold text-cyan-100">{{ coreEditor.onu.customer_name || coreEditor.onu.interface }}</span>
                                        <span class="block truncate text-cyan-300/80">
                                            {{ coreEditor.onu.interface }}<template v-if="coreEditor.onu.serial_number"> · {{ coreEditor.onu.serial_number }}</template>
                                        </span>
                                    </span>
                                    <button
                                        type="button"
                                        class="inline-flex min-h-8 items-center rounded-lg border border-rose-500/30 bg-rose-500/10 px-2 text-xs font-semibold text-rose-200 transition hover:bg-rose-500/20"
                                        @click="clearCustomer"
                                    >
                                        {{ $t('map.cable_core_unlink') }}
                                    </button>
                                </div>
                                <template v-else>
                                    <input
                                        v-model="customerQuery"
                                        type="search"
                                        class="kv-input w-full"
                                        :placeholder="$t('map.cable_core_customer_search')"
                                        :aria-label="$t('map.cable_core_customer_search')"
                                    />
                                    <p v-if="customersLoading" class="mt-1 flex items-center gap-1.5 text-xs text-slate-400">
                                        <Loader2 class="h-3 w-3 animate-spin" /> {{ $t('common.loading') }}
                                    </p>
                                    <ul
                                        v-else-if="customers.length"
                                        class="absolute left-0 right-0 top-full z-20 mt-1 max-h-48 overflow-y-auto overscroll-contain rounded-lg border border-white/10 bg-slate-900/95 py-1 shadow-xl"
                                    >
                                        <li v-for="customer in customers" :key="`${customer.snmp_olt_id}-${customer.slot}-${customer.port}-${customer.onu_id}`">
                                            <button
                                                type="button"
                                                class="flex w-full items-start gap-2 px-2.5 py-1.5 text-left transition-colors hover:bg-white/5"
                                                @click="linkCustomer(customer)"
                                            >
                                                <span class="min-w-0 flex-1">
                                                    <span class="block truncate text-xs font-semibold text-slate-100">
                                                        {{ customer.label }}
                                                    </span>
                                                    <span class="block truncate text-xs text-slate-400">
                                                        {{ customer.interface }}<template v-if="customer.odp_name"> · {{ customer.odp_name }}</template>
                                                    </span>
                                                </span>
                                            </button>
                                        </li>
                                    </ul>
                                    <p v-else-if="customerQuery" class="mt-1 text-xs text-slate-500">{{ $t('map.cable_core_customer_empty') }}</p>
                                </template>
                            </div>
                            <div class="mt-2 flex justify-end">
                                <button
                                    type="button"
                                    class="inline-flex min-h-9 items-center gap-1.5 rounded-lg bg-cyan-500 px-3 text-xs font-semibold text-slate-950 transition hover:bg-cyan-400 disabled:opacity-50"
                                    :disabled="coreEditorBusy || !coreEditor.core"
                                    @click="saveCoreEditor"
                                >
                                    <Loader2 v-if="coreEditorBusy" class="h-3.5 w-3.5 animate-spin" />
                                    {{ $t('common.save') }}
                                </button>
                            </div>
                        </div>
                    </template>
                </div>

                <p v-if="detailCable.notes" class="mt-3 rounded-lg bg-white/5 px-3 py-2 text-xs text-slate-300">{{ detailCable.notes }}</p>

                <div class="mt-6 flex flex-wrap items-center justify-end gap-2">
                    <SecondaryButton type="button" @click="detailId = null">{{ $t('common.close') }}</SecondaryButton>
                    <SecondaryButton type="button" @click="openTrace(detailCable); detailId = null">
                        <Route class="mr-2 h-4 w-4" />
                        {{ $t('map.trace_title') }}
                    </SecondaryButton>
                    <PrimaryButton type="button" @click="goMap(detailCable)">
                        <MapPin class="mr-2 h-4 w-4" />
                        {{ $t('map.cables_view_map') }}
                    </PrimaryButton>
                </div>
            </div>
        </Modal>

        <!-- Konektivitas: kabel ini tersambung ke mana saja, dengan core & warna apa -->
        <Modal :show="connectivityId !== null" max-width="2xl" @close="connectivityId = null">
            <div class="p-6">
                <div class="flex items-start gap-2">
                    <span class="mt-0.5 flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-cyan-500/15 text-cyan-300">
                        <Network class="h-5 w-5" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <h3 class="truncate text-base font-semibold text-white">
                            {{ connectivity?.cable?.code ?? $t('map.cable_connectivity') }}
                        </h3>
                        <p class="truncate text-xs text-slate-400">
                            {{ connectivity?.cable?.name || $t('map.cable_connectivity_sub') }}
                        </p>
                    </div>
                    <IconButton :title="$t('common.close')" @click="connectivityId = null">
                        <X class="h-4 w-4" />
                    </IconButton>
                </div>

                <p v-if="connectivityLoading" class="mt-4 flex items-center gap-2 text-sm text-slate-400">
                    <Loader2 class="h-4 w-4 animate-spin" /> {{ $t('common.loading') }}
                </p>

                <div v-else-if="connectivity" class="mt-4 space-y-4">
                    <!-- Ujung perangkat -->
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cables_col_endpoints') }}</p>
                        <div class="mt-1 flex flex-wrap items-center gap-2 text-sm text-slate-200">
                            <span class="rounded-md bg-white/5 px-2 py-1">{{ connectivity.endpoints?.from?.name || '—' }}</span>
                            <span class="text-slate-500">→</span>
                            <span class="rounded-md bg-white/5 px-2 py-1">{{ connectivity.endpoints?.to?.name || '—' }}</span>
                        </div>
                    </div>

                    <!-- Titik temu -->
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_connectivity_splices') }}</p>
                        <p v-if="!connectivity.splices?.length" class="mt-1 text-sm text-slate-400">{{ $t('map.cable_connectivity_no_splice') }}</p>
                        <ul v-else class="mt-1 space-y-1.5">
                            <li
                                v-for="splice in connectivity.splices"
                                :key="splice.id"
                                class="flex flex-wrap items-center gap-2 rounded-lg border border-white/10 bg-white/5 px-2.5 py-2 text-sm"
                            >
                                <span
                                    class="inline-flex h-6 w-6 items-center justify-center rounded text-xs font-bold text-slate-950"
                                    :style="{ backgroundColor: splice.color }"
                                    :title="splice.color_key ? $t('map.fiber_color_' + splice.color_key) : ''"
                                >
                                    {{ splice.core ?? '–' }}
                                </span>
                                <span class="text-slate-400">↔</span>
                                <template v-if="splice.target?.type === 'cable'">
                                    <span
                                        class="inline-flex h-6 w-6 items-center justify-center rounded text-xs font-bold text-slate-950"
                                        :style="{ backgroundColor: splice.target.color }"
                                        :title="splice.target.color_key ? $t('map.fiber_color_' + splice.target.color_key) : ''"
                                    >
                                        {{ splice.target.core ?? '–' }}
                                    </span>
                                    <span class="font-semibold text-slate-100">{{ splice.target.code }}</span>
                                </template>
                                <template v-else>
                                    <span class="rounded-md bg-white/5 px-2 py-0.5 font-semibold text-slate-100">{{ splice.target?.name }}</span>
                                    <span v-if="splice.target?.port" class="text-xs text-slate-400">port {{ splice.target.port }}</span>
                                </template>
                                <span class="rounded-md bg-cyan-500/10 px-2 py-0.5 text-xs font-semibold text-cyan-300">{{ splice.kind_label }}</span>
                                <span v-if="splice.closure_name" class="text-xs text-slate-400">{{ splice.closure_name }}</span>
                                <span v-if="splice.loss_db !== null" class="text-xs tabular-nums text-slate-400">{{ splice.loss_db }} dB</span>
                                <span v-if="splice.record" class="text-xs text-slate-400">· {{ splice.record.title }}</span>
                            </li>
                        </ul>
                    </div>

                    <!-- Tautan topologi -->
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_connectivity_links') }}</p>
                        <p v-if="!connectivity.links?.length" class="mt-1 text-sm text-slate-400">{{ $t('map.cable_connectivity_no_link') }}</p>
                        <ul v-else class="mt-1 space-y-1.5">
                            <li
                                v-for="(link, index) in connectivity.links"
                                :key="index"
                                class="flex flex-wrap items-center gap-2 rounded-lg border border-white/10 bg-white/5 px-2.5 py-2 text-sm"
                            >
                                <span
                                    class="inline-flex h-6 w-6 items-center justify-center rounded text-xs font-bold text-slate-950"
                                    :style="{ backgroundColor: link.color || '#94a3b8' }"
                                    :title="link.color_key ? $t('map.fiber_color_' + link.color_key) : ''"
                                >
                                    {{ link.core ?? '–' }}
                                </span>
                                <span class="text-slate-400">→</span>
                                <span class="font-semibold text-slate-100">{{ link.to_node || '—' }}</span>
                                <span class="rounded-md bg-white/5 px-2 py-0.5 text-xs text-slate-400">{{ link.kind }}</span>
                            </li>
                        </ul>
                    </div>
                </div>

                <div class="mt-6 flex flex-wrap items-center justify-end gap-2">
                    <SecondaryButton type="button" @click="connectivityId = null">{{ $t('common.close') }}</SecondaryButton>
                    <PrimaryButton
                        v-if="can_edit && connectivity?.cable"
                        type="button"
                        @click="openSplice({ id: connectivity.cable.id, code: connectivity.cable.code, core_count: connectivity.cable.core_count }); connectivityId = null"
                    >
                        <Link2 class="mr-2 h-4 w-4" />
                        {{ $t('map.splice_connect') }}
                    </PrimaryButton>
                </div>
            </div>
        </Modal>

        <CableTraceModal
            :show="traceOpen"
            :cable="traceCable"
            :cores="traceCores"
            :initial-core="traceCore"
            @close="traceOpen = false"
        />

        <SpliceModal
            :show="spliceOpen"
            :lock-ends="false"
            :a-end="spliceCable ? { type: 'cable', cable_id: spliceCable.id } : null"
            :b-end="null"
            :point="null"
            :cables="cables"
            :nodes="nodes"
            :kinds="splice_kinds"
            @close="spliceOpen = false"
            @saved="onSpliceSaved"
        />

        <ConfirmModal :state="confirmState" @confirm="handleConfirm" @cancel="handleCancel" />
    </AuthenticatedLayout>
</template>
