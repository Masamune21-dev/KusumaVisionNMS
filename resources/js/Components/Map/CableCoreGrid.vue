<script setup>
/**
 * Kisi isi core kabel — dipakai kartu kabel di peta dan halaman Kabel.
 *
 * Warna tiap core mengikuti kode serat standar TIA-598 (dikirim server), jadi teknisi bisa
 * mencocokkan langsung dengan kabel fisik. Klik chip = ubah penanda manual:
 * kosong → terpakai → booking → kosong. Core yang sudah tersambung lewat topologi
 * (`source = link`) tidak bisa diubah dari sini — sambungan nyata dilepas dari sisi topologi,
 * bukan dari penanda; chip-nya diberi cincin cyan dan nama perangkat tujuan.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    cores: { type: Array, default: () => [] },
    // Boleh mengubah penanda? (rute tulis kabel = peran lapangan, bukan demo)
    editable: { type: Boolean, default: false },
    // Core yang sedang disimpan — chip-nya diberi animasi tunggu.
    saving: { type: Number, default: null },
    // Tampilkan nama tujuan/keterangan di bawah tiap chip (dipakai di halaman Kabel).
    showLabels: { type: Boolean, default: false },
});

const emit = defineEmits(['toggle']);

const usedCount = computed(() => props.cores.filter((core) => core.status !== 'free').length);

const chipClass = (core) => {
    if (core.source === 'link') return 'ring-2 ring-cyan-400';
    if (core.status === 'used') return 'ring-2 ring-emerald-400';
    if (core.status === 'reserved') return 'ring-2 ring-amber-300 opacity-90';

    return 'ring-white/20 opacity-70 hover:opacity-100';
};

const labelFor = (core) => {
    // Pelanggan yang ditautkan langsung menang atas keterangan bebas.
    if (core.onu) return core.onu.customer_name || core.onu.interface || core.label || t('map.cable_core_used');
    if (core.source === 'link') return core.to_node || t('map.cable_core_linked');
    if (core.status === 'used') return core.label || t('map.cable_core_used');
    if (core.status === 'reserved') return core.label || t('map.cable_core_reserved');

    return t('map.cable_core_free');
};

const titleFor = (core) => {
    const base = `${core.core} · ${t('map.fiber_color_'+core.color_key)}`;
    if (core.onu) {
        return `${base} · ${t('map.cable_core_customer', {
            name: core.onu.customer_name || core.onu.interface || 'ONU',
            serial: core.onu.serial_number || '—',
        })}`;
    }
    if (core.source === 'link') {
        return `${base} · ${t('map.cable_core_linked_to', { name: core.to_node || '—' })}`;
    }
    if (!props.editable) {
        return `${base} · ${labelFor(core)}`;
    }

    return `${base} · ${labelFor(core)} — ${t('map.cable_core_click_hint')}`;
};

const nextStatus = (core) => {
    if (core.status === 'used') return 'reserved';
    if (core.status === 'reserved') return 'free';

    return 'used';
};

const toggle = (core) => {
    if (!props.editable || core.source === 'link' || props.saving !== null) return;
    emit('toggle', { core: core.core, status: nextStatus(core) });
};
</script>

<template>
    <div>
        <div class="flex flex-wrap items-center gap-2">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.cable_cores_title') }}</p>
            <span class="text-xs text-slate-400">{{ $t('map.cable_cores_used', { used: usedCount, total: cores.length }) }}</span>
            <span v-if="editable" class="text-xs text-slate-500">· {{ $t('map.cable_core_click_hint') }}</span>
        </div>
        <p class="mt-1 text-xs text-slate-500">{{ $t('map.cable_cores_legend') }}</p>

        <div
            class="mt-2 grid gap-1.5"
            :class="showLabels ? 'grid-cols-6 sm:grid-cols-12' : 'grid-cols-8 sm:grid-cols-12'"
        >
            <div v-for="core in cores" :key="core.core" class="flex flex-col items-center gap-1">
                <button
                    type="button"
                    class="flex h-7 w-full items-center justify-center rounded text-xs font-bold leading-none tabular-nums text-slate-950 ring-1 transition"
                    :class="[chipClass(core), core.source === 'link' || !editable ? 'cursor-default' : 'cursor-pointer hover:scale-105']"
                    :style="{ backgroundColor: core.color }"
                    :title="titleFor(core)"
                    :aria-label="titleFor(core)"
                    :disabled="!editable || core.source === 'link' || saving !== null"
                    @click="toggle(core)"
                >
                    <span v-if="saving === core.core" class="h-3 w-3 animate-spin rounded-full border-2 border-slate-900/40 border-t-slate-900"></span>
                    <template v-else>{{ core.core }}</template>
                </button>
                <span
                    v-if="showLabels"
                    class="w-full truncate text-center text-xs text-slate-500"
                    :class="core.status !== 'free' ? 'text-slate-300' : ''"
                    :title="labelFor(core)"
                >
                    {{ labelFor(core) }}
                </span>
            </div>
        </div>
    </div>
</template>
