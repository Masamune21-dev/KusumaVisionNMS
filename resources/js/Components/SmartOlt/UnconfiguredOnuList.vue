<script setup>
import { computed, ref } from 'vue';

const props = defineProps({
    onus: { type: Array, required: true },
});

const filter = ref('all');
const filteredOnus = computed(() => {
    if (filter.value === 'all') return props.onus;
    return props.onus.filter((onu) => Boolean(onu.registered) === (filter.value === 'registered'));
});
</script>

<template>
    <label v-if="onus.length" class="flex flex-col gap-2 border-b border-white/10 px-4 py-3 sm:flex-row sm:items-center sm:gap-3 sm:px-6">
        <span class="text-sm font-medium text-slate-300">{{ $t('unconfigured.registration_filter') }}</span>
        <select v-model="filter" class="kv-filter-control min-h-11 w-full sm:w-auto">
            <option value="all">{{ $t('unconfigured.filter_all') }}</option>
            <option value="candidate">{{ $t('unconfigured.filter_candidate') }}</option>
            <option value="registered">{{ $t('unconfigured.filter_registered') }}</option>
        </select>
    </label>

    <p v-if="filteredOnus.length === 0" role="status" class="px-6 py-10 text-center text-sm text-slate-500">
        {{ onus.length ? $t('unconfigured.empty_filter') : $t('unconfigured.empty_discovery') }}
    </p>
    <slot v-else :filtered-onus="filteredOnus" />
</template>
