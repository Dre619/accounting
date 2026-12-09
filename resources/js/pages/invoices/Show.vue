<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Banknote, FileCheck2, FileMinus, FileText, Mail, Pencil, Printer, Send, XCircle } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Separator } from '@/components/ui/separator';
import type { ZraQueue } from '@/components/ZraQueueNotice.vue';
import ZraQueueNotice from '@/components/ZraQueueNotice.vue';
import type { ZraCodesPanel } from '@/components/ZraMissingCodes.vue';
import ZraMissingCodes from '@/components/ZraMissingCodes.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import * as invoices from '@/routes/invoices';

interface TaxRate { name: string; rate: string }
interface Account { code: string; name: string }
interface Item {
    id: number; description: string; quantity: string; unit_price: string;
    discount_percent: string; subtotal: string; tax_amount: string; total: string;
    tax_rate: TaxRate | null; account: Account | null;
}
interface Contact { id: number; name: string; email: string | null; address: string | null; city: string | null; tpin: string | null }
interface Invoice {
    id: number; invoice_number: string; status: string;
    issue_date: string; due_date: string; reference: string | null;
    notes: string | null; footer: string | null;
    subtotal: string; tax_amount: string; discount_amount: string; total: string;
    amount_paid: string; amount_credited: string; amount_due: string;
    contact: Contact; items: Item[];
    created_by: { name: string } | null;
    zra_submitted_at: string | null;
    zra_rcpt_no: number | null;
    zra_rcpt_sign: string | null;
    zra_sdc_id: string | null;
    zra_mrc_no: string | null;
    zra_internal_data: string | null;
    zra_invoice_path: string | null;
}
interface Company {
    name: string; address: string | null; city: string | null; tpin: string | null;
    vat_number: string | null; email: string | null; phone: string | null;
    bank_name: string | null; bank_account_name: string | null; bank_account_number: string | null;
    bank_branch: string | null; bank_branch_code: string | null; bank_swift_code: string | null;
    mobile_money_provider: string | null; mobile_money_number: string | null; mobile_money_name: string | null;
    payment_instructions: string | null;
}

interface CreditNoteRow { id: number; credit_note_number: string; issue_date: string; reason_code: string; total: string; zra_submitted_at: string | null }

const props = defineProps<{
    invoice: Invoice; company: Company; zraQueue: ZraQueue | null; zraQr: string | null; creditNotes: CreditNoteRow[];
    zraCodes: ZraCodesPanel | null;
    bankAccounts: { id: number; code: string; name: string }[];
}>();

// ── Issue and record payment ──────────────────────────────────────────────
// Issuing and recording the payment together lets ZRA see how the sale was paid
// (cash, mobile money…) rather than a credit sale.
const paying = ref(false);
const methods: [string, string][] = [
    ['cash', 'Cash'], ['airtel_money', 'Airtel Money'], ['mtn_money', 'MTN MoMo'], ['zamtel_money', 'Zamtel Kwacha'],
    ['bank_transfer', 'Bank transfer'], ['cheque', 'Cheque'], ['other', 'Other'],
];
const payForm = useForm({
    amount: Number(props.invoice.total),
    method: 'cash',
    payment_date: new Date().toISOString().slice(0, 10),
    deposit_account_id: props.bankAccounts[0]?.id ?? null as number | null,
    reference: '',
});

function issueAndPay() {
    payForm.post(`/invoices/${props.invoice.id}/issue-and-pay`, {
        preserveScroll: true,
        onSuccess: () => (paying.value = false),
    });
}

const bankRows = computed(() => ([
    ['Bank', props.company.bank_name],
    ['Account Name', props.company.bank_account_name],
    ['Account No.', props.company.bank_account_number],
    ['Branch', props.company.bank_branch],
    ['Branch Code', props.company.bank_branch_code],
    ['SWIFT / BIC', props.company.bank_swift_code],
] as const).filter(([, v]) => v));

const momoRows = computed(() => ([
    ['Provider', props.company.mobile_money_provider],
    ['Number', props.company.mobile_money_number],
    ['Name', props.company.mobile_money_name],
] as const).filter(([, v]) => v));

const showPaymentDetails = computed(() =>
    !['paid', 'void'].includes(props.invoice.status)
    && (bankRows.value.length > 0 || momoRows.value.length > 0 || !!props.company.payment_instructions));

const zraBusy = computed(() => props.zraQueue?.status === 'queued' || props.zraQueue?.status === 'delivering');

// Once ZRA has the invoice (or it is on its way), or part of it was credited, it can only be reversed by credit note.
const canVoid = computed(() =>
    !['void', 'paid'].includes(props.invoice.status)
    && !props.invoice.zra_submitted_at && !zraBusy.value && props.creditNotes.length === 0);

const canCredit = computed(() =>
    !['draft', 'void'].includes(props.invoice.status) && Number(props.invoice.amount_due) > 0);

const statusVariant: Record<string, 'default' | 'secondary' | 'destructive' | 'outline'> = {
    paid: 'default', sent: 'secondary', partial: 'secondary',
    overdue: 'destructive', draft: 'outline', void: 'outline',
};

function fmt(v: string | number) {
    return Number(v).toLocaleString('en-ZM', { minimumFractionDigits: 2 });
}

function sendInvoice() {
    if (confirm('Mark this invoice as sent?')) {
        router.post(invoices.send.url(props.invoice.id));
    }
}

function voidInvoice() {
    if (confirm('Void this invoice? This creates a reversal journal entry and cannot be undone.')) {
        router.post(invoices.voidMethod.url(props.invoice.id));
    }
}

function submitToZra() {
    if (confirm(`Submit invoice ${props.invoice.invoice_number} to ZRA Smart Invoice?`)) {
        router.post(`/invoices/${props.invoice.id}/zra-submit`);
    }
}

function emailInvoice() {
    if (!props.invoice.contact.email) {
        alert('This contact has no email address on file.');
        return;
    }
    if (confirm(`Email invoice ${props.invoice.invoice_number} to ${props.invoice.contact.email}?`)) {
        router.post(`/invoices/${props.invoice.id}/email`);
    }
}
</script>

<template>
    <Head :title="`Invoice ${invoice.invoice_number}`" />
    <AppLayout>
        <div class="max-w-4xl mx-auto p-6 space-y-4">

            <!-- Actions bar -->
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-3">
                    <h1 class="whitespace-nowrap text-xl font-bold font-mono">{{ invoice.invoice_number }}</h1>
                    <Badge :variant="statusVariant[invoice.status] ?? 'outline'" class="capitalize text-sm">
                        {{ invoice.status }}
                    </Badge>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a :href="`/invoices/${invoice.id}/print`" target="_blank">
                        <Button variant="outline" size="sm">
                            <Printer class="mr-2 h-4 w-4" /> Print
                        </Button>
                    </a>
                    <Button v-if="invoice.status === 'draft'" variant="outline" as-child>
                        <Link :href="invoices.edit.url(invoice.id)">
                            <Pencil class="mr-2 h-4 w-4" /> Edit
                        </Link>
                    </Button>
                    <Button v-if="invoice.status === 'draft' && bankAccounts.length" @click="paying = true">
                        <Banknote class="mr-2 h-4 w-4" /> Issue and record payment
                    </Button>
                    <Button v-if="invoice.status === 'draft'" :variant="invoice.status === 'draft' && bankAccounts.length ? 'outline' : 'default'" @click="sendInvoice">
                        <Send class="mr-2 h-4 w-4" /> Mark as Sent
                    </Button>
                    <Button v-if="invoice.contact.email && ['draft','sent'].includes(invoice.status)"
                        variant="outline" @click="emailInvoice">
                        <Mail class="mr-2 h-4 w-4" /> Email
                    </Button>
                    <a v-if="invoice.zra_invoice_path"
                        :href="`/storage/${invoice.zra_invoice_path}`" target="_blank">
                        <Button variant="outline" size="sm">
                            <FileText class="mr-2 h-4 w-4" /> ZRA Invoice
                        </Button>
                    </a>
                    <Button v-if="['sent','partial','paid'].includes(invoice.status) && !invoice.zra_submitted_at && !zraBusy"
                        variant="outline" @click="submitToZra">
                        <FileCheck2 class="mr-2 h-4 w-4" /> Submit to ZRA
                    </Button>
                    <Button v-if="canCredit" variant="outline" as-child>
                        <Link :href="`/invoices/${invoice.id}/credit-notes/create`">
                            <FileMinus class="mr-2 h-4 w-4" /> Credit Note
                        </Link>
                    </Button>
                    <Button v-if="canVoid"
                        variant="destructive" @click="voidInvoice">
                        <XCircle class="mr-2 h-4 w-4" /> Void
                    </Button>
                </div>
            </div>

            <ZraQueueNotice v-if="!invoice.zra_submitted_at" :queue="zraQueue" />
            <ZraMissingCodes v-if="zraCodes" :key="zraCodes.lines.map(l => l.id).join()" :panel="zraCodes" document="invoice" :url="(line) => `/invoices/${invoice.id}/items/${line}/zra-code`" />

            <!-- Invoice document -->
            <Card>
                <CardContent class="p-8 space-y-8">

                    <!-- Header: from / to -->
                    <div class="flex justify-between">
                        <div class="space-y-0.5">
                            <p class="font-bold text-lg">{{ company.name }}</p>
                            <p v-if="company.address" class="text-sm text-muted-foreground">{{ company.address }}{{ company.city ? ', ' + company.city : '' }}</p>
                            <p v-if="company.tpin" class="text-sm text-muted-foreground">TPIN: {{ company.tpin }}</p>
                            <p v-if="company.vat_number" class="text-sm text-muted-foreground">VAT: {{ company.vat_number }}</p>
                            <p v-if="company.email" class="text-sm text-muted-foreground">{{ company.email }}</p>
                        </div>
                        <div class="text-right space-y-0.5">
                            <p class="text-3xl font-bold text-primary">INVOICE</p>
                            <p class="font-mono font-semibold">{{ invoice.invoice_number }}</p>
                            <p class="text-sm text-muted-foreground">Issued: {{ new Date(invoice.issue_date).toLocaleDateString('en-ZM', { day:'numeric', month:'long', year:'numeric' }) }}</p>
                            <p class="text-sm" :class="invoice.status === 'overdue' ? 'text-destructive font-medium' : 'text-muted-foreground'">
                                Due: {{ new Date(invoice.due_date).toLocaleDateString('en-ZM', { day:'numeric', month:'long', year:'numeric' }) }}
                            </p>
                            <p v-if="invoice.reference" class="text-sm text-muted-foreground">Ref: {{ invoice.reference }}</p>
                        </div>
                    </div>

                    <!-- Bill to -->
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-muted-foreground mb-1">Bill To</p>
                        <p class="font-semibold">{{ invoice.contact.name }}</p>
                        <p v-if="invoice.contact.address" class="text-sm text-muted-foreground">{{ invoice.contact.address }}</p>
                        <p v-if="invoice.contact.tpin" class="text-sm text-muted-foreground">TPIN: {{ invoice.contact.tpin }}</p>
                        <p v-if="invoice.contact.email" class="text-sm text-muted-foreground">{{ invoice.contact.email }}</p>
                    </div>

                    <!-- Line items table -->
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b text-left text-muted-foreground">
                                <th class="pb-2 font-medium">Description</th>
                                <th class="pb-2 font-medium text-right w-16">Qty</th>
                                <th class="pb-2 font-medium text-right w-28">Unit Price</th>
                                <th class="pb-2 font-medium text-right w-20">Disc%</th>
                                <th class="pb-2 font-medium text-right w-24">Tax</th>
                                <th class="pb-2 font-medium text-right w-28">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in invoice.items" :key="item.id" class="border-b last:border-0">
                                <td class="py-2">
                                    {{ item.description }}
                                    <span v-if="item.account" class="block text-xs text-muted-foreground">{{ item.account.code }} — {{ item.account.name }}</span>
                                </td>
                                <td class="py-2 text-right">{{ item.quantity }}</td>
                                <td class="py-2 text-right">{{ fmt(item.unit_price) }}</td>
                                <td class="py-2 text-right text-muted-foreground">
                                    {{ Number(item.discount_percent) > 0 ? item.discount_percent + '%' : '—' }}
                                </td>
                                <td class="py-2 text-right text-muted-foreground">
                                    {{ item.tax_rate ? item.tax_rate.name : '—' }}
                                </td>
                                <td class="py-2 text-right font-medium">ZMW {{ fmt(item.total) }}</td>
                            </tr>
                        </tbody>
                    </table>

                    <!-- Totals -->
                    <div class="flex justify-end">
                        <dl class="w-64 space-y-1.5 text-sm">
                            <div class="flex justify-between">
                                <dt class="text-muted-foreground">Subtotal</dt>
                                <dd>ZMW {{ fmt(invoice.subtotal) }}</dd>
                            </div>
                            <div class="flex justify-between">
                                <dt class="text-muted-foreground">VAT</dt>
                                <dd>ZMW {{ fmt(invoice.tax_amount) }}</dd>
                            </div>
                            <div v-if="Number(invoice.discount_amount) > 0" class="flex justify-between">
                                <dt class="text-muted-foreground">Discount</dt>
                                <dd class="text-red-600">− ZMW {{ fmt(invoice.discount_amount) }}</dd>
                            </div>
                            <Separator />
                            <div class="flex justify-between font-bold text-base">
                                <dt>Total</dt>
                                <dd>ZMW {{ fmt(invoice.total) }}</dd>
                            </div>
                            <div v-if="Number(invoice.amount_paid) > 0" class="flex justify-between text-green-600">
                                <dt>Paid</dt>
                                <dd>ZMW {{ fmt(invoice.amount_paid) }}</dd>
                            </div>
                            <div v-if="Number(invoice.amount_credited) > 0" class="flex justify-between text-muted-foreground">
                                <dt>Credited</dt>
                                <dd>− ZMW {{ fmt(invoice.amount_credited) }}</dd>
                            </div>
                            <div v-if="Number(invoice.amount_due) > 0" class="flex justify-between font-semibold text-amber-600">
                                <dt>Amount Due</dt>
                                <dd>ZMW {{ fmt(invoice.amount_due) }}</dd>
                            </div>
                        </dl>
                    </div>

                    <!-- ZRA Smart Invoice receipt data -->
                    <div v-if="invoice.zra_submitted_at" class="border rounded-md p-4 bg-muted/40 text-sm space-y-1">
                        <p class="font-semibold text-xs uppercase tracking-wider text-muted-foreground mb-2">ZRA Smart Invoice</p>
                        <div class="grid grid-cols-2 gap-x-4 gap-y-1">
                            <span class="text-muted-foreground">Receipt No.</span>
                            <span class="font-mono">{{ invoice.zra_rcpt_no }}</span>
                            <span class="text-muted-foreground">SDC ID</span>
                            <span class="font-mono">{{ invoice.zra_sdc_id }}</span>
                            <span class="text-muted-foreground">MRC No.</span>
                            <span class="font-mono">{{ invoice.zra_mrc_no }}</span>
                        </div>
                        <p class="text-xs text-muted-foreground mt-2 break-all">
                            <span class="font-medium">Signature: </span>{{ invoice.zra_rcpt_sign }}
                        </p>
                        <img v-if="zraQr" :src="zraQr" alt="ZRA receipt QR code" class="mt-3 h-28 w-28" />
                    </div>

                    <!-- Payment details -->
                    <div v-if="showPaymentDetails" class="border rounded-md overflow-hidden text-sm">
                        <div class="flex items-center justify-between bg-muted px-4 py-2">
                            <p class="font-semibold text-xs uppercase tracking-wider text-muted-foreground">How to Pay</p>
                            <p class="text-xs text-muted-foreground">Reference: <span class="font-mono font-medium text-foreground">{{ invoice.invoice_number }}</span></p>
                        </div>
                        <div class="p-4 space-y-3">
                            <div v-if="bankRows.length || momoRows.length" class="grid sm:grid-cols-2 gap-4">
                                <div v-if="bankRows.length">
                                    <p class="text-xs font-semibold uppercase tracking-wider text-orange-500 mb-1">Bank Transfer</p>
                                    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-0.5">
                                        <template v-for="[label, value] in bankRows" :key="label">
                                            <dt class="text-muted-foreground">{{ label }}</dt>
                                            <dd class="font-medium">{{ value }}</dd>
                                        </template>
                                    </dl>
                                </div>
                                <div v-if="momoRows.length">
                                    <p class="text-xs font-semibold uppercase tracking-wider text-orange-500 mb-1">Mobile Money</p>
                                    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-0.5">
                                        <template v-for="[label, value] in momoRows" :key="label">
                                            <dt class="text-muted-foreground">{{ label }}</dt>
                                            <dd class="font-medium">{{ value }}</dd>
                                        </template>
                                    </dl>
                                </div>
                            </div>
                            <p v-if="company.payment_instructions" class="text-muted-foreground whitespace-pre-line">{{ company.payment_instructions }}</p>
                        </div>
                    </div>

                    <!-- Notes / Footer -->
                    <div v-if="invoice.notes || invoice.footer" class="space-y-2 text-sm text-muted-foreground border-t pt-4">
                        <p v-if="invoice.notes" class="whitespace-pre-line"><span class="font-medium text-foreground">Notes:</span> {{ invoice.notes }}</p>
                        <p v-if="invoice.footer" class="whitespace-pre-line">{{ invoice.footer }}</p>
                    </div>
                </CardContent>
            </Card>

            <!-- Credit notes against this invoice -->
            <Card v-if="creditNotes.length">
                <CardContent class="p-6">
                    <p class="font-semibold text-xs uppercase tracking-wider text-muted-foreground mb-3">Credit Notes</p>
                    <table class="w-full text-sm">
                        <tbody>
                            <tr v-for="note in creditNotes" :key="note.id" class="border-b last:border-0">
                                <td class="py-2">
                                    <Link :href="`/credit-notes/${note.id}`" class="font-mono font-medium text-primary hover:underline">
                                        {{ note.credit_note_number }}
                                    </Link>
                                </td>
                                <td class="py-2 text-muted-foreground">
                                    {{ new Date(note.issue_date).toLocaleDateString('en-ZM', { day:'numeric', month:'short', year:'numeric' }) }}
                                </td>
                                <td class="py-2">
                                    <Badge :variant="note.zra_submitted_at ? 'default' : 'outline'">
                                        {{ note.zra_submitted_at ? 'On ZRA' : 'Not on ZRA' }}
                                    </Badge>
                                </td>
                                <td class="py-2 text-right font-medium">ZMW {{ fmt(note.total) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
        <Dialog v-model:open="paying">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Issue and record payment</DialogTitle>
                    <DialogDescription>
                        Issues invoice {{ invoice.invoice_number }} and records the payment against it, so the invoice reaches ZRA with
                        the way it was paid.
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="issueAndPay">
                    <div class="grid grid-cols-2 gap-4">
                        <div class="space-y-1.5">
                            <Label for="pay-amount">Amount received</Label>
                            <Input id="pay-amount" v-model.number="payForm.amount" type="number" step="0.01" min="0.01" :max="Number(invoice.total)" />
                            <InputError :message="payForm.errors.amount" />
                        </div>
                        <div class="space-y-1.5">
                            <Label for="pay-date">Date</Label>
                            <Input id="pay-date" v-model="payForm.payment_date" type="date" />
                            <InputError :message="payForm.errors.payment_date" />
                        </div>
                    </div>
                    <div class="space-y-1.5">
                        <Label for="pay-method">Paid by</Label>
                        <select id="pay-method" v-model="payForm.method"
                            class="flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring">
                            <option v-for="[value, label] in methods" :key="value" :value="value">{{ label }}</option>
                        </select>
                        <InputError :message="payForm.errors.method" />
                    </div>
                    <div class="space-y-1.5">
                        <Label for="pay-account">Received into</Label>
                        <select id="pay-account" v-model="payForm.deposit_account_id"
                            class="flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring">
                            <option v-for="a in bankAccounts" :key="a.id" :value="a.id">{{ a.code }} — {{ a.name }}</option>
                        </select>
                        <InputError :message="payForm.errors.deposit_account_id" />
                    </div>
                    <div class="space-y-1.5">
                        <Label for="pay-ref">Reference <span class="text-muted-foreground">(optional)</span></Label>
                        <Input id="pay-ref" v-model="payForm.reference" placeholder="Receipt or transaction number" />
                    </div>
                    <p v-if="payForm.amount < Number(invoice.total)" class="text-xs text-muted-foreground">
                        Less than the total: the rest stays owing, and ZRA is told the sale was part cash, part credit.
                    </p>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="paying = false">Cancel</Button>
                        <Button type="submit" :disabled="payForm.processing">Issue and record payment</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
