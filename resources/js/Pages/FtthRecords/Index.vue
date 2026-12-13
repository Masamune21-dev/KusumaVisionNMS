<script setup>
/**
 * Halaman Pencatatan Penjaluran FTTH (Lapangan).
 *
 * Memungkinkan semua teknisi mencatat jalur kabel, sambungan joint closure,
 * tiang/ODP, koordinat GPS (serlok), patokan alamat, serta foto dokumentasi lapangan.
 */
import ConfirmModal from '@/Components/ConfirmModal.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import FilterCard from '@/Components/Shell/FilterCard.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    Camera,
    ExternalLink,
    FileText,
    Image as ImageIcon,
    LocateFixed,
    MapPin,
    Network,
    Pencil,
    Plus,
    Search,
    Trash2,
    User,
    Waypoints,
    X,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    records: { type: Object, required: true },
    filters: { type: Object, default: () => ({ q: '', category: '', snmp_olt_id: '' }) },
    categories: { type: Object, default: () => ({}) },
    olts: { type: Array, default: () => [] },
    odps: { type: Array, default: () => [] },
    nodes: { type: Array, default: () => [] },
});

const page = usePage();
const flash = computed(() => page.props.flash ?? {});
const { confirmState, confirm, handleConfirm, handleCancel } = useConfirm();

// Filter state
const search = ref(props.filters.q || '');
const categoryFilter = ref(props.filters.category || '');
const oltFilter = ref(props.filters.snmp_olt_id ? String(props.filters.snmp_olt_id) : '');

const hasFilter = computed(
    () => search.value.trim() !== '' || categoryFilter.value !== '' || oltFilter.value !== '',
);

const applyFilter = () => {
    router.get(
        route('ftth-records.index'),
        {
            q: search.value.trim() || undefined,
            category: categoryFilter.value || undefined,
            snmp_olt_id: oltFilter.value || undefined,
        },
        { preserveState: true, replace: true },
    );
};

const clearFilters = () => {
    search.value = '';
    categoryFilter.value = '';
    oltFilter.value = '';
    applyFilter();
};

// Modal Form (Tambah / Edit)
const createModalOpen = ref(false);
const editingRecord = ref(null);
const photoPreview = ref(null);
const photoInput = ref(null);
const gettingLocation = ref(false);
const locationError = ref('');

const form = useForm({
    title: '',
    category: 'tarik_kabel',
    description: '',
    latitude: '',
    longitude: '',
    address: '',
    snmp_olt_id: '',
    ftth_node_id: '',
    photo: null,
});

const openCreate = () => {
    editingRecord.value = null;
    form.reset();
    form.clearErrors();
    photoPreview.value = null;
    locationError.value = '';
    createModalOpen.value = true;
};

const openEdit = (record) => {
    editingRecord.value = record;
    form.clearErrors();
    form.title = record.title || '';
    form.category = record.category || 'tarik_kabel';
    form.description = record.description || '';
    form.latitude = record.latitude !== null && record.latitude !== undefined ? record.latitude : '';
    form.longitude = record.longitude !== null && record.longitude !== undefined ? record.longitude : '';
    form.address = record.address || '';
    form.snmp_olt_id = record.snmp_olt_id ? String(record.snmp_olt_id) : '';
    form.ftth_node_id = record.ftth_node_id || record.odp_id ? String(record.ftth_node_id ?? record.odp_id) : '';
    form.photo = null;
    photoPreview.value = record.photo_url || null;
    locationError.value = '';
    detailModalOpen.value = false;
    createModalOpen.value = true;
};

const closeFormModal = () => {
    createModalOpen.value = false;
    editingRecord.value = null;
    form.reset();
    form.clearErrors();
    photoPreview.value = null;
    locationError.value = '';
};

// Filter perangkat FTTH berdasarkan OLT di modal (OTB/ODC/ODP).
const filteredNodesInForm = computed(() => {
    if (!form.snmp_olt_id) return props.nodes;
    return props.nodes.filter((node) => node.snmp_olt_id === Number(form.snmp_olt_id));
});

const onPhotoChange = (e) => {
    const file = e.target.files?.[0];
    if (!file) return;
    form.photo = file;
    photoPreview.value = URL.createObjectURL(file);
};

const removePhoto = () => {
    form.photo = null;
    if (photoPreview.value) {
        URL.revokeObjectURL(photoPreview.value);
        photoPreview.value = null;
    }
    if (photoInput.value) {
        photoInput.value.value = '';
    }
};

const getCurrentLocation = () => {
    if (!navigator.geolocation) {
        locationError.value = 'Peramban tidak mendukung geolokasi GPS.';
        return;
    }

    gettingLocation.value = true;
    locationError.value = '';

    navigator.geolocation.getCurrentPosition(
        (pos) => {
            gettingLocation.value = false;
            form.latitude = Number(pos.coords.latitude.toFixed(7));
            form.longitude = Number(pos.coords.longitude.toFixed(7));
        },
        (err) => {
            gettingLocation.value = false;
            locationError.value = `Gagal mengambil GPS: ${err.message}`;
        },
        { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 },
    );
};

const submitForm = () => {
    if (editingRecord.value) {
        form.post(route('ftth-records.update', editingRecord.value.id), {
            preserveScroll: true,
            onSuccess: () => {
                closeFormModal();
            },
        });
    } else {
        form.post(route('ftth-records.store'), {
            preserveScroll: true,
            onSuccess: () => {
                closeFormModal();
            },
        });
    }
};

// Modal Detail / Foto
const detailModalOpen = ref(false);
const selectedRecord = ref(null);

const openDetail = (record) => {
    selectedRecord.value = record;
    detailModalOpen.value = true;
};

const closeDetail = () => {
    detailModalOpen.value = false;
    selectedRecord.value = null;
};

// Hapus Catatan
const deleteRecord = async (record) => {
    const ok = await confirm({
        title: t('ftth.delete_title'),
        message: t('ftth.delete_confirm'),
        confirmLabel: t('common.delete'),
        variant: 'danger',
    });
    if (!ok) return;

    router.delete(route('ftth-records.destroy', record.id), {
        preserveScroll: true,
    });
};

// Kategori badge color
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
            return 'border-slate-500/30 bg-slate-500/10 text-slate-300';
    }
};

const mapsUrl = (lat, lng) => `https://www.google.com/maps?q=${lat},${lng}`;
</script>

<template>
    <Head :title="$t('ftth.title')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-lg font-semibold leading-tight text-white sm:text-xl">{{ $t('ftth.title') }}</h2>
                    <p class="mt-0.5 text-xs text-slate-400">{{ $t('ftth.subtitle') }}</p>
                </div>
                <PrimaryButton class="w-full sm:w-auto" @click="openCreate">
                    <Plus class="mr-2 h-4 w-4" />
                    {{ $t('ftth.add_record') }}
                </PrimaryButton>
            </div>
        </template>

        <div class="min-h-[60vh] pt-5 pb-16 sm:pt-8">
            <div class="w-full space-y-4 px-4 sm:px-6 lg:px-8">
                <!-- Flash feedback -->
                <div v-if="flash.success" class="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-200">
                    {{ flash.success }}
                </div>
                <div v-if="flash.error" class="rounded-lg border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-200">
                    {{ flash.error }}
                </div>

                <!-- Filter Card -->
                <FilterCard :title="$t('ftth.title')" :subtitle="$t('ftth.subtitle')" :icon="Search">
                    <template #actions>
                        <button v-if="hasFilter" type="button" class="kv-filter-reset" @click="clearFilters">
                            <X class="h-4 w-4" /> {{ $t('common.reset') }}
                        </button>
                    </template>
                    <div class="flex flex-wrap items-center gap-2">
                        <div class="relative w-full lg:flex-1 lg:min-w-[16rem]">
                            <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-500" />
                            <input
                                v-model="search"
                                type="text"
                                :placeholder="$t('ftth.search_placeholder')"
                                class="kv-filter-control !pl-9 !pr-9"
                                @keydown.enter="applyFilter"
                            />
                            <button
                                v-if="search"
                                type="button"
                                :title="$t('common.clear_search')"
                                class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-500 hover:text-slate-300"
                                @click="search = ''; applyFilter();"
                            >
                                <X class="h-4 w-4" />
                            </button>
                        </div>
                        <select v-model="categoryFilter" class="kv-filter-control w-full sm:w-auto" @change="applyFilter">
                            <option value="">{{ $t('ftth.all_categories') }}</option>
                            <option v-for="(label, key) in categories" :key="key" :value="key">
                                {{ label }}
                            </option>
                        </select>
                        <select v-model="oltFilter" class="kv-filter-control w-full sm:w-auto" @change="applyFilter">
                            <option value="">{{ $t('ftth.all_olts') }}</option>
                            <option v-for="olt in olts" :key="olt.id" :value="String(olt.id)">
                                {{ olt.name }}
                            </option>
                        </select>
                    </div>
                </FilterCard>

                <!-- Records List / Grid -->
                <div v-if="records.data.length === 0" class="rounded-xl border border-dashed border-cyan-500/20 bg-slate-900/40 p-12 text-center backdrop-blur-md">
                    <Network class="mx-auto h-12 w-12 text-cyan-400/50" />
                    <h3 class="mt-4 text-base font-semibold text-slate-200">{{ $t('ftth.empty_title') }}</h3>
                    <p class="mt-1 text-sm text-slate-400">{{ $t('ftth.empty_desc') }}</p>
                    <div class="mt-6">
                        <PrimaryButton @click="openCreate">
                            <Plus class="mr-2 h-4 w-4" />
                            {{ $t('ftth.add_record') }}
                        </PrimaryButton>
                    </div>
                </div>

                <div v-else class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                    <div
                        v-for="r in records.data"
                        :key="r.id"
                        class="kv-surface flex flex-col justify-between rounded-xl border border-white/10 bg-slate-900/60 p-5 shadow-lg backdrop-blur-md transition hover:border-cyan-400/40"
                    >
                        <div>
                            <!-- Header Baris Kartu -->
                            <div class="flex items-start justify-between gap-2">
                                <span
                                    :class="categoryColor(r.category)"
                                    class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-medium"
                                >
                                    {{ r.category_label }}
                                </span>
                                <span class="text-xs text-slate-400">{{ r.created_at_human }}</span>
                            </div>

                            <!-- Judul & Keterangan -->
                            <h3 class="mt-2.5 text-base font-semibold text-white line-clamp-2">
                                {{ r.title }}
                            </h3>

                            <p v-if="r.description" class="mt-2 text-xs leading-relaxed text-slate-300 line-clamp-3">
                                {{ r.description }}
                            </p>

                            <!-- Foto Cuplikan -->
                            <div v-if="r.photo_url" class="mt-3 cursor-pointer overflow-hidden rounded-lg border border-white/10 bg-canvas-3/60" @click="openDetail(r)">
                                <img
                                    :src="r.photo_url"
                                    :alt="r.title"
                                    class="h-40 w-full object-cover transition duration-300 hover:scale-105"
                                    loading="lazy"
                                />
                            </div>

                            <!-- Informasi Lokasi & Patokan -->
                            <div class="mt-3.5 space-y-1.5 border-t border-white/10 pt-3 text-xs text-slate-400">
                                <div v-if="r.address" class="flex items-start gap-1.5">
                                    <MapPin class="mt-0.5 h-3.5 w-3.5 shrink-0 text-cyan-400" />
                                    <span class="text-slate-300">{{ r.address }}</span>
                                </div>
                                <div v-if="r.latitude && r.longitude" class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex items-center gap-1.5 font-mono text-cyan-300">
                                        <LocateFixed class="h-3.5 w-3.5 shrink-0" />
                                        <span>{{ r.latitude }}, {{ r.longitude }}</span>
                                    </div>
                                    <div class="flex items-center gap-2.5">
                                        <Link
                                            :href="route('map.index', { focus_ftth_id: r.id })"
                                            class="inline-flex items-center gap-1 text-xs text-violet-400 hover:text-violet-300 hover:underline"
                                        >
                                            <MapPin class="h-3 w-3" />
                                            {{ $t('ftth.view_onu_map') }}
                                        </Link>
                                        <a
                                            :href="mapsUrl(r.latitude, r.longitude)"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="inline-flex items-center gap-1 text-xs text-cyan-400 hover:text-cyan-300 hover:underline"
                                        >
                                            {{ $t('ftth.open_map') }}
                                            <ExternalLink class="h-3 w-3" />
                                        </a>
                                    </div>
                                </div>
                                <div v-if="r.olt_name || r.odp_name" class="flex flex-wrap items-center gap-2 pt-1 text-xs">
                                    <span v-if="r.olt_name" class="rounded border border-white/10 bg-canvas-3/80 px-2 py-0.5 text-slate-300">
                                        OLT: {{ r.olt_name }}
                                    </span>
                                    <span v-if="r.ftth_node_name" class="rounded border border-white/10 bg-canvas-3/80 px-2 py-0.5 text-slate-300">
                                        {{ r.ftth_node_type_label || 'ODP' }}: {{ r.ftth_node_name }}
                                    </span>
                                </div>
                            </div>
                        </div>

                        <!-- Footer Kartu: Author & Aksi -->
                        <div class="mt-4 flex items-center justify-between border-t border-white/10 pt-3 text-xs">
                            <div class="flex items-center gap-1.5 text-slate-400">
                                <User class="h-3.5 w-3.5 text-slate-500" />
                                <span class="font-medium text-slate-300">{{ r.author_name }}</span>
                            </div>
                            <div class="flex items-center gap-2">
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 text-xs text-slate-400 hover:text-white"
                                    @click="openDetail(r)"
                                >
                                    <FileText class="h-3.5 w-3.5" />
                                    <span>Detail</span>
                                </button>
                                <button
                                    v-if="r.can_edit"
                                    type="button"
                                    class="inline-flex items-center gap-1 text-xs text-cyan-400 hover:text-cyan-300"
                                    :title="$t('ftth.edit_record')"
                                    :aria-label="$t('ftth.edit_record')"
                                    @click="openEdit(r)"
                                >
                                    <Pencil class="h-3.5 w-3.5" />
                                    <span>Edit</span>
                                </button>
                                <button
                                    v-if="r.can_delete"
                                    type="button"
                                    class="text-rose-400 hover:text-rose-300"
                                    :title="$t('common.delete')"
                                    :aria-label="$t('common.delete')"
                                    @click="deleteRecord(r)"
                                >
                                    <Trash2 class="h-3.5 w-3.5" />
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Pagination -->
                <div v-if="records.links && records.links.length > 3" class="flex items-center justify-between pt-4">
                    <span class="text-xs text-slate-400">
                        Total {{ records.total }} catatan (halaman {{ records.current_page }} dari {{ records.last_page }})
                    </span>
                    <div class="flex items-center gap-1">
                        <Link
                            v-for="(link, i) in records.links"
                            :key="i"
                            :href="link.url || '#'"
                            :class="[
                                'rounded px-3 py-1.5 text-xs font-medium transition',
                                link.active
                                    ? 'bg-cyan-500 text-slate-950 font-bold'
                                    : link.url
                                      ? 'bg-slate-800/80 text-slate-300 hover:bg-slate-700 hover:text-white'
                                      : 'cursor-not-allowed bg-slate-900/40 text-slate-600',
                            ]"
                            v-html="link.label"
                        />
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Tambah / Edit Catatan -->
        <Modal :show="createModalOpen" max-width="2xl" @close="closeFormModal">
            <div class="p-6">
                <div class="flex items-center justify-between border-b border-white/10 pb-3">
                    <div class="flex items-center gap-2">
                        <Network class="h-5 w-5 text-cyan-400" />
                        <h3 class="text-base font-semibold text-white">
                            {{ editingRecord ? $t('ftth.edit_title') : $t('ftth.add_record') }}
                        </h3>
                    </div>
                    <button
                        type="button"
                        :title="$t('common.close')"
                        :aria-label="$t('common.close')"
                        class="text-slate-400 hover:text-white"
                        @click="closeFormModal"
                    >
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <form class="mt-4 space-y-4" @submit.prevent="submitForm">
                    <!-- Judul -->
                    <div>
                        <InputLabel for="title" :value="$t('ftth.form_title')" />
                        <TextInput
                            id="title"
                            v-model="form.title"
                            type="text"
                            class="mt-1 block w-full"
                            :placeholder="$t('ftth.form_title_placeholder')"
                            required
                        />
                        <InputError class="mt-1" :message="form.errors.title" />
                    </div>

                    <!-- Kategori -->
                    <div>
                        <InputLabel for="category" :value="$t('ftth.form_category')" />
                        <select
                            id="category"
                            v-model="form.category"
                            class="mt-1 block w-full rounded-md border-slate-700 bg-slate-900 text-sm text-slate-200 shadow-sm focus:border-cyan-500 focus:ring-cyan-500"
                        >
                            <option v-for="(label, key) in categories" :key="key" :value="key">
                                {{ label }}
                            </option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.category" />
                    </div>

                    <!-- Keterangan -->
                    <div>
                        <InputLabel for="description" :value="$t('ftth.form_description')" />
                        <textarea
                            id="description"
                            v-model="form.description"
                            rows="3"
                            class="mt-1 block w-full rounded-md border-slate-700 bg-slate-900 text-sm text-slate-200 shadow-sm focus:border-cyan-500 focus:ring-cyan-500"
                            :placeholder="$t('ftth.form_description_placeholder')"
                        ></textarea>
                        <InputError class="mt-1" :message="form.errors.description" />
                    </div>

                    <!-- Lokasi GPS & Patokan -->
                    <div class="rounded-lg border border-white/10 bg-canvas-3/60 p-4 space-y-3">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-semibold uppercase tracking-wider text-cyan-400">
                                {{ $t('ftth.form_location') }}
                            </span>
                            <button
                                type="button"
                                :disabled="gettingLocation"
                                class="inline-flex items-center gap-1.5 rounded bg-cyan-500/10 px-2.5 py-1 text-xs font-medium text-cyan-300 hover:bg-cyan-500/20 disabled:opacity-50"
                                @click="getCurrentLocation"
                            >
                                <LocateFixed class="h-3.5 w-3.5" :class="{ 'animate-spin': gettingLocation }" />
                                <span>{{ gettingLocation ? 'Mencari GPS...' : 'Ambil Lokasi Saat Ini' }}</span>
                            </button>
                        </div>

                        <div v-if="locationError" class="text-xs text-rose-400">
                            {{ locationError }}
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <InputLabel for="latitude" :value="$t('ftth.form_latitude')" />
                                <TextInput
                                    id="latitude"
                                    v-model="form.latitude"
                                    type="number"
                                    step="any"
                                    class="mt-1 block w-full"
                                    placeholder="-7.1234567"
                                />
                                <InputError class="mt-1" :message="form.errors.latitude" />
                            </div>
                            <div>
                                <InputLabel for="longitude" :value="$t('ftth.form_longitude')" />
                                <TextInput
                                    id="longitude"
                                    v-model="form.longitude"
                                    type="number"
                                    step="any"
                                    class="mt-1 block w-full"
                                    placeholder="110.1234567"
                                />
                                <InputError class="mt-1" :message="form.errors.longitude" />
                            </div>
                        </div>

                        <div>
                            <InputLabel for="address" :value="$t('ftth.form_address')" />
                            <TextInput
                                id="address"
                                v-model="form.address"
                                type="text"
                                class="mt-1 block w-full"
                                :placeholder="$t('ftth.form_address_placeholder')"
                            />
                            <InputError class="mt-1" :message="form.errors.address" />
                        </div>
                    </div>

                    <!-- Relasi OLT & ODP -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <InputLabel for="snmp_olt_id" :value="$t('ftth.form_olt')" />
                            <select
                                id="snmp_olt_id"
                                v-model="form.snmp_olt_id"
                                class="mt-1 block w-full rounded-md border-slate-700 bg-slate-900 text-sm text-slate-200 shadow-sm focus:border-cyan-500 focus:ring-cyan-500"
                            >
                                <option value="">{{ $t('ftth.select_olt') }}</option>
                                <option v-for="olt in olts" :key="olt.id" :value="olt.id">
                                    {{ olt.name }}
                                </option>
                            </select>
                            <InputError class="mt-1" :message="form.errors.snmp_olt_id" />
                        </div>
                        <div>
                            <InputLabel for="ftth_node_id" :value="$t('ftth.form_node')" />
                            <select
                                id="ftth_node_id"
                                v-model="form.ftth_node_id"
                                class="mt-1 block w-full rounded-md border-slate-700 bg-slate-900 text-sm text-slate-200 shadow-sm focus:border-cyan-500 focus:ring-cyan-500"
                            >
                                <option value="">{{ $t('ftth.select_node') }}</option>
                                <option v-for="node in filteredNodesInForm" :key="node.id" :value="node.id">
                                    {{ node.type_label }} · {{ node.name }}
                                </option>
                            </select>
                            <InputError class="mt-1" :message="form.errors.ftth_node_id" />
                        </div>
                    </div>

                    <!-- Foto Dokumentasi -->
                    <div>
                        <InputLabel :value="$t('ftth.form_photo')" />
                        <div class="mt-1 flex items-center gap-3">
                            <input
                                ref="photoInput"
                                type="file"
                                accept="image/jpeg,image/png,image/webp"
                                class="hidden"
                                @change="onPhotoChange"
                            />
                            <button
                                type="button"
                                class="inline-flex items-center gap-2 rounded-lg border border-dashed border-cyan-500/30 bg-slate-900 px-4 py-2.5 text-xs font-medium text-slate-300 hover:border-cyan-400 hover:text-white"
                                @click="photoInput?.click()"
                            >
                                <Camera class="h-4 w-4 text-cyan-400" />
                                <span>Pilih / Ambil Foto</span>
                            </button>
                            <span v-if="form.photo" class="text-xs text-slate-400 truncate max-w-xs">
                                {{ form.photo.name }}
                            </span>
                        </div>
                        <InputError class="mt-1" :message="form.errors.photo" />

                        <!-- Preview Foto -->
                        <div v-if="photoPreview" class="relative mt-3 inline-block">
                            <img
                                :src="photoPreview"
                                alt="Preview"
                                class="h-32 w-48 rounded-lg object-cover border border-cyan-500/30"
                            />
                            <button
                                type="button"
                                title="Hapus foto"
                                aria-label="Hapus foto"
                                class="absolute -top-2 -right-2 rounded-full bg-rose-600 p-1 text-white shadow hover:bg-rose-500"
                                @click="removePhoto"
                            >
                                <X class="h-3.5 w-3.5" />
                            </button>
                        </div>
                    </div>

                    <!-- Tombol Aksi -->
                    <div class="mt-6 flex items-center justify-end gap-3 border-t border-white/10 pt-4">
                        <SecondaryButton type="button" @click="closeFormModal">
                            {{ $t('common.cancel') }}
                        </SecondaryButton>
                        <PrimaryButton :disabled="form.processing">
                            {{ form.processing ? (editingRecord ? $t('ftth.updating') : $t('ftth.saving')) : (editingRecord ? $t('ftth.update') : $t('ftth.save')) }}
                        </PrimaryButton>
                    </div>
                </form>
            </div>
        </Modal>

        <!-- Modal Detail & Foto -->
        <Modal :show="detailModalOpen" max-width="3xl" @close="closeDetail">
            <div v-if="selectedRecord" class="p-6">
                <div class="flex items-center justify-between border-b border-white/10 pb-3">
                    <div>
                        <span
                            :class="categoryColor(selectedRecord.category)"
                            class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-medium"
                        >
                            {{ selectedRecord.category_label }}
                        </span>
                        <h3 class="mt-1 text-lg font-bold text-white">{{ selectedRecord.title }}</h3>
                    </div>
                    <button
                        type="button"
                        :title="$t('common.close')"
                        :aria-label="$t('common.close')"
                        class="text-slate-400 hover:text-white"
                        @click="closeDetail"
                    >
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <div class="mt-4 space-y-4">
                    <!-- Foto Besar -->
                    <div v-if="selectedRecord.photo_url" class="overflow-hidden rounded-xl border border-white/10 bg-canvas-3/60">
                        <img
                            :src="selectedRecord.photo_url"
                            :alt="selectedRecord.title"
                            class="max-h-[60vh] w-full object-contain"
                        />
                    </div>

                    <!-- Keterangan -->
                    <div v-if="selectedRecord.description" class="rounded-lg bg-canvas-3/40 p-4 border border-white/10 text-sm leading-relaxed text-slate-100 whitespace-pre-line">
                        {{ selectedRecord.description }}
                    </div>

                    <!-- Meta Data Rincian -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 rounded-lg bg-canvas-3/60 p-4 border border-white/10 text-xs">
                        <div>
                            <span class="text-slate-500">Teknisi:</span>
                            <p class="font-medium text-slate-100">{{ selectedRecord.author_name }}</p>
                        </div>
                        <div>
                            <span class="text-slate-500">Waktu Catatan:</span>
                            <p class="font-medium text-slate-100">{{ selectedRecord.created_at_formatted }} ({{ selectedRecord.created_at_human }})</p>
                        </div>
                        <div v-if="selectedRecord.address">
                            <span class="text-slate-500">Patokan / Alamat:</span>
                            <p class="font-medium text-slate-100">{{ selectedRecord.address }}</p>
                        </div>
                        <div v-if="selectedRecord.latitude && selectedRecord.longitude">
                            <span class="text-slate-500">Koordinat GPS:</span>
                            <div class="flex flex-wrap items-center gap-3 mt-0.5">
                                <span class="font-mono text-cyan-400 font-semibold">{{ selectedRecord.latitude }}, {{ selectedRecord.longitude }}</span>
                                <Link
                                    :href="route('map.index', { focus_ftth_id: selectedRecord.id })"
                                    class="inline-flex items-center gap-1 text-violet-400 hover:text-violet-300 hover:underline"
                                >
                                    <MapPin class="h-3 w-3" />
                                    <span>{{ $t('ftth.view_onu_map') }}</span>
                                </Link>
                                <a
                                    :href="mapsUrl(selectedRecord.latitude, selectedRecord.longitude)"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-1 text-cyan-400 hover:underline"
                                >
                                    <span>Buka Maps</span>
                                    <ExternalLink class="h-3 w-3" />
                                </a>
                            </div>
                        </div>
                        <div v-if="selectedRecord.olt_name">
                            <span class="text-slate-500">Terkait OLT:</span>
                            <p class="font-medium text-slate-100">{{ selectedRecord.olt_name }}</p>
                        </div>
                        <div v-if="selectedRecord.ftth_node_name">
                            <span class="text-slate-500">Terkait ODP:</span>
                            <p class="font-medium text-slate-100">{{ selectedRecord.ftth_node_type_label || 'ODP' }} · {{ selectedRecord.ftth_node_name }}</p>
                        </div>
                    </div>
                </div>

                <div class="mt-6 flex items-center justify-between border-t border-white/10 pt-3">
                    <div>
                        <PrimaryButton
                            v-if="selectedRecord.can_edit"
                            size="sm"
                            @click="openEdit(selectedRecord)"
                        >
                            <Pencil class="mr-1.5 h-3.5 w-3.5" />
                            {{ $t('ftth.edit_record') }}
                        </PrimaryButton>
                    </div>
                    <SecondaryButton @click="closeDetail">
                        {{ $t('common.close') }}
                    </SecondaryButton>
                </div>
            </div>
        </Modal>

        <!-- Confirm Modal Hapus -->
        <ConfirmModal
            :show="confirmState.show"
            :title="confirmState.title"
            :message="confirmState.message"
            :confirm-label="confirmState.confirmLabel"
            :variant="confirmState.variant"
            @confirm="handleConfirm"
            @cancel="handleCancel"
        />
    </AuthenticatedLayout>
</template>
