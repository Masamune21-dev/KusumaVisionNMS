<script setup>
/**
 * Kartu detail titik temu fiber di peta (dibuka dengan mengklik penanda closure).
 *
 * Isinya sengaja ringkas — yang dicari teknisi saat gangguan: closure mana, di titik apa
 * (gantung/handhole/rak), core apa bertemu core apa, redaman, foto dokumentasi, dan catatan
 * FTTH yang tertaut. Tombol ubah/hapus mengikuti izin peran lapangan.
 */
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { router } from '@inertiajs/vue3';
import { Camera, ImagePlus, Loader2, MapPin, Network, Pencil, Trash2, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    splice: { type: Object, required: true },
    canEdit: { type: Boolean, default: false },
    fiberPalette: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'edit']);

const { confirmState, confirm, handleConfirm, handleCancel } = useConfirm();
const busy = ref(false);
const photoBusy = ref(false);
const photoError = ref('');
const photoUrl = ref(props.splice.photo_url ?? null);
const fileInput = ref(null);

const colorOf = (coreNo) => {
    if (coreNo == null) return null;
    const entry = props.fiberPalette[(Number(coreNo) - 1) % 12];

    return entry?.hex ?? '#94a3b8';
};

const kindClass = computed(() => ({
    splice: 'bg-cyan-500/10 text-cyan-300 ring-cyan-500/30',
    connector: 'bg-violet-500/10 text-violet-300 ring-violet-500/30',
    splitter: 'bg-amber-500/10 text-amber-300 ring-amber-500/30',
    patch: 'bg-slate-500/10 text-slate-300 ring-slate-500/30',
}[props.splice.kind] ?? 'bg-slate-500/10 text-slate-300 ring-slate-500/30'));

const pickPhoto = () => fileInput.value?.click();

const onPhotoPicked = async (event) => {
    const picked = event.target.files?.[0] ?? null;
    event.target.value = '';
    if (!picked) return;

    photoBusy.value = true;
    photoError.value = '';
    const form = new FormData();
    form.append('photo', picked);

    try {
        const { data } = await window.axios.post(route('map.splices.photo.store', props.splice.id), form);
        photoUrl.value = data.photo_url;
    } catch (exception) {
        photoError.value = exception?.response?.data?.message ?? t('map.splice_photo_failed');
    } finally {
        photoBusy.value = false;
    }
};

const removePhoto = async () => {
    photoBusy.value = true;
    photoError.value = '';
    try {
        await window.axios.delete(route('map.splices.photo.destroy', props.splice.id));
        photoUrl.value = null;
    } catch (exception) {
        photoError.value = exception?.response?.data?.message ?? t('map.splice_photo_failed');
    } finally {
        photoBusy.value = false;
    }
};

const remove = async () => {
    const ok = await confirm({
        title: t('map.splice_delete_title'),
        message: t('map.splice_delete_msg'),
        confirmLabel: t('common.delete'),
        variant: 'danger',
    });
    if (!ok) return;

    busy.value = true;
    try {
        await window.axios.delete(route('map.splices.destroy', props.splice.id));
        emit('close');
        router.reload({ only: ['ftth_splices', 'ftth_cables', 'flash'], preserveScroll: true, preserveState: true });
    } finally {
        busy.value = false;
    }
};

const mapsHref = computed(() => (props.splice.latitude != null
    ? `https://www.google.com/maps?q=${props.splice.latitude},${props.splice.longitude}`
    : null));
</script>

<template>
    <div class="rounded-2xl border border-white/10 bg-canvas-3/95 p-3 text-slate-200 shadow-xl">
        <div class="flex items-start gap-2">
            <span class="mt-0.5 flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg bg-cyan-500/15 text-cyan-300">
                <Network class="h-4 w-4" />
            </span>
            <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-semibold text-white">{{ splice.closure_name || $t('map.splice_unnamed') }}</p>
                <p class="truncate text-xs text-slate-400">{{ splice.point_kind_label || splice.kind_label }}</p>
            </div>
            <IconButton :title="$t('common.close')" @click="emit('close')">
                <X class="h-4 w-4" />
            </IconButton>
        </div>

        <div class="mt-2 flex flex-wrap items-center gap-1.5 text-xs">
            <span class="rounded-md px-2 py-0.5 font-semibold ring-1" :class="kindClass">{{ splice.kind_label }}</span>
            <span v-if="splice.loss_db !== null" class="rounded-md bg-white/5 px-2 py-0.5 tabular-nums text-slate-300">
                {{ splice.loss_db }} dB
            </span>
        </div>

        <!-- Ujung A ↔ ujung B, dengan chip warna core -->
        <div class="mt-2 flex flex-wrap items-center gap-1.5 rounded-lg bg-white/5 px-2 py-1.5 text-xs">
            <span class="inline-flex items-center gap-1">
                <span
                    v-if="splice.a_core_no != null"
                    class="inline-flex h-5 w-5 items-center justify-center rounded text-xs font-bold text-slate-950"
                    :style="{ backgroundColor: colorOf(splice.a_core_no) }"
                >
                    {{ splice.a_core_no }}
                </span>
                <span class="font-semibold text-slate-100">{{ splice.a_label }}</span>
            </span>
            <span class="text-slate-500">↔</span>
            <span class="inline-flex items-center gap-1">
                <span
                    v-if="splice.b_core_no != null"
                    class="inline-flex h-5 w-5 items-center justify-center rounded text-xs font-bold text-slate-950"
                    :style="{ backgroundColor: colorOf(splice.b_core_no) }"
                >
                    {{ splice.b_core_no }}
                </span>
                <span class="font-semibold text-slate-100">{{ splice.b_label }}</span>
            </span>
        </div>

        <p v-if="splice.notes" class="mt-2 rounded-lg bg-white/5 px-2 py-1.5 text-xs text-slate-300">{{ splice.notes }}</p>

        <p v-if="splice.record_title" class="mt-2 text-xs text-slate-400">
            {{ $t('map.splice_linked_record') }}: <span class="text-slate-200">{{ splice.record_title }}</span>
        </p>

        <!-- Foto dokumentasi closure -->
        <div class="mt-2 border-t border-white/10 pt-2">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.splice_photo') }}</p>
                <div v-if="canEdit" class="flex items-center gap-1">
                    <input
                        ref="fileInput"
                        type="file"
                        accept="image/jpeg,image/png,image/webp"
                        class="hidden"
                        @change="onPhotoPicked"
                    />
                    <button
                        type="button"
                        class="inline-flex min-h-8 items-center gap-1 rounded-lg border border-white/10 bg-white/5 px-2 text-xs font-semibold text-slate-200 transition hover:bg-white/10 disabled:opacity-50"
                        :disabled="photoBusy"
                        @click="pickPhoto"
                    >
                        <Loader2 v-if="photoBusy" class="h-3 w-3 animate-spin" />
                        <ImagePlus v-else class="h-3 w-3" />
                        {{ photoUrl ? $t('map.splice_photo_replace') : $t('map.splice_photo_add') }}
                    </button>
                    <button
                        v-if="photoUrl"
                        type="button"
                        class="inline-flex min-h-8 items-center rounded-lg border border-rose-500/30 bg-rose-500/10 px-2 text-xs font-semibold text-rose-200 transition hover:bg-rose-500/20 disabled:opacity-50"
                        :disabled="photoBusy"
                        @click="removePhoto"
                    >
                        {{ $t('common.delete') }}
                    </button>
                </div>
            </div>

            <a v-if="photoUrl" :href="photoUrl" target="_blank" rel="noopener" class="mt-1.5 block">
                <img :src="photoUrl" :alt="$t('map.splice_photo')" class="max-h-40 w-full rounded-lg object-cover ring-1 ring-white/10" loading="lazy" />
            </a>
            <p v-else class="mt-1 flex items-center gap-1.5 text-xs text-slate-500">
                <Camera class="h-3.5 w-3.5" /> {{ $t('map.splice_photo_empty') }}
            </p>
            <p v-if="photoError" class="mt-1 text-xs text-rose-300">{{ photoError }}</p>
        </div>

        <div class="mt-3 flex flex-wrap items-center justify-end gap-2">
            <a
                v-if="mapsHref"
                :href="mapsHref"
                target="_blank"
                rel="noopener"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-white/10 bg-white/5 px-3 text-xs font-semibold text-slate-200 transition hover:bg-white/10"
            >
                <MapPin class="h-3.5 w-3.5" /> {{ $t('map.open_maps') }}
            </a>
            <button
                v-if="canEdit"
                type="button"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-white/10 bg-white/5 px-3 text-xs font-semibold text-slate-200 transition hover:bg-white/10"
                @click="emit('edit', splice)"
            >
                <Pencil class="h-3.5 w-3.5" /> {{ $t('common.edit') }}
            </button>
            <button
                v-if="canEdit"
                type="button"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-rose-500/30 bg-rose-500/10 px-3 text-xs font-semibold text-rose-200 transition hover:bg-rose-500/20 disabled:opacity-50"
                :disabled="busy"
                @click="remove"
            >
                <Trash2 class="h-3.5 w-3.5" /> {{ $t('common.delete') }}
            </button>
        </div>

        <ConfirmModal :state="confirmState" @confirm="handleConfirm" @cancel="handleCancel" />
    </div>
</template>
