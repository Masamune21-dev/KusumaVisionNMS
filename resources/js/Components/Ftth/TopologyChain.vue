<script setup>
/**
 * Skema jalur perangkat: OLT → OTB → ODC → ODP.
 *
 * Hanya menampilkan rantai yang sudah tercatat (induk boleh dilewati), dengan nomor port
 * pada tiap sambungan. Klik kartu = buka detail perangkat.
 */
import { FTTH_TYPE_META, ftthColor } from '@/lib/ftth';
import { Link } from '@inertiajs/vue3';
import { ArrowRight, MapPin } from '@lucide/vue';
import { computed } from 'vue';

const props = defineProps({
    trace: { type: Array, default: () => [] },
    olts: { type: Array, default: () => [] },
    node: { type: Object, default: null },
});

const steps = computed(() => {
    const rows = props.trace.map((step) => ({
        key: `node-${step.id}`,
        id: step.id,
        href: route('ftth.show', step.id),
        name: step.name,
        type: step.type,
        type_label: step.type_label,
        color: ftthColor(step),
        // Port di perangkat induk tempat langkah ini digantung (fallback: port masuk).
        port_no: step.parent_port_no ?? step.port_no,
        kind: step.kind,
    }));

    // Ujung hulu: OLT acuan + PON port (dari kolom node, bukan tautan) bila ada.
    const first = props.trace[0];
    const olt = props.olts.find((row) => row.id === Number(first?.snmp_olt_id ?? props.node?.snmp_olt_id));
    if (olt && props.node?.slot != null && props.node?.port != null) {
        rows.unshift({
            key: `olt-${olt.id}`,
            id: null,
            href: route(`${olt.route_prefix || 'smartolt'}.detail`, olt.id),
            name: olt.name,
            type: 'olt',
            type_label: 'OLT',
            color: '#22d3ee',
            port_no: `${props.node.slot}/${props.node.port}`,
            kind: 'olt_pon',
        });
    }

    return rows;
});
</script>

<template>
    <div>
        <ol class="flex items-stretch gap-2 overflow-x-auto pb-2">
            <li v-for="(step, index) in steps" :key="step.key" class="flex items-center gap-2">
                <component
                    :is="step.href ? Link : 'div'"
                    :href="step.href"
                    class="min-w-[10rem] rounded-xl border border-white/10 bg-white/[0.03] p-3 transition"
                    :class="step.href ? 'hover:border-cyan-500/40 hover:bg-white/[0.06]' : ''"
                >
                    <div class="flex items-center gap-2">
                        <span class="h-2.5 w-2.5 rounded-full" :style="{ backgroundColor: step.color }"></span>
                        <span class="text-xs font-semibold uppercase tracking-wide text-slate-400">{{ step.type_label }}</span>
                    </div>
                    <p class="mt-1 truncate text-sm font-semibold text-slate-100" :title="step.name">{{ step.name }}</p>
                    <p class="mt-0.5 flex items-center gap-1 text-xs text-slate-500">
                        <MapPin class="h-3 w-3" />
                        {{ step.port_no ? `Port ${step.port_no}` : $t('ftthnode.no_source') }}
                        <span v-if="step.kind && index > 0" class="text-slate-600">· {{ $t(`ftthnode.link_kind_${step.kind}`) }}</span>
                    </p>
                </component>
                <ArrowRight v-if="index < steps.length - 1" class="h-4 w-4 flex-shrink-0 text-slate-600" />
            </li>
        </ol>
        <p v-if="!steps.length" class="text-xs text-slate-500">{{ $t('ftthnode.no_parent') }}</p>
    </div>
</template>
