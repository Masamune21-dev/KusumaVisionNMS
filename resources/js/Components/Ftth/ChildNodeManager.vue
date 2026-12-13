<script setup>
/**
 * Modal "Kelola ODC / ODP / ONU" (OTB), "Kelola ODP / ONU" (ODC), atau "Kelola ONU" (ODP).
 * Isinya `ChildNodePanel` — panel yang sama dipakai editor port saat jalur FTTH dipilih.
 */
import ChildNodePanel from '@/Components/Ftth/ChildNodePanel.vue';
import Modal from '@/Components/Modal.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { manageChildrenLabel } from '@/lib/ftth';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    show: { type: Boolean, default: false },
    node: { type: Object, required: true },
    /** Total ONU node (dari halaman detail) — dipakai mode ODP mengelola dirinya sendiri. */
    onuTotal: { type: Number, default: 0 },
});

const emit = defineEmits(['close', 'changed']);

const isSelfOdp = computed(() => props.node.type === 'odp');
const title = computed(() => manageChildrenLabel(t, props.node.type));
</script>

<template>
    <Modal :show="show" max-width="5xl" @close="emit('close')">
        <div class="flex max-h-[85vh] flex-col">
            <div class="flex items-start justify-between gap-3 border-b border-white/10 p-5">
                <div>
                    <h2 class="text-lg font-semibold text-white">{{ title }}</h2>
                    <p class="mt-0.5 text-xs text-slate-500">
                        {{ node.type_label }} · {{ node.name }}
                        {{ isSelfOdp ? ` — ${$t('ftthnode.onu_hint')}` : ` — ${$t('ftthnode.manage_children_hint')}` }}
                    </p>
                </div>
            </div>

            <ChildNodePanel :active="show" :node="node" :onu-total="onuTotal" @changed="emit('changed')" />

            <div class="flex items-center justify-between gap-2 border-t border-white/10 p-4">
                <span class="text-xs text-slate-500">{{ isSelfOdp ? $t('ftthnode.onu_hint') : $t('ftthnode.manage_children_footer') }}</span>
                <SecondaryButton type="button" @click="emit('close')">{{ $t('common.close') }}</SecondaryButton>
            </div>
        </div>
    </Modal>
</template>
