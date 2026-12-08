<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';

interface Purchase {
    id: number; supplier: string | null; tpin: string | null; invoice_no: number; date: string | null;
    total: number; tax: number; item_count: number; status: 'pending' | 'accepted' | 'rejected';
    sending: boolean; error: string | null; bill: { id: number; bill_number: string | null; status: string } | null;
}

interface Import {
    id: number; declaration: string | null; date: string | null; item: string | null; hs_code: string | null;
    qty: number; unit: string | null; origin: string | null; supplier: string | null; amount: number; currency: string | null;
    open: boolean; status: string; product: { id: number; name: string } | null; sending: boolean; error: string | null;
}

const props = defineProps<{
    ready: boolean; syncedAt: string | null; fetching: boolean;
    purchases: Purchase[]; imports: Import[]; products: { id: number; name: string; cls_code_id: number | null }[];
}>();

const chosen = reactive<Record<number, number | ''>>(Object.fromEntries(props.imports.map((i) => [i.id, i.product?.id ?? ''])));

const selectClass = 'h-8 w-full rounded-md border border-input bg-transparent px-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring';

function money(n: number, currency = 'ZMW') {
    return `${currency} ${n.toLocaleString('en-ZM', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

function fetchFromZra() {
    router.post('/zra/incoming/sync', {}, { preserveScroll: true });
}

function recordAsBill(p: Purchase) {
    router.post(`/zra/purchases/${p.id}/bill`);
}

function rejectPurchase(p: Purchase) {
    const reason = prompt(`Reject invoice ${p.invoice_no} from ${p.supplier ?? p.tpin}? ZRA will be told you did not make this purchase.\n\nReason (optional):`);
    if (reason === null) {
        return;
    }
    router.post(`/zra/purchases/${p.id}/reject`, { reason: reason || null }, { preserveScroll: true });
}

function acceptImport(i: Import) {
    if (!chosen[i.id]) {
        alert('Choose the product these goods are first.');
        return;
    }
    router.post(`/zra/imports/${i.id}/decide`, { accept: true, product_id: chosen[i.id] }, { preserveScroll: true });
}

function rejectImport(i: Import) {
    const remark = prompt(`Reject the import of ${i.item}? ZRA will be told these goods are not yours.\n\nReason (optional):`);
    if (remark === null) {
        return;
    }
    router.post(`/zra/imports/${i.id}/decide`, { accept: false, remark: remark || null }, { preserveScroll: true });
}

const statusVariant: Record<string, 'default' | 'secondary' | 'destructive' | 'outline'> = {
    pending: 'secondary', accepted: 'default', rejected: 'outline',
};
</script>

<template>
    <Head title="Purchases and imports from ZRA" />
    <AppLayout>
        <div class="mx-auto max-w-6xl space-y-6 p-6">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-semibold">Purchases and imports from ZRA</h1>
                    <p class="text-sm text-muted-foreground">
                        Sales other taxpayers reported to ZRA with you as the buyer, and goods customs cleared for you.
                        ZRA expects you to accept or reject each one.
                    </p>
                </div>
                <div class="flex items-center gap-3">
                    <Link href="/zra" class="text-sm text-muted-foreground hover:underline">ZRA Smart Invoice</Link>
                    <Button variant="outline" :disabled="!ready || fetching" @click="fetchFromZra">
                        {{ fetching ? 'Waiting for the bridge…' : 'Fetch from ZRA' }}
                    </Button>
                </div>
            </div>
            <p v-if="!ready" class="text-sm text-amber-700 dark:text-amber-400">Set up and initialize the VSDC device first.</p>
            <p v-else class="text-xs text-muted-foreground">
                Last fetched {{ syncedAt ? new Date(syncedAt).toLocaleString() : 'never' }}. Only changes since then are downloaded.
            </p>

            <Card>
                <CardHeader>
                    <CardTitle>Purchases</CardTitle>
                    <CardDescription>
                        <strong>Record as bill</strong> creates a draft bill from the supplier's invoice. Check it, approve it and submit it
                        to ZRA: that accepts the purchase. <strong>Reject</strong> tells ZRA you did not make it.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <p v-if="!purchases.length" class="py-6 text-center text-sm text-muted-foreground">No purchases from ZRA yet.</p>
                    <table v-else class="w-full text-sm">
                        <thead>
                            <tr class="border-b text-left text-xs text-muted-foreground">
                                <th class="pb-2 pr-4 font-medium">Date</th>
                                <th class="pb-2 pr-4 font-medium">Supplier</th>
                                <th class="pb-2 pr-4 font-medium">Invoice</th>
                                <th class="pb-2 pr-4 text-right font-medium">Total</th>
                                <th class="pb-2 pr-4 font-medium">Status</th>
                                <th class="pb-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in purchases" :key="p.id" class="border-b align-top last:border-0">
                                <td class="whitespace-nowrap py-2 pr-4">{{ p.date }}</td>
                                <td class="py-2 pr-4">
                                    {{ p.supplier }}
                                    <span class="block font-mono text-xs text-muted-foreground">TPIN {{ p.tpin }}</span>
                                </td>
                                <td class="py-2 pr-4 font-mono">{{ p.invoice_no }} <span class="text-xs text-muted-foreground">({{ p.item_count }} item(s))</span></td>
                                <td class="whitespace-nowrap py-2 pr-4 text-right">{{ money(p.total) }}<span class="block text-xs text-muted-foreground">VAT {{ money(p.tax) }}</span></td>
                                <td class="py-2 pr-4">
                                    <Badge :variant="statusVariant[p.status]" class="capitalize">{{ p.sending ? 'sending' : p.status }}</Badge>
                                    <p v-if="p.error" class="mt-1 max-w-56 text-xs text-destructive">{{ p.error }}</p>
                                </td>
                                <td class="py-2 text-right whitespace-nowrap">
                                    <template v-if="p.bill">
                                        <Link :href="`/bills/${p.bill.id}`" class="text-sm hover:underline">Bill {{ p.bill.bill_number }}</Link>
                                    </template>
                                    <template v-else-if="p.status === 'pending' && !p.sending">
                                        <Button size="sm" :disabled="!ready" @click="recordAsBill(p)">Record as bill</Button>
                                        <Button size="sm" variant="ghost" class="ml-1" :disabled="!ready" @click="rejectPurchase(p)">Reject</Button>
                                    </template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Imports</CardTitle>
                    <CardDescription>
                        Choose the product each imported item is and <strong>Accept</strong> it, or <strong>Reject</strong> it. The product needs a
                        ZRA classification code. Record the goods in your books as usual, with the bill for them.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <p v-if="!imports.length" class="py-6 text-center text-sm text-muted-foreground">No imports from ZRA yet.</p>
                    <table v-else class="w-full text-sm">
                        <thead>
                            <tr class="border-b text-left text-xs text-muted-foreground">
                                <th class="pb-2 pr-4 font-medium">Declaration</th>
                                <th class="pb-2 pr-4 font-medium">Item</th>
                                <th class="pb-2 pr-4 text-right font-medium">Quantity</th>
                                <th class="pb-2 pr-4 text-right font-medium">Invoice</th>
                                <th class="pb-2 pr-4 font-medium">Status</th>
                                <th class="w-64 pb-2 font-medium">Product</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="i in imports" :key="i.id" class="border-b align-top last:border-0">
                                <td class="py-2 pr-4 font-mono text-xs">{{ i.declaration }}<span class="block text-muted-foreground">{{ i.date }}</span></td>
                                <td class="py-2 pr-4">
                                    {{ i.item }}
                                    <span class="block text-xs text-muted-foreground">HS {{ i.hs_code }} · from {{ i.origin }} · {{ i.supplier }}</span>
                                </td>
                                <td class="whitespace-nowrap py-2 pr-4 text-right">{{ i.qty.toLocaleString() }} {{ i.unit }}</td>
                                <td class="whitespace-nowrap py-2 pr-4 text-right">{{ money(i.amount, i.currency ?? '') }}</td>
                                <td class="py-2 pr-4">
                                    <Badge :variant="i.open ? 'secondary' : 'outline'">{{ i.sending ? 'Sending' : i.status }}</Badge>
                                    <p v-if="i.error" class="mt-1 max-w-56 text-xs text-destructive">{{ i.error }}</p>
                                </td>
                                <td class="py-2 pr-4">
                                    <template v-if="i.open && !i.sending">
                                        <select v-model="chosen[i.id]" :class="selectClass">
                                            <option value="">Choose product…</option>
                                            <option v-for="p in products" :key="p.id" :value="p.id" :disabled="!p.cls_code_id">
                                                {{ p.name }}{{ p.cls_code_id ? '' : ' (no ZRA code)' }}
                                            </option>
                                        </select>
                                        <div class="mt-1 flex gap-1">
                                            <Button size="sm" :disabled="!ready" @click="acceptImport(i)">Accept</Button>
                                            <Button size="sm" variant="ghost" :disabled="!ready" @click="rejectImport(i)">Reject</Button>
                                        </div>
                                    </template>
                                    <span v-else class="text-muted-foreground">{{ i.product?.name ?? '—' }}</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
