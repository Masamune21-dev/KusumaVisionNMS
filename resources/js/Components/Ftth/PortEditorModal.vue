<script setup>
import ChildNodePanel from '@/Components/Ftth/ChildNodePanel.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { FTTH_SERVICES } from '@/lib/ftth';
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    show: { type: Boolean, default: false },
    node: { type: Object, required: true },
    port: { type: Object, default: null },
    splitterRatios: { type: Array, default: () => [] },
    olts: { type: Array, default: () => [] },
    sourceNodes: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'saved', 'changed']);

const portStatuses = [
    { value: 'free', label: t('ftthnode.port_status_free') },
    { value: 'used', label: t('ftthnode.port_status_used') },
    { value: 'reserved', label: t('ftthnode.port_status_reserved') },
    { value: 'broken', label: t('ftthnode.port_status_broken') },
];

const form = useForm({
    status: 'free',
    label: '',
    description: '',
    splitter_ratio: '',
    notes: '',
    source_kind: 'none',
    source_olt_id: '',
    source_slot: '',
    source_port: '',
    source_node_id: '',
    source_node_port_no: '',
    source_label: '',
    service: '',
    target_label: '',
});

const title = computed(() => (props.port ? t('ftthnode.port_edit_title', { port: props.port.port_no }) : ''));

watch(
    () => props.show,
    (open) => {
        if (!open || !props.port) return;
        form.clearErrors();
        form.status = props.port.status;
        form.label = props.port.label ?? '';
        form.description = props.port.description ?? '';
        form.splitter_ratio = props.port.splitter_ratio ?? '';
        form.notes = props.port.notes ?? '';
        form.source_kind = props.port.source?.kind ?? 'none';
        form.source_olt_id = props.port.source?.olt_id ?? '';
        form.source_slot = props.port.source?.slot ?? '';
        form.source_port = props.port.source?.port ?? '';
        form.source_node_id = props.port.source?.node_id ?? '';
        form.source_node_port_no = props.port.source?.node_port_no ?? '';
        form.source_label = props.port.source?.kind === 'label' ? (props.port.source.label ?? '') : '';
        form.service = props.port.service ?? ((props.port.children ?? []).length ? 'ftth' : '');
        form.target_label = props.port.target_label ?? '';
    },
);

// Sumber per port hanya untuk OTB (OTB punya banyak port dengan inlet berbeda).
const showSource = computed(() => props.node?.type === 'otb');
const sourceOlt = computed(() => props.olts.find((olt) => olt.id === Number(form.source_olt_id)));
const sourcePorts = computed(() => sourceOlt.value?.ports ?? []);
const sourcePortSel = computed({
    get: () => (form.source_slot === '' || form.source_port === '' ? '' : `${form.source_slot}/${form.source_port}`),
    set: (value) => {
        const [slot, port] = value ? String(value).split('/') : ['', ''];
        form.source_slot = slot === '' ? '' : Number(slot);
        form.source_port = port === undefined || port === '' ? '' : Number(port);
    },
});
const sourcePortMissing = computed(
    () => sourcePortSel.value !== '' && !sourcePorts.value.some((p) => p.slot === Number(form.source_slot) && p.port === Number(form.source_port)),
);
const sourceKinds = [
    { value: 'none', label: t('ftthnode.source_kind_none') },
    { value: 'olt_pon', label: t('ftthnode.source_kind_olt') },
    { value: 'node_port', label: t('ftthnode.source_kind_node') },
    { value: 'label', label: t('ftthnode.source_kind_label') },
];

const onSourceKindChange = () => {
    if (form.source_kind !== 'olt_pon') {
        form.source_olt_id = '';
        form.source_slot = '';
        form.source_port = '';
    }
    if (form.source_kind !== 'node_port') {
        form.source_node_id = '';
        form.source_node_port_no = '';
    }
    if (form.source_kind !== 'label') {
        form.source_label = '';
    }
};

const sourceNode = computed(() => props.sourceNodes.find((node) => node.id === Number(form.source_node_id)));
const sourceNodePorts = computed(() => {
    const total = Number(sourceNode.value?.port_count) || 0;
    const options = total > 0 ? Array.from({ length: total }, (_, index) => index + 1) : [];

    // Perangkat sumber tanpa daftar port (mis. ODP) → input angka.
    return options;
});

// Jenis jalur keluar port — label diterjemahkan dari kunci (kontrak FtthPort::SERVICES).
const services = FTTH_SERVICES.map((key) => ({ value: key, label: t(`ftthnode.service_${key}`) }));

const isFtth = computed(() => form.service === 'ftth');

// Memilih jenis jalur pada port kosong → otomatis "Terpakai" (operator tetap bisa mengubah).
const onServiceChange = () => {
    if (form.service && form.status === 'free') form.status = 'used';
};

const submit = () => {
    form.put(route('ftth.ports.update', [props.node.id, props.port.id]), {
        preserveScroll: true,
        onSuccess: () => {
            emit('saved');
            emit('close');
        },
    });
};
</script>

<template>
    <!-- Jalur FTTH: panel kelola ODC/ODP/ONU port ini ikut tampil → modal melebar. -->
    <Modal :show="show" :max-width="isFtth ? '5xl' : 'lg'" @close="emit('close')">
        <form class="p-6" @submit.prevent="submit">
            <h2 class="text-lg font-semibold text-white">{{ title }}</h2>
            <p class="mt-1 text-xs text-slate-500">{{ node.name }}</p>

            <div class="mt-5 grid gap-3 sm:grid-cols-2">
                <div>
                    <InputLabel for="port-status" :value="$t('ftthnode.port_status')" />
                    <select id="port-status" v-model="form.status" class="kv-filter-control mt-1 w-full">
                        <option v-for="status in portStatuses" :key="status.value" :value="status.value">{{ status.label }}</option>
                    </select>
                    <InputError class="mt-1" :message="form.errors.status" />
                </div>
                <div>
                    <InputLabel for="port-label" :value="$t('ftthnode.port_name')" />
                    <input id="port-label" v-model="form.label" type="text" maxlength="64" class="kv-filter-control mt-1 w-full" />
                    <InputError class="mt-1" :message="form.errors.label" />
                </div>
                <div class="sm:col-span-2">
                    <InputLabel for="port-description" :value="$t('ftthnode.port_description')" />
                    <input
                        id="port-description"
                        v-model="form.description"
                        type="text"
                        maxlength="255"
                        class="kv-filter-control mt-1 w-full"
                        :placeholder="$t('ftthnode.port_description_placeholder')"
                    />
                    <InputError class="mt-1" :message="form.errors.description" />
                </div>
                <div>
                    <InputLabel for="port-splitter" :value="$t('ftthnode.port_splitter')" />
                    <select id="port-splitter" v-model="form.splitter_ratio" class="kv-filter-control mt-1 w-full">
                        <option value="">—</option>
                        <option v-for="ratio in splitterRatios" :key="ratio" :value="ratio">{{ ratio }}</option>
                    </select>
                    <InputError class="mt-1" :message="form.errors.splitter_ratio" />
                </div>
            </div>

            <div v-if="showSource" class="mt-4 rounded-xl border border-cyan-500/20 bg-cyan-500/5 p-3">
                <h3 class="text-xs font-semibold uppercase tracking-wide text-cyan-200">{{ $t('ftthnode.source_olt') }}</h3>
                <p class="mt-0.5 text-xs text-slate-400">{{ $t('ftthnode.port_source_optional_hint') }}</p>

                <div class="mt-2">
                    <InputLabel for="port-source-kind" :value="$t('ftthnode.source_kind')" />
                    <select id="port-source-kind" v-model="form.source_kind" class="kv-filter-control mt-1 w-full" @change="onSourceKindChange">
                        <option v-for="kind in sourceKinds" :key="kind.value" :value="kind.value">{{ kind.label }}</option>
                    </select>
                    <InputError class="mt-1" :message="form.errors.source_kind" />
                </div>

                <!-- PON OLT -->
                <div v-if="form.source_kind === 'olt_pon'" class="mt-2 grid gap-3 sm:grid-cols-2">
                    <div>
                        <InputLabel for="port-source-olt" :value="$t('ftthnode.f_olt')" />
                        <select id="port-source-olt" v-model="form.source_olt_id" class="kv-filter-control mt-1 w-full">
                            <option value="">—</option>
                            <option v-for="olt in olts" :key="olt.id" :value="olt.id">{{ olt.name }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.source_olt_id" />
                    </div>
                    <div>
                        <InputLabel for="port-source-pon" :value="$t('ftthnode.f_pon')" />
                        <select
                            v-if="sourcePorts.length"
                            id="port-source-pon"
                            v-model="sourcePortSel"
                            class="kv-filter-control mt-1 w-full"
                            :disabled="!form.source_olt_id"
                        >
                            <option value="">—</option>
                            <option v-for="port in sourcePorts" :key="`${port.slot}/${port.port}`" :value="`${port.slot}/${port.port}`">
                                {{ port.label ? `Slot ${port.slot}/${port.port} · ${port.label}` : `Slot ${port.slot}/${port.port}` }}
                            </option>
                            <option v-if="sourcePortMissing" :value="sourcePortSel">{{ sourcePortSel }}</option>
                        </select>
                        <div v-else class="mt-1 grid grid-cols-2 gap-2">
                            <input v-model="form.source_slot" type="number" min="0" class="kv-filter-control w-full" :placeholder="$t('ftthnode.slot')" :disabled="!form.source_olt_id" />
                            <input v-model="form.source_port" type="number" min="0" class="kv-filter-control w-full" :placeholder="$t('ftthnode.port')" :disabled="!form.source_olt_id" />
                        </div>
                        <InputError class="mt-1" :message="form.errors.source_port" />
                    </div>
                </div>

                <!-- Port perangkat lain -->
                <div v-else-if="form.source_kind === 'node_port'" class="mt-2 grid gap-3 sm:grid-cols-2">
                    <div>
                        <InputLabel for="port-source-node" :value="$t('ftthnode.source_node')" />
                        <select id="port-source-node" v-model="form.source_node_id" class="kv-filter-control mt-1 w-full">
                            <option value="">—</option>
                            <option v-for="node in sourceNodes" :key="node.id" :value="node.id">
                                {{ node.type_label }} · {{ node.name }}
                            </option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.source_node_id" />
                    </div>
                    <div>
                        <InputLabel for="port-source-node-port" :value="$t('ftthnode.source_node_port')" />
                        <select
                            v-if="sourceNodePorts.length"
                            id="port-source-node-port"
                            v-model="form.source_node_port_no"
                            class="kv-filter-control mt-1 w-full"
                            :disabled="!form.source_node_id"
                        >
                            <option value="">—</option>
                            <option v-for="portNo in sourceNodePorts" :key="portNo" :value="portNo">Port {{ portNo }}</option>
                        </select>
                        <input
                            v-else
                            id="port-source-node-port"
                            v-model="form.source_node_port_no"
                            type="number"
                            min="1"
                            class="kv-filter-control mt-1 w-full"
                            :disabled="!form.source_node_id"
                        />
                        <InputError class="mt-1" :message="form.errors.source_node_port_no" />
                    </div>
                </div>

                <!-- Teks bebas (switch / interkoneksi) -->
                <div v-else-if="form.source_kind === 'label'" class="mt-2">
                    <InputLabel for="port-source-label" :value="$t('ftthnode.source_label_field')" />
                    <input
                        id="port-source-label"
                        v-model="form.source_label"
                        type="text"
                        maxlength="128"
                        class="kv-filter-control mt-1 w-full"
                        :placeholder="$t('ftthnode.source_label_placeholder')"
                    />
                    <InputError class="mt-1" :message="form.errors.source_label" />
                </div>
            </div>

            <!-- Jalur keluar: FTTH (ke ODC/ODP), PTP switch, TV, mitra, distribusi sendiri, lainnya. -->
            <div class="mt-4 rounded-xl border border-white/10 bg-white/[0.03] p-3">
                <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-300">{{ $t('ftthnode.port_out_title') }}</h3>
                <div class="mt-2 grid gap-3 sm:grid-cols-2">
                    <div>
                        <InputLabel for="port-service" :value="$t('ftthnode.service_field')" />
                        <select id="port-service" v-model="form.service" class="kv-filter-control mt-1 w-full" @change="onServiceChange">
                            <option value="">{{ $t('ftthnode.service_unset') }}</option>
                            <option v-for="service in services" :key="service.value" :value="service.value">{{ service.label }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.service" />
                    </div>
                    <div v-if="!isFtth">
                        <InputLabel for="port-target" :value="$t('ftthnode.target_field')" />
                        <input
                            id="port-target"
                            v-model="form.target_label"
                            type="text"
                            maxlength="128"
                            class="kv-filter-control mt-1 w-full"
                            :placeholder="$t('ftthnode.target_placeholder')"
                        />
                        <InputError class="mt-1" :message="form.errors.target_label" />
                    </div>
                </div>
                <p class="mt-2 text-xs text-slate-500">{{ isFtth ? $t('ftthnode.target_ftth_hint') : $t('ftthnode.target_hint') }}</p>

                <!-- FTTH: ODC/ODP/ONU di port ini — panel yang sama dengan modal «Kelola». -->
                <div v-if="isFtth && port" class="mt-3 flex max-h-[60vh] flex-col">
                    <ChildNodePanel :active="show && isFtth" :node="node" :port-no="Number(port.port_no)" @changed="emit('changed')" />
                </div>
            </div>

            <div class="mt-3">
                <InputLabel for="port-notes" :value="$t('ftthnode.port_notes')" />
                <textarea id="port-notes" v-model="form.notes" rows="2" maxlength="500" class="kv-filter-control mt-1 w-full" />
                <InputError class="mt-1" :message="form.errors.notes" />
            </div>

            <div class="mt-6 flex items-center justify-end gap-2 border-t border-white/10 pt-4">
                <SecondaryButton type="button" @click="emit('close')">{{ $t('ftthnode.cancel') }}</SecondaryButton>
                <PrimaryButton :disabled="form.processing">{{ form.processing ? $t('ftthnode.saving') : $t('ftthnode.save') }}</PrimaryButton>
            </div>
        </form>
    </Modal>
</template>
