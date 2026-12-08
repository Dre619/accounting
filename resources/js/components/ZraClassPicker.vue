<script setup lang="ts">
import { computed, ref, watch } from 'vue';

/**
 * Picks the ZRA item classification of a line or product.
 *
 * Offers the codes already known here (`options`); once ZRA's own list has been
 * fetched (`zraSearch`), typing also searches it on the server, and a class picked
 * from it is added as a goods or service code so it can be stored like the others.
 */
export interface ClsCode { id: number; name: string; hs_code: number | string }
interface ZraClass { code: string; name: string }

const props = defineProps<{
    modelValue: number | null;
    itemType: 'goods' | 'service';
    options: ClsCode[];
    zraSearch?: boolean;
}>();

const emit = defineEmits<{ 'update:modelValue': [value: number | null] }>();

const open = ref(false);
const query = ref('');
const remote = ref<ZraClass[]>([]);
const loading = ref(false);
const error = ref<string | null>(null);
// Picked from ZRA's list in this form, not yet in the page's options.
const added = ref<ClsCode[]>([]);

const all = computed(() => [...props.options, ...added.value.filter((a) => !props.options.some((o) => o.id === a.id))]);
const selected = computed(() => all.value.find((c) => c.id === props.modelValue) ?? null);

const local = computed(() => {
    const q = query.value.trim().toLowerCase();

    return q ? all.value.filter((c) => c.name.toLowerCase().includes(q) || String(c.hs_code).includes(q)) : all.value;
});

// ZRA results not already offered locally.
const fromZra = computed(() => remote.value.filter((r) => !all.value.some((c) => String(c.hs_code) === r.code)));

let timer: ReturnType<typeof setTimeout> | undefined;
let lastQuery = '';

watch(query, (q) => {
    clearTimeout(timer);
    error.value = null;

    if (!props.zraSearch || q.trim().length < 2) {
        remote.value = [];

        return;
    }

    timer = setTimeout(() => search(q.trim()), 250);
});

async function search(q: string) {
    lastQuery = q;
    loading.value = true;

    try {
        const res = await fetch(`/zra/item-classes?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } });
        const data: ZraClass[] = res.ok ? await res.json() : [];

        if (lastQuery === q) {
            remote.value = data;
        }
    } catch {
        error.value = 'Could not search ZRA’s list.';
    } finally {
        loading.value = false;
    }
}

function xsrf(): string {
    return decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
}

async function pickZra(c: ZraClass) {
    error.value = null;

    try {
        const res = await fetch('/zra/item-classes/select', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            body: JSON.stringify({ code: c.code, type: props.itemType }),
        });

        if (!res.ok) {
            throw new Error();
        }

        const code: ClsCode = await res.json();
        added.value.push(code);
        choose(code.id);
    } catch {
        error.value = 'Could not use that code. Try again.';
    }
}

function toggle() {
    open.value = !open.value;
    query.value = '';
}

function choose(id: number | null) {
    emit('update:modelValue', id);
    open.value = false;
    query.value = '';
}
</script>

<template>
    <div class="relative">
        <div v-if="open" class="fixed inset-0 z-40" @click="open = false" />
        <button type="button"
            class="flex h-9 w-full items-center justify-between rounded-md border border-input bg-transparent px-2 py-1 text-sm shadow-sm focus:outline-none focus:ring-1 focus:ring-ring"
            @click="toggle">
            <span v-if="selected" class="truncate text-left">{{ selected.name }}</span>
            <span v-else class="truncate text-muted-foreground">Select ZRA code…</span>
            <svg class="ml-1 h-4 w-4 shrink-0 opacity-50" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" /></svg>
        </button>
        <div v-if="open" class="absolute z-50 mt-1 w-80 rounded-md border border-input bg-popover text-sm shadow-lg">
            <div class="border-b border-input p-2">
                <input v-model="query" type="text" autofocus
                    :placeholder="zraSearch ? 'Search ZRA’s list: name or code…' : 'Type to filter…'"
                    class="w-full rounded-sm border border-input bg-transparent px-2 py-1 text-sm focus:outline-none focus:ring-1 focus:ring-ring" />
            </div>
            <ul class="max-h-64 overflow-y-auto">
                <li>
                    <button type="button" class="flex w-full items-center gap-2 px-3 py-2 italic text-muted-foreground hover:bg-accent" @click="choose(null)">— None</button>
                </li>
                <li v-for="c in local" :key="c.id">
                    <button type="button"
                        class="flex w-full items-start gap-2 px-3 py-2 text-left hover:bg-accent"
                        :class="{ 'bg-accent font-medium': modelValue === c.id }"
                        @click="choose(c.id)">
                        <span class="w-20 shrink-0 pt-0.5 font-mono text-xs text-muted-foreground">{{ c.hs_code }}</span>
                        <span class="leading-snug">{{ c.name }}</span>
                    </button>
                </li>
                <template v-if="zraSearch && fromZra.length">
                    <li class="border-t border-input px-3 pb-1 pt-2 text-xs font-semibold uppercase tracking-wider text-muted-foreground">From ZRA</li>
                    <li v-for="c in fromZra" :key="c.code">
                        <button type="button" class="flex w-full items-start gap-2 px-3 py-2 text-left hover:bg-accent" @click="pickZra(c)">
                            <span class="w-20 shrink-0 pt-0.5 font-mono text-xs text-muted-foreground">{{ c.code }}</span>
                            <span class="leading-snug">{{ c.name }}</span>
                        </button>
                    </li>
                </template>
                <li v-if="loading" class="px-3 py-2 text-muted-foreground">Searching ZRA…</li>
                <li v-else-if="!local.length && !fromZra.length" class="px-3 py-2 text-muted-foreground">
                    {{ zraSearch && query.trim().length < 2 ? 'Type at least 2 characters' : 'No results' }}
                </li>
                <li v-if="error" class="px-3 py-2 text-destructive">{{ error }}</li>
            </ul>
        </div>
    </div>
</template>
