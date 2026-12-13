<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { rxBadgeClass } from '@/Composables/useRxLevel';
import { useForm } from '@inertiajs/vue3';
import { Loader2, MapPin, Search, Wifi, WifiOff } from '@lucide/vue';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    show: { type: Boolean, default: false },
    olts: { type: Array, default: () => [] },
    onus: { type: Array, default: () => [] },
    // Perangkat FTTH (OTB/ODC/ODP) untuk menautkan catatan penjaluran.
    nodes: { type: Array, default: () => [] },
    coords: { type: Object, default: null }, // {lat,lng} dari klik peta
    preset: { type: Object, default: null }, // {snmp_olt_id,slot,port,onu_id} dari Port ONUs
    loading: { type: Boolean, default: false }, // daftar ONU masih diambil (prop optional)
    // Peran yang boleh menambah perangkat FTTH (rute `otb.store`/`odc.store` = admin/operator/partner).
    canAddNode: { type: Boolean, default: true },
});

const emit = defineEmits(['close', 'saved']);

// Jenis pin yang dibuat: onu, odp, otb, odc, atau catatan penjaluran (ftth).
const pinType = ref('onu');

// Kategori catatan penjaluran — kunci sama dengan FtthRecord::CATEGORIES di server;
// labelnya diterjemahkan lewat `ftthnode.record_cat_*`.
const RECORD_CATEGORIES = ['tarik_kabel', 'sambungan', 'tiang_odp', 'perbaikan', 'lainnya'];

const form = useForm({
    snmp_olt_id: '',
    slot: '',
    port: '',
    onu_id: '',
    serial_number: '',
    latitude: '',
    longitude: '',
    customer_name: '',
    address: '',
    phone: '',
    notes: '',
});

// Form ODP terpisah (OLT + port opsional + nama + koordinat).
// `port` menyimpan "slot/port" untuk dropdown, di-split jadi slot+port saat submit.
const odpForm = useForm({
    snmp_olt_id: '',
    port: '',
    name: '',
    latitude: '',
    longitude: '',
    notes: '',
});

// Form OTB/ODC — nama, OLT acuan, PON port, kapasitas port, koordinat.
const nodeForm = useForm({
    snmp_olt_id: '',
    port: '',
    name: '',
    port_count: '',
    latitude: '',
    longitude: '',
    notes: '',
});

// Form catatan penjaluran FTTH — judul, kategori, keterangan, tautan perangkat.
const recordForm = useForm({
    title: '',
    category: 'tarik_kabel',
    description: '',
    address: '',
    ftth_node_id: '',
    latitude: '',
    longitude: '',
});

const search = ref('');

// --- dropdown bertingkat OLT → Port → ONU ---
const oltScopedOnus = computed(() =>
    form.snmp_olt_id ? props.onus.filter((o) => o.olt_id === Number(form.snmp_olt_id)) : [],
);

const portOptions = computed(() => {
    const set = new Map();
    for (const onu of oltScopedOnus.value) {
        set.set(`${onu.slot}/${onu.port}`, { slot: onu.slot, port: onu.port });
    }
    return [...set.values()].sort((a, b) => a.slot - b.slot || a.port - b.port);
});

const onuOptions = computed(() =>
    oltScopedOnus.value
        .filter((o) => form.port === '' || `${o.slot}/${o.port}` === form.port)
        .sort((a, b) => a.onu_id - b.onu_id),
);

// --- search global lintas semua OLT ---
const searchResults = computed(() => {
    const term = search.value.trim().toLowerCase();
    if (!term) return [];
    return props.onus
        .filter((o) => {
            const hay = [o.interface, o.serial_number, o.customer_name, o.name, o.olt_name]
                .filter(Boolean)
                .join(' ')
                .toLowerCase();
            return hay.includes(term);
        })
        .slice(0, 30);
});

const selectedOnu = computed(() =>
    props.onus.find(
        (o) =>
            o.olt_id === Number(form.snmp_olt_id) &&
            `${o.slot}/${o.port}` === form.port &&
            o.onu_id === Number(form.onu_id),
    ),
);

const applyOnu = (onu) => {
    form.snmp_olt_id = onu.olt_id;
    form.slot = onu.slot;
    form.port = `${onu.slot}/${onu.port}`;
    form.onu_id = onu.onu_id;
    form.serial_number = onu.serial_number ?? '';
    search.value = '';
};

const onPickResult = (onu) => applyOnu(onu);

const onOltChange = () => {
    form.port = '';
    form.onu_id = '';
};

// --- port ODP (dropdown port PON dari ONU OLT terpilih) ---
const odpScopedOnus = computed(() =>
    odpForm.snmp_olt_id ? props.onus.filter((o) => o.olt_id === Number(odpForm.snmp_olt_id)) : [],
);

const odpPortOptions = computed(() => {
    const set = new Map();
    for (const onu of odpScopedOnus.value) {
        set.set(`${onu.slot}/${onu.port}`, { slot: onu.slot, port: onu.port });
    }
    return [...set.values()].sort((a, b) => a.slot - b.slot || a.port - b.port);
});

// --- port PON untuk OTB/ODC (dropdown yang sama dengan ODP) ---
const nodeScopedOnus = computed(() =>
    nodeForm.snmp_olt_id ? props.onus.filter((o) => o.olt_id === Number(nodeForm.snmp_olt_id)) : [],
);

const nodePortOptions = computed(() => {
    const set = new Map();
    for (const onu of nodeScopedOnus.value) {
        set.set(`${onu.slot}/${onu.port}`, { slot: onu.slot, port: onu.port });
    }
    return [...set.values()].sort((a, b) => a.slot - b.slot || a.port - b.port);
});

// OTB boleh tanpa OLT (sumber fiber per port), ODC wajib punya OLT acuan.
const nodeNeedsOlt = computed(() => pinType.value === 'odc');

// Pilihan perangkat untuk menautkan catatan penjaluran (opsional).
const nodeOptions = computed(() => props.nodes);

const onOdpOltChange = () => {
    odpForm.port = '';
};

const onPortChange = () => {
    form.onu_id = '';
};

watch(
    () => form.onu_id,
    () => {
        const onu = selectedOnu.value;
        if (onu) form.serial_number = onu.serial_number ?? '';
    },
);

// Cocokkan preset ke ONU asli (untuk mengisi serial otomatis). Bisa gagal saat modal dibuka
// sebelum daftar ONU tiba — dicoba ulang oleh watcher props.onus di bawah.
const applyPreset = (preset) => {
    const match = props.onus.find(
        (o) =>
            o.olt_id === preset.snmp_olt_id &&
            o.slot === preset.slot &&
            o.port === preset.port &&
            o.onu_id === preset.onu_id,
    );

    if (match) {
        applyOnu(match);

        return;
    }

    form.snmp_olt_id = preset.snmp_olt_id;
    form.slot = preset.slot;
    form.port = `${preset.slot}/${preset.port}`;
    form.onu_id = preset.onu_id;
};

// Daftar ONU tiba setelah modal terbuka → ulangi pencocokan preset.
watch(
    () => props.onus,
    () => {
        if (props.show && props.preset && form.serial_number === '') applyPreset(props.preset);
    },
);

// Pilihan jenis pin di kepala modal. OTB/ODC hanya untuk peran yang boleh menulis
// perangkat FTTH (`canAddNode`); Penjaluran tersedia untuk semua staf yang bisa membuka peta.
const PIN_TYPES = computed(() => [
    { key: 'onu', label: 'map.type_onu', active: 'bg-cyan-500/20 text-cyan-200' },
    { key: 'odp', label: 'map.type_odp', active: 'bg-amber-500/20 text-amber-200' },
    ...(props.canAddNode
        ? [
            { key: 'otb', label: 'map.type_otb', active: 'bg-cyan-500/20 text-cyan-200' },
            { key: 'odc', label: 'map.type_odc', active: 'bg-indigo-500/20 text-indigo-200' },
        ]
        : []),
    { key: 'ftth', label: 'map.type_ftth', active: 'bg-violet-500/20 text-violet-200' },
]);

const modalTitle = computed(() => ({
    onu: 'map.modal_title',
    odp: 'map.odp_modal_title',
    otb: 'map.otb_modal_title',
    odc: 'map.odc_modal_title',
    ftth: 'map.ftth_modal_title',
}[pinType.value]));

const modalIconClass = computed(() => ({
    onu: 'text-cyan-400',
    odp: 'text-amber-400',
    otb: 'text-cyan-400',
    odc: 'text-indigo-400',
    ftth: 'text-violet-400',
}[pinType.value]));

const isNodeType = computed(() => pinType.value === 'otb' || pinType.value === 'odc');

const submitLabel = computed(() => ({
    onu: 'map.save_pin',
    odp: 'map.save_odp',
    otb: 'map.save_otb',
    odc: 'map.save_odc',
    ftth: 'map.save_ftth',
}[pinType.value]));

const submitDisabled = computed(() => ({
    onu: !canSubmit || form.processing,
    odp: !canSubmitOdp || odpForm.processing,
    otb: !canSubmitNode.value || nodeForm.processing,
    odc: !canSubmitNode.value || nodeForm.processing,
    ftth: !canSubmitRecord.value || recordForm.processing,
}[pinType.value]));

const onSubmit = () => {
    if (pinType.value === 'onu') submit();
    else if (pinType.value === 'odp') submitOdp();
    else if (isNodeType.value) submitNode();
    else submitRecord();
};

// Inisialisasi saat modal dibuka: isi koordinat + preset ONU (mode placement).
watch(
    () => props.show,
    (open) => {
        if (!open) return;
        form.reset();
        form.clearErrors();
        odpForm.reset();
        odpForm.clearErrors();
        nodeForm.reset();
        nodeForm.clearErrors();
        recordForm.reset();
        recordForm.clearErrors();
        search.value = '';
        // Preset dari Port ONUs = selalu pin ONU; klik peta biasa boleh pilih jenis.
        pinType.value = 'onu';
        if (props.coords) {
            const lat = props.coords.lat.toFixed(7);
            const lng = props.coords.lng.toFixed(7);
            form.latitude = lat;
            form.longitude = lng;
            odpForm.latitude = lat;
            odpForm.longitude = lng;
            nodeForm.latitude = lat;
            nodeForm.longitude = lng;
            recordForm.latitude = lat;
            recordForm.longitude = lng;
        }
        if (props.preset) applyPreset(props.preset);
    },
);

const canSubmit = computed(
    () => form.snmp_olt_id && form.onu_id !== '' && form.latitude !== '' && form.longitude !== '',
);

const canSubmitOdp = computed(
    () => odpForm.snmp_olt_id && odpForm.name.trim() !== '' && odpForm.latitude !== '' && odpForm.longitude !== '',
);

// OTB: OLT opsional (sumber fiber per port). ODC: OLT + PON port wajib.
// Keduanya wajib nama + kapasitas port.
const canSubmitNode = computed(() => {
    if (!nodeForm.name.trim()) return false;
    if (!nodeForm.port_count || Number(nodeForm.port_count) < 1) return false;
    if (nodeNeedsOlt.value && (!nodeForm.snmp_olt_id || !nodeForm.port)) return false;

    return nodeForm.latitude !== '' && nodeForm.longitude !== '';
});

const canSubmitRecord = computed(
    () => recordForm.title.trim() !== '' && recordForm.latitude !== '' && recordForm.longitude !== '',
);

// "slot/port" → {slot, port} numerik; kosong → keduanya null.
const splitPort = (value) => {
    if (!value) return { slot: null, port: null };
    const [slot, port] = String(value).split('/');

    return {
        slot: slot !== '' && slot != null ? Number(slot) : null,
        port: port != null && port !== '' ? Number(port) : null,
    };
};

const submitNode = () => {
    const { slot, port } = splitPort(nodeForm.port);

    nodeForm
        .transform((data) => ({
            ...data,
            slot,
            port,
            // Penanda asal: server kembali ke peta, bukan ke halaman detail perangkat.
            from_map: true,
        }))
        .post(route(pinType.value === 'otb' ? 'otb.store' : 'odc.store'), {
            preserveScroll: true,
            onSuccess: () => emit('saved'),
        });
};

const submitRecord = () => {
    recordForm
        .transform((data) => ({
            ...data,
            ftth_node_id: data.ftth_node_id !== '' ? Number(data.ftth_node_id) : null,
            from_map: true,
        }))
        .post(route('ftth-records.store'), {
            preserveScroll: true,
            onSuccess: () => emit('saved'),
        });
};

const submitOdp = () => {
    // form.port menyimpan "slot/port" → split jadi slot+port numerik untuk backend.
    odpForm
        .transform((data) => {
            const [slot, port] = data.port ? String(data.port).split('/') : [null, null];
            return {
                ...data,
                slot: slot !== null ? Number(slot) : null,
                port: port != null ? Number(port) : null,
            };
        })
        .post(route('map.odps.store'), {
            preserveScroll: true,
            onSuccess: () => emit('saved'),
        });
};

const submit = () => {
    // Kirim slot/port numerik (form.port menyimpan "slot/port" untuk dropdown).
    const onu = selectedOnu.value;
    form
        .transform((data) => ({
            ...data,
            slot: onu ? onu.slot : Number(String(data.port).split('/')[0]),
            port: onu ? onu.port : Number(String(data.port).split('/')[1]),
        }))
        .post(route('map.pins.store'), {
            preserveScroll: true,
            onSuccess: () => emit('saved'),
        });
};
</script>

<template>
    <Modal :show="show" max-width="2xl" @close="emit('close')">
        <div class="p-6">
            <div class="mb-4 flex items-center gap-2">
                <MapPin class="h-5 w-5" :class="modalIconClass" />
                <h3 class="text-lg font-semibold text-white">{{ $t(modalTitle) }}</h3>
            </div>

            <!-- Toggle jenis pin (disembunyikan saat preset dari Port ONUs = selalu ONU) -->
            <div v-if="!preset" class="mb-4 flex flex-wrap gap-1 rounded-lg border border-white/10 bg-white/5 p-0.5 text-sm">
                <button
                    v-for="option in PIN_TYPES"
                    :key="option.key"
                    type="button"
                    class="rounded-md px-3 py-1.5 font-medium transition"
                    :class="pinType === option.key ? option.active : 'text-slate-400 hover:text-slate-200'"
                    @click="pinType = option.key"
                >
                    {{ $t(option.label) }}
                </button>
            </div>

            <!-- Daftar ONU diambil terpisah (prop optional) — beri tanda selagi dimuat. -->
            <p v-if="loading && !onus.length" class="mb-3 flex items-center gap-2 rounded-lg border border-white/10 bg-white/5 px-3 py-2 text-xs text-slate-400">
                <Loader2 class="h-3.5 w-3.5 animate-spin text-cyan-400" />
                {{ $t('map.loading_onus') }}
            </p>

            <!-- ===== Mode ONU ===== -->
            <template v-if="pinType === 'onu'">
            <!-- Search global lintas OLT -->
            <div class="relative mb-4">
                <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-500" />
                <input
                    v-model="search"
                    type="text"
                    :placeholder="$t('map.search_placeholder')"
                    class="kv-input w-full pl-9"
                />
                <div
                    v-if="searchResults.length"
                    class="absolute z-20 mt-1 max-h-60 w-full overflow-auto rounded-lg border border-white/10 bg-slate-900/95 shadow-xl backdrop-blur"
                >
                    <button
                        v-for="onu in searchResults"
                        :key="`${onu.olt_id}-${onu.slot}-${onu.port}-${onu.onu_id}`"
                        type="button"
                        class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-white/5"
                        @click="onPickResult(onu)"
                    >
                        <span class="min-w-0">
                            <span class="block truncate font-medium text-white">{{ onu.interface }} · {{ onu.customer_name || onu.name || '—' }}</span>
                            <span class="block truncate text-xs text-slate-500">{{ onu.olt_name }} · {{ onu.serial_number || '—' }}</span>
                        </span>
                        <component :is="onu.online ? Wifi : WifiOff" class="h-4 w-4 shrink-0" :class="onu.online ? 'text-emerald-400' : 'text-slate-500'" />
                    </button>
                </div>
            </div>

            <!-- Dropdown bertingkat -->
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div>
                    <InputLabel value="OLT" />
                    <select v-model="form.snmp_olt_id" class="kv-input mt-1 w-full" @change="onOltChange">
                        <option value="">{{ $t('map.pick_olt') }}</option>
                        <option v-for="olt in olts" :key="olt.id" :value="olt.id">{{ olt.name }}</option>
                    </select>
                    <InputError :message="form.errors.snmp_olt_id" class="mt-1" />
                </div>
                <div>
                    <InputLabel value="Port" />
                    <select v-model="form.port" class="kv-input mt-1 w-full" :disabled="!form.snmp_olt_id" @change="onPortChange">
                        <option value="">{{ $t('map.pick_port') }}</option>
                        <option v-for="p in portOptions" :key="`${p.slot}/${p.port}`" :value="`${p.slot}/${p.port}`">{{ p.slot }}/{{ p.port }}</option>
                    </select>
                </div>
                <div>
                    <InputLabel value="ONU" />
                    <select v-model="form.onu_id" class="kv-input mt-1 w-full" :disabled="!form.snmp_olt_id">
                        <option value="">{{ $t('map.pick_onu') }}</option>
                        <option v-for="onu in onuOptions" :key="onu.onu_id" :value="onu.onu_id">
                            #{{ onu.onu_id }} · {{ onu.customer_name || onu.name || onu.serial_number || onu.interface }}
                        </option>
                    </select>
                    <InputError :message="form.errors.onu_id" class="mt-1" />
                </div>
            </div>

            <!-- Ringkasan ONU terpilih -->
            <div v-if="selectedOnu" class="mt-3 flex flex-wrap items-center gap-2 rounded-lg border border-white/10 bg-white/5 px-3 py-2 text-sm">
                <span class="font-medium text-white">{{ selectedOnu.interface }}</span>
                <span class="text-slate-500">·</span>
                <span class="text-slate-300">{{ selectedOnu.serial_number || '—' }}</span>
                <span v-if="selectedOnu.rx_power_label" class="ml-auto inline-flex rounded-full px-2 py-0.5 text-xs font-semibold" :class="rxBadgeClass(selectedOnu.rx_power_dbm)">
                    RX {{ selectedOnu.rx_power_label }}
                </span>
            </div>

            <!-- Koordinat -->
            <div class="mt-4 grid grid-cols-2 gap-4">
                <div>
                    <InputLabel value="Latitude" />
                    <TextInput v-model="form.latitude" type="number" step="any" class="mt-1 w-full" />
                    <InputError :message="form.errors.latitude" class="mt-1" />
                </div>
                <div>
                    <InputLabel value="Longitude" />
                    <TextInput v-model="form.longitude" type="number" step="any" class="mt-1 w-full" />
                    <InputError :message="form.errors.longitude" class="mt-1" />
                </div>
            </div>

            <!-- Data pelanggan tambahan -->
            <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <InputLabel :value="$t('map.customer_name_label')" />
                    <TextInput v-model="form.customer_name" type="text" class="mt-1 w-full" :placeholder="selectedOnu?.customer_name || $t('map.customer_name_placeholder')" />
                </div>
                <div>
                    <InputLabel :value="$t('map.phone_label')" />
                    <TextInput v-model="form.phone" type="text" class="mt-1 w-full" />
                </div>
                <div class="sm:col-span-2">
                    <InputLabel :value="$t('map.address_label')" />
                    <TextInput v-model="form.address" type="text" class="mt-1 w-full" />
                </div>
                <div class="sm:col-span-2">
                    <InputLabel :value="$t('map.notes_label')" />
                    <textarea v-model="form.notes" rows="2" class="kv-input mt-1 w-full"></textarea>
                </div>
            </div>
            </template>

            <!-- ===== Mode ODP ===== -->
            <template v-else-if="pinType === 'odp'">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <InputLabel value="OLT" />
                        <select v-model="odpForm.snmp_olt_id" class="kv-input mt-1 w-full" @change="onOdpOltChange">
                            <option value="">{{ $t('map.pick_olt') }}</option>
                            <option v-for="olt in olts" :key="olt.id" :value="olt.id">{{ olt.name }}</option>
                        </select>
                        <InputError :message="odpForm.errors.snmp_olt_id" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="$t('map.odp_port_label')" />
                        <select v-model="odpForm.port" class="kv-input mt-1 w-full" :disabled="!odpForm.snmp_olt_id">
                            <option value="">{{ $t('map.pick_port') }}</option>
                            <option v-for="p in odpPortOptions" :key="`${p.slot}/${p.port}`" :value="`${p.slot}/${p.port}`">{{ p.slot }}/{{ p.port }}</option>
                        </select>
                        <p class="mt-1 text-xs text-slate-500">{{ $t('map.odp_port_hint') }}</p>
                        <InputError :message="odpForm.errors.port" class="mt-1" />
                    </div>
                </div>

                <div class="mt-4">
                    <InputLabel :value="$t('map.odp_name')" />
                    <TextInput v-model="odpForm.name" type="text" maxlength="128" class="mt-1 w-full" :placeholder="$t('map.odp_name_placeholder')" />
                    <InputError :message="odpForm.errors.name" class="mt-1" />
                </div>

                <!-- Koordinat ODP -->
                <div class="mt-4 grid grid-cols-2 gap-4">
                    <div>
                        <InputLabel value="Latitude" />
                        <TextInput v-model="odpForm.latitude" type="number" step="any" class="mt-1 w-full" />
                        <InputError :message="odpForm.errors.latitude" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel value="Longitude" />
                        <TextInput v-model="odpForm.longitude" type="number" step="any" class="mt-1 w-full" />
                        <InputError :message="odpForm.errors.longitude" class="mt-1" />
                    </div>
                </div>

                <div class="mt-4">
                    <InputLabel :value="$t('map.notes_label')" />
                    <textarea v-model="odpForm.notes" rows="2" class="kv-input mt-1 w-full"></textarea>
                </div>
            </template>

            <!-- ===== Mode OTB / ODC ===== -->
            <template v-else-if="isNodeType">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <InputLabel value="OLT" />
                        <select v-model="nodeForm.snmp_olt_id" class="kv-input mt-1 w-full" @change="nodeForm.port = ''">
                            <option value="">{{ nodeNeedsOlt ? $t('map.pick_olt') : $t('map.olt_optional') }}</option>
                            <option v-for="olt in olts" :key="olt.id" :value="olt.id">{{ olt.name }}</option>
                        </select>
                        <InputError :message="nodeForm.errors.snmp_olt_id" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="$t('map.pon_port_label')" />
                        <select v-model="nodeForm.port" class="kv-input mt-1 w-full" :disabled="!nodeForm.snmp_olt_id">
                            <option value="">{{ $t('map.pick_port') }}</option>
                            <option v-for="p in nodePortOptions" :key="`${p.slot}/${p.port}`" :value="`${p.slot}/${p.port}`">{{ p.slot }}/{{ p.port }}</option>
                        </select>
                        <p class="mt-1 text-xs text-slate-500">{{ pinType === 'otb' ? $t('map.otb_port_hint') : $t('map.odc_port_hint') }}</p>
                        <InputError :message="nodeForm.errors.port" class="mt-1" />
                    </div>
                </div>

                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div class="sm:col-span-2">
                        <InputLabel :value="$t('map.node_name_label')" />
                        <TextInput v-model="nodeForm.name" type="text" maxlength="128" class="mt-1 w-full" :placeholder="$t('map.node_name_placeholder')" />
                        <InputError :message="nodeForm.errors.name" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="$t('map.port_count_label')" />
                        <TextInput v-model="nodeForm.port_count" type="number" min="1" max="1024" class="mt-1 w-full" :placeholder="$t('map.port_count_placeholder')" />
                        <InputError :message="nodeForm.errors.port_count" class="mt-1" />
                    </div>
                </div>

                <div class="mt-4 grid grid-cols-2 gap-4">
                    <div>
                        <InputLabel value="Latitude" />
                        <TextInput v-model="nodeForm.latitude" type="number" step="any" class="mt-1 w-full" />
                        <InputError :message="nodeForm.errors.latitude" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel value="Longitude" />
                        <TextInput v-model="nodeForm.longitude" type="number" step="any" class="mt-1 w-full" />
                        <InputError :message="nodeForm.errors.longitude" class="mt-1" />
                    </div>
                </div>

                <div class="mt-4">
                    <InputLabel :value="$t('map.notes_label')" />
                    <textarea v-model="nodeForm.notes" rows="2" class="kv-input mt-1 w-full"></textarea>
                </div>
            </template>

            <!-- ===== Mode Catatan Penjaluran ===== -->
            <template v-else>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <InputLabel :value="$t('map.record_title_label')" />
                        <TextInput v-model="recordForm.title" type="text" maxlength="200" class="mt-1 w-full" :placeholder="$t('map.record_title_placeholder')" />
                        <InputError :message="recordForm.errors.title" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="$t('map.record_category_label')" />
                        <select v-model="recordForm.category" class="kv-input mt-1 w-full">
                            <option v-for="key in RECORD_CATEGORIES" :key="key" :value="key">{{ $t(`ftthnode.record_cat_${key}`) }}</option>
                        </select>
                        <InputError :message="recordForm.errors.category" class="mt-1" />
                    </div>
                </div>

                <div class="mt-4">
                    <InputLabel :value="$t('map.record_description_label')" />
                    <textarea v-model="recordForm.description" rows="2" class="kv-input mt-1 w-full" :placeholder="$t('map.record_description_placeholder')"></textarea>
                    <InputError :message="recordForm.errors.description" class="mt-1" />
                </div>

                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <InputLabel :value="$t('map.record_node_label')" />
                        <select v-model="recordForm.ftth_node_id" class="kv-input mt-1 w-full">
                            <option value="">{{ $t('map.record_node_none') }}</option>
                            <option v-for="node in nodeOptions" :key="node.id" :value="node.id">{{ node.type_label }} · {{ node.name }}</option>
                        </select>
                        <p class="mt-1 text-xs text-slate-500">{{ $t('map.record_node_hint') }}</p>
                    </div>
                    <div>
                        <InputLabel :value="$t('map.address_label')" />
                        <TextInput v-model="recordForm.address" type="text" class="mt-1 w-full" />
                    </div>
                </div>

                <div class="mt-4 grid grid-cols-2 gap-4">
                    <div>
                        <InputLabel value="Latitude" />
                        <TextInput v-model="recordForm.latitude" type="number" step="any" class="mt-1 w-full" />
                        <InputError :message="recordForm.errors.latitude" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel value="Longitude" />
                        <TextInput v-model="recordForm.longitude" type="number" step="any" class="mt-1 w-full" />
                        <InputError :message="recordForm.errors.longitude" class="mt-1" />
                    </div>
                </div>

                <p class="mt-3 rounded-lg bg-violet-500/10 px-3 py-2 text-xs text-violet-200">
                    {{ $t('map.record_hint') }}
                </p>
            </template>

            <div class="mt-6 flex justify-end gap-3">
                <SecondaryButton @click="emit('close')">{{ $t('common.cancel') }}</SecondaryButton>
                <PrimaryButton :disabled="submitDisabled" @click="onSubmit">{{ $t(submitLabel) }}</PrimaryButton>
            </div>
        </div>
    </Modal>
</template>
