<script setup>
// Kartu detail kabel FTTH di peta: atribut, panjang, isi core, dan aksi ubah/hapus.
// Isi core diambil dari rute detail (dipanggil saat kartu dibuka, bukan saat render peta).
import CableCoreGrid from '@/Components/Map/CableCoreGrid.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { router } from '@inertiajs/vue3';
import { Cable, Loader2, Pencil, Trash2, X } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    cable: { type: Object, required: true },
    // Boleh menandai core? (peran lapangan & bukan demo)
    canEdit: { type: Boolean, default: false },
});

const emit = defineEmits(['close', 'edit']);

const { confirmState, confirm, handleConfirm, handleCancel } = useConfirm();
const busy = ref(false);
const cores = ref([]);
const loadingCores = ref(true);

const lengthLabel = computed(() => (props.cable.length_m == null
    ? '—'
    : `${Math.round(props.cable.length_m).toLocaleString('id-ID')} m`));

const savingCore = ref(null);
// Galat penandaan core ditampilkan inline (bukan dialog browser — aturan UI NMS).
const coreError = ref('');

const statusClass = computed(() => ({
    active: 'bg-emerald-500/10 text-emerald-300 ring-emerald-500/30',
    planned: 'bg-sky-500/10 text-sky-300 ring-sky-500/30',
    broken: 'bg-rose-500/10 text-rose-300 ring-rose-500/30',
    retired: 'bg-slate-500/10 text-slate-400 ring-slate-500/30',
}[props.cable.status] ?? 'bg-slate-500/10 text-slate-400 ring-slate-500/30'));

// Klik chip core = ubah penanda manual (kosong → terpakai → booking → kosong).
const toggleCore = async ({ core, status }) => {
    if (savingCore.value !== null) return;

    savingCore.value = core;
    coreError.value = '';
    try {
        const { data } = await window.axios.post(route('map.cables.cores.mark', props.cable.id), { core, status });
        cores.value = data.cores ?? cores.value;
    } catch (exception) {
        // 409 = core tersambung lewat topologi; pesannya sudah jelas dari server.
        coreError.value = exception?.response?.data?.message ?? t('map.cable_core_failed');
    } finally {
        savingCore.value = null;
    }
};

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('map.cables.show', props.cable.id));
        cores.value = data.cores ?? [];
    } catch {
        cores.value = [];
    } finally {
        loadingCores.value = false;
    }
});

const remove = async () => {
    const ok = await confirm({
        title: t('map.cable_delete_title'),
        message: t('map.cable_delete_msg', { code: props.cable.code }),
        confirmLabel: t('common.delete'),
        variant: 'danger',
    });
    if (!ok) return;

    busy.value = true;
    router.delete(route('map.cables.destroy', props.cable.id), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => emit('close'),
        onFinish: () => {
            busy.value = false;
        },
    });
};
</script>

<template>
    <div class="rounded-2xl border border-white/10 bg-canvas-3/95 p-3 text-slate-200 shadow-xl">
        <div class="flex items-start gap-2">
            <span class="mt-0.5 flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg bg-cyan-500/15 text-cyan-300">
                <Cable class="h-4 w-4" />
            </span>
            <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-semibold text-white" :title="cable.code">{{ cable.code }}</p>
                <p v-if="cable.name" class="truncate text-xs text-slate-400">{{ cable.name }}</p>
            </div>
            <IconButton :title="$t('common.close')" variant="default" @click="emit('close')">
                <X class="h-4 w-4" />
            </IconButton>
        </div>

        <div class="mt-2 flex flex-wrap items-center gap-1.5 text-xs">
            <span class="rounded-md bg-white/5 px-2 py-0.5 font-semibold text-slate-300">{{ cable.kind_label || cable.kind }}</span>
            <span class="rounded-md px-2 py-0.5 font-semibold ring-1" :class="statusClass">
                {{ $t(`map.cable_status_${cable.status}`) }}
            </span>
            <span v-if="cable.core_count" class="rounded-md bg-white/5 px-2 py-0.5 tabular-nums text-slate-300">
                {{ $t('map.cable_cores_count', { count: cable.core_count }) }}
            </span>
            <span v-if="cable.fiber_type" class="rounded-md bg-white/5 px-2 py-0.5 text-slate-300">{{ cable.fiber_type }}</span>
        </div>

        <dl class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
            <dt class="text-slate-500">{{ $t('map.cable_length') }}</dt>
            <dd class="text-right font-semibold tabular-nums text-slate-100">{{ lengthLabel }}</dd>
            <dt class="text-slate-500">{{ $t('map.cable_slack') }}</dt>
            <dd class="text-right tabular-nums text-slate-300">{{ cable.slack_percent ?? 0 }}%</dd>
            <dt class="text-slate-500">{{ $t('map.cable_olt') }}</dt>
            <dd class="truncate text-right text-slate-300">{{ cable.olt_name || '—' }}</dd>
            <dt class="text-slate-500">{{ $t('map.cable_points') }}</dt>
            <dd class="text-right tabular-nums text-slate-300">{{ (cable.geometry ?? []).length }}</dd>
        </dl>

        <p v-if="cable.notes" class="mt-2 rounded-lg bg-white/5 px-2 py-1.5 text-xs text-slate-300">{{ cable.notes }}</p>

        <div class="mt-2 border-t border-white/10 pt-2">
            <p v-if="loadingCores" class="flex items-center gap-1.5 text-xs text-slate-400">
                <Loader2 class="h-3 w-3 animate-spin" /> {{ $t('common.loading') }}
            </p>
            <p v-else-if="!cores.length" class="text-xs text-slate-400">{{ $t('map.cable_cores_empty') }}</p>
            <template v-else>
                <CableCoreGrid
                    :cores="cores"
                    :editable="canEdit"
                    :saving="savingCore"
                    @toggle="toggleCore"
                />
                <p v-if="coreError" class="mt-1.5 text-xs text-rose-300">{{ coreError }}</p>
            </template>
        </div>

        <div class="mt-3 flex flex-wrap items-center justify-end gap-2">
            <button
                type="button"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-white/10 bg-white/5 px-3 text-xs font-semibold text-slate-200 transition hover:bg-white/10"
                @click="emit('edit', cable)"
            >
                <Pencil class="h-3.5 w-3.5" /> {{ $t('common.edit') }}
            </button>
            <button
                type="button"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-rose-500/30 bg-rose-500/10 px-3 text-xs font-semibold text-rose-200 transition hover:bg-rose-500/20 disabled:opacity-50"
                :disabled="busy"
                @click="remove"
            >
                <Trash2 class="h-3.5 w-3.5" /> {{ $t('common.delete') }}
            </button>
        </div>

        <ConfirmModal
            :state="confirmState"
            @confirm="handleConfirm"
            @cancel="handleCancel"
        />
    </div>
</template>
