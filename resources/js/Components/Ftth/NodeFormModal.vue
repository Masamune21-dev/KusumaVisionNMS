<script setup>
/**
 * Form tambah/ubah perangkat FTTH (OTB/ODC/ODP).
 *
 * Tata letak & urutan SAMA dengan modal ODP di `Pages/Odp/Index.vue` (Nama → OLT →
 * PON port → link Google Maps → koordinat → catatan), ditambah isian khusus OTB/ODC
 * (kapasitas port, splitter, induk). Isian yang jarang dipakai (kode aset, status,
 * konektor, jenis sumber, alamat, tanggal pasang) dilipat di «Detail lainnya».
 */
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { useForm } from '@inertiajs/vue3';
import { ChevronDown, Loader2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    show: { type: Boolean, default: false },
    node: { type: Object, default: null },
    type: { type: String, default: 'otb' },
    olts: { type: Array, default: () => [] },
    portPresets: { type: Array, default: () => [] },
    splitterRatios: { type: Array, default: () => [] },
    connectorTypes: { type: Array, default: () => [] },
    upstreamKinds: { type: Array, default: () => [] },
    linkKinds: { type: Array, default: () => [] },
    parentCandidates: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'saved']);

const editing = computed(() => Boolean(props.node?.id));
const typeLabel = computed(() => t(`ftthnode.type_${['odc', 'odp'].includes(props.type) ? props.type : 'otb'}`));

const form = useForm({
    snmp_olt_id: '',
    name: '',
    code: '',
    slot: '',
    port: '',
    upstream_kind: 'olt_pon',
    upstream_label: '',
    port_count: props.type === 'odc' ? 16 : 8,
    splitter_ratio: props.type === 'odc' ? '1:8' : '',
    connector_type: '',
    status: 'active',
    latitude: '',
    longitude: '',
    address: '',
    installed_at: '',
    notes: '',
    parent_id: '',
    parent_port_no: '',
    parent_kind: 'distribution',
});

// «Detail lainnya» terbuka sendiri bila node sudah punya isinya atau ada error di sana.
const moreOpen = ref(false);
const MORE_FIELDS = ['code', 'status', 'connector_type', 'upstream_kind', 'upstream_label', 'address', 'installed_at'];
const moreHasError = computed(() => MORE_FIELDS.some((field) => form.errors[field]));
watch(moreHasError, (value) => {
    if (value) moreOpen.value = true;
});

const linkUrl = ref('');
const linkBusy = ref(false);
const linkError = ref('');

const resetLink = () => {
    linkUrl.value = '';
    linkError.value = '';
    linkBusy.value = false;
};

const applyDefaults = () => {
    form.clearErrors();
    resetLink();

    if (props.node) {
        form.snmp_olt_id = props.node.snmp_olt_id ?? '';
        form.name = props.node.name ?? '';
        form.code = props.node.code ?? '';
        form.slot = props.node.slot ?? '';
        form.port = props.node.port ?? '';
        form.upstream_kind = props.node.upstream_kind || (props.node.slot != null ? 'olt_pon' : 'none');
        form.upstream_label = props.node.upstream_label ?? '';
        form.port_count = props.node.port_count ?? '';
        form.splitter_ratio = props.node.splitter_ratio ?? '';
        form.connector_type = props.node.connector_type ?? '';
        form.status = props.node.status ?? 'active';
        form.latitude = props.node.latitude ?? '';
        form.longitude = props.node.longitude ?? '';
        form.address = props.node.address ?? '';
        form.installed_at = props.node.installed_at ?? '';
        form.notes = props.node.notes ?? '';
        form.parent_id = props.node.parent?.id ?? '';
        form.parent_port_no = props.node.parent?.port_no ?? '';
        form.parent_kind = 'distribution';
        moreOpen.value = Boolean(
            props.node.code || props.node.address || props.node.installed_at || props.node.connector_type
                || (props.node.upstream_kind && props.node.upstream_kind !== 'olt_pon' && props.type !== 'otb')
                || (props.node.status && props.node.status !== 'active'),
        );

        return;
    }

    moreOpen.value = false;

    form.reset();
    // OTB berdiri sendiri: tanpa OLT acuan; sumber fiber diatur per port di halaman detail.
    form.upstream_kind = props.type === 'otb' ? 'none' : 'olt_pon';
    form.status = 'active';
    form.port_count = props.type === 'odc' ? 16 : 8;
    form.splitter_ratio = props.type === 'odc' ? '1:8' : '';
    form.parent_kind = 'distribution';
    form.snmp_olt_id = props.type === 'otb' ? '' : (props.olts[0]?.id ?? '');
};

watch(
    () => props.show,
    (open) => {
        if (open) applyDefaults();
    },
);

const isOltSource = computed(() => form.upstream_kind === 'olt_pon');
const ponRequired = computed(() => props.type === 'odc' && isOltSource.value);

const formOlt = computed(() => props.olts.find((olt) => olt.id === Number(form.snmp_olt_id)));
const formPorts = computed(() => formOlt.value?.ports ?? []);
const portSlots = computed(() => {
    const groups = new Map();
    for (const port of formPorts.value) {
        if (!groups.has(port.slot)) groups.set(port.slot, []);
        groups.get(port.slot).push(port);
    }

    return [...groups.entries()].map(([slot, ports]) => ({ slot, ports }));
});
const portSel = computed({
    get: () => (form.slot === '' || form.port === '' ? '' : `${form.slot}/${form.port}`),
    set: (value) => {
        const [slot, port] = value ? String(value).split('/') : ['', ''];
        form.slot = slot === '' ? '' : Number(slot);
        form.port = port === undefined || port === '' ? '' : Number(port);
    },
});
const portSelMissing = computed(
    () => portSel.value !== '' && !formPorts.value.some((p) => p.slot === Number(form.slot) && p.port === Number(form.port)),
);
const portOptionLabel = (port) =>
    port.label
        ? t('odp.port_option_labeled', { slot: port.slot, port: port.port, label: port.label })
        : t('odp.port_option', { slot: port.slot, port: port.port });

const onOltChange = () => {
    if (portSelMissing.value && formPorts.value.length) portSel.value = '';
};

/**
 * Ambil koordinat dari link Google Maps (termasuk link pendek maps.app.goo.gl —
 * di-expand di server). Mengembalikan true bila koordinat berhasil terisi.
 */
let inFlight = null;

const resolveLink = async () => {
    if (!linkUrl.value.trim()) return false;
    // Permintaan yang sedang jalan DITUNGGU (bukan ditolak) supaya klik Simpan tepat
    // setelah menempel link tidak gagal gara-gara resolusi belum selesai.
    if (inFlight) return inFlight;

    linkBusy.value = true;
    linkError.value = '';
    inFlight = (async () => {
        try {
            const { data } = await window.axios.post(route('map.resolve-link'), { url: linkUrl.value.trim() });
            if (!data.ok) {
                linkError.value = data.error ?? t('ftthnode.coords_not_found');

                return false;
            }
            form.latitude = data.latitude;
            form.longitude = data.longitude;

            return true;
        } catch (e) {
            linkError.value = e?.response?.data?.error ?? t('ftthnode.gmaps_failed');

            return false;
        } finally {
            linkBusy.value = false;
            inFlight = null;
        }
    })();

    return inFlight;
};

// Tempel / tinggalkan kolom link → langsung ambil koordinat (tanpa klik tombol).
const onLinkPaste = () => setTimeout(() => { resolveLink(); }, 50);
const onLinkBlur = () => {
    if (linkUrl.value.trim() && form.latitude === '' && form.longitude === '') resolveLink();
};

// Induk yang boleh dipilih: OLT sama, bukan ODP, urutan tidak lebih hilir, bukan dirinya.
const parentOptions = computed(() => {
    const rank = { otb: 0, odc: 1, odp: 2 };
    const selfRank = rank[props.type] ?? 2;

    return props.parentCandidates.filter(
        (parent) =>
            Number(parent.snmp_olt_id) === Number(form.snmp_olt_id) &&
            parent.type !== 'odp' &&
            parent.id !== props.node?.id &&
            (rank[parent.type] ?? 9) <= selfRank,
    );
});

const selectedParent = computed(() => parentOptions.value.find((parent) => parent.id === Number(form.parent_id)));
const parentPortOptions = computed(() => {
    const total = Number(selectedParent.value?.port_count) || 0;

    return total > 0 ? Array.from({ length: total }, (_, index) => index + 1) : [];
});

const onParentChange = () => {
    form.parent_port_no = '';
};

const submit = async () => {
    // Link sudah ditempel tapi koordinat belum terisi (pengguna tidak menekan tombol):
    // ambil otomatis dulu supaya koordinat tidak ikut hilang saat disimpan.
    if (linkUrl.value.trim() && (form.latitude === '' || form.longitude === '')) {
        const ok = await resolveLink();
        if (!ok && form.latitude === '' && form.longitude === '') {
            form.clearErrors();
            linkError.value = linkError.value || t('ftthnode.coords_not_found');
            return;
        }
    }

    const options = {
        preserveScroll: true,
        onSuccess: () => {
            emit('saved');
            emit('close');
        },
    };

    if (editing.value) {
        form.put(route('ftth.update', props.node.id), options);
    } else {
        form.post(route(`${props.type}.store`), options);
    }
};
</script>

<template>
    <!-- Tata letak sengaja disamakan dengan modal tambah/edit ODP (Pages/Odp/Index.vue). -->
    <Modal :show="show" max-width="lg" @close="emit('close')">
        <form class="p-6" @submit.prevent="submit">
            <h3 class="text-base font-semibold text-white">
                {{ editing ? $t('ftthnode.form_title_edit', { type: typeLabel }) : $t('ftthnode.form_title_create', { type: typeLabel }) }}
            </h3>
            <p class="mt-1 text-sm text-slate-500">
                {{ editing ? $t('ftthnode.form_edit_sub', { type: typeLabel }) : $t('ftthnode.form_add_sub', { type: typeLabel }) }}
            </p>

            <div class="mt-5 grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <InputLabel for="ftth-name" :value="$t('ftthnode.f_name_typed', { type: typeLabel })" />
                    <TextInput id="ftth-name" v-model="form.name" type="text" class="mt-1 block w-full" maxlength="128" required autofocus />
                    <InputError class="mt-1" :message="form.errors.name" />
                </div>

                <!-- OTB berdiri sendiri: tanpa OLT acuan, sumber fiber diatur per port. -->
                <p
                    v-if="type === 'otb'"
                    class="rounded-lg border border-cyan-500/20 bg-cyan-500/5 px-4 py-3 text-xs text-cyan-100 sm:col-span-2"
                >
                    {{ $t('ftthnode.otb_standalone_hint') }}
                </p>

                <template v-else>
                    <div class="sm:col-span-2">
                        <InputLabel for="ftth-olt" :value="$t('odp.col_olt')" />
                        <select id="ftth-olt" v-model="form.snmp_olt_id" required class="kv-input mt-1 block min-h-11 w-full" @change="onOltChange">
                            <option value="" disabled>—</option>
                            <option v-for="olt in olts" :key="olt.id" :value="olt.id">{{ olt.name }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.snmp_olt_id" />
                    </div>

                    <template v-if="isOltSource">
                        <div v-if="formPorts.length" class="sm:col-span-2">
                            <InputLabel
                                for="ftth-pon"
                                :value="ponRequired ? $t('ftthnode.f_pon') : $t('odp.pon_port_label')"
                            />
                            <select id="ftth-pon" v-model="portSel" class="kv-input mt-1 block min-h-11 w-full">
                                <option value="">{{ $t('odp.port_unknown') }}</option>
                                <option v-if="portSelMissing" :value="portSel">{{ $t('odp.port_not_scanned', { slot: form.slot, port: form.port }) }}</option>
                                <optgroup v-for="group in portSlots" :key="group.slot" :label="$t('odp.slot_group', { slot: group.slot })">
                                    <option v-for="port in group.ports" :key="`${port.slot}/${port.port}`" :value="`${port.slot}/${port.port}`">
                                        {{ portOptionLabel(port) }}
                                    </option>
                                </optgroup>
                            </select>
                            <InputError class="mt-1" :message="form.errors.slot || form.errors.port" />
                        </div>
                        <template v-else>
                            <div>
                                <InputLabel for="ftth-slot" :value="$t('odp.slot_label')" />
                                <TextInput id="ftth-slot" v-model="form.slot" type="number" min="0" class="mt-1 block w-full" />
                                <InputError class="mt-1" :message="form.errors.slot" />
                            </div>
                            <div>
                                <InputLabel for="ftth-port" :value="$t('odp.port_label')" />
                                <TextInput id="ftth-port" v-model="form.port" type="number" min="0" class="mt-1 block w-full" />
                                <InputError class="mt-1" :message="form.errors.port" />
                            </div>
                            <p v-if="form.snmp_olt_id" class="text-xs text-amber-300/90 sm:col-span-2">{{ $t('odp.port_manual_hint') }}</p>
                        </template>
                        <p class="text-xs text-slate-500 sm:col-span-2">
                            {{ ponRequired ? $t('ftthnode.pon_required_hint') : type === 'odp' ? $t('odp.port_hint') : $t('ftthnode.source_other_hint') }}
                        </p>
                    </template>

                    <div v-else class="sm:col-span-2">
                        <InputLabel for="ftth-source-label" :value="$t('ftthnode.f_source_label')" />
                        <TextInput
                            id="ftth-source-label"
                            v-model="form.upstream_label"
                            type="text"
                            maxlength="128"
                            class="mt-1 block w-full"
                            placeholder="SW-CORE-1 Gi0/1 SFP"
                        />
                        <p class="mt-1 text-xs text-slate-500">{{ $t('ftthnode.source_other_hint') }}</p>
                        <InputError class="mt-1" :message="form.errors.upstream_label" />
                    </div>
                </template>

                <!-- Khusus OTB/ODC: kapasitas port & splitter (ODP tidak punya port terkelola). -->
                <template v-if="type !== 'odp'">
                    <div>
                        <InputLabel for="ftth-capacity" :value="$t('ftthnode.f_port_count')" />
                        <TextInput id="ftth-capacity" v-model="form.port_count" type="number" min="1" max="1024" required class="mt-1 block w-full" />
                        <div class="mt-1.5 flex flex-wrap gap-1">
                            <button
                                v-for="preset in portPresets"
                                :key="preset"
                                type="button"
                                class="rounded-md px-2 py-0.5 text-xs ring-1 transition"
                                :class="Number(form.port_count) === preset ? 'bg-cyan-500/20 text-cyan-200 ring-cyan-500/40' : 'bg-white/5 text-slate-400 ring-white/10 hover:text-white'"
                                :aria-label="`${$t('ftthnode.f_port_count')} ${preset}`"
                                @click="form.port_count = preset"
                            >
                                {{ preset }}
                            </button>
                        </div>
                        <InputError class="mt-1" :message="form.errors.port_count" />
                    </div>
                    <div>
                        <InputLabel for="ftth-splitter" :value="$t('ftthnode.f_splitter')" />
                        <select id="ftth-splitter" v-model="form.splitter_ratio" class="kv-input mt-1 block min-h-11 w-full">
                            <option value="">—</option>
                            <option v-for="ratio in splitterRatios" :key="ratio" :value="ratio">{{ ratio }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.splitter_ratio" />
                    </div>
                </template>

                <!-- Induk (opsional) — OTB tidak punya induk perangkat. -->
                <template v-if="type !== 'otb'">
                    <div>
                        <InputLabel for="ftth-parent" :value="$t('ftthnode.f_parent')" />
                        <select id="ftth-parent" v-model="form.parent_id" class="kv-input mt-1 block min-h-11 w-full" @change="onParentChange">
                            <option value="">{{ $t('ftthnode.no_parent') }}</option>
                            <option v-for="parent in parentOptions" :key="parent.id" :value="parent.id">
                                {{ parent.type_label }} · {{ parent.name }}
                            </option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.parent_id" />
                    </div>
                    <div>
                        <InputLabel for="ftth-parent-port" :value="$t('ftthnode.f_parent_port')" />
                        <select
                            v-if="parentPortOptions.length"
                            id="ftth-parent-port"
                            v-model="form.parent_port_no"
                            class="kv-input mt-1 block min-h-11 w-full"
                        >
                            <option value="">—</option>
                            <option v-for="port in parentPortOptions" :key="port" :value="port">Port {{ port }}</option>
                        </select>
                        <TextInput
                            v-else
                            id="ftth-parent-port"
                            v-model="form.parent_port_no"
                            type="number"
                            min="1"
                            class="mt-1 block w-full"
                            :disabled="!form.parent_id"
                            :placeholder="$t('ftthnode.parent_port_placeholder')"
                        />
                        <InputError class="mt-1" :message="form.errors.parent_port_no" />
                    </div>
                    <p class="text-xs text-slate-500 sm:col-span-2">{{ $t('ftthnode.parent_optional_hint') }}</p>
                </template>

                <div class="sm:col-span-2">
                    <InputLabel :value="$t('odp.gmaps_label')" />
                    <div class="mt-1 flex gap-2">
                        <TextInput
                            v-model="linkUrl"
                            type="url"
                            class="block w-full"
                            :placeholder="$t('odp.gmaps_placeholder')"
                            @paste="onLinkPaste"
                            @blur="onLinkBlur"
                            @keydown.enter.prevent="resolveLink"
                        />
                        <SecondaryButton type="button" :disabled="linkBusy || !linkUrl.trim()" @click="resolveLink">
                            {{ linkBusy ? $t('common.loading') : $t('odp.gmaps_apply') }}
                        </SecondaryButton>
                    </div>
                    <p v-if="linkError" class="mt-1 text-xs text-rose-300">{{ linkError }}</p>
                    <p v-else class="mt-1 text-xs text-slate-500">{{ $t('odp.gmaps_hint') }}</p>
                </div>
                <div>
                    <InputLabel for="ftth-lat" :value="$t('odp.latitude')" />
                    <TextInput id="ftth-lat" v-model="form.latitude" type="text" inputmode="decimal" class="mt-1 block w-full font-mono" />
                    <InputError class="mt-1" :message="form.errors.latitude" />
                </div>
                <div>
                    <InputLabel for="ftth-lng" :value="$t('odp.longitude')" />
                    <TextInput id="ftth-lng" v-model="form.longitude" type="text" inputmode="decimal" class="mt-1 block w-full font-mono" />
                    <InputError class="mt-1" :message="form.errors.longitude" />
                </div>
                <div class="sm:col-span-2">
                    <InputLabel for="ftth-notes" :value="$t('odp.notes_label')" />
                    <textarea id="ftth-notes" v-model="form.notes" rows="2" maxlength="2000" class="kv-input mt-1 block w-full"></textarea>
                    <InputError class="mt-1" :message="form.errors.notes" />
                </div>

                <!-- Detail lainnya (dilipat) — jarang diisi saat membuat. -->
                <div class="sm:col-span-2">
                    <button
                        type="button"
                        class="flex min-h-11 w-full items-center justify-between rounded-lg border border-white/10 px-4 text-sm text-slate-300 transition-colors hover:bg-white/5"
                        :aria-expanded="moreOpen"
                        @click="moreOpen = !moreOpen"
                    >
                        <span>{{ $t('ftthnode.more_details') }}</span>
                        <ChevronDown class="h-4 w-4 transition-transform" :class="moreOpen ? 'rotate-180' : ''" />
                    </button>
                </div>
                <template v-if="moreOpen">
                    <div>
                        <InputLabel for="ftth-code" :value="$t('ftthnode.f_code')" />
                        <TextInput id="ftth-code" v-model="form.code" type="text" maxlength="64" class="mt-1 block w-full" placeholder="ODC-PTI-01" />
                        <InputError class="mt-1" :message="form.errors.code" />
                    </div>
                    <div>
                        <InputLabel for="ftth-status" :value="$t('ftthnode.f_status')" />
                        <select id="ftth-status" v-model="form.status" class="kv-input mt-1 block min-h-11 w-full">
                            <option value="planned">{{ $t('ftthnode.status_planned') }}</option>
                            <option value="active">{{ $t('ftthnode.status_active') }}</option>
                            <option value="maintenance">{{ $t('ftthnode.status_maintenance') }}</option>
                            <option value="retired">{{ $t('ftthnode.status_retired') }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.status" />
                    </div>
                    <div v-if="type !== 'otb'">
                        <InputLabel for="ftth-upstream" :value="$t('ftthnode.f_source_kind')" />
                        <select id="ftth-upstream" v-model="form.upstream_kind" class="kv-input mt-1 block min-h-11 w-full">
                            <option v-for="kind in upstreamKinds" :key="kind.value" :value="kind.value">{{ kind.label }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.upstream_kind" />
                    </div>
                    <div v-if="type !== 'odp'">
                        <InputLabel for="ftth-connector" :value="$t('ftthnode.f_connector')" />
                        <select id="ftth-connector" v-model="form.connector_type" class="kv-input mt-1 block min-h-11 w-full">
                            <option value="">—</option>
                            <option v-for="connector in connectorTypes" :key="connector" :value="connector">{{ connector }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.connector_type" />
                    </div>
                    <div>
                        <InputLabel for="ftth-address" :value="$t('ftthnode.f_address')" />
                        <TextInput id="ftth-address" v-model="form.address" type="text" maxlength="255" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="form.errors.address" />
                    </div>
                    <div>
                        <InputLabel for="ftth-installed" :value="$t('ftthnode.f_installed_at')" />
                        <TextInput
                            id="ftth-installed"
                            v-model="form.installed_at"
                            type="text"
                            inputmode="numeric"
                            placeholder="YYYY-MM-DD"
                            pattern="\d{4}-\d{2}-\d{2}"
                            class="mt-1 block w-full"
                        />
                        <InputError class="mt-1" :message="form.errors.installed_at" />
                    </div>
                </template>
            </div>

            <div class="mt-6 grid gap-2 sm:flex sm:justify-end">
                <SecondaryButton type="button" @click="emit('close')">{{ $t('common.cancel') }}</SecondaryButton>
                <PrimaryButton type="submit" :disabled="form.processing">
                    <Loader2 v-if="form.processing" class="mr-1.5 h-4 w-4 animate-spin" />
                    {{ editing ? $t('common.save') : $t('ftthnode.form_create', { type: typeLabel }) }}
                </PrimaryButton>
            </div>
        </form>
    </Modal>
</template>
