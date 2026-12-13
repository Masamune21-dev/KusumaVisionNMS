<script setup>
// Impor KML ke Peta ONU — dua langkah: PRATINJAU (tidak menulis apa pun) lalu TERAPKAN.
// Berkas yang sama dikirim ulang saat menerapkan; server yang menentukan ulang
// pencocokan, jadi pratinjau tak bisa "dipalsukan" dari klien.
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { AlertTriangle, CheckCircle2, FileUp, Loader2, Upload } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    show: { type: Boolean, default: false },
    // OLT untuk perangkat baru yang tidak membawa kv_olt_id (KML buatan sendiri).
    olts: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'applied']);

const fileInput = ref(null);
const file = ref(null);
const busy = ref(false);
const error = ref('');
const report = ref(null);
const applied = ref(false);
const createPins = ref(true);
const createNodes = ref(true);
const createCables = ref(true);
const defaultOlt = ref('');

const visibleRows = computed(() => (report.value?.rows ?? []).slice(0, 200));
const hiddenRows = computed(() => Math.max(0, (report.value?.rows?.length ?? 0) - visibleRows.value.length));
const summary = computed(() => report.value?.summary ?? { total: 0, update: 0, create: 0, skip: 0 });

// Modal dibuka ulang → mulai dari keadaan bersih (berkas & hasil sebelumnya dibuang).
watch(
    () => props.show,
    (open) => {
        if (!open) return;
        file.value = null;
        report.value = null;
        applied.value = false;
        error.value = '';
        busy.value = false;




    },
);

const pick = () => fileInput.value?.click();

const onPicked = (event) => {
    const picked = event.target.files?.[0] ?? null;
    // Reset supaya memilih berkas yang sama dua kali tetap memicu `change`.
    event.target.value = '';
    if (!picked) return;

    file.value = picked;
    report.value = null;
    applied.value = false;
    error.value = '';




};

const buildForm = () => {
    const form = new FormData();
    form.append('file', file.value);
    form.append('create_pins', createPins.value ? '1' : '0');
    form.append('create_nodes', createNodes.value ? '1' : '0');
    form.append('create_cables', createCables.value ? '1' : '0');
    if (defaultOlt.value !== '') form.append('default_olt_id', String(defaultOlt.value));

    return form;
};

const send = async (dryRun) => {
    if (!file.value || busy.value) return;

    busy.value = true;
    error.value = '';

    const form = buildForm();

    try {
        const url = dryRun ? route('map.kml.preview') : route('map.kml.import');
        const { data } = await window.axios.post(url, form);

        report.value = data;
        applied.value = !dryRun;

        if (!dryRun) emit('applied', data);
    } catch (exception) {
        const payload = exception?.response?.data ?? {};
        error.value = payload.error
            ? t(`map.kml_error_${payload.error}`)
            : (payload.errors?.file?.[0] ?? payload.message ?? t('map.kml_error_generic'));
    } finally {
        busy.value = false;
    }
};

const actionLabel = (action) => t(`map.kml_action_${action}`);
const typeLabel = (type) => t(`map.kml_type_${type}`);
const reasonLabel = (reason) => (reason ? t(`map.kml_reason_${reason}`) : '');

const actionClass = (action) =>
    action === 'create'
        ? 'bg-emerald-500/10 text-emerald-300 ring-emerald-500/30'
        : action === 'update'
            ? 'bg-cyan-500/10 text-cyan-300 ring-cyan-500/30'
            : 'bg-slate-500/10 text-slate-400 ring-slate-500/30';
</script>

<template>
    <Modal :show="show" max-width="2xl" @close="emit('close')">
        <div class="p-6">
            <div class="mb-1 flex items-center gap-2">
                <FileUp class="h-5 w-5 text-cyan-400" />
                <h3 class="text-lg font-semibold text-white">{{ $t('map.kml_import_title') }}</h3>
            </div>
            <p class="mb-4 text-xs text-slate-400">{{ $t('map.kml_import_hint') }}</p>

            <input
                ref="fileInput"
                type="file"
                accept=".kml,.kmz,application/vnd.google-earth.kml+xml,application/vnd.google-earth.kmz"
                class="hidden"
                @change="onPicked"
            />

            <button
                type="button"
                class="flex w-full items-center gap-3 rounded-xl border border-dashed border-white/15 bg-white/5 px-4 py-4 text-left transition hover:border-cyan-500/40 hover:bg-white/10"
                @click="pick"
            >
                <span class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-xl bg-cyan-500/15 text-cyan-300">
                    <Upload class="h-5 w-5" />
                </span>
                <span class="min-w-0">
                    <span class="block truncate text-sm font-semibold text-slate-100">
                        {{ file ? file.name : $t('map.kml_pick_file') }}
                    </span>
                    <span class="block text-xs text-slate-400">{{ $t('map.kml_file_hint') }}</span>
                </span>
            </button>

            <!-- Pilihan penulisan -->
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <label class="flex items-start gap-2 rounded-xl border border-white/10 bg-white/5 px-3 py-2.5 text-xs text-slate-200">
                    <input v-model="createPins" type="checkbox" class="mt-0.5 rounded border-white/20 bg-slate-900 text-cyan-500 focus:ring-cyan-500" />
                    <span>{{ $t('map.kml_create_pins') }}</span>
                </label>
                <label class="flex items-start gap-2 rounded-xl border border-white/10 bg-white/5 px-3 py-2.5 text-xs text-slate-200">
                    <input v-model="createNodes" type="checkbox" class="mt-0.5 rounded border-white/20 bg-slate-900 text-cyan-500 focus:ring-cyan-500" />
                    <span>{{ $t('map.kml_create_nodes') }}</span>
                </label>
                <label class="flex items-start gap-2 rounded-xl border border-white/10 bg-white/5 px-3 py-2.5 text-xs text-slate-200 sm:col-span-2">
                    <input v-model="createCables" type="checkbox" class="mt-0.5 rounded border-white/20 bg-slate-900 text-cyan-500 focus:ring-cyan-500" />
                    <span>{{ $t('map.kml_create_cables') }}</span>
                </label>
            </div>

            <label v-if="createNodes || createCables" class="mt-3 block">
                <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.kml_default_olt') }}</span>
                <select v-model="defaultOlt" class="kv-input mt-1 w-full">
                    <option value="">{{ $t('map.kml_default_olt_none') }}</option>
                    <option v-for="olt in olts" :key="olt.id" :value="olt.id">{{ olt.name }}</option>
                </select>
                <span class="mt-1 block text-xs text-slate-500">{{ $t('map.kml_default_olt_hint') }}</span>
            </label>

            <div v-if="error" class="mt-4 flex items-start gap-2 rounded-lg border border-rose-500/30 bg-rose-500/10 px-3 py-2.5 text-sm text-rose-200">
                <AlertTriangle class="mt-0.5 h-4 w-4 flex-shrink-0" />
                <span>{{ error }}</span>
            </div>

            <!-- Ringkasan hasil pratinjau / penerapan -->
            <div v-if="report" class="mt-4">
                <div class="flex flex-wrap items-center gap-2 rounded-xl border border-white/10 bg-slate-900/60 px-3 py-2.5 text-sm text-slate-200">
                    <CheckCircle2 v-if="applied" class="h-4 w-4 text-emerald-400" />
                    <span>
                        {{ $t('map.kml_summary', { total: summary.total, update: summary.update, create: summary.create, skip: summary.skip }) }}
                    </span>
                    <span v-if="applied" class="ml-auto rounded-md bg-emerald-500/15 px-2 py-0.5 text-xs font-semibold text-emerald-300">
                        {{ $t('map.kml_applied_badge') }}
                    </span>
                </div>

                <div v-if="!report.rows.length" class="mt-3 rounded-lg border border-white/10 bg-white/5 px-3 py-3 text-sm text-slate-400">
                    {{ $t('map.kml_no_changes') }}
                </div>

                <div v-else class="mt-3 max-h-72 overflow-y-auto overscroll-contain rounded-xl border border-white/10">
                    <table class="min-w-full divide-y divide-white/5 text-left text-xs">
                        <thead class="sticky top-0 bg-slate-900/95 text-xs uppercase tracking-wide text-slate-500">
                            <tr>
                                <th class="px-3 py-2 font-semibold">{{ $t('map.kml_col_name') }}</th>
                                <th class="px-3 py-2 font-semibold">{{ $t('map.kml_col_type') }}</th>
                                <th class="px-3 py-2 font-semibold">{{ $t('map.kml_col_action') }}</th>
                                <th class="px-3 py-2 font-semibold">{{ $t('map.kml_col_detail') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-white/5">
                            <tr v-for="(row, index) in visibleRows" :key="index" class="align-top">
                                <td class="max-w-[14rem] truncate px-3 py-2 font-medium text-slate-100" :title="row.name">{{ row.name }}</td>
                                <td class="px-3 py-2 text-slate-400">{{ typeLabel(row.type) }}</td>
                                <td class="px-3 py-2">
                                    <span class="inline-flex rounded-md px-2 py-0.5 text-xs font-semibold ring-1" :class="actionClass(row.action)">
                                        {{ actionLabel(row.action) }}
                                    </span>
                                </td>
                                <td class="px-3 py-2 text-slate-400">
                                    <span v-if="row.action === 'skip'">{{ reasonLabel(row.reason) }}</span>
                                    <span v-else>{{ row.detail || '—' }}<span v-if="row.moved === false" class="text-slate-500"> · {{ $t('map.kml_reason_same_position') }}</span></span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p v-if="hiddenRows" class="mt-2 text-xs text-slate-500">{{ $t('map.kml_more', { count: hiddenRows }) }}</p>

            </div>

            <div class="mt-6 flex flex-wrap items-center justify-end gap-2">
                <SecondaryButton type="button" :disabled="busy" @click="emit('close')">
                    {{ applied ? $t('map.kml_done') : $t('common.cancel') }}
                </SecondaryButton>

                <PrimaryButton v-if="!applied" type="button" :disabled="!file || busy" @click="send(true)">
                    <Loader2 v-if="busy && !report" class="mr-2 h-4 w-4 animate-spin" />
                    {{ $t('map.kml_preview') }}
                </PrimaryButton>

                <PrimaryButton
                    v-if="!applied && report && (summary.update > 0 || summary.create > 0)"
                    type="button"
                    :disabled="busy"
                    @click="send(false)"
                >
                    <Loader2 v-if="busy" class="mr-2 h-4 w-4 animate-spin" />
                    {{ busy ? $t('map.kml_applying') : $t('map.kml_apply') }}
                </PrimaryButton>

            </div>
        </div>
    </Modal>
</template>
