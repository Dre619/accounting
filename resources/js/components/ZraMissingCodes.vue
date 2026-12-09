<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { AlertTriangle } from 'lucide-vue-next';
import { reactive } from 'vue';
import { Button } from '@/components/ui/button';
import type { ClsCode } from '@/components/ZraClassPicker.vue';
import ZraClassPicker from '@/components/ZraClassPicker.vue';

export interface ZraCodesPanel {
    lines: { id: number; description: string; item_type: 'goods' | 'service' }[];
    goodsCodes: ClsCode[];
    serviceCodes: ClsCode[];
    zraSearch: boolean;
}

/**
 * Lines of an issued invoice or approved bill that have no ZRA classification code yet.
 * The document cannot be edited any more, so each line's code is set here instead.
 */
const props = defineProps<{ panel: ZraCodesPanel; url: (lineId: number) => string; document: string }>();

const choice = reactive(Object.fromEntries(props.panel.lines.map((l) => [l.id, { item_type: l.item_type, cls_code_id: null as number | null }])));

function save(lineId: number) {
    router.post(props.url(lineId), choice[lineId], { preserveScroll: true });
}
</script>

<template>
    <div class="rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
        <div class="flex items-start gap-2">
            <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
            <div>
                <p class="font-medium">Lines that need a ZRA code</p>
                <p class="text-xs">ZRA needs a classification code on every line. Choose one for each line below, then use “Submit to ZRA”. The {{ document }} itself does not change.</p>
            </div>
        </div>
        <div class="mt-3 space-y-2">
            <div v-for="line in panel.lines" :key="line.id" class="grid items-center gap-2 rounded-md bg-background p-2 text-foreground sm:grid-cols-[1fr_7rem_16rem_auto]">
                <span class="font-medium">{{ line.description }}</span>
                <select v-model="choice[line.id].item_type" @change="choice[line.id].cls_code_id = null"
                    class="h-9 w-full rounded-md border border-input bg-transparent px-2 py-1 text-sm focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring">
                    <option value="service">Service</option>
                    <option value="goods">Goods</option>
                </select>
                <ZraClassPicker v-model="choice[line.id].cls_code_id" :item-type="choice[line.id].item_type"
                    :options="choice[line.id].item_type === 'goods' ? panel.goodsCodes : panel.serviceCodes"
                    :zra-search="panel.zraSearch" :suggest-from="line.description" hint />
                <Button size="sm" :disabled="!choice[line.id].cls_code_id" @click="save(line.id)">Save</Button>
            </div>
        </div>
    </div>
</template>
