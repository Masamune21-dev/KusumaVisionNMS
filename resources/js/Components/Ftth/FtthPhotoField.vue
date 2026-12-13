<script setup>
/**
 * Foto dokumentasi satu perangkat FTTH (OTB/ODC/ODP).
 *
 * Sama seperti foto ODP: berkas disimpan di disk privat dan hanya keluar lewat rute
 * ber-auth `ftth.photo`. Komponen ini generik karena OTB/ODC memakai rute yang sama.
 */
import ConfirmModal from '@/Components/ConfirmModal.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { router } from '@inertiajs/vue3';
import { Camera, ImageOff, Trash2, Upload } from '@lucide/vue';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    node: { type: Object, required: true },
    compact: { type: Boolean, default: false },
});

const { confirmState, confirm, handleConfirm, handleCancel } = useConfirm();

const fileInput = ref(null);
const busy = ref(false);
const progress = ref(0);
const error = ref('');
const lightbox = ref(false);

const pick = () => {
    error.value = '';
    fileInput.value?.click();
};

const onPicked = (event) => {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;

    busy.value = true;
    progress.value = 0;
    router.post(
        route('ftth.photo.store', props.node.id),
        { photo: file },
        {
            forceFormData: true,
            preserveScroll: true,
            preserveState: true,
            only: ['node', 'nodes', 'flash'],
            onProgress: (event) => (progress.value = event.percentage ?? 0),
            onError: (errors) => (error.value = errors.photo ?? t('ftthnode.photo_hint')),
            onFinish: () => {
                busy.value = false;
                progress.value = 0;
            },
        },
    );
};

const remove = async () => {
    const ok = await confirm({
        title: t('ftthnode.photo_delete_title'),
        message: t('ftthnode.photo_delete_msg'),
        confirmLabel: t('ftthnode.delete'),
        variant: 'danger',
    });
    if (!ok) return;

    busy.value = true;
    router.delete(route('ftth.photo.destroy', props.node.id), {
        preserveScroll: true,
        preserveState: true,
        only: ['node', 'nodes', 'flash'],
        onFinish: () => (busy.value = false),
    });
};

const title = computed(() => t('ftthnode.photo_title'));
</script>

<template>
    <div class="space-y-2">
        <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ title }}</span>
            <span v-if="busy && progress" class="text-xs tabular-nums text-cyan-300">{{ progress }}%</span>
        </div>

        <button
            v-if="node.photo_url"
            type="button"
            class="group relative block w-full overflow-hidden rounded-xl border border-white/10 bg-black/30"
            :title="$t('ftthnode.photo_replace')"
            @click="lightbox = true"
        >
            <img :src="node.photo_url" :alt="node.name" class="w-full object-cover transition group-hover:opacity-90" :class="compact ? 'h-28' : 'h-44'" loading="lazy" />
        </button>
        <div
            v-else
            class="flex flex-col items-center justify-center gap-1 rounded-xl border border-dashed border-white/15 bg-white/[0.03] text-slate-500"
            :class="compact ? 'h-20' : 'h-32'"
        >
            <ImageOff class="h-5 w-5" />
            <span class="text-xs">{{ $t('ftthnode.photo_empty') }}</span>
        </div>

        <p v-if="error" class="rounded-lg bg-rose-500/10 px-2 py-1 text-xs text-rose-300">{{ error }}</p>
        <p v-else class="text-xs leading-snug text-slate-500">{{ $t('ftthnode.photo_hint') }}</p>

        <div class="flex gap-2">
            <button type="button" class="kv-photo-btn flex-1" :disabled="busy" @click="pick">
                <component :is="node.photo_url ? Upload : Camera" class="h-3.5 w-3.5" />
                {{ node.photo_url ? $t('ftthnode.photo_replace') : $t('ftthnode.photo_upload') }}
            </button>
            <button
                v-if="node.photo_url"
                type="button"
                :title="$t('ftthnode.photo_delete')"
                :aria-label="$t('ftthnode.photo_delete')"
                class="kv-photo-btn kv-photo-btn--danger"
                :disabled="busy"
                @click="remove"
            >
                <Trash2 class="h-3.5 w-3.5" />
            </button>
        </div>

        <input ref="fileInput" type="file" accept="image/jpeg,image/png,image/webp" class="hidden" @change="onPicked" />

        <Teleport to="body">
            <div v-if="lightbox" class="fixed inset-0 z-[900] flex items-center justify-center bg-black/80 p-6" @click.self="lightbox = false">
                <img :src="node.photo_url" :alt="node.name" class="max-h-full max-w-full rounded-xl object-contain" />
            </div>
        </Teleport>

        <ConfirmModal :state="confirmState" @confirm="handleConfirm" @cancel="handleCancel" />
    </div>
</template>

<style scoped>
/* Salinan gaya tombol foto ODP — kelas ini milik OdpPhotoField (scoped), jadi komponen
   generik ini butuh definisinya sendiri. */
.kv-photo-btn {
    display: inline-flex;
    min-height: 2.25rem;
    align-items: center;
    justify-content: center;
    gap: 0.375rem;
    border-radius: 0.5rem;
    border: 1px solid rgb(var(--kv-white) / 0.1);
    background: rgb(var(--kv-white) / 0.04);
    padding: 0 0.625rem;
    font-size: 0.6875rem;
    font-weight: 600;
    color: rgb(var(--kv-slate-300));
    transition: color 0.15s ease, background-color 0.15s ease, border-color 0.15s ease;
}

.kv-photo-btn:hover:not(:disabled) {
    border-color: rgb(var(--kv-cyan-500) / 0.4);
    background: rgb(var(--kv-cyan-500) / 0.12);
    color: rgb(var(--kv-cyan-200));
}

.kv-photo-btn:disabled {
    cursor: not-allowed;
    opacity: 0.5;
}

.kv-photo-btn--danger {
    border-color: rgb(var(--kv-rose-500) / 0.3);
    background: rgb(var(--kv-rose-500) / 0.1);
    color: rgb(var(--kv-rose-300));
    padding: 0 0.5rem;
}

.kv-photo-btn--danger:hover:not(:disabled) {
    border-color: rgb(var(--kv-rose-500) / 0.5);
    background: rgb(var(--kv-rose-500) / 0.2);
}
</style>
