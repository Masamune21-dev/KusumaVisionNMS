<script setup>
// Form kabel FTTH — dipakai untuk membuat kabel baru (setelah menggambar rute) dan
// mengubah atributnya. Rute (`geometry`) TIDAK diubah dari sini: rute datang dari peta
// (mode gambar) atau dari impor KML, jadi modal ini murni atribut + pratinjau panjang.
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Cable, Loader2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    show: { type: Boolean, default: false },
    // [{ lat, lng }, …] dari mode gambar di peta (minimal 2 titik).
    geometry: { type: Array, default: () => [] },
    // Diisi saat mengubah kabel yang sudah ada (payload `ftth_cables`).
    cable: { type: Object, default: null },
    olts: { type: Array, default: () => [] },
    // OLT yang sedang tersaring di peta — jadi nilai awal untuk kabel baru.
    defaultOlt: { type: [String, Number], default: 'all' },
    // Kode warna serat standar (TIA-598) dari server (App\Support\FiberColors).
    fiberPalette: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'saved']);

const KINDS = ['feeder', 'distribution', 'drop', 'patch', 'internal'];
const STATUSES = ['planned', 'active', 'broken', 'retired'];
const CORES = [2, 4, 6, 8, 12, 24, 48, 96];

// Warna garis kabel = 12 warna serat standar (TIA-598), ditambah warna tema untuk kabel
// yang memang bukan serat (patch/internal). Urutan & hex datang dari server supaya sama
// dengan pratinjau core di kartu kabel.
const THEME_COLORS = ['#f59e0b', '#a78bfa', '#94a3b8'];
const swatches = computed(() => {
    const palette = props.fiberPalette.length
        ? props.fiberPalette
        : [
              { key: 'blue', hex: '#2563eb' }, { key: 'orange', hex: '#f97316' },
              { key: 'green', hex: '#16a34a' }, { key: 'brown', hex: '#92400e' },
              { key: 'slate', hex: '#64748b' }, { key: 'white', hex: '#e2e8f0' },
              { key: 'red', hex: '#dc2626' }, { key: 'black', hex: '#111827' },
              { key: 'yellow', hex: '#facc15' }, { key: 'violet', hex: '#7c3aed' },
              { key: 'rose', hex: '#fb7185' }, { key: 'aqua', hex: '#22d3ee' },
          ];

    return palette.map((color) => ({
        hex: color.hex,
        label: t(`map.fiber_color_${color.key}`),
    }));
});
const themeSwatches = THEME_COLORS.map((hex) => ({ hex, label: hex }));

const form = ref({
    code: '',
    name: '',
    kind: 'distribution',
    core_count: 12,
    fiber_type: '',
    status: 'active',
    slack_percent: 5,
    color: '#22d3ee',
    snmp_olt_id: '',
    notes: '',
});
const busy = ref(false);
const errors = ref({});

// Panjang perkiraan (haversine + slack) supaya operator tahu hasilnya sebelum menyimpan.
// Server tetap menghitung ulang — ini hanya pratinjau.
const previewLength = computed(() => {
    const points = props.geometry;
    if (points.length < 2) return 0;

    let total = 0;
    for (let i = 1; i < points.length; i++) {
        const a = points[i - 1];
        const b = points[i];
        const dLat = ((b.lat - a.lat) * Math.PI) / 180;
        const dLng = ((b.lng - a.lng) * Math.PI) / 180;
        const h = Math.sin(dLat / 2) ** 2
            + Math.cos((a.lat * Math.PI) / 180) * Math.cos((b.lat * Math.PI) / 180) * Math.sin(dLng / 2) ** 2;
        total += 2 * 6371008.8 * Math.asin(Math.min(1, Math.sqrt(h)));
    }

    return total * (1 + (Number(form.value.slack_percent) || 0) / 100);
});

const lengthLabel = computed(() => `${Math.round(previewLength.value).toLocaleString('id-ID')} m`);

const reset = () => {
    const cable = props.cable;
    form.value = cable
        ? {
              code: cable.code ?? '',
              name: cable.name ?? '',
              kind: cable.kind ?? 'distribution',
              core_count: cable.core_count ?? 12,
              fiber_type: cable.fiber_type ?? '',
              status: cable.status ?? 'active',
              slack_percent: cable.slack_percent ?? 5,
              color: cable.color ?? '#22d3ee',
              snmp_olt_id: cable.snmp_olt_id ?? '',
              notes: cable.notes ?? '',
          }
        : {
              code: '',
              name: '',
              kind: 'distribution',
              core_count: 12,
              fiber_type: '',
              status: 'active',
              slack_percent: 5,
              color: '#22d3ee',
              snmp_olt_id: props.defaultOlt !== 'all' ? Number(props.defaultOlt) : '',
              notes: '',
          };
    errors.value = {};
    busy.value = false;
};

watch(() => props.show, (open) => {
    if (open) reset();
});

const submit = () => {
    if (busy.value) return;
    busy.value = true;
    errors.value = {};

    const payload = {
        ...form.value,
        snmp_olt_id: form.value.snmp_olt_id === '' ? null : Number(form.value.snmp_olt_id),
        core_count: form.value.core_count === '' ? null : Number(form.value.core_count),
        fiber_type: form.value.fiber_type || null,
    };

    const options = {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => emit('saved'),
        onError: (validationErrors) => {
            errors.value = validationErrors;
        },
        onFinish: () => {
            busy.value = false;
        },
    };

    if (props.cable) {
        router.put(route('map.cables.update', props.cable.id), payload, options);
    } else {
        router.post(route('map.cables.store'), { ...payload, geometry: props.geometry }, options);
    }
};
</script>

<template>
    <Modal :show="show" max-width="lg" @close="emit('close')">
        <div class="p-6">
            <div class="mb-1 flex items-center gap-2">
                <Cable class="h-5 w-5 text-cyan-400" />
                <h3 class="text-base font-semibold text-white">
                    {{ cable ? $t('map.cable_edit_title') : $t('map.cable_new_title') }}
                </h3>
            </div>
            <p class="mb-4 text-xs text-slate-400">
                {{ cable ? $t('map.cable_edit_hint') : $t('map.cable_new_hint', { count: geometry.length }) }}
            </p>

            <div class="grid gap-3 sm:grid-cols-2">
                <label class="block sm:col-span-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_code') }}</span>
                    <input v-model="form.code" type="text" maxlength="64" class="kv-input mt-1 w-full" placeholder="FEED-PTI-01" />
                    <span v-if="errors.code" class="mt-1 block text-xs text-rose-300">{{ errors.code }}</span>
                </label>

                <label class="block sm:col-span-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_name') }}</span>
                    <input v-model="form.name" type="text" maxlength="128" class="kv-input mt-1 w-full" />
                </label>

                <label class="block">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_kind') }}</span>
                    <select v-model="form.kind" class="kv-input mt-1 w-full">
                        <option v-for="kind in KINDS" :key="kind" :value="kind">{{ $t(`map.cable_kind_${kind}`) }}</option>
                    </select>
                </label>

                <label class="block">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_status') }}</span>
                    <select v-model="form.status" class="kv-input mt-1 w-full">
                        <option v-for="status in STATUSES" :key="status" :value="status">{{ $t(`map.cable_status_${status}`) }}</option>
                    </select>
                </label>

                <label class="block">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_cores') }}</span>
                    <select v-model="form.core_count" class="kv-input mt-1 w-full">
                        <option v-for="core in CORES" :key="core" :value="core">{{ core }}</option>
                    </select>
                </label>

                <label class="block">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_fiber') }}</span>
                    <select v-model="form.fiber_type" class="kv-input mt-1 w-full">
                        <option value="">{{ $t('map.cable_fiber_none') }}</option>
                        <option value="G.652D">G.652D</option>
                        <option value="G.657A1">G.657A1</option>
                        <option value="G.657A2">G.657A2</option>
                    </select>
                </label>

                <label class="block">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_slack') }}</span>
                    <input v-model.number="form.slack_percent" type="number" min="0" max="50" step="0.5" class="kv-input mt-1 w-full" />
                </label>

                <label class="block">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_olt') }}</span>
                    <select v-model="form.snmp_olt_id" class="kv-input mt-1 w-full">
                        <option value="">{{ $t('map.cable_olt_none') }}</option>
                        <option v-for="olt in olts" :key="olt.id" :value="olt.id">{{ olt.name }}</option>
                    </select>
                </label>

                <div class="sm:col-span-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_color') }}</span>
                    <div class="mt-1 flex flex-wrap items-center gap-2">
                        <button
                            v-for="color in swatches"
                            :key="color.hex"
                            type="button"
                            class="h-8 w-8 rounded-lg ring-1 ring-white/20 transition hover:scale-105"
                            :class="form.color === color.hex ? 'ring-2 ring-cyan-400' : ''"
                            :style="{ backgroundColor: color.hex }"
                            :aria-label="color.label"
                            :title="color.label"
                            @click="form.color = color.hex"
                        ></button>
                        <span class="mx-1 h-6 w-px bg-white/10"></span>
                        <button
                            v-for="color in themeSwatches"
                            :key="color.hex"
                            type="button"
                            class="h-8 w-8 rounded-lg ring-1 ring-white/20 transition hover:scale-105"
                            :class="form.color === color.hex ? 'ring-2 ring-cyan-400' : ''"
                            :style="{ backgroundColor: color.hex }"
                            :aria-label="color.label"
                            :title="color.label"
                            @click="form.color = color.hex"
                        ></button>
                        <span class="ml-auto rounded-lg bg-white/5 px-3 py-1.5 text-sm font-semibold tabular-nums text-slate-200">
                            {{ $t('map.cable_length_preview', { length: lengthLabel }) }}
                        </span>
                    </div>
                    <span class="mt-1 block text-xs text-slate-500">{{ $t('map.cable_color_hint') }}</span>
                </div>

                <label class="block sm:col-span-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_notes') }}</span>
                    <textarea v-model="form.notes" rows="2" maxlength="1000" class="kv-input mt-1 w-full"></textarea>
                </label>
            </div>

            <div class="mt-6 flex flex-wrap items-center justify-end gap-2">
                <SecondaryButton type="button" :disabled="busy" @click="emit('close')">{{ $t('common.cancel') }}</SecondaryButton>
                <PrimaryButton type="button" :disabled="busy || !form.code" @click="submit">
                    <Loader2 v-if="busy" class="mr-2 h-4 w-4 animate-spin" />
                    {{ $t('common.save') }}
                </PrimaryButton>
            </div>
        </div>
    </Modal>
</template>
