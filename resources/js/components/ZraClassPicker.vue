<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';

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
    /** The item's name: codes likely to fit it are suggested. */
    suggestFrom?: string;
    /** Show the best suggestion under the field, to take with one click, while no code is chosen. */
    hint?: boolean;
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

// ── Suggestions from the item's name ─────────────────────────────────────
interface Suggestions { used: (ClsCode & { product: string })[]; zra: ZraClass[]; local: ClsCode[] }

const suggestions = ref<Suggestions>({ used: [], zra: [], local: [] });
let suggestedFor = '';
let suggestTimer: ReturnType<typeof setTimeout> | undefined;

async function loadSuggestions() {
    const name = (props.suggestFrom ?? '').trim();
    const key = `${props.itemType}|${name}`;
    if (key === suggestedFor) {
        return;
    }
    suggestedFor = key;

    if (name.length < 3) {
        suggestions.value = { used: [], zra: [], local: [] };

        return;
    }

    try {
        const res = await fetch(`/item-classes/suggest?type=${props.itemType}&name=${encodeURIComponent(name)}`, { headers: { Accept: 'application/json' } });
        const data: Suggestions = res.ok ? await res.json() : { used: [], zra: [], local: [] };
        if (suggestedFor === key) {
            // Classes from ZRA's list can only be taken where ZRA's list is searchable.
            suggestions.value = { ...data, zra: props.zraSearch ? data.zra : [] };
        }
    } catch {
        // Suggestions are a convenience: without them the list still works.
    }
}

watch(() => [props.suggestFrom, props.itemType, props.modelValue], () => {
    clearTimeout(suggestTimer);
    if (props.hint && !props.modelValue) {
        suggestTimer = setTimeout(loadSuggestions, 600);
    }
}, { immediate: true });

const hasSuggestions = computed(() => suggestions.value.used.length + suggestions.value.zra.length + suggestions.value.local.length > 0);

/** The one suggestion offered under the field. */
const best = computed<{ label: string; code: string | number; take: () => void } | null>(() => {
    const s = suggestions.value;
    if (s.used[0]) {
        return { label: s.used[0].name, code: s.used[0].hs_code, take: () => takeLocal(s.used[0]) };
    }
    if (s.zra[0]) {
        return { label: s.zra[0].name, code: s.zra[0].code, take: () => pickZra(s.zra[0]) };
    }
    if (s.local[0]) {
        return { label: s.local[0].name, code: s.local[0].hs_code, take: () => takeLocal(s.local[0]) };
    }

    return null;
});

function takeLocal(c: ClsCode) {
    if (!all.value.some((o) => o.id === c.id)) {
        added.value.push({ id: c.id, name: c.name, hs_code: c.hs_code });
    }
    choose(c.id);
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

// The list is placed on the page body, next to the button, and kept on screen: it opens
// upwards when there is more room above, and its height fits the room there is. The page
// still scrolls while it is open; the list follows the button.
const button = ref<HTMLElement | null>(null);
const panel = ref<HTMLElement | null>(null);
const searchBox = ref<HTMLInputElement | null>(null);
const place = ref({ top: 'auto', bottom: 'auto', left: '0px', listMax: 256 });

const PANEL_WIDTH = 320;
const MARGIN = 8;

function position() {
    const rect = button.value?.getBoundingClientRect();
    if (!rect) {
        return;
    }

    const below = window.innerHeight - rect.bottom - MARGIN;
    const above = rect.top - MARGIN;
    const up = below < 300 && above > below;
    const room = up ? above : below;
    const left = Math.max(MARGIN, Math.min(rect.left, window.innerWidth - PANEL_WIDTH - MARGIN));

    place.value = {
        top: up ? 'auto' : `${rect.bottom + 4}px`,
        bottom: up ? `${window.innerHeight - rect.top + 4}px` : 'auto',
        left: `${left}px`,
        // Room left for the list once the search box is counted.
        listMax: Math.max(120, Math.min(320, room - 64)),
    };

    // The button scrolled out of sight: close rather than float over something else.
    if (rect.bottom < 0 || rect.top > window.innerHeight) {
        close();
    }
}

function onPointerDown(e: PointerEvent) {
    const target = e.target as Node;
    if (!panel.value?.contains(target) && !button.value?.contains(target)) {
        close();
    }
}

function onKey(e: KeyboardEvent) {
    if (e.key === 'Escape') {
        close();
    }
}

function listen(on: boolean) {
    const method = on ? 'addEventListener' : 'removeEventListener';
    window[method]('scroll', position, true);
    window[method]('resize', position);
    document[method]('pointerdown', onPointerDown as EventListener, true);
    document[method]('keydown', onKey as EventListener);
}

async function toggle() {
    if (open.value) {
        close();

        return;
    }

    query.value = '';
    open.value = true;
    position();
    loadSuggestions();
    listen(true);
    await nextTick();
    searchBox.value?.focus();
}

function close() {
    if (!open.value) {
        return;
    }
    open.value = false;
    query.value = '';
    listen(false);
}

onBeforeUnmount(() => listen(false));

function choose(id: number | null) {
    emit('update:modelValue', id);
    close();
}
</script>

<template>
    <div class="relative">
        <button ref="button" type="button"
            class="flex h-9 w-full items-center justify-between rounded-md border border-input bg-transparent px-2 py-1 text-sm shadow-sm focus:outline-none focus:ring-1 focus:ring-ring"
            @click="toggle">
            <span v-if="selected" class="truncate text-left">{{ selected.name }}</span>
            <span v-else class="truncate text-muted-foreground">Select ZRA code…</span>
            <svg class="ml-1 h-4 w-4 shrink-0 opacity-50" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" /></svg>
        </button>
        <p v-if="hint && !modelValue && best" class="mt-1 text-xs text-muted-foreground">
            Suggested: <span class="font-mono">{{ best.code }}</span> {{ best.label }}
            <button type="button" class="ml-1 font-medium text-primary hover:underline" @click="best.take()">Use this</button>
        </p>
        <Teleport to="body">
        <div v-if="open" ref="panel" class="fixed z-50 w-80 rounded-md border border-input bg-popover text-sm text-popover-foreground shadow-lg"
            :style="{ top: place.top, bottom: place.bottom, left: place.left }">
            <div class="border-b border-input p-2">
                <input ref="searchBox" v-model="query" type="text"
                    :placeholder="zraSearch ? 'Search ZRA’s list: name or code…' : 'Type to filter…'"
                    class="w-full rounded-sm border border-input bg-transparent px-2 py-1 text-sm focus:outline-none focus:ring-1 focus:ring-ring" />
            </div>
            <ul class="overflow-y-auto overscroll-contain" :style="{ maxHeight: `${place.listMax}px` }">
                <template v-if="!query.trim() && hasSuggestions">
                    <li class="px-3 pb-1 pt-2 text-xs font-semibold uppercase tracking-wider text-muted-foreground">Suggested</li>
                    <li v-for="c in suggestions.used" :key="`u${c.id}`">
                        <button type="button" class="flex w-full items-start gap-2 px-3 py-2 text-left hover:bg-accent" @click="takeLocal(c)">
                            <span class="w-20 shrink-0 pt-0.5 font-mono text-xs text-muted-foreground">{{ c.hs_code }}</span>
                            <span class="leading-snug">{{ c.name }}<span class="block text-xs text-muted-foreground">Used for {{ c.product }}</span></span>
                        </button>
                    </li>
                    <li v-for="c in suggestions.zra" :key="`z${c.code}`">
                        <button type="button" class="flex w-full items-start gap-2 px-3 py-2 text-left hover:bg-accent" @click="pickZra(c)">
                            <span class="w-20 shrink-0 pt-0.5 font-mono text-xs text-muted-foreground">{{ c.code }}</span>
                            <span class="leading-snug">{{ c.name }}</span>
                        </button>
                    </li>
                    <li v-for="c in suggestions.local" :key="`l${c.id}`">
                        <button type="button" class="flex w-full items-start gap-2 px-3 py-2 text-left hover:bg-accent" @click="takeLocal(c)">
                            <span class="w-20 shrink-0 pt-0.5 font-mono text-xs text-muted-foreground">{{ c.hs_code }}</span>
                            <span class="leading-snug">{{ c.name }}</span>
                        </button>
                    </li>
                    <li class="border-b border-input" />
                </template>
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
        </Teleport>
    </div>
</template>
