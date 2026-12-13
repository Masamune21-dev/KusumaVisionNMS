<script setup>
/**
 * Telusur jalur satu core dari ujung ke ujung.
 *
 * Menampilkan rantai: hulu (menuju PON OLT) → core yang dipilih → hilir (menuju ODP/ONU).
 * Setiap lompatan menyebut closure yang dilewati (nama + jenis titik + redaman), jadi teknisi
 * bisa tahu di titik mana harus membuka closure saat ada gangguan.
 */
import Modal from '@/Components/Modal.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { ArrowDown, ArrowUp, Cable, Loader2, MapPin, Network, Server, Waypoints } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    show: { type: Boolean, default: false },
    cable: { type: Object, default: null },
    cores: { type: Array, default: () => [] },
    // Core awal (bila dibuka dari kisi core).
    initialCore: { type: Number, default: null },
});

const emit = defineEmits(['close']);

const core = ref(null);
const busy = ref(false);
const error = ref('');
const result = ref(null);

const coreOptions = computed(() => props.cores.map((item) => item.core));

const run = async () => {
    if (!props.cable || !core.value) return;

    busy.value = true;
    error.value = '';
    result.value = null;

    try {
        const { data } = await window.axios.get(route('map.cables.trace', props.cable.id), {
            params: { core: core.value },
        });
        result.value = data;
    } catch (exception) {
        error.value = exception?.response?.data?.message ?? t('map.trace_failed');
    } finally {
        busy.value = false;
    }
};

watch(
    () => [props.show, props.cable?.id, props.initialCore],
    ([open]) => {
        if (!open) return;
        result.value = null;
        error.value = '';
        busy.value = false;
        core.value = props.initialCore ?? coreOptions.value[0] ?? null;
        if (core.value) run();
    },
    { immediate: true },
);

watch(core, (value) => {
    if (props.show && value) run();
});

const hopIcon = (hop) => (hop.kind === 'olt' ? Server : hop.kind === 'cable' ? Cable : hop.kind === 'node' ? Waypoints : Network);

const hopClass = (hop) => {
    if (hop.kind === 'olt') return 'bg-sky-500/15 text-sky-300';
    if (hop.kind === 'cable') return 'bg-cyan-500/15 text-cyan-300';
    if (hop.node_type === 'odp') return 'bg-amber-500/15 text-amber-300';

    return 'bg-violet-500/15 text-violet-300';
};
</script>

<template>
    <Modal :show="show" max-width="lg" @close="emit('close')">
        <div class="p-5 sm:p-6">
            <div class="flex items-start gap-2">
                <span class="mt-0.5 flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-cyan-500/15 text-cyan-300">
                    <Network class="h-5 w-5" />
                </span>
                <div class="min-w-0 flex-1">
                    <h3 class="text-base font-semibold text-white">{{ $t('map.trace_title') }}</h3>
                    <p class="truncate text-xs text-slate-400">
                        {{ cable?.code }}<template v-if="cable?.name"> · {{ cable.name }}</template>
                    </p>
                </div>
                <select v-model="core" class="kv-input w-28" :aria-label="$t('map.trace_core')">
                    <option v-for="item in coreOptions" :key="item" :value="item">#{{ item }}</option>
                </select>
            </div>

            <p v-if="busy" class="mt-4 flex items-center gap-2 text-sm text-slate-400">
                <Loader2 class="h-4 w-4 animate-spin" /> {{ $t('map.trace_running') }}
            </p>
            <p v-else-if="error" class="mt-4 text-sm text-rose-300">{{ error }}</p>

            <div v-else-if="result" class="mt-4 space-y-4">
                <!-- Hulu: menuju PON OLT -->
                <div>
                    <p class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <ArrowUp class="h-3.5 w-3.5" /> {{ $t('map.trace_upstream') }}
                    </p>
                    <ol v-if="result.upstream?.length" class="mt-1 space-y-1.5">
                        <li
                            v-for="(hop, index) in [...result.upstream].reverse()"
                            :key="'up-'+index"
                            class="flex items-start gap-2 rounded-lg border border-white/10 bg-white/5 px-2.5 py-2"
                        >
                            <span class="mt-0.5 flex h-6 w-6 flex-shrink-0 items-center justify-center rounded" :class="hopClass(hop)">
                                <component :is="hopIcon(hop)" class="h-3.5 w-3.5" />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="flex flex-wrap items-center gap-1.5">
                                    <span
                                        v-if="hop.color"
                                        class="inline-flex h-5 w-5 items-center justify-center rounded text-xs font-bold text-slate-950"
                                        :style="{ backgroundColor: hop.color }"
                                    >{{ hop.core }}</span>
                                    <span class="text-sm font-semibold text-slate-100">{{ hop.label }}</span>
                                    <span v-if="hop.port && hop.kind === 'node'" class="text-xs text-slate-400">port {{ hop.port }}</span>
                                </span>
                                <span v-if="hop.sub" class="mt-0.5 block truncate text-xs text-slate-500">{{ hop.sub }}</span>
                                <span v-if="hop.via" class="mt-0.5 block text-xs text-slate-400">
                                    {{ $t('map.trace_via') }} {{ hop.via.closure_name || $t('map.splice_unnamed') }}
                                    <template v-if="hop.via.loss_db !== null"> · {{ hop.via.loss_db }} dB</template>
                                </span>
                            </span>
                        </li>
                    </ol>
                    <p v-else class="mt-1 text-xs text-slate-500">{{ $t('map.trace_upstream_empty') }}</p>
                </div>

                <!-- Core yang ditelusuri -->
                <div class="rounded-xl border border-cyan-500/30 bg-cyan-500/10 px-3 py-2">
                    <div class="flex items-center gap-2">
                        <span
                            class="inline-flex h-7 w-7 items-center justify-center rounded text-sm font-bold text-slate-950"
                            :style="{ backgroundColor: result.core.color }"
                        >{{ result.core.core }}</span>
                        <span class="text-sm font-semibold text-cyan-100">{{ result.cable.code }} · core {{ result.core.core }}</span>
                    </div>
                </div>

                <!-- Hilir: menuju ODP/ONU -->
                <div>
                    <p class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <ArrowDown class="h-3.5 w-3.5" /> {{ $t('map.trace_downstream') }}
                    </p>
                    <ol v-if="result.downstream?.length" class="mt-1 space-y-1.5">
                        <li
                            v-for="(hop, index) in result.downstream"
                            :key="'down-'+index"
                            class="flex items-start gap-2 rounded-lg border border-white/10 bg-white/5 px-2.5 py-2"
                        >
                            <span class="mt-0.5 flex h-6 w-6 flex-shrink-0 items-center justify-center rounded" :class="hopClass(hop)">
                                <component :is="hopIcon(hop)" class="h-3.5 w-3.5" />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="flex flex-wrap items-center gap-1.5">
                                    <span
                                        v-if="hop.color"
                                        class="inline-flex h-5 w-5 items-center justify-center rounded text-xs font-bold text-slate-950"
                                        :style="{ backgroundColor: hop.color }"
                                    >{{ hop.core }}</span>
                                    <span class="text-sm font-semibold text-slate-100">{{ hop.label }}</span>
                                    <span v-if="hop.port && hop.kind === 'node'" class="text-xs text-slate-400">port {{ hop.port }}</span>
                                </span>
                                <span v-if="hop.sub" class="mt-0.5 block truncate text-xs text-slate-500">{{ hop.sub }}</span>
                                <span v-if="hop.via" class="mt-0.5 block text-xs text-slate-400">
                                    {{ $t('map.trace_via') }} {{ hop.via.closure_name || $t('map.splice_unnamed') }}
                                    <template v-if="hop.via.loss_db !== null"> · {{ hop.via.loss_db }} dB</template>
                                </span>
                            </span>
                        </li>
                    </ol>
                    <p v-else class="mt-1 text-xs text-slate-500">{{ $t('map.trace_downstream_empty') }}</p>
                </div>

                <!-- ONU di ODP ujung -->
                <div v-if="result.onus?.length">
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.trace_onus', { count: result.onus.length }) }}</p>
                    <ul class="mt-1 flex flex-wrap gap-1.5">
                        <li
                            v-for="onu in result.onus"
                            :key="`${onu.odp_id}-${onu.onu_id}`"
                            class="rounded-md bg-white/5 px-2 py-1 text-xs tabular-nums text-slate-300"
                        >
                            {{ onu.slot }}/{{ onu.port }}:{{ onu.onu_id }}
                        </li>
                    </ul>
                </div>

                <p v-if="result.branches > 0" class="text-xs text-amber-300">
                    {{ $t('map.trace_branches', { count: result.branches }) }}
                </p>
            </div>

            <div class="mt-5 flex flex-wrap items-center justify-end gap-2">
                <SecondaryButton type="button" @click="emit('close')">{{ $t('common.close') }}</SecondaryButton>
            </div>
        </div>
    </Modal>
</template>
