<script setup>
// Tombol Ekspor/Impor KML untuk header Peta ONU + modal impornya.
// Dipisah dari `Pages/Map/Index.vue` supaya halaman peta tak terus membengkak.
import KmlImportModal from '@/Components/Map/KmlImportModal.vue';
import { Download, Upload } from '@lucide/vue';
import { computed, ref } from 'vue';

const props = defineProps({
    olts: { type: Array, default: () => [] },
    // Impor = penulisan massal → hanya admin (prop `can_import_kml` dari OnuMapController).
    canImport: { type: Boolean, default: false },
    // Saringan OLT aktif di peta ('all' atau id) — ekspor mengikuti saringan ini.
    olt: { type: [String, Number], default: 'all' },
});

const emit = defineEmits(['applied']);

const modalOpen = ref(false);
// Foto dokumentasi ODP/OTB/ODC/catatan ikut dibundel? Bawaannya TIDAK: satu foto ±200 KB
// dan arsipnya bisa puluhan MB. Pilihan diingat selama halaman terbuka.
const withPhotos = ref(false);
// Format berkas ekspor. KMZ (bawaan) = satu arsip berisi `doc.kml` + ikon pin, jadi Google
// Earth tak perlu mengambil gambar dari server. KML = teks polos dengan URL ikon absolut —
// untuk yang memang butuh teks (My Maps, GIS, diolah skrip). Impor menerima keduanya.
const format = ref('kmz');

const exportUrl = computed(() => {
    const params = { format: format.value };
    if (props.olt !== 'all') params.olt = props.olt;
    if (withPhotos.value) params.media = 1;

    return route('map.export.kml', params);
});
</script>

<template>
    <div class="flex flex-wrap items-center gap-2">
        <label
            class="inline-flex min-h-11 items-center gap-2 rounded-xl border border-white/10 bg-white/5 pl-3 pr-2 text-xs font-medium text-slate-300"
            :title="$t('map.export_format_hint')"
        >
            <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $t('map.export_format') }}</span>
            <select v-model="format" class="kv-input min-h-9 py-1 pl-2 pr-6 text-xs font-semibold text-slate-100">
                <option value="kmz">KMZ</option>
                <option value="kml">KML</option>
            </select>
        </label>

        <a
            :href="exportUrl"
            class="inline-flex min-h-11 flex-1 items-center justify-center gap-2 rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-200 transition hover:bg-white/10 sm:flex-none"
            :title="$t('map.export_kml_title')"
        >
            <Download class="h-4 w-4" />
            {{ $t('map.export_kml') }}
        </a>

        <label
            class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-xl border border-white/10 bg-white/5 px-3 text-xs font-medium text-slate-300 transition hover:bg-white/10"
            :title="$t('map.export_media_hint')"
        >
            <input
                v-model="withPhotos"
                type="checkbox"
                class="rounded border-white/20 bg-slate-900 text-cyan-500 focus:ring-cyan-500"
            />
            {{ $t('map.export_media') }}
        </label>

        <button
            v-if="canImport"
            type="button"
            class="inline-flex min-h-11 flex-1 items-center justify-center gap-2 rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-200 transition hover:bg-white/10 sm:flex-none"
            :title="$t('map.import_kml_title')"
            @click="modalOpen = true"
        >
            <Upload class="h-4 w-4" />
            {{ $t('map.import_kml') }}
        </button>

        <KmlImportModal
            :show="modalOpen"
            :olts="olts"
            @close="modalOpen = false"
            @applied="emit('applied', $event)"
        />
    </div>
</template>
