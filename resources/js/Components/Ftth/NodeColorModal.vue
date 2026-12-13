<script setup>
/**
 * Pemilih warna pin perangkat FTTH (OTB/ODC/ODP) — generik.
 *
 * Berbeda dari OdpColorModal (ODP): warna di sini murni penanda SATU perangkat, tanpa
 * saklar "terapkan ke se-PON-port" karena itu semantik khusus ODP di peta.
 * Palet dikirim server (App\Support\OdpColors) — jangan hardcode daftar warna di klien.
 */
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { textOn } from '@/lib/odpColors';
import { router } from '@inertiajs/vue3';
import { Check, Dices, RotateCcw } from '@lucide/vue';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    show: { type: Boolean, default: false },
    node: { type: Object, default: null },
    // Palet dikirim server (App\Support\OdpColors) — jangan hardcode daftar warna di klien.
    palette: { type: Array, default: () => [] },
    // Warna bila node belum punya warna tersimpan (sama dengan meta tipe di lib/ftth).
    defaultColor: { type: String, default: '#94a3b8' },
});

const emit = defineEmits(['close']);

const busy = ref(false);
const error = ref('');
const selected = ref(props.defaultColor);

watch(
    () => props.show,
    (open) => {
        if (!open) return;
        error.value = '';
        selected.value = props.node?.color || props.defaultColor;
    },
    { immediate: true },
);

const submit = (payload) => {
    busy.value = true;
    router.post(route('ftth.color', props.node.id), payload, {
        preserveScroll: true,
        preserveState: true,
        // `node` dipakai ulang halaman detail; `nodes` dipakai halaman daftar; `ftth_nodes`
        // dipakai halaman Peta. `flash` wajib ikut supaya toast tidak tersaring `only`.
        only: ['node', 'nodes', 'ftth_nodes', 'flash'],
        // Tutup hanya bila tersimpan; validasi gagal → modal tetap terbuka dengan pesan.
        onSuccess: () => emit('close'),
        onError: (errors) => (error.value = errors.color ?? Object.values(errors)[0] ?? ''),
        onFinish: () => {
            busy.value = false;
        },
    });
};

const save = () => submit({ color: selected.value });
const randomize = () => submit({ random: true });
const reset = () => submit({ color: null });

const previewBadge = computed(() => textOn(selected.value));
</script>

<template>
    <Modal :show="show" max-width="md" @close="emit('close')">
        <div class="p-6">
            <h3 class="text-lg font-semibold text-white">{{ $t('ftthnode.color_title') }}</h3>
            <p class="mt-1 truncate text-xs text-slate-400">{{ node?.name }}</p>

            <!-- Pratinjau pin -->
            <div class="mt-4 flex items-center gap-3 rounded-xl border border-white/10 bg-white/5 px-3 py-2.5">
                <span class="relative inline-flex h-8 w-8 items-center justify-center rounded-full ring-2 ring-white/70" :style="{ background: selected }">
                    <span
                        class="absolute -right-1 -top-1 rounded-full px-1 text-xs font-bold leading-4"
                        :style="{ background: selected, color: previewBadge, boxShadow: '0 0 0 1.5px rgba(255,255,255,0.7)' }"
                    >{{ node?.onu_total ?? 0 }}</span>
                </span>
                <span class="font-mono text-xs uppercase text-slate-300">{{ selected }}</span>
            </div>

            <!-- Palet -->
            <div class="mt-4 grid grid-cols-8 gap-2">
                <button
                    v-for="hex in palette"
                    :key="hex"
                    type="button"
                    class="relative flex h-8 w-full items-center justify-center rounded-lg ring-1 ring-white/15 transition hover:scale-105"
                    :class="hex.toLowerCase() === selected.toLowerCase() ? 'ring-2 ring-white' : ''"
                    :style="{ background: hex }"
                    :title="hex"
                    :aria-label="hex"
                    @click="selected = hex"
                >
                    <Check v-if="hex.toLowerCase() === selected.toLowerCase()" class="h-4 w-4" :style="{ color: textOn(hex) }" />
                </button>
            </div>

            <!-- Warna bebas -->
            <label class="mt-3 flex items-center gap-2 text-xs text-slate-300">
                <input v-model="selected" type="color" class="h-8 w-12 cursor-pointer rounded-lg border border-white/15 bg-transparent p-0.5" />
                {{ $t('map.odp_color_custom') }}
            </label>

            <p class="mt-4 rounded-xl border border-dashed border-white/10 px-3 py-2.5 text-xs text-slate-400">
                {{ $t('ftthnode.color_hint') }}
            </p>
            <p v-if="error" class="mt-3 text-xs text-rose-400" role="alert">{{ error }}</p>

            <div class="mt-6 flex flex-wrap items-center justify-between gap-2">
                <div class="flex gap-2">
                    <SecondaryButton :disabled="busy" @click="randomize">
                        <Dices class="mr-1.5 h-4 w-4" /> {{ $t('map.odp_color_random') }}
                    </SecondaryButton>
                    <SecondaryButton :disabled="busy" @click="reset">
                        <RotateCcw class="mr-1.5 h-4 w-4" /> {{ $t('map.odp_color_reset') }}
                    </SecondaryButton>
                </div>
                <div class="flex gap-2">
                    <SecondaryButton :disabled="busy" @click="emit('close')">{{ $t('common.cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="busy" @click="save">{{ $t('common.save') }}</PrimaryButton>
                </div>
            </div>
        </div>
    </Modal>
</template>
