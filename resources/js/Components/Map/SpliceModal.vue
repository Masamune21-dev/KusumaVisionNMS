<script setup>
/**
 * Form titik temu fiber (splice closure / patch / splitter).
 *
 * Dipakai dua tempat:
 *  - **Peta** — saat mode «Hubungkan»: sisi A & B sudah terisi dari klik pada kabel/perangkat,
 *    di sini operator melengkapi jenis, nama closure, redaman, dan (opsional) catatan FTTH.
 *  - **Halaman Kabel** — tanpa klik peta: kedua sisi dipilih lewat dropdown, titik temu boleh
 *    dikosongkan (nanti bisa digeser dari peta bila sambungannya ditampilkan).
 *
 * Redaman (`loss_db`) diisi dari hasil OTDR/OLTS saat commissioning — dipakai untuk menghitung
 * anggaran redaman jalur, jadi satuannya dB dan tidak pernah dikira-kira sistem.
 */
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Camera, Loader2, Network } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    show: { type: Boolean, default: false },
    // Ujung yang sudah dipilih dari peta: { type: 'cable', cable_id, core_no } | { type: 'node', node_id, node_port_no }
    aEnd: { type: Object, default: null },
    bEnd: { type: Object, default: null },
    // Titik temu dari klik peta { lat, lng } — boleh null.
    point: { type: Object, default: null },
    // Untuk mengubah sambungan yang sudah ada.
    splice: { type: Object, default: null },
    cables: { type: Array, default: () => [] },
    nodes: { type: Array, default: () => [] },
    kinds: { type: Array, default: () => [] },
    // Jenis titik fisik (closure gantung, handhole, rak/ODF, kotak splitter, tiang).
    pointKinds: { type: Array, default: () => [] },
    // true = sisi yang datang dari klik peta dikunci (tidak bisa diganti di form).
    // Halaman Kabel mengirim false supaya kedua sisi tetap bisa dipilih walau sudah terisi.
    lockEnds: { type: Boolean, default: true },
});

const emit = defineEmits(['close', 'saved']);

const busy = ref(false);
const errors = ref({});
// Foto pekerjaan untuk catatan FTTH (hanya saat membuat catatan baru).
const recordPhoto = ref(null);
const recordPhotoInput = ref(null);

const pickRecordPhoto = () => recordPhotoInput.value?.click();
const onRecordPhotoPicked = (event) => {
    recordPhoto.value = event.target.files?.[0] ?? null;
    event.target.value = '';
};

const blankEnd = () => ({ type: 'cable', cable_id: '', core_no: '', node_id: '', node_port_no: '' });

const form = ref({
    kind: 'splice',
    closure_name: '',
    point_kind: 'closure',
    loss_db: '',
    notes: '',
    a: blankEnd(),
    b: blankEnd(),
    create_record: false,
    record_title: '',
    record_description: '',
});

const toFormEnd = (end) => {
    if (!end) return blankEnd();

    return {
        type: end.type ?? (end.cable_id ? 'cable' : 'node'),
        cable_id: end.cable_id ?? '',
        core_no: end.core_no ?? '',
        node_id: end.node_id ?? '',
        node_port_no: end.node_port_no ?? '',
    };
};

const reset = () => {
    errors.value = {};
    busy.value = false;
    recordPhoto.value = null;

    if (props.splice) {
        form.value = {
            kind: props.splice.kind ?? 'splice',
            closure_name: props.splice.closure_name ?? '',
            point_kind: props.splice.point_kind ?? 'closure',
            loss_db: props.splice.loss_db ?? '',
            notes: props.splice.notes ?? '',
            a: toFormEnd({ type: props.splice.a?.cable_id ? 'cable' : 'node', ...(props.splice.a ?? {}) }),
            b: toFormEnd({ type: props.splice.b?.cable_id ? 'cable' : 'node', ...(props.splice.b ?? {}) }),
            create_record: false,
            record_title: '',
            record_description: '',
        };

        return;
    }

    form.value = {
        kind: 'splice',
        closure_name: '',
        point_kind: 'closure',
        loss_db: '',
        notes: '',
        a: toFormEnd(props.aEnd),
        b: toFormEnd(props.bEnd),
        create_record: Boolean(props.aEnd && props.bEnd),
        record_title: '',
        record_description: '',
    };
};

watch(() => props.show, (open) => {
    if (open) reset();
});

// Kabel yang punya kapasitas core — untuk pilihan nomor core.
const cableById = (id) => props.cables.find((cable) => Number(cable.id) === Number(id)) ?? null;
const coreOptions = (end) => {
    const cable = cableById(end.cable_id);
    const count = Number(cable?.core_count ?? 0);
    if (count <= 0) return [];

    return Array.from({ length: count }, (_, index) => index + 1);
};

const nodePortOptions = (end) => {
    const node = props.nodes.find((item) => Number(item.id) === Number(end.node_id));
    const count = Number(node?.port_count ?? 0);
    if (count <= 0) return [];

    return Array.from({ length: Math.min(count, 128) }, (_, index) => index + 1);
};

// Ringkasan ujung yang dipilih dari peta (read-only) supaya operator tahu apa yang disambung.
const endSummary = (end) => {
    if (end.type === 'cable') {
        const cable = cableById(end.cable_id);

        return cable ? `${cable.code} #${end.core_no}` : `#${end.cable_id} #${end.core_no}`;
    }
    const node = props.nodes.find((item) => Number(item.id) === Number(end.node_id));

    return (node?.name ?? `#${end.node_id}`) + (end.node_port_no ? ` · port ${end.node_port_no}` : '');
};

const lockedA = computed(() => props.lockEnds && props.aEnd !== null && !props.splice);
const lockedB = computed(() => props.lockEnds && props.bEnd !== null && !props.splice);

const payloadEnd = (end) => (end.type === 'cable'
    ? { cable_id: Number(end.cable_id), core_no: Number(end.core_no) }
    : { node_id: Number(end.node_id), node_port_no: end.node_port_no === '' ? null : Number(end.node_port_no) });

const valid = computed(() => {
    const ok = (end) => (end.type === 'cable'
        ? end.cable_id !== '' && end.core_no !== ''
        : end.node_id !== '');

    return ok(form.value.a) && ok(form.value.b);
});

const submit = async () => {
    if (busy.value || !valid.value) return;

    busy.value = true;
    errors.value = {};

    const body = {
        kind: form.value.kind,
        closure_name: form.value.closure_name || null,
        point_kind: form.value.point_kind,
        loss_db: form.value.loss_db === '' ? null : Number(form.value.loss_db),
        notes: form.value.notes || null,
        a: payloadEnd(form.value.a),
        b: payloadEnd(form.value.b),
    };

    if (props.point) {
        body.latitude = props.point.lat;
        body.longitude = props.point.lng;
    }
    if (!props.splice) {
        body.create_record = form.value.create_record;
        body.record_title = form.value.record_title || null;
        body.record_description = form.value.record_description || null;
    }

    try {
        let data;

        if (props.splice) {
            // Ubah sambungan: atribut saja (foto catatan hanya dibuat sekali saat pembuatan).
            data = (await window.axios.put(route('map.splices.update', props.splice.id), body)).data;
        } else if (recordPhoto.value) {
            // Multipart karena membawa berkas. Nested array ditulis gaya form (a[cable_id]).
            const form = new FormData();
            for (const [key, value] of Object.entries(body)) {
                if (value === null || value === undefined) continue;
                if (key === 'a' || key === 'b') {
                    for (const [field, fieldValue] of Object.entries(value)) {
                        if (fieldValue === null || fieldValue === undefined) continue;
                        form.append(`${key}[${field}]`, String(fieldValue));
                    }
                    continue;
                }
                form.append(key, typeof value === 'boolean' ? (value ? '1' : '0') : String(value));
            }
            form.append('record_photo', recordPhoto.value);
            data = (await window.axios.post(route('map.splices.store'), form)).data;
        } else {
            data = (await window.axios.post(route('map.splices.store'), body)).data;
        }

        emit('saved', data.splice);
    } catch (exception) {
        const payload = exception?.response?.data ?? {};
        errors.value = { general: payload.message ?? t('map.splice_failed') };
    } finally {
        busy.value = false;
    }
};
</script>

<template>
    <Modal :show="show" max-width="lg" @close="emit('close')">
        <div class="p-5 sm:p-6">
            <div class="mb-1 flex items-center gap-2">
                <Network class="h-5 w-5 text-cyan-400" />
                <h3 class="text-base font-semibold text-white">
                    {{ splice ? $t('map.splice_edit_title') : $t('map.splice_new_title') }}
                </h3>
            </div>
            <p class="mb-4 text-xs text-slate-400">{{ $t('map.splice_hint') }}</p>

            <div class="space-y-3">
                <!-- Sisi A -->
                <div class="rounded-xl border border-white/10 bg-white/5 p-3">
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.splice_side_a') }}</p>
                    <p v-if="lockedA" class="mt-1 text-sm font-semibold text-slate-100">{{ endSummary(form.a) }}</p>
                    <div v-else class="mt-1 grid gap-2 sm:grid-cols-3">
                        <select v-model="form.a.type" class="kv-input w-full">
                            <option value="cable">{{ $t('map.splice_type_cable') }}</option>
                            <option value="node">{{ $t('map.splice_type_node') }}</option>
                        </select>
                        <select v-if="form.a.type === 'cable'" v-model="form.a.cable_id" class="kv-input w-full">
                            <option value="">{{ $t('map.splice_choose_cable') }}</option>
                            <option v-for="cable in cables" :key="cable.id" :value="cable.id">{{ cable.code }}</option>
                        </select>
                        <select v-if="form.a.type === 'cable'" v-model="form.a.core_no" class="kv-input w-full">
                            <option value="">{{ $t('map.splice_choose_core') }}</option>
                            <option v-for="core in coreOptions(form.a)" :key="core" :value="core">#{{ core }}</option>
                        </select>
                        <select v-if="form.a.type === 'node'" v-model="form.a.node_id" class="kv-input w-full sm:col-span-2">
                            <option value="">{{ $t('map.splice_choose_node') }}</option>
                            <option v-for="node in nodes" :key="node.id" :value="node.id">{{ node.name }}</option>
                        </select>
                        <select v-if="form.a.type === 'node'" v-model="form.a.node_port_no" class="kv-input w-full">
                            <option value="">{{ $t('map.splice_no_port') }}</option>
                            <option v-for="port in nodePortOptions(form.a)" :key="port" :value="port">{{ $t('map.splice_port', { port }) }}</option>
                        </select>
                    </div>
                </div>

                <!-- Sisi B -->
                <div class="rounded-xl border border-white/10 bg-white/5 p-3">
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.splice_side_b') }}</p>
                    <p v-if="lockedB" class="mt-1 text-sm font-semibold text-slate-100">{{ endSummary(form.b) }}</p>
                    <div v-else class="mt-1 grid gap-2 sm:grid-cols-3">
                        <select v-model="form.b.type" class="kv-input w-full">
                            <option value="cable">{{ $t('map.splice_type_cable') }}</option>
                            <option value="node">{{ $t('map.splice_type_node') }}</option>
                        </select>
                        <select v-if="form.b.type === 'cable'" v-model="form.b.cable_id" class="kv-input w-full">
                            <option value="">{{ $t('map.splice_choose_cable') }}</option>
                            <option v-for="cable in cables" :key="cable.id" :value="cable.id">{{ cable.code }}</option>
                        </select>
                        <select v-if="form.b.type === 'cable'" v-model="form.b.core_no" class="kv-input w-full">
                            <option value="">{{ $t('map.splice_choose_core') }}</option>
                            <option v-for="core in coreOptions(form.b)" :key="core" :value="core">#{{ core }}</option>
                        </select>
                        <select v-if="form.b.type === 'node'" v-model="form.b.node_id" class="kv-input w-full sm:col-span-2">
                            <option value="">{{ $t('map.splice_choose_node') }}</option>
                            <option v-for="node in nodes" :key="node.id" :value="node.id">{{ node.name }}</option>
                        </select>
                        <select v-if="form.b.type === 'node'" v-model="form.b.node_port_no" class="kv-input w-full">
                            <option value="">{{ $t('map.splice_no_port') }}</option>
                            <option v-for="port in nodePortOptions(form.b)" :key="port" :value="port">{{ $t('map.splice_port', { port }) }}</option>
                        </select>
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block">
                        <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.splice_kind') }}</span>
                        <select v-model="form.kind" class="kv-input mt-1 w-full">
                            <option v-for="kind in kinds" :key="kind.value" :value="kind.value">{{ kind.label }}</option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.splice_closure') }}</span>
                        <input v-model="form.closure_name" type="text" maxlength="128" class="kv-input mt-1 w-full" placeholder="JC-PTI-01" />
                    </label>
                    <label class="block">
                        <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.splice_point_kind') }}</span>
                        <select v-model="form.point_kind" class="kv-input mt-1 w-full">
                            <option v-for="kind in pointKinds" :key="kind.value" :value="kind.value">{{ kind.label }}</option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.splice_loss') }}</span>
                        <input v-model="form.loss_db" type="number" min="0" max="30" step="0.01" class="kv-input mt-1 w-full" placeholder="0.10" />
                    </label>
                    <label class="block sm:col-span-2">
                        <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_notes') }}</span>
                        <textarea v-model="form.notes" rows="2" maxlength="2000" class="kv-input mt-1 w-full"></textarea>
                    </label>
                </div>

                <!-- Catatan FTTH di titik temu -->
                <div v-if="!splice" class="rounded-xl border border-cyan-500/20 bg-cyan-500/5 p-3">
                    <label class="flex items-start gap-2 text-sm text-slate-200">
                        <input v-model="form.create_record" type="checkbox" class="mt-0.5 rounded border-white/20 bg-slate-900 text-cyan-500 focus:ring-cyan-500" />
                        <span>
                            {{ $t('map.splice_create_record') }}
                            <span class="mt-0.5 block text-xs text-slate-400">{{ $t('map.splice_create_record_hint') }}</span>
                        </span>
                    </label>
                    <div v-if="form.create_record" class="mt-2 grid gap-2">
                        <input
                            v-model="form.record_title"
                            type="text"
                            maxlength="200"
                            class="kv-input w-full"
                            :placeholder="$t('map.splice_record_title_placeholder')"
                        />
                        <textarea
                            v-model="form.record_description"
                            rows="2"
                            maxlength="5000"
                            class="kv-input w-full"
                            :placeholder="$t('map.splice_record_desc_placeholder')"
                        ></textarea>
                        <div class="flex flex-wrap items-center gap-2">
                            <input
                                ref="recordPhotoInput"
                                type="file"
                                accept="image/jpeg,image/png,image/webp"
                                class="hidden"
                                @change="onRecordPhotoPicked"
                            />
                            <button
                                type="button"
                                class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-white/10 bg-white/5 px-3 text-xs font-semibold text-slate-200 transition hover:bg-white/10"
                                @click="pickRecordPhoto"
                            >
                                <Camera class="h-3.5 w-3.5" />
                                {{ recordPhoto ? $t('map.splice_record_photo_chosen') : $t('map.splice_record_photo') }}
                            </button>
                            <span v-if="recordPhoto" class="min-w-0 flex-1 truncate text-xs text-slate-400">{{ recordPhoto.name }}</span>
                        </div>
                    </div>
                </div>

                <p v-if="errors.general" class="text-sm text-rose-300">{{ errors.general }}</p>
            </div>

            <div class="mt-5 flex flex-wrap items-center justify-end gap-2">
                <SecondaryButton type="button" :disabled="busy" @click="emit('close')">{{ $t('common.cancel') }}</SecondaryButton>
                <PrimaryButton type="button" :disabled="busy || !valid" @click="submit">
                    <Loader2 v-if="busy" class="mr-2 h-4 w-4 animate-spin" />
                    {{ $t('common.save') }}
                </PrimaryButton>
            </div>
        </div>
    </Modal>
</template>
