<script setup>
/**
 * Pemilih core pada sebuah kabel — kisi warna serat TIA-598.
 *
 * Dipakai saat menghubungkan dua kabel di peta: klik kabel → pilih core di sini → klik target.
 * Core yang sudah tersambung tetap bisa dipilih (splice kedua di ujung lain), tetapi core yang
 * sudah punya dua sambungan ditandai penuh dan tidak bisa dipilih lagi (server juga menolak).
 */
import Modal from '@/Components/Modal.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Loader2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    show: { type: Boolean, default: false },
    // { id, code, name } kabel yang core-nya dipilih.
    cable: { type: Object, default: null },
    // Core yang sudah dipilih di sisi lain — hanya dilarang bila kabelnya SAMA.
    // Dua kabel berbeda boleh memakai nomor core yang sama (biru↔biru) — itu justru
    // kasus paling umum di lapangan (core 1 feeder disambung ke core 1 distribution).
    excludeCore: { type: Number, default: null },
    excludeCableId: { type: [Number, null], default: null },
    // Judul konteks: 'A' (kabel pertama) atau 'B' (kabel tujuan).
    side: { type: String, default: 'a' },
});

const emit = defineEmits(['close', 'pick']);

const cores = ref([]);
const loading = ref(false);

watch(
    () => [props.show, props.cable?.id],
    async ([open, id]) => {
        if (!open || !id) return;

        loading.value = true;
        cores.value = [];
        try {
            const { data } = await window.axios.get(route('map.cables.show', id));
            cores.value = data.cores ?? [];
        } catch {
            cores.value = [];
        } finally {
            loading.value = false;
        }
    },
    { immediate: true },
);

// Core dengan dua sambungan (dua ujung fiber) sudah penuh.
const isFull = (core) => (core.splices ?? []).length >= 2;
const isSameAsOtherSide = (core) => props.excludeCableId != null
    && props.cable != null
    && Number(props.cable.id) === Number(props.excludeCableId)
    && Number(core.core) === Number(props.excludeCore);

const isDisabled = (core) => isFull(core) || isSameAsOtherSide(core);

const statusLabel = (core) => {
    if (isFull(core)) return t('map.cable_core_full');
    if (isSameAsOtherSide(core)) return t('map.cable_core_same_side');
    if (core.status === 'used') return t('map.cable_core_used');
    if (core.status === 'reserved') return t('map.cable_core_reserved');

    return t('map.cable_core_free');
};

const ringClass = (core) => {
    if (isDisabled(core)) return 'ring-1 ring-white/20 opacity-40 cursor-not-allowed';
    if ((core.splices ?? []).length) return 'ring-2 ring-cyan-400 hover:scale-105';
    if (core.status === 'used') return 'ring-2 ring-emerald-400 hover:scale-105';
    if (core.status === 'reserved') return 'ring-2 ring-amber-300 hover:scale-105';

    return 'ring-1 ring-white/20 hover:scale-105';
};

const pick = (core) => {
    if (isDisabled(core)) return;
    emit('pick', { core: core.core, color: core.color, color_key: core.color_key });
};

const title = computed(() => t('map.splice_pick_core_title', { code: props.cable?.code ?? '' }));
</script>

<template>
    <Modal :show="show" max-width="md" @close="emit('close')">
        <div class="p-5 sm:p-6">
            <h3 class="text-base font-semibold text-white">{{ title }}</h3>
            <p class="mt-1 text-xs text-slate-400">
                {{ side === 'a' ? $t('map.splice_pick_core_first') : $t('map.splice_pick_core_second') }}
            </p>

            <p v-if="loading" class="mt-4 flex items-center gap-2 text-sm text-slate-400">
                <Loader2 class="h-4 w-4 animate-spin" /> {{ $t('common.loading') }}
            </p>

            <div v-else-if="!cores.length" class="mt-4 text-sm text-slate-400">
                {{ $t('map.cable_cores_empty') }}
            </div>

            <div v-else class="mt-4 grid grid-cols-6 gap-1.5 sm:grid-cols-12">
                <button
                    v-for="core in cores"
                    :key="core.core"
                    type="button"
                    class="flex h-9 w-full items-center justify-center rounded text-xs font-bold tabular-nums text-slate-950 ring-1 transition"
                    :class="ringClass(core)"
                    :style="{ backgroundColor: core.color }"
                    :title="`${core.core} · ${$t('map.fiber_color_' + core.color_key)} · ${statusLabel(core)}`"
                    :aria-label="`${core.core} ${statusLabel(core)}`"
                    :disabled="isDisabled(core)"
                    @click="pick(core)"
                >
                    {{ core.core }}
                </button>
            </div>

            <p class="mt-3 text-xs text-slate-500">{{ $t('map.cable_cores_legend') }}</p>

            <div class="mt-5 flex justify-end">
                <SecondaryButton type="button" @click="emit('close')">{{ $t('common.cancel') }}</SecondaryButton>
            </div>
        </div>
    </Modal>
</template>
