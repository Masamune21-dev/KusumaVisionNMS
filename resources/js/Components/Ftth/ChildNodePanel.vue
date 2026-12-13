<script setup>
/**
 * Panel "Kelola ODC / ODP / ONU" untuk OTB/ODC (dan "Kelola ONU" untuk ODP) — isi bersama
 * modal `ChildNodeManager` dan editor port (`PortEditorModal`, terkunci ke satu port lewat
 * prop `portNo` saat jalur FTTH dipilih).
 *
 * Satu modal dua panel:
 *  - kiri: daftar anak + kandidat (ODP untuk ODC; ODC/ODP untuk OTB) + port induk;
 *  - kanan: bila anak yang dipilih ODP, daftar ONU terhubung & kandidat bisa langsung
 *    dipasang/dilepas (endpoint yang sama dengan halaman ODP: `odp.onus` + `onu-odp.assign`).
 *
 * Semua aksi memakai endpoint server yang sudah ada; modal hanya menyatukan alurnya.
 */
import ConfirmModal from '@/Components/ConfirmModal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { ftthSourceText } from '@/lib/ftth';
import {
    ArrowLeftRight,
    Boxes,
    Check,
    Loader2,
    Plus,
    Search,
    Unlink,
    Waypoints,
    Wifi,
    WifiOff,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    /** true = panel terlihat → (muat ulang) data. */
    active: { type: Boolean, default: false },
    node: { type: Object, required: true },
    /** Kunci ke satu port induk (editor port): pilihan port disembunyikan, anak disaring. */
    portNo: { type: Number, default: null },
    /** Total ONU node (dari halaman detail) — dipakai mode ODP mengelola dirinya sendiri. */
    onuTotal: { type: Number, default: 0 },
});

const emit = defineEmits(['changed']);

const { confirmState, confirm, handleConfirm, handleCancel } = useConfirm();

const list = ref({ children: [], candidates: [], ports: [] });
const loading = ref(false);
const error = ref('');

// ODP tidak punya anak (tidak boleh jadi induk): modal berubah mode menjadi
// "kelola ONU perangkat ini sendiri", alur sama dengan halaman daftar ODP.
const isSelfOdp = computed(() => props.node.type === 'odp');

const selectedId = ref(null);
const candidateId = ref('');
const candidatePort = ref('');
const busy = ref(false);

const onus = ref({ connected: [], available: [] });
const onuLoading = ref(false);
const onuError = ref('');
const onuSearch = ref('');
const onuBusyKey = ref('');

const locked = computed(() => props.portNo !== null);
// Anak yang ditampilkan: semua, atau hanya yang di port terkunci.
const visibleChildren = computed(() =>
    locked.value ? list.value.children.filter((row) => Number(row.port_no) === Number(props.portNo)) : list.value.children,
);
const selected = computed(() =>
    isSelfOdp.value ? props.node : visibleChildren.value.find((row) => row.id === selectedId.value) ?? null,
);
const selectedOdp = computed(() => (selected.value?.type === 'odp' ? selected.value : null));

// Port yang masih bisa ditempati anak. Port OTB boleh membawa banyak ODC/ODP; `occupied`
// dari server hanya port feeder (OTB) atau port ODC yang sudah berisi satu ODP.
const freePorts = computed(() => (list.value.ports ?? []).filter((port) => !port.occupied));
// Mode terkunci: bisa menambah bila port itu bukan port feeder.
const canAddHere = computed(() =>
    locked.value ? freePorts.value.some((port) => Number(port.port_no) === Number(props.portNo)) : freePorts.value.length > 0,
);

// Port WAJIB untuk OTB (banyak port dengan sumber berbeda); ODC cukup satu jalur hulu.
const portRequired = computed(() => props.node.type === 'otb');
const canSubmit = computed(() => Boolean(candidateId.value) && (!portRequired.value || Boolean(candidatePort.value)));

const selectedPort = computed(() => freePorts.value.find((port) => Number(port.port_no) === Number(candidatePort.value)) ?? null);
const selectedPortSource = computed(() => selectedPort.value?.source ?? null);

/**
 * Kandidat anak mengikuti sumber port terpilih: OLT & PON harus sama. Port tanpa
 * sumber OLT menampilkan semua kandidat (sumbernya diisi belakangan).
 */
const candidateOptions = computed(() => {
    // ODC/ODP: kandidat sudah disaring server memakai sumber perangkat itu sendiri.
    if (!portRequired.value) return list.value.candidates ?? [];

    if (!candidatePort.value) return [];
    const byPort = list.value.candidates_by_port ?? {};
    const scoped = byPort[String(candidatePort.value)];

    if (scoped) return scoped;
    if (selectedPortSource.value) return [];

    return list.value.candidates ?? [];
});

const onPortChange = () => {
    candidateId.value = '';
};

const sourceLabel = (source) => {
    if (!source) return t('ftthnode.child_port_no_source');

    return ftthSourceText(source) ?? t('ftthnode.child_port_no_source');
};

const load = async (keepSelection = true) => {
    if (isSelfOdp.value) return; // mode ODP: tidak ada daftar anak, langsung ONU

    loading.value = true;
    error.value = '';
    try {
        const { data } = await window.axios.get(route('ftth.children.index', props.node.id));
        list.value = data;
        const rows = locked.value ? data.children.filter((row) => Number(row.port_no) === Number(props.portNo)) : data.children;
        if (!keepSelection || !rows.some((row) => row.id === selectedId.value)) {
            selectedId.value = rows.find((row) => row.type === 'odp')?.id ?? null;
        }
    } catch (e) {
        error.value = e?.response?.data?.message ?? t('ftthnode.error_generic');
    } finally {
        loading.value = false;
    }
};


const notify = () => emit('changed');

const addChild = async () => {
    // ODC: port opsional (dulu tombol aktif tapi diam saja bila port dibiarkan kosong).
    if (!canSubmit.value || busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        await window.axios.post(route('ftth.children.store', props.node.id), {
            child_id: Number(candidateId.value),
            port_no: candidatePort.value ? Number(candidatePort.value) : null,
        });
        candidateId.value = '';
        if (!locked.value) candidatePort.value = '';
        await load(false);
        notify();
    } catch (e) {
        const errors = e?.response?.data?.errors ?? {};
        error.value = errors.child_id?.[0] ?? errors.parent_port_no?.[0] ?? errors.port_no?.[0] ?? e?.response?.data?.message ?? t('ftthnode.error_generic');
    } finally {
        busy.value = false;
    }
};

const detach = async (child) => {
    const ok = await confirm({
        title: t('ftthnode.child_remove'),
        message: `${child.type_label} ${child.name}`,
        confirmLabel: t('ftthnode.child_remove'),
        variant: 'danger',
    });
    if (!ok) return;

    busy.value = true;
    try {
        await window.axios.delete(route('ftth.links.destroy', child.link_id));
        if (selectedId.value === child.id) selectedId.value = null;
        await load(true);
        notify();
    } finally {
        busy.value = false;
    }
};

const loadOnus = async () => {
    onus.value = { connected: [], available: [] };
    onuError.value = '';
    if (!selectedOdp.value) return;

    onuLoading.value = true;
    try {
        const { data } = await window.axios.get(route('odp.onus', selectedOdp.value.id));
        onus.value = { connected: data.connected ?? [], available: data.available ?? [] };
    } catch (e) {
        onuError.value = e?.response?.data?.message ?? t('ftthnode.error_generic');
    } finally {
        onuLoading.value = false;
    }
};

watch(selectedId, loadOnus);

const onuKey = (onu) => `${onu.slot}.${onu.port}.${onu.onu_id}`;

const matchSearch = (onu) => {
    const term = onuSearch.value.trim().toLowerCase();
    if (!term) return true;

    return [onu.name, onu.serial_number, onu.interface, `${onu.slot}/${onu.port}`, String(onu.onu_id)]
        .filter(Boolean)
        .join(' ')
        .toLowerCase()
        .includes(term);
};

const filteredConnected = computed(() => onus.value.connected.filter(matchSearch));
const filteredAvailable = computed(() => onus.value.available.filter(matchSearch));

const assign = async (onu) => {
    if (!selectedOdp.value || onuBusyKey.value) return;
    onuBusyKey.value = onuKey(onu);
    onuError.value = '';
    try {
        await window.axios.post(route('onu-odp.assign'), {
            snmp_olt_id: selectedOdp.value.snmp_olt_id,
            slot: onu.slot,
            port: onu.port,
            onu_id: onu.onu_id,
            serial_number: onu.serial_number ?? null,
            odp_id: selectedOdp.value.id,
        });
        await Promise.all([loadOnus(), load(true)]);
        notify();
        emitSelfChanged();
    } catch (e) {
        onuError.value = e?.response?.data?.message ?? t('ftthnode.error_generic');
    } finally {
        onuBusyKey.value = '';
    }
};

const unassign = async (onu) => {
    if (!selectedOdp.value || onuBusyKey.value) return;
    onuBusyKey.value = onuKey(onu);
    onuError.value = '';
    try {
        await window.axios.post(route('onu-odp.assign'), {
            snmp_olt_id: selectedOdp.value.snmp_olt_id,
            slot: onu.slot,
            port: onu.port,
            onu_id: onu.onu_id,
            serial_number: onu.serial_number ?? null,
            odp_id: null,
        });
        await Promise.all([loadOnus(), load(true)]);
        notify();
        emitSelfChanged();
    } catch (e) {
        onuError.value = e?.response?.data?.message ?? t('ftthnode.error_generic');
    } finally {
        onuBusyKey.value = '';
    }
};

// Mode ODP: perubahan ONU mengubah angka di halaman detail → minta induk memuat ulang prop.
const emitSelfChanged = () => {
    if (isSelfOdp.value) emit('changed');
};

// Dipasang PALING AKHIR: `immediate` memanggil load/loadOnus yang harus sudah dideklarasikan.
watch(
    () => [props.active, props.node.id, props.portNo],
    ([open]) => {
        if (!open) return;
        error.value = '';
        onuSearch.value = '';
        candidateId.value = '';
        candidatePort.value = locked.value ? props.portNo : '';
        selectedId.value = null;
        list.value = { children: [], candidates: [], ports: [] };
        if (isSelfOdp.value) {
            // Mode ODP: node itu sendiri adalah "ODP terpilih". Muat ONU langsung — id
            // yang sama dengan pembukaan sebelumnya tak memicu watcher `selectedId`.
            selectedId.value = props.node.id;
            loadOnus();
            return;
        }
        load(false);
    },
    { immediate: true },
);
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <div v-if="error" class="mx-5 mt-3 rounded-lg bg-rose-500/10 px-3 py-2 text-xs text-rose-300">{{ error }}</div>

        <div v-if="isSelfOdp" class="min-h-0 flex-1 overflow-y-auto p-5">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-3">
                    <span class="flex h-14 w-14 items-center justify-center rounded-2xl bg-cyan-500/10 text-xl font-bold text-cyan-200 ring-1 ring-cyan-500/30">
                        {{ onuTotal }}
                    </span>
                    <div>
                        <h3 class="text-sm font-semibold text-white">{{ $t('ftthnode.onu_title') }}</h3>
                        <p class="mt-0.5 text-xs text-slate-500">{{ node.olt_name || '—' }}<template v-if="node.slot != null"> · {{ node.slot }}/{{ node.port }}</template></p>
                    </div>
                </div>
                <div class="relative w-full sm:w-64">
                    <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-cyan-400" />
                    <input v-model="onuSearch" type="search" class="kv-filter-control w-full !pl-9" :placeholder="$t('ftthnode.onu_search')" :aria-label="$t('ftthnode.onu_search')" @keydown.enter.prevent />
                </div>
            </div>

            <p v-if="onuError" class="mt-3 rounded-lg bg-rose-500/10 px-3 py-2 text-xs text-rose-300">{{ onuError }}</p>

            <div v-if="onuLoading" class="mt-4 flex items-center gap-2 text-xs text-slate-400">
                <Loader2 class="h-4 w-4 animate-spin" />
                {{ $t('ftthnode.onu_loading') }}
            </div>

            <div v-else class="mt-4 grid gap-4 xl:grid-cols-2">
                <section>
                    <h4 class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-emerald-300">
                        <Wifi class="h-3.5 w-3.5" />
                        {{ $t('ftthnode.onu_connected') }} ({{ filteredConnected.length }})
                    </h4>
                    <ul class="mt-2 space-y-1.5">
                        <li v-for="onu in filteredConnected" :key="`c-${onuKey(onu)}`" class="flex items-center gap-2 rounded-lg border border-white/10 bg-white/[0.03] px-2.5 py-2">
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-xs font-semibold text-slate-100">{{ onu.name || onu.interface || `ONU ${onu.onu_id}` }}</span>
                                <span class="block truncate text-xs tabular-nums text-slate-500">
                                    {{ onu.slot }}/{{ onu.port }}/{{ onu.onu_id }} · {{ onu.serial_number || '—' }}
                                    <template v-if="onu.rx_power_label"> · {{ onu.rx_power_label }}</template>
                                </span>
                            </span>
                            <span class="kv-pill" :class="onu.online ? 'kv-pill-success' : 'kv-pill-danger'">{{ onu.online ? 'ON' : 'OFF' }}</span>
                            <button
                                type="button"
                                class="rounded p-1 text-rose-300 transition hover:bg-rose-500/15"
                                :title="$t('ftthnode.onu_remove')"
                                :aria-label="$t('ftthnode.onu_remove')"
                                :disabled="onuBusyKey === onuKey(onu)"
                                @click="unassign(onu)"
                            >
                                <Loader2 v-if="onuBusyKey === onuKey(onu)" class="h-3.5 w-3.5 animate-spin" />
                                <Unlink v-else class="h-3.5 w-3.5" />
                            </button>
                        </li>
                    </ul>
                    <p v-if="!filteredConnected.length" class="mt-2 text-xs text-slate-500">{{ $t('ftthnode.onu_empty') }}</p>
                </section>

                <section>
                    <h4 class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-cyan-300">
                        <WifiOff class="h-3.5 w-3.5" />
                        {{ $t('ftthnode.onu_available') }} ({{ filteredAvailable.length }})
                    </h4>
                    <ul class="mt-2 space-y-1.5">
                        <li v-for="onu in filteredAvailable" :key="`a-${onuKey(onu)}`" class="flex items-center gap-2 rounded-lg border border-white/10 bg-white/[0.03] px-2.5 py-2">
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-xs font-semibold text-slate-100">{{ onu.name || onu.interface || `ONU ${onu.onu_id}` }}</span>
                                <span class="block truncate text-xs tabular-nums text-slate-500">
                                    {{ onu.slot }}/{{ onu.port }}/{{ onu.onu_id }} · {{ onu.serial_number || '—' }}
                                    <template v-if="onu.current_odp_name"> · {{ onu.current_odp_name }}</template>
                                </span>
                            </span>
                            <button
                                type="button"
                                class="rounded p-1 text-cyan-300 transition hover:bg-cyan-500/15"
                                :title="$t('ftthnode.onu_add')"
                                :aria-label="$t('ftthnode.onu_add')"
                                :disabled="onuBusyKey === onuKey(onu)"
                                @click="assign(onu)"
                            >
                                <Loader2 v-if="onuBusyKey === onuKey(onu)" class="h-3.5 w-3.5 animate-spin" />
                                <Check v-else class="h-3.5 w-3.5" />
                            </button>
                        </li>
                    </ul>
                    <p v-if="!filteredAvailable.length" class="mt-2 text-xs text-slate-500">{{ $t('ftthnode.onu_empty') }}</p>
                </section>
            </div>
        </div>

        <div v-else class="grid min-h-0 flex-1 gap-0 overflow-hidden lg:grid-cols-5" :class="locked ? 'rounded-xl border border-white/10' : ''">
            <!-- Kiri: anak + kandidat -->
            <div class="min-h-0 overflow-y-auto border-b border-white/10 p-4 lg:col-span-2 lg:border-b-0 lg:border-r">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-400">{{ $t('ftthnode.children_title') }}</h3>
                    <Loader2 v-if="loading" class="h-4 w-4 animate-spin text-cyan-300" />
                </div>

                <ul class="mt-2 space-y-1.5">
                    <li v-for="child in visibleChildren" :key="child.id">
                        <div
                            class="flex items-start gap-2 rounded-lg border px-2.5 py-2 transition"
                            :class="child.id === selectedId ? 'border-cyan-500/40 bg-cyan-500/10' : 'border-white/10 bg-white/[0.03]'"
                        >
                            <button type="button" class="min-w-0 flex-1 text-left" @click="selectedId = child.type === 'odp' ? child.id : null">
                                <span class="flex items-center gap-1.5">
                                    <Waypoints v-if="child.type === 'odp'" class="h-3.5 w-3.5 flex-shrink-0 text-amber-300" />
                                    <Boxes v-else class="h-3.5 w-3.5 flex-shrink-0 text-indigo-300" />
                                    <span class="truncate text-sm font-semibold text-slate-100">{{ child.name }}</span>
                                </span>
                                <span class="mt-0.5 flex flex-wrap items-center gap-1 text-xs text-slate-500">
                                    <span class="kv-pill kv-pill-muted">Port {{ child.port_no ?? '—' }}</span>
                                    <span>{{ child.type_label }}</span>
                                    <span>· {{ $t('ftthnode.onu_total', { count: child.onu_count }) }}</span>
                                    <span v-if="child.olt_name" class="truncate">· {{ child.olt_name }}<template v-if="child.slot != null"> {{ child.slot }}/{{ child.port }}</template></span>
                                </span>
                            </button>
                            <button
                                type="button"
                                class="rounded p-1 text-rose-300 transition hover:bg-rose-500/15"
                                :title="$t('ftthnode.child_remove')"
                                :aria-label="$t('ftthnode.child_remove')"
                                :disabled="busy"
                                @click="detach(child)"
                            >
                                <Unlink class="h-3.5 w-3.5" />
                            </button>
                        </div>
                    </li>
                </ul>
                <p v-if="!loading && !visibleChildren.length" class="mt-3 text-xs text-slate-500">{{ $t('ftthnode.child_empty') }}</p>

                <div class="mt-4 border-t border-white/10 pt-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-400">{{ $t('ftthnode.child_candidates') }}</h3>
                    <div v-if="canAddHere" class="mt-2 space-y-2">
                        <div v-if="!locked">
                            <InputLabel for="child-port" :value="portRequired ? $t('ftthnode.child_pick_port') : $t('ftthnode.child_port')" />
                            <select id="child-port" v-model="candidatePort" class="kv-filter-control mt-1 w-full" @change="onPortChange">
                                <option value="">{{ portRequired ? $t('ftthnode.child_pick_port') : $t('ftthnode.child_port_none') }}</option>
                                <option v-for="port in freePorts" :key="port.port_no" :value="port.port_no">
                                    Port {{ port.port_no }}<template v-if="port.label"> · {{ port.label }}</template>
                                    · {{ sourceLabel(port.source) }}<template v-if="port.child_count"> · {{ $t('ftthnode.port_child_count', { count: port.child_count }) }}</template>
                                </option>
                            </select>
                            <p class="mt-1 text-xs text-slate-500">{{ $t('ftthnode.child_pick_port_hint') }}</p>
                        </div>

                        <div v-if="!portRequired || candidatePort">
                            <InputLabel for="child-candidate" :value="$t('ftthnode.child_candidates')" />
                            <select id="child-candidate" v-model="candidateId" class="kv-filter-control mt-1 w-full" :disabled="!candidateOptions.length">
                                <option value="">— {{ $t('ftthnode.child_add') }} —</option>
                                <option v-for="candidate in candidateOptions" :key="candidate.id" :value="candidate.id">
                                    {{ candidate.type_label }} · {{ candidate.name }}
                                    <template v-if="candidate.olt_name"> ({{ candidate.olt_name }}<template v-if="candidate.slot != null"> {{ candidate.slot }}/{{ candidate.port }}</template>)</template>
                                    <template v-if="candidate.current_parent"> — {{ $t('ftthnode.child_current_parent') }}: {{ candidate.current_parent.name }}</template>
                                </option>
                            </select>
                            <p v-if="!candidateOptions.length" class="mt-1 rounded-lg bg-amber-500/10 px-2 py-1 text-xs text-amber-200">
                                {{ $t('ftthnode.child_no_candidate_for_port') }}
                            </p>
                        </div>

                        <button
                            type="button"
                            class="inline-flex min-h-9 w-full items-center justify-center gap-1.5 rounded-lg bg-cyan-500/15 px-3 text-xs font-semibold text-cyan-200 ring-1 ring-cyan-500/30 transition hover:bg-cyan-500/25 disabled:opacity-50"
                            :disabled="!canSubmit || busy"
                            @click="addChild"
                        >
                            <Plus class="h-4 w-4" />
                            {{ $t('ftthnode.child_add') }}
                        </button>
                    </div>
                    <p v-else class="mt-2 text-xs text-slate-500">{{ $t('ftthnode.child_no_candidates') }}</p>
                </div>
            </div>

            <!-- Kanan: ONU dari ODP terpilih -->
            <div class="min-h-0 overflow-y-auto p-4 lg:col-span-3">
                <div v-if="!selectedOdp" class="flex h-full min-h-48 flex-col items-center justify-center gap-2 text-center text-slate-500">
                    <ArrowLeftRight class="h-7 w-7" />
                    <p class="text-xs">{{ $t('ftthnode.manage_onu') }}: {{ $t('ftthnode.child_empty') }}</p>
                </div>

                <template v-else>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-semibold text-white">{{ selectedOdp.name }}</h3>
                            <p class="text-xs text-slate-500">
                                ODP · {{ selectedOdp.onu_count }} {{ $t('ftthnode.col_onu') }}
                                <template v-if="selectedOdp.port_no"> · Port {{ selectedOdp.port_no }}</template>
                            </p>
                        </div>
                        <div class="relative w-full sm:w-64">
                            <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-cyan-400" />
                            <input v-model="onuSearch" type="search" class="kv-filter-control w-full !pl-9" :placeholder="$t('ftthnode.onu_search')" :aria-label="$t('ftthnode.onu_search')" @keydown.enter.prevent />
                        </div>
                    </div>

                    <p v-if="onuError" class="mt-2 rounded-lg bg-rose-500/10 px-3 py-2 text-xs text-rose-300">{{ onuError }}</p>

                    <div v-if="onuLoading" class="mt-4 flex items-center gap-2 text-xs text-slate-400">
                        <Loader2 class="h-4 w-4 animate-spin" />
                        {{ $t('ftthnode.onu_loading') }}
                    </div>

                    <div v-else class="mt-3 grid gap-3 xl:grid-cols-2">
                        <section>
                            <h4 class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-emerald-300">
                                <Wifi class="h-3.5 w-3.5" />
                                {{ $t('ftthnode.onu_connected') }} ({{ filteredConnected.length }})
                            </h4>
                            <ul class="mt-2 space-y-1.5">
                                <li v-for="onu in filteredConnected" :key="`c-${onuKey(onu)}`" class="flex items-center gap-2 rounded-lg border border-white/10 bg-white/[0.03] px-2.5 py-2">
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-xs font-semibold text-slate-100">{{ onu.name || onu.interface || `ONU ${onu.onu_id}` }}</span>
                                        <span class="block truncate text-xs tabular-nums text-slate-500">
                                            {{ onu.slot }}/{{ onu.port }}/{{ onu.onu_id }} · {{ onu.serial_number || '—' }}
                                            <template v-if="onu.rx_power_label"> · {{ onu.rx_power_label }}</template>
                                        </span>
                                    </span>
                                    <span class="kv-pill" :class="onu.online ? 'kv-pill-success' : 'kv-pill-danger'">{{ onu.online ? 'ON' : 'OFF' }}</span>
                                    <button
                                        type="button"
                                        class="rounded p-1 text-rose-300 transition hover:bg-rose-500/15"
                                        :title="$t('ftthnode.onu_remove')"
                                        :aria-label="$t('ftthnode.onu_remove')"
                                        :disabled="onuBusyKey === onuKey(onu)"
                                        @click="unassign(onu)"
                                    >
                                        <Loader2 v-if="onuBusyKey === onuKey(onu)" class="h-3.5 w-3.5 animate-spin" />
                                        <Unlink v-else class="h-3.5 w-3.5" />
                                    </button>
                                </li>
                            </ul>
                            <p v-if="!filteredConnected.length" class="mt-2 text-xs text-slate-500">{{ $t('ftthnode.onu_empty') }}</p>
                        </section>

                        <section>
                            <h4 class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-cyan-300">
                                <WifiOff class="h-3.5 w-3.5" />
                                {{ $t('ftthnode.onu_available') }} ({{ filteredAvailable.length }})
                            </h4>
                            <ul class="mt-2 space-y-1.5">
                                <li v-for="onu in filteredAvailable" :key="`a-${onuKey(onu)}`" class="flex items-center gap-2 rounded-lg border border-white/10 bg-white/[0.03] px-2.5 py-2">
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-xs font-semibold text-slate-100">{{ onu.name || onu.interface || `ONU ${onu.onu_id}` }}</span>
                                        <span class="block truncate text-xs tabular-nums text-slate-500">
                                            {{ onu.slot }}/{{ onu.port }}/{{ onu.onu_id }} · {{ onu.serial_number || '—' }}
                                            <template v-if="onu.current_odp_name"> · {{ onu.current_odp_name }}</template>
                                        </span>
                                    </span>
                                    <button
                                        type="button"
                                        class="rounded p-1 text-cyan-300 transition hover:bg-cyan-500/15"
                                        :title="$t('ftthnode.onu_add')"
                                        :aria-label="$t('ftthnode.onu_add')"
                                        :disabled="onuBusyKey === onuKey(onu)"
                                        @click="assign(onu)"
                                    >
                                        <Loader2 v-if="onuBusyKey === onuKey(onu)" class="h-3.5 w-3.5 animate-spin" />
                                        <Check v-else class="h-3.5 w-3.5" />
                                    </button>
                                </li>
                            </ul>
                            <p v-if="!filteredAvailable.length" class="mt-2 text-xs text-slate-500">{{ $t('ftthnode.onu_empty') }}</p>
                        </section>
                    </div>
                </template>
            </div>
        </div>

        <ConfirmModal :state="confirmState" @confirm="handleConfirm" @cancel="handleCancel" />
    </div>
</template>
