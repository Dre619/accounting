<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { FileCheck2, Printer } from 'lucide-vue-next';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Separator } from '@/components/ui/separator';
import type { ZraQueue } from '@/components/ZraQueueNotice.vue';
import ZraQueueNotice from '@/components/ZraQueueNotice.vue';
import AppLayout from '@/layouts/AppLayout.vue';

interface Item {
    id: number; description: string; quantity: string; unit_price: string;
    subtotal: string; tax_amount: string; total: string; tax_rate: { name: string } | null;
}
interface CreditNote {
    id: number; credit_note_number: string; issue_date: string;
    reason_code: string; reason_label: string; reason_note: string | null;
    subtotal: string; tax_amount: string; total: string;
    contact: { name: string; tpin: string | null };
    invoice: { id: number; invoice_number: string; zra_rcpt_no: number | null; zra_submitted_at: string | null };
    items: Item[];
    created_by: { name: string } | null;
    zra_submitted_at: string | null; zra_rcpt_no: number | null; zra_rcpt_sign: string | null;
    zra_sdc_id: string | null; zra_mrc_no: string | null;
}

const props = defineProps<{ creditNote: CreditNote; zraQueue: ZraQueue | null; zraQr: string | null; zraEnabled: boolean }>();

const zraBusy = computed(() => props.zraQueue?.status === 'queued' || props.zraQueue?.status === 'delivering');

function fmt(v: string | number) {
    return Number(v).toLocaleString('en-ZM', { minimumFractionDigits: 2 });
}

function submitToZra() {
    if (confirm(`Submit credit note ${props.creditNote.credit_note_number} to ZRA Smart Invoice?`)) {
        router.post(`/credit-notes/${props.creditNote.id}/zra-submit`);
    }
}
</script>

<template>
    <Head :title="`Credit note ${creditNote.credit_note_number}`" />
    <AppLayout>
        <div class="max-w-4xl mx-auto p-6 space-y-4">
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-3">
                    <h1 class="text-xl font-bold font-mono">{{ creditNote.credit_note_number }}</h1>
                    <Badge :variant="creditNote.zra_submitted_at ? 'default' : 'outline'">
                        {{ creditNote.zra_submitted_at ? 'On ZRA' : 'Not on ZRA' }}
                    </Badge>
                </div>
                <div class="flex gap-2">
                    <a :href="`/credit-notes/${creditNote.id}/print`" target="_blank">
                        <Button variant="outline" size="sm">
                            <Printer class="mr-2 h-4 w-4" /> Print
                        </Button>
                    </a>
                    <Button v-if="zraEnabled && !creditNote.zra_submitted_at && !zraBusy"
                        variant="outline" :disabled="!creditNote.invoice.zra_rcpt_no" @click="submitToZra">
                        <FileCheck2 class="mr-2 h-4 w-4" /> Submit to ZRA
                    </Button>
                </div>
            </div>

            <p v-if="zraEnabled && !creditNote.zra_submitted_at && !creditNote.invoice.zra_rcpt_no" class="text-sm text-muted-foreground">
                Submit invoice {{ creditNote.invoice.invoice_number }} to ZRA first; this credit note refers to its ZRA receipt.
            </p>

            <ZraQueueNotice v-if="!creditNote.zra_submitted_at" :queue="zraQueue" />

            <Card>
                <CardContent class="p-8 space-y-8">
                    <div class="flex justify-between">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wider text-muted-foreground mb-1">Credit To</p>
                            <p class="font-semibold">{{ creditNote.contact.name }}</p>
                            <p v-if="creditNote.contact.tpin" class="text-sm text-muted-foreground">TPIN: {{ creditNote.contact.tpin }}</p>
                        </div>
                        <div class="text-right space-y-0.5">
                            <p class="text-3xl font-bold text-primary">CREDIT NOTE</p>
                            <p class="text-sm text-muted-foreground">
                                {{ new Date(creditNote.issue_date).toLocaleDateString('en-ZM', { day:'numeric', month:'long', year:'numeric' }) }}
                            </p>
                            <p class="text-sm text-muted-foreground">
                                Invoice
                                <Link :href="`/invoices/${creditNote.invoice.id}`" class="font-mono text-primary hover:underline">{{ creditNote.invoice.invoice_number }}</Link>
                                <template v-if="creditNote.invoice.zra_rcpt_no"> · ZRA receipt {{ creditNote.invoice.zra_rcpt_no }}</template>
                            </p>
                            <p class="text-sm text-muted-foreground">Reason: {{ creditNote.reason_label }}</p>
                        </div>
                    </div>

                    <p v-if="creditNote.reason_note" class="text-sm text-muted-foreground">{{ creditNote.reason_note }}</p>

                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b text-left text-muted-foreground">
                                <th class="pb-2 font-medium">Description</th>
                                <th class="pb-2 font-medium text-right w-16">Qty</th>
                                <th class="pb-2 font-medium text-right w-28">Unit Price</th>
                                <th class="pb-2 font-medium text-right w-24">Tax</th>
                                <th class="pb-2 font-medium text-right w-28">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in creditNote.items" :key="item.id" class="border-b last:border-0">
                                <td class="py-2">{{ item.description }}</td>
                                <td class="py-2 text-right">{{ Number(item.quantity) }}</td>
                                <td class="py-2 text-right">{{ fmt(item.unit_price) }}</td>
                                <td class="py-2 text-right text-muted-foreground">{{ item.tax_rate ? item.tax_rate.name : '—' }}</td>
                                <td class="py-2 text-right font-medium">ZMW {{ fmt(item.total) }}</td>
                            </tr>
                        </tbody>
                    </table>

                    <div class="flex justify-end">
                        <dl class="w-64 space-y-1.5 text-sm">
                            <div class="flex justify-between">
                                <dt class="text-muted-foreground">Subtotal</dt>
                                <dd>ZMW {{ fmt(creditNote.subtotal) }}</dd>
                            </div>
                            <div class="flex justify-between">
                                <dt class="text-muted-foreground">VAT</dt>
                                <dd>ZMW {{ fmt(creditNote.tax_amount) }}</dd>
                            </div>
                            <Separator />
                            <div class="flex justify-between font-bold text-base">
                                <dt>Total credited</dt>
                                <dd>ZMW {{ fmt(creditNote.total) }}</dd>
                            </div>
                        </dl>
                    </div>

                    <div v-if="creditNote.zra_submitted_at" class="border rounded-md p-4 bg-muted/40 text-sm space-y-1">
                        <p class="font-semibold text-xs uppercase tracking-wider text-muted-foreground mb-2">ZRA Smart Invoice</p>
                        <div class="grid grid-cols-2 gap-x-4 gap-y-1">
                            <span class="text-muted-foreground">Receipt No.</span>
                            <span class="font-mono">{{ creditNote.zra_rcpt_no }}</span>
                            <span class="text-muted-foreground">SDC ID</span>
                            <span class="font-mono">{{ creditNote.zra_sdc_id }}</span>
                            <span class="text-muted-foreground">MRC No.</span>
                            <span class="font-mono">{{ creditNote.zra_mrc_no }}</span>
                        </div>
                        <p class="text-xs text-muted-foreground mt-2 break-all">
                            <span class="font-medium">Signature: </span>{{ creditNote.zra_rcpt_sign }}
                        </p>
                        <img v-if="zraQr" :src="zraQr" alt="ZRA receipt QR code" class="mt-3 h-28 w-28" />
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
