<script setup>
import { Link } from '@inertiajs/vue3';

defineProps({
    oltId: { type: Number, required: true },
    registrations: { type: Array, required: true },
});
</script>

<template>
    <div class="mt-1 flex flex-col items-start gap-1 font-sans">
        <span class="kv-pill-muted">
            {{ registrations.length ? $t('unconfigured.registered_disabled') : $t('unconfigured.filter_registered') }}
        </span>
        <Link
            v-for="entry in registrations"
            :key="`${entry.slot}.${entry.port}.${entry.onu_id}`"
            :href="route('smartolt.port-onus', [oltId, entry.slot, entry.port])"
            class="text-xs font-medium text-cyan-400 underline underline-offset-2"
        >
            {{ $t('unconfigured.registered_position', { slot: entry.slot, port: entry.port, id: entry.onu_id }) }}
        </Link>
    </div>
</template>
