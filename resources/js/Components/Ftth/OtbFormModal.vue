<script setup>
/**
 * Form tambah/ubah OTB — tampilan OTB yang lama (identitas → lokasi), dipertahankan
 * atas permintaan pemilik saat modal ODC disamakan dengan modal ODP (17 Nov 2026).
 *
 * OTB berdiri sendiri: tanpa OLT acuan & tanpa induk perangkat — sumber fiber diatur
 * per port di halaman detail. Modal ODC/ODP ada di `NodeFormModal.vue`.
 */
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { useForm } from '@inertiajs/vue3';
import { Link2, Loader2, MapPin, Save } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    show: { type: Boolean, default: false },
    node: { type: Object, default: null },
    portPresets: { type: Array, default: () => [] },
    splitterRatios: { type: Array, default: () => [] },
    connectorTypes: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'saved']);

const editing = computed(() => Boolean(props.node?.id));
const typeLabel = computed(() => t('ftthnode.type_otb'));

const form = useForm({
    name: '',
    code: '',
    upstream_kind: 'none',
    port_count: 8,
    splitter_ratio: '',
    connector_type: '',
    status: 'active',
    latitude: '',
    longitude: '',
    address: '',
    installed_at: '',
    notes: '',
});

const linkUrl = ref('');
const linkBusy = ref(false);
const linkError = ref('');

const applyDefaults = () => {
    form.clearErrors();
    linkUrl.value = '';
    linkError.value = '';
    linkBusy.value = false;

    if (props.node) {
        form.name = props.node.name ?? '';
        form.code = props.node.code ?? '';
        form.upstream_kind = props.node.upstream_kind || 'none';
        form.port_count = props.node.port_count ?? '';
        form.splitter_ratio = props.node.splitter_ratio ?? '';
        form.connector_type = props.node.connector_type ?? '';
        form.status = props.node.status ?? 'active';
        form.latitude = props.node.latitude ?? '';
        form.longitude = props.node.longitude ?? '';
        form.address = props.node.address ?? '';
        form.installed_at = props.node.installed_at ?? '';
        form.notes = props.node.notes ?? '';

        return;
    }

    form.reset();
};

watch(
    () => props.show,
    (open) => {
        if (open) applyDefaults();
    },
);

/**
 * Ambil koordinat dari link Google Maps (termasuk link pendek maps.app.goo.gl —
 * di-expand di server). Mengembalikan true bila koordinat berhasil terisi.
 */
let inFlight = null;

const resolveLink = async () => {
    if (!linkUrl.value.trim()) return false;
    // Permintaan yang sedang jalan DITUNGGU (bukan ditolak) supaya klik Simpan tepat
    // setelah menempel link tidak gagal gara-gara resolusi belum selesai.
    if (inFlight) return inFlight;

    linkBusy.value = true;
    linkError.value = '';
    inFlight = (async () => {
        try {
            const { data } = await window.axios.post(route('map.resolve-link'), { url: linkUrl.value.trim() });
            if (!data.ok) {
                linkError.value = data.error ?? t('ftthnode.coords_not_found');

                return false;
            }
            form.latitude = data.latitude;
            form.longitude = data.longitude;

            return true;
        } catch (e) {
            linkError.value = e?.response?.data?.error ?? t('ftthnode.gmaps_failed');

            return false;
        } finally {
            linkBusy.value = false;
            inFlight = null;
        }
    })();

    return inFlight;
};

// Tempel / tinggalkan kolom link → langsung ambil koordinat (tanpa klik tombol).
const onLinkPaste = () => setTimeout(() => { resolveLink(); }, 50);
const onLinkBlur = () => {
    if (linkUrl.value.trim() && form.latitude === '' && form.longitude === '') resolveLink();
};

const submit = async () => {
    // Link sudah ditempel tapi koordinat belum terisi: ambil otomatis dulu supaya
    // koordinat tidak ikut hilang saat disimpan.
    if (linkUrl.value.trim() && (form.latitude === '' || form.longitude === '')) {
        const ok = await resolveLink();
        if (!ok && form.latitude === '' && form.longitude === '') {
            form.clearErrors();
            linkError.value = linkError.value || t('ftthnode.coords_not_found');
            return;
        }
    }

    const options = {
        preserveScroll: true,
        onSuccess: () => {
            emit('saved');
            emit('close');
        },
    };

    if (editing.value) {
        form.put(route('ftth.update', props.node.id), options);
    } else {
        form.post(route('otb.store'), options);
    }
};
</script>

<template>
    <Modal :show="show" max-width="3xl" @close="emit('close')">
        <form class="max-h-[85vh] overflow-y-auto p-6" @submit.prevent="submit">
            <div class="mb-5 flex items-start justify-between gap-3 border-b border-white/10 pb-3">
                <div>
                    <h2 class="text-lg font-semibold text-white">
                        {{ editing ? $t('ftthnode.form_title_edit', { type: typeLabel }) : $t('ftthnode.form_title_create', { type: typeLabel }) }}
                    </h2>
                    <p class="mt-0.5 text-xs text-slate-500">{{ $t('ftthnode.parent_optional_hint') }}</p>
                </div>
                <span class="kv-pill kv-pill-info">{{ typeLabel }}</span>
            </div>

            <div class="rounded-xl border border-cyan-500/20 bg-cyan-500/5 px-3 py-2.5 text-xs text-cyan-100">
                {{ $t('ftthnode.otb_standalone_hint') }}
            </div>

            <!-- 1. Identitas -->
            <section class="mt-6 space-y-3 border-t border-white/10 pt-5">
                <h3 class="text-sm font-semibold text-cyan-300">{{ $t('ftthnode.section_identity') }}</h3>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <InputLabel for="otb-name" :value="$t('ftthnode.f_name')" />
                        <input id="otb-name" v-model="form.name" type="text" required maxlength="128" class="kv-filter-control mt-1 w-full" />
                        <InputError class="mt-1" :message="form.errors.name" />
                    </div>
                    <div>
                        <InputLabel for="otb-code" :value="$t('ftthnode.f_code')" />
                        <input id="otb-code" v-model="form.code" type="text" maxlength="64" class="kv-filter-control mt-1 w-full" placeholder="OTB-PTI-01" />
                        <InputError class="mt-1" :message="form.errors.code" />
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <InputLabel for="otb-capacity" :value="$t('ftthnode.f_port_count')" />
                        <input id="otb-capacity" v-model="form.port_count" type="number" min="1" max="1024" required class="kv-filter-control mt-1 w-full" />
                        <div class="mt-1.5 flex flex-wrap gap-1">
                            <button
                                v-for="preset in portPresets"
                                :key="preset"
                                type="button"
                                class="rounded-md px-2 py-0.5 text-xs ring-1 transition"
                                :class="Number(form.port_count) === preset ? 'bg-cyan-500/20 text-cyan-200 ring-cyan-500/40' : 'bg-white/5 text-slate-400 ring-white/10 hover:text-white'"
                                :aria-label="`${$t('ftthnode.f_port_count')} ${preset}`"
                                @click="form.port_count = preset"
                            >
                                {{ preset }}
                            </button>
                        </div>
                        <InputError class="mt-1" :message="form.errors.port_count" />
                    </div>
                    <div>
                        <InputLabel for="otb-splitter" :value="$t('ftthnode.f_splitter')" />
                        <select id="otb-splitter" v-model="form.splitter_ratio" class="kv-filter-control mt-1 w-full">
                            <option value="">—</option>
                            <option v-for="ratio in splitterRatios" :key="ratio" :value="ratio">{{ ratio }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.splitter_ratio" />
                    </div>
                    <div>
                        <InputLabel for="otb-connector" :value="$t('ftthnode.f_connector')" />
                        <select id="otb-connector" v-model="form.connector_type" class="kv-filter-control mt-1 w-full">
                            <option value="">—</option>
                            <option v-for="connector in connectorTypes" :key="connector" :value="connector">{{ connector }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.connector_type" />
                    </div>
                    <div>
                        <InputLabel for="otb-status" :value="$t('ftthnode.f_status')" />
                        <select id="otb-status" v-model="form.status" class="kv-filter-control mt-1 w-full">
                            <option value="planned">{{ $t('ftthnode.status_planned') }}</option>
                            <option value="active">{{ $t('ftthnode.status_active') }}</option>
                            <option value="maintenance">{{ $t('ftthnode.status_maintenance') }}</option>
                            <option value="retired">{{ $t('ftthnode.status_retired') }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.status" />
                    </div>
                </div>
            </section>

            <!-- 2. Lokasi -->
            <section class="mt-6 space-y-3 border-t border-white/10 pt-5">
                <h3 class="text-sm font-semibold text-cyan-300">{{ $t('ftthnode.section_location') }}</h3>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <InputLabel for="otb-lat" :value="$t('ftthnode.f_lat')" />
                        <input id="otb-lat" v-model="form.latitude" type="text" inputmode="decimal" class="kv-filter-control mt-1 w-full" />
                        <InputError class="mt-1" :message="form.errors.latitude" />
                    </div>
                    <div>
                        <InputLabel for="otb-lng" :value="$t('ftthnode.f_lng')" />
                        <input id="otb-lng" v-model="form.longitude" type="text" inputmode="decimal" class="kv-filter-control mt-1 w-full" />
                        <InputError class="mt-1" :message="form.errors.longitude" />
                    </div>
                </div>

                <div>
                    <InputLabel :value="$t('ftthnode.paste_gmaps')" />
                    <div class="mt-1 flex flex-col gap-2 sm:flex-row">
                        <input
                            v-model="linkUrl"
                            type="url"
                            class="kv-filter-control w-full"
                            :placeholder="$t('ftthnode.gmaps_placeholder')"
                            @paste="onLinkPaste"
                            @blur="onLinkBlur"
                            @keydown.enter.prevent="resolveLink"
                        />
                        <button type="button" class="kv-filter-control inline-flex items-center justify-center gap-2 whitespace-nowrap" :disabled="linkBusy" @click="resolveLink">
                            <Loader2 v-if="linkBusy" class="h-4 w-4 animate-spin" />
                            <Link2 v-else class="h-4 w-4" />
                            {{ $t('ftthnode.gmaps_btn') }}
                        </button>
                    </div>
                    <p v-if="linkError" class="mt-1 text-xs text-rose-300">{{ linkError }}</p>
                    <p v-else class="mt-1 text-xs text-slate-500">{{ $t('ftthnode.gmaps_hint') }}</p>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <InputLabel for="otb-address" :value="$t('ftthnode.f_address')" />
                        <input id="otb-address" v-model="form.address" type="text" maxlength="255" class="kv-filter-control mt-1 w-full" />
                        <InputError class="mt-1" :message="form.errors.address" />
                    </div>
                    <div>
                        <InputLabel for="otb-installed" :value="$t('ftthnode.f_installed_at')" />
                        <input
                            id="otb-installed"
                            v-model="form.installed_at"
                            type="text"
                            inputmode="numeric"
                            placeholder="YYYY-MM-DD"
                            pattern="\d{4}-\d{2}-\d{2}"
                            class="kv-filter-control mt-1 w-full"
                        />
                        <InputError class="mt-1" :message="form.errors.installed_at" />
                    </div>
                </div>

                <div>
                    <InputLabel for="otb-notes" :value="$t('ftthnode.f_notes')" />
                    <textarea id="otb-notes" v-model="form.notes" rows="2" maxlength="2000" class="kv-filter-control mt-1 w-full" />
                    <InputError class="mt-1" :message="form.errors.notes" />
                </div>
            </section>

            <div class="mt-6 flex items-center justify-between gap-3 border-t border-white/10 pt-4">
                <span class="inline-flex items-center gap-1.5 text-xs text-slate-500">
                    <MapPin class="h-3.5 w-3.5" />
                    {{ $t('ftthnode.parent_optional_hint') }}
                </span>
                <div class="flex items-center gap-2">
                    <SecondaryButton type="button" @click="emit('close')">{{ $t('ftthnode.cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="form.processing">
                        <Loader2 v-if="form.processing" class="mr-1.5 h-4 w-4 animate-spin" />
                        <Save v-else class="mr-1.5 h-4 w-4" />
                        {{ form.processing ? $t('ftthnode.saving') : $t('ftthnode.save') }}
                    </PrimaryButton>
                </div>
            </div>
        </form>
    </Modal>
</template>
