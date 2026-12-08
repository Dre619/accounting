<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';

interface Line {
    id: number; description: string; quantity: number; remaining: number;
    unit_price: number; subtotal: number; tax_amount: number; tax_rate: string | null;
}
interface Reason { code: string; label: string }

const props = defineProps<{
    invoice: { id: number; invoice_number: string; total: string; amount_due: string; zra_rcpt_no: number | null; contact: { name: string } };
    items: Line[];
    reasons: Reason[];
    reasonsFromZra: boolean;
}>();

const form = useForm({
    issue_date: new Date().toISOString().slice(0, 10),
    reason_code: '',
    reason_note: '',
    items: props.items.map((l) => ({ invoice_item_id: l.id, quantity: 0 })),
});

function fmt(v: number | string) {
    return Number(v).toLocaleString('en-ZM', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

// Estimate only: the server prices each line from the invoice, and takes exactly what is left of a fully credited line.
const estimate = computed(() => props.items.reduce((sum, line, i) => {
    const qty = Number(form.items[i].quantity) || 0;

    return sum + (line.quantity > 0 ? (line.subtotal + line.tax_amount) * (qty / line.quantity) : 0);
}, 0));

const overLimit = computed(() => estimate.value > Number(props.invoice.amount_due) + 0.005);

function creditAll() {
    props.items.forEach((line, i) => {
        form.items[i].quantity = line.remaining;
    });
}

function submit() {
    form.transform((data) => ({ ...data, items: data.items.filter((r) => Number(r.quantity) > 0) }))
        .post(`/invoices/${props.invoice.id}/credit-notes`);
}

const errors = computed(() => form.errors as Record<string, string>);
</script>

<template>
    <Head :title="`Credit note for ${invoice.invoice_number}`" />
    <AppLayout>
        <div class="max-w-4xl mx-auto p-6 space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <h1 class="text-xl font-bold">Credit note</h1>
                    <p class="text-sm text-muted-foreground">
                        Against invoice
                        <Link :href="`/invoices/${invoice.id}`" class="font-mono text-primary hover:underline">{{ invoice.invoice_number }}</Link>
                        for {{ invoice.contact.name }} · still owed ZMW {{ fmt(invoice.amount_due) }}
                    </p>
                </div>
            </div>

            <p v-if="!invoice.zra_rcpt_no" class="rounded-md border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                This invoice is not on ZRA yet. You can issue the credit note now, but it can only be submitted to ZRA after the invoice.
            </p>

            <Card>
                <CardContent class="p-6 space-y-6">
                    <div class="grid sm:grid-cols-2 gap-4">
                        <div class="space-y-2">
                            <Label for="issue_date">Date <span class="text-destructive">*</span></Label>
                            <Input id="issue_date" v-model="form.issue_date" type="date" />
                            <InputError :message="form.errors.issue_date" />
                        </div>
                        <div class="space-y-2">
                            <Label for="reason_code">Reason <span class="text-destructive">*</span></Label>
                            <select id="reason_code" v-model="form.reason_code"
                                class="flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring">
                                <option value="" disabled>Select a reason…</option>
                                <option v-for="r in reasons" :key="r.code" :value="r.code">{{ r.label }}</option>
                            </select>
                            <p v-if="!reasonsFromZra" class="text-xs text-muted-foreground">Built-in list. Refresh the ZRA code lists on the ZRA Smart Invoice page to use ZRA's own reasons.</p>
                            <InputError :message="form.errors.reason_code" />
                        </div>
                        <div class="sm:col-span-2 space-y-2">
                            <Label for="reason_note">Note</Label>
                            <Input id="reason_note" v-model="form.reason_note" maxlength="200" placeholder="e.g. 2 units returned damaged" />
                            <InputError :message="form.errors.reason_note" />
                        </div>
                    </div>

                    <div>
                        <div class="flex items-center justify-between mb-2">
                            <p class="text-sm font-medium">Lines to credit</p>
                            <Button type="button" variant="outline" size="sm" @click="creditAll">Credit everything left</Button>
                        </div>
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b text-left text-muted-foreground">
                                    <th class="pb-2 font-medium">Description</th>
                                    <th class="pb-2 font-medium text-right w-24">Invoiced</th>
                                    <th class="pb-2 font-medium text-right w-24">Left</th>
                                    <th class="pb-2 font-medium text-right w-28">Unit Price</th>
                                    <th class="pb-2 font-medium text-right w-24">Tax</th>
                                    <th class="pb-2 font-medium text-right w-28">Credit Qty</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(line, i) in items" :key="line.id" class="border-b last:border-0">
                                    <td class="py-2">{{ line.description }}</td>
                                    <td class="py-2 text-right">{{ line.quantity }}</td>
                                    <td class="py-2 text-right">{{ line.remaining }}</td>
                                    <td class="py-2 text-right">{{ fmt(line.unit_price) }}</td>
                                    <td class="py-2 text-right text-muted-foreground">{{ line.tax_rate ?? '—' }}</td>
                                    <td class="py-2 pl-2">
                                        <Input v-model.number="form.items[i].quantity" type="number" min="0" :max="line.remaining" step="any"
                                            :disabled="line.remaining <= 0" class="text-right" />
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <InputError :message="form.errors.items" />
                        <InputError v-for="(msg, key) in errors" v-show="String(key).startsWith('items.')" :key="key" :message="msg" />
                    </div>

                    <div class="flex items-center justify-between border-t pt-4">
                        <div class="text-sm">
                            <span class="text-muted-foreground">Credit total (incl. VAT): </span>
                            <span class="font-semibold">ZMW {{ fmt(estimate) }}</span>
                            <p v-if="overLimit" class="text-destructive text-xs mt-1">
                                More than is still owed on the invoice. Unallocate or refund payments received first.
                            </p>
                        </div>
                        <div class="flex gap-2">
                            <Button variant="outline" as-child>
                                <Link :href="`/invoices/${invoice.id}`">Cancel</Link>
                            </Button>
                            <Button :disabled="form.processing || estimate <= 0 || overLimit || !form.reason_code" @click="submit">
                                Issue credit note
                            </Button>
                        </div>
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
