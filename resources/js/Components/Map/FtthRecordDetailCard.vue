<script setup>
import { ExternalLink, FileText, Image as ImageIcon, Lock, LockOpen, MapPin, Network, User, X } from '@lucide/vue';
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    record: { type: Object, required: true },
});

const emit = defineEmits(['close']);

// Kunci/buka posisi pin catatan di peta — pola sama dengan pin ONU/ODP.
const busy = ref(false);
const toggleLock = () => {
    busy.value = true;
    router.put(
        route('ftth-records.update', props.record.id),
        { locked: props.record.locked === false },
        {
            preserveScroll: true,
            preserveState: true,
            only: ['ftth_records', 'flash'],
            onFinish: () => (busy.value = false),
        },
    );
};

const googleHref = computed(() => `https://www.google.com/maps?q=${props.record.latitude},${props.record.longitude}`);
const ftthIndexHref = computed(() => `${route('ftth-records.index')}?q=${encodeURIComponent(props.record.title)}`);

const categoryColor = (cat) => {
    switch (cat) {
        case 'tarik_kabel':
            return 'border-cyan-500/30 bg-cyan-500/10 text-cyan-300';
        case 'sambungan':
            return 'border-indigo-500/30 bg-indigo-500/10 text-indigo-300';
        case 'tiang_odp':
            return 'border-amber-500/30 bg-amber-500/10 text-amber-300';
        case 'perbaikan':
            return 'border-rose-500/30 bg-rose-500/10 text-rose-300';
        default:
            return 'border-purple-500/30 bg-purple-500/10 text-purple-300';
    }
};
</script>

<template>
    <div class="flex flex-col gap-2.5 rounded-2xl border border-purple-500/30 bg-canvas-3/95 p-3.5 shadow-xl shadow-black/50 backdrop-blur-xl">
        <!-- Header -->
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0 flex-1">
                <div class="flex items-center gap-1.5">
                    <span
                        class="inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-semibold"
                        :class="categoryColor(record.category)"
                    >
                        {{ record.category_label || $t('map.type_ftth') }}
                    </span>
                    <span v-if="record.created_at_human" class="text-xs text-slate-400">
                        {{ record.created_at_human }}
                    </span>
                </div>
                <h3 class="mt-1 truncate text-sm font-semibold text-white" :title="record.title">
                    {{ record.title }}
                </h3>
            </div>
            <button
                type="button"
                class="-mr-1 -mt-1 rounded-lg p-1 text-slate-400 transition hover:bg-white/10 hover:text-white"
                :title="$t('common.close')"
                @click="emit('close')"
            >
                <X class="h-4 w-4" />
            </button>
        </div>

        <!-- Foto Dokumentasi jika ada -->
        <div v-if="record.photo_url" class="relative overflow-hidden rounded-lg border border-white/10 bg-slate-900/60">
            <a :href="record.photo_url" target="_blank" rel="noopener noreferrer" class="block group">
                <img
                    :src="record.photo_url"
                    :alt="record.title"
                    class="h-32 w-full object-cover transition duration-300 group-hover:scale-105"
                    loading="lazy"
                />
                <span class="absolute bottom-1 right-1 rounded bg-black/70 px-1.5 py-0.5 text-xs text-slate-200 backdrop-blur">
                    Ukuran Penuh
                </span>
            </a>
        </div>

        <!-- Keterangan -->
        <p v-if="record.description" class="text-xs leading-relaxed text-slate-300 line-clamp-3">
            {{ record.description }}
        </p>

        <!-- Metadata Teknis -->
        <div class="space-y-1 border-t border-white/10 pt-2 text-xs">
            <div v-if="record.address" class="flex items-start gap-1.5 text-slate-300">
                <MapPin class="mt-0.5 h-3.5 w-3.5 shrink-0 text-purple-400" />
                <span class="truncate">{{ record.address }}</span>
            </div>

            <div class="flex items-center gap-1.5 text-slate-400">
                <User class="h-3.5 w-3.5 shrink-0 text-slate-500" />
                <span>Teknisi: <strong class="text-slate-200">{{ record.author_name }}</strong></span>
            </div>

            <div v-if="record.olt_name || record.odp_name" class="flex flex-wrap items-center gap-1.5 pt-0.5 text-xs">
                <span v-if="record.olt_name" class="rounded border border-white/10 bg-white/5 px-2 py-0.5 text-slate-300">
                    OLT: {{ record.olt_name }}
                </span>
                <span v-if="record.odp_name" class="rounded border border-white/10 bg-white/5 px-2 py-0.5 text-slate-300">
                    ODP: {{ record.odp_name }}
                </span>
            </div>
        </div>

        <!-- Kunci posisi: pin hanya bisa digeser setelah dibuka -->
        <p v-if="record.locked === false" class="rounded-lg bg-cyan-500/10 px-2.5 py-1.5 text-xs text-cyan-200">
            {{ $t('map.unlocked_hint') }}
        </p>
        <button
            type="button"
            class="inline-flex min-h-9 w-full items-center justify-center gap-1.5 rounded-lg px-2.5 text-xs font-semibold ring-1 transition disabled:opacity-50"
            :class="record.locked === false ? 'bg-cyan-500/20 text-cyan-100 ring-cyan-500/40' : 'bg-white/5 text-slate-200 ring-white/10 hover:bg-white/10'"
            :disabled="busy"
            @click="toggleLock"
        >
            <component :is="record.locked === false ? LockOpen : Lock" class="h-3.5 w-3.5" />
            {{ record.locked === false ? $t('map.lock') : $t('map.unlock') }}
        </button>

        <!-- Tombol Aksi -->
        <div class="flex items-center justify-between border-t border-white/10 pt-2 text-xs">
            <a
                :href="googleHref"
                target="_blank"
                rel="noopener noreferrer"
                class="inline-flex items-center gap-1 text-purple-400 hover:text-purple-300 hover:underline"
            >
                <ExternalLink class="h-3.5 w-3.5" />
                Google Maps
            </a>

            <a
                :href="ftthIndexHref"
                class="inline-flex items-center gap-1 text-cyan-400 hover:text-cyan-300 hover:underline"
            >
                <FileText class="h-3.5 w-3.5" />
                Daftar Penjaluran
            </a>
        </div>
    </div>
</template>
