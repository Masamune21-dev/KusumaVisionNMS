<script setup>
/**
 * Kartu detail perangkat FTTH di peta (OTB/ODC). Menempel di atas pin, pola sama
 * dengan kartu ODP: ringkas + tombol buka halaman detail.
 */
import { FTTH_TYPE_META, ftthColor } from '@/lib/ftth';
import { Link, router } from '@inertiajs/vue3';
import { ArrowUpRight, Lock, LockOpen, Network, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    node: { type: Object, required: true },
});

const emit = defineEmits(['close']);

const color = computed(() => ftthColor(props.node));
const typeLabel = computed(() => props.node.type_label || FTTH_TYPE_META[props.node.type]?.label || '—');
const source = computed(() => {
    if (props.node.slot != null && props.node.port != null) return `PON ${props.node.slot}/${props.node.port}`;

    return props.node.upstream_label || t('ftthnode.no_source');
});
// Kunci/buka posisi pin — sama seperti pin ONU & ODP: buka dulu, baru bisa digeser.
const busy = ref(false);
const toggleLock = () => {
    busy.value = true;
    router.put(
        route('ftth.update', props.node.id),
        { locked: props.node.locked === false },
        {
            preserveScroll: true,
            preserveState: true,
            only: ['ftth_nodes', 'flash'],
            onFinish: () => (busy.value = false),
        },
    );
};

const capacity = computed(() => {
    if (props.node.port_count == null) return null;

    return `${props.node.used_ports_count ?? 0}/${props.node.port_count}`;
});
</script>

<template>
    <div class="flex flex-col gap-2.5 rounded-2xl border border-white/10 bg-canvas-3/95 p-3.5 shadow-xl shadow-black/50 backdrop-blur-xl">
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0 flex-1">
                <div class="flex items-center gap-1.5">
                    <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold" :style="{ backgroundColor: `${color}22`, color }">
                        <Network class="h-3 w-3" />
                        {{ typeLabel }}
                    </span>
                    <span v-if="node.code" class="truncate text-xs text-slate-400">{{ node.code }}</span>
                </div>
                <h3 class="mt-1 truncate text-sm font-semibold text-white" :title="node.name">{{ node.name }}</h3>
                <p class="mt-0.5 truncate text-xs text-slate-400">
                    {{ node.olt_name || '—' }} · {{ source }}
                </p>
            </div>
            <button
                type="button"
                class="-mr-1 -mt-1 rounded-lg p-1 text-slate-400 transition hover:bg-white/10 hover:text-white"
                :title="$t('common.close')"
                :aria-label="$t('common.close')"
                @click="emit('close')"
            >
                <X class="h-4 w-4" />
            </button>
        </div>

        <dl class="grid grid-cols-2 gap-2 text-xs">
            <div class="rounded-lg bg-white/[0.03] px-2 py-1.5">
                <dt class="text-slate-500">{{ $t('ftthnode.col_ports') }}</dt>
                <dd class="font-semibold tabular-nums text-slate-200">{{ capacity ?? '—' }}</dd>
            </div>
            <div class="rounded-lg bg-white/[0.03] px-2 py-1.5">
                <dt class="text-slate-500">{{ $t('ftthnode.col_children') }}</dt>
                <dd class="font-semibold tabular-nums text-slate-200">{{ node.children_count ?? 0 }}</dd>
            </div>
            <div class="col-span-2 rounded-lg bg-white/[0.03] px-2 py-1.5">
                <dt class="text-slate-500">{{ $t('ftthnode.col_parent') }}</dt>
                <dd class="truncate font-semibold text-slate-200">
                    <template v-if="node.parent">
                        {{ node.parent.type_label }} · {{ node.parent.name }}
                        <span v-if="node.parent.port_no" class="text-slate-400"> · P{{ node.parent.port_no }}</span>
                    </template>
                    <span v-else class="text-slate-500">{{ $t('ftthnode.no_parent') }}</span>
                </dd>
            </div>
        </dl>

        <p v-if="node.locked === false" class="rounded-lg bg-cyan-500/10 px-2.5 py-1.5 text-xs text-cyan-200">
            {{ $t('map.unlocked_hint') }}
        </p>

        <div class="grid grid-cols-2 gap-2">
            <button
                type="button"
                class="inline-flex min-h-9 items-center justify-center gap-1.5 rounded-lg px-2.5 text-xs font-semibold ring-1 transition disabled:opacity-50"
                :class="node.locked === false ? 'bg-cyan-500/20 text-cyan-100 ring-cyan-500/40' : 'bg-white/5 text-slate-200 ring-white/10 hover:bg-white/10'"
                :disabled="busy"
                @click="toggleLock"
            >
                <component :is="node.locked === false ? LockOpen : Lock" class="h-3.5 w-3.5" />
                {{ node.locked === false ? $t('map.lock') : $t('map.unlock') }}
            </button>
            <Link
                :href="route('ftth.show', node.id)"
                class="inline-flex min-h-9 items-center justify-center gap-1.5 rounded-lg bg-cyan-500/15 px-2.5 text-xs font-semibold text-cyan-200 ring-1 ring-cyan-500/30 transition hover:bg-cyan-500/25"
            >
                {{ $t('ftthnode.view_detail') }}
                <ArrowUpRight class="h-3.5 w-3.5" />
            </Link>
        </div>
    </div>
</template>
