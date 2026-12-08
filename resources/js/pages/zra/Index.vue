<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { AlertCircle, CheckCircle2, Copy, Download, RefreshCw, XCircle } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Separator } from '@/components/ui/separator';
import AppLayout from '@/layouts/AppLayout.vue';

interface Company {
    name: string;
    tpin: string | null;
    vsdc_mode: 'direct' | 'bridge';
    vsdc_url: string | null;
    vsdc_bhf_id: string | null;
    vsdc_dvc_srl_no: string | null;
    vsdc_initialized: boolean;
    vsdc_sdc_id: string | null;
    vsdc_mrc_no: string | null;
    vsdc_status: string | null;
    vsdc_last_seen_at: string | null;
    zra_auto_submit: boolean;
}

interface Failure {
    id: number;
    kind: string;
    reference: string | null;
    error: string | null;
    attempts: number;
    completed_at: string | null;
}

interface Bridge {
    has_token: boolean;
    online: boolean;
    seen_at: string | null;
    version: string | null;
    host: string | null;
    mode: 'log' | 'sandbox' | 'live' | null;
    server_url: string;
    download_available: boolean;
    setup_code_expires_at: string | null;
    queue: { queued: number; delivering: number; failed: number; logged: number; succeeded_today: number };
    recent_failures: Failure[];
}

interface CodeLists {
    codes_synced_at: string | null;
    item_classes_synced_at: string | null;
    codes: number;
    item_classes: number;
    waiting: boolean;
}

interface StockReport { sar_no: number; type: string; date: string; remark: string | null; reported_at: string | null; status: string }

interface Stock { reported: number; waiting: number; products: number; unclassified: number; recent: StockReport[] }

interface BranchData {
    synced_at: string | null;
    branches: { bhf_id: string; bhf_nm: string | null; bhf_stts_cd: string | null; hq: boolean; location: string | null; mgr_nm: string | null }[];
    items: { registered: number; confirmed: number };
    received: { cust_tpin: string | null; sar_no: number; ocrn_dt: string | null; tot_item_cnt: number; tot_amt: string; remark: string | null }[];
    waiting: boolean;
}

const props = defineProps<{
    company: Company; bridge: Bridge | null; canManage: boolean; newSetupCode: string | null;
    codeLists: CodeLists; stock: Stock; branchData: BranchData; incoming: { purchases: number; imports: number };
}>();

const modeLabels: Record<string, string> = { log: 'Log only', sandbox: 'Sandbox', live: 'Live' };

const form = useForm({
    vsdc_url:        props.company.vsdc_url        ?? '',
    vsdc_bhf_id:     props.company.vsdc_bhf_id     ?? '',
    vsdc_dvc_srl_no: props.company.vsdc_dvc_srl_no ?? '',
});

const usesBridge = computed(() => props.company.vsdc_mode === 'bridge');

const canInitialize = computed(() =>
    props.canManage && !!props.company.vsdc_bhf_id && (usesBridge.value ? !!props.bridge?.has_token : !!props.company.vsdc_url),
);

const copied = ref(false);

async function copyCode(code: string) {
    await navigator.clipboard.writeText(code);
    copied.value = true;
    setTimeout(() => (copied.value = false), 2000);
}

function fmtDate(iso: string | null) {
    return iso ? new Date(iso).toLocaleString() : '—';
}

function save() {
    form.put('/zra', { preserveScroll: true });
}

function initialize() {
    const message = usesBridge.value
        ? 'Send the initialization request to your VSDC through the bridge?'
        : 'Send the initialization request to your VSDC now?';

    if (confirm(message)) {
        router.post('/settings/vsdc/initialize', {}, { preserveScroll: true });
    }
}

function retryFailed() {
    router.post('/zra/bridge/retry', {}, { preserveScroll: true });
}

function resendLogged() {
    if (props.bridge?.mode === 'log' && !confirm('The bridge is still in Log only mode, so these will only be logged again. Resend anyway?')) {
        return;
    }

    router.post('/zra/bridge/resend-logged', {}, { preserveScroll: true });
}

function syncCodes() {
    router.post('/zra/codes/sync', {}, { preserveScroll: true });
}

function setAutoSubmit(on: boolean) {
    router.post('/zra/auto-submit', { on }, { preserveScroll: true });
}

function reportStock() {
    router.post('/zra/stock/report', {}, { preserveScroll: true });
}

function syncBranchData() {
    router.post('/zra/branch-data/sync', {}, { preserveScroll: true });
}

function issueSetupCode() {
    if (props.bridge?.has_token && !confirm('A setup code is only needed to set up the bridge on a computer. Using it disconnects the computer set up before. Continue?')) {
        return;
    }

    router.post('/zra/bridge/setup-code', {}, { preserveScroll: true });
}
</script>

<template>
    <Head title="ZRA Smart Invoice" />
    <AppLayout>
        <div class="flex max-w-3xl flex-col gap-6 p-6">
            <div>
                <h1 class="text-2xl font-bold">ZRA Smart Invoice</h1>
                <p class="mt-0.5 text-sm text-muted-foreground">
                    Your connection to ZRA through the VSDC (Virtual Sales Data Controller).
                    <template v-if="company.tpin"> TPIN: <span class="font-mono">{{ company.tpin }}</span></template>
                </p>
            </div>

            <p v-if="!canManage" class="rounded-md bg-muted/50 px-4 py-2 text-sm text-muted-foreground">
                Only the company owner or an admin can change these settings.
            </p>

            <!-- Status banner -->
            <div v-if="company.vsdc_initialized"
                class="flex items-center gap-3 rounded-lg border px-4 py-3 text-sm"
                :class="company.vsdc_status === 'offline'
                    ? 'border-red-200 bg-red-50 text-red-800 dark:border-red-800 dark:bg-red-950 dark:text-red-200'
                    : 'border-green-200 bg-green-50 text-green-800 dark:border-green-800 dark:bg-green-950 dark:text-green-200'">
                <XCircle v-if="company.vsdc_status === 'offline'" class="h-4 w-4 shrink-0" />
                <CheckCircle2 v-else class="h-4 w-4 shrink-0" />
                <span>
                    Device initialized, ready to send invoices to ZRA
                    <template v-if="company.vsdc_last_seen_at"> · Last answer {{ fmtDate(company.vsdc_last_seen_at) }}</template>
                </span>
            </div>
            <div v-else class="flex items-center gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                <AlertCircle class="h-4 w-4 shrink-0" />
                <span v-if="usesBridge">Not initialized yet. Save your Branch ID, set up the bridge on the computer that runs the VSDC (below), then click <strong>Initialize device</strong>.</span>
                <span v-else>Not initialized yet. Save your VSDC address and Branch ID, then click <strong>Initialize device</strong>.</span>
            </div>

            <!-- Device settings -->
            <Card>
                <CardHeader>
                    <CardTitle>Device</CardTitle>
                    <CardDescription>
                        <template v-if="usesBridge">Your VSDC is reached through the CloudOne VSDC Bridge on your own computer. Its address is set on that computer.</template>
                        <template v-else>CloudOne calls your VSDC directly at the address below.</template>
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="space-y-4" @submit.prevent="save">
                        <div v-if="!usesBridge" class="space-y-2">
                            <Label for="vsdc_url">VSDC address <span class="text-destructive">*</span></Label>
                            <Input id="vsdc_url" v-model="form.vsdc_url" placeholder="http://192.168.1.x:8080" :disabled="!canManage" />
                            <p class="text-xs text-muted-foreground">The VSDC's base address, reachable from the internet. If your VSDC runs on your own PC, ask CloudOne support to connect it through the bridge instead.</p>
                            <InputError :message="form.errors.vsdc_url" />
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <div class="space-y-2">
                                <Label for="vsdc_bhf_id">Branch ID <span class="text-destructive">*</span></Label>
                                <Input id="vsdc_bhf_id" v-model="form.vsdc_bhf_id" placeholder="000" maxlength="3" class="font-mono" :disabled="!canManage" />
                                <InputError :message="form.errors.vsdc_bhf_id" />
                            </div>
                            <div class="space-y-2">
                                <Label for="vsdc_dvc_srl_no">Device serial no.</Label>
                                <Input id="vsdc_dvc_srl_no" v-model="form.vsdc_dvc_srl_no" placeholder="e.g. SN12345678" class="font-mono" :disabled="!canManage" />
                                <InputError :message="form.errors.vsdc_dvc_srl_no" />
                            </div>
                        </div>

                        <div v-if="canManage" class="flex justify-end">
                            <Button type="submit" :disabled="form.processing">
                                {{ form.processing ? 'Saving…' : 'Save' }}
                            </Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <!-- Bridge -->
            <Card v-if="bridge">
                <CardHeader>
                    <CardTitle class="flex items-center gap-2">
                        VSDC Bridge
                        <span class="inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium"
                            :class="bridge.online ? 'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-200' : 'bg-muted text-muted-foreground'">
                            <span class="h-1.5 w-1.5 rounded-full" :class="bridge.online ? 'bg-green-500' : 'bg-gray-400'" />
                            {{ bridge.online ? 'Online' : bridge.seen_at ? 'Offline' : 'Not set up yet' }}
                        </span>
                    </CardTitle>
                    <CardDescription>A small program on the computer that runs your VSDC. It passes your invoices from CloudOne to the VSDC.</CardDescription>
                </CardHeader>
                <CardContent class="space-y-5">
                    <div v-if="bridge.seen_at" class="grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
                        <div>
                            <p class="mb-1 text-xs text-muted-foreground">Mode</p>
                            <p class="font-medium">
                                <span v-if="bridge.mode" class="rounded px-1.5 py-0.5 text-xs font-semibold"
                                    :class="bridge.mode === 'live' ? 'bg-green-100 text-green-800' : bridge.mode === 'sandbox' ? 'bg-blue-100 text-blue-800' : 'bg-amber-100 text-amber-800'">
                                    {{ modeLabels[bridge.mode] }}
                                </span>
                                <span v-else>—</span>
                            </p>
                        </div>
                        <div>
                            <p class="mb-1 text-xs text-muted-foreground">Last seen</p>
                            <p class="font-medium">{{ fmtDate(bridge.seen_at) }}</p>
                        </div>
                        <div>
                            <p class="mb-1 text-xs text-muted-foreground">Computer</p>
                            <p class="font-mono font-medium">{{ bridge.host ?? '—' }}</p>
                        </div>
                        <div>
                            <p class="mb-1 text-xs text-muted-foreground">Version</p>
                            <p class="font-mono font-medium">{{ bridge.version ?? '—' }}</p>
                        </div>
                    </div>

                    <p v-if="bridge.mode === 'log'" class="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:bg-amber-950 dark:text-amber-100">
                        The bridge is in <strong>Log only</strong> mode: invoices reach your computer and are written to its log, but nothing is sent to ZRA.
                        When you're ready, open <em>CloudOne VSDC Bridge</em> from the Start menu on that computer and choose Sandbox or Live.
                    </p>

                    <!-- Setup -->
                    <div v-if="canManage" class="space-y-3 rounded-lg border p-4">
                        <p class="text-sm font-medium">{{ bridge.has_token ? 'Set up on another computer' : 'Set up the bridge' }}</p>
                        <ol class="list-decimal space-y-1 pl-5 text-sm text-muted-foreground">
                            <li>Download the installer on, or copy it to, the computer that runs your VSDC.</li>
                            <li>Double-click it and click <strong>Yes</strong> when Windows asks for permission.</li>
                            <li>A setup page opens in your browser: click <strong>Connect</strong>, choose <strong>Log only</strong> to start, then <strong>Install</strong>.</li>
                        </ol>
                        <div class="flex flex-wrap items-center gap-2">
                            <a v-if="bridge.download_available" href="/zra/bridge/installer">
                                <Button><Download class="mr-2 h-4 w-4" /> Download installer</Button>
                            </a>
                            <span v-else class="text-xs text-muted-foreground">The installer isn't available yet. Please contact CloudOne support.</span>
                            <Button variant="outline" @click="issueSetupCode">Get a setup code</Button>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            Each installer or code works once, within 7 days, and replaces any earlier unused one.
                            Using it disconnects any computer set up before.
                            If Windows says <em>“Windows protected your PC”</em>, click <em>More info → Run anyway</em>.
                            <template v-if="bridge.setup_code_expires_at"> An unused code is valid until {{ fmtDate(bridge.setup_code_expires_at) }}.</template>
                        </p>

                        <div v-if="newSetupCode" class="flex flex-wrap items-center gap-3 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
                            <span>Setup code:</span>
                            <code class="text-lg font-bold tracking-widest">{{ newSetupCode }}</code>
                            <Button size="sm" variant="outline" @click="copyCode(newSetupCode)">
                                <Copy class="mr-1 h-3.5 w-3.5" /> {{ copied ? 'Copied' : 'Copy' }}
                            </Button>
                            <span class="text-xs">CloudOne address: <code>{{ bridge.server_url }}</code></span>
                        </div>
                    </div>

                    <Separator />

                    <!-- Queue -->
                    <div class="space-y-3">
                        <div class="flex items-center justify-between">
                            <p class="text-sm font-medium">Invoices and bills sent through the bridge</p>
                            <div v-if="canManage" class="flex gap-2">
                                <Button v-if="bridge.queue.logged > 0" size="sm" variant="outline" @click="resendLogged">
                                    <RefreshCw class="mr-1 h-3.5 w-3.5" /> Resend logged
                                </Button>
                                <Button v-if="bridge.queue.failed > 0" size="sm" variant="outline" @click="retryFailed">
                                    <RefreshCw class="mr-1 h-3.5 w-3.5" /> Retry failed
                                </Button>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-3 text-center text-sm sm:grid-cols-5">
                            <div class="rounded-md border p-2">
                                <p class="text-lg font-semibold">{{ bridge.queue.queued }}</p>
                                <p class="text-xs text-muted-foreground">Waiting</p>
                            </div>
                            <div class="rounded-md border p-2">
                                <p class="text-lg font-semibold">{{ bridge.queue.delivering }}</p>
                                <p class="text-xs text-muted-foreground">Being sent</p>
                            </div>
                            <div class="rounded-md border p-2" :class="bridge.queue.failed ? 'border-red-300 text-red-700 dark:text-red-300' : ''">
                                <p class="text-lg font-semibold">{{ bridge.queue.failed }}</p>
                                <p class="text-xs text-muted-foreground">Failed</p>
                            </div>
                            <div class="rounded-md border p-2" :class="bridge.queue.logged ? 'border-amber-300 text-amber-700 dark:text-amber-300' : ''">
                                <p class="text-lg font-semibold">{{ bridge.queue.logged }}</p>
                                <p class="text-xs text-muted-foreground">Logged only</p>
                            </div>
                            <div class="rounded-md border p-2">
                                <p class="text-lg font-semibold">{{ bridge.queue.succeeded_today }}</p>
                                <p class="text-xs text-muted-foreground">Sent today</p>
                            </div>
                        </div>

                        <table v-if="bridge.recent_failures.length" class="w-full text-xs">
                            <thead>
                                <tr class="border-b text-left text-muted-foreground">
                                    <th class="py-1.5 font-medium">Document</th>
                                    <th class="py-1.5 font-medium">Error</th>
                                    <th class="py-1.5 text-right font-medium">Attempts</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="f in bridge.recent_failures" :key="f.id" class="border-b align-top last:border-0">
                                    <td class="whitespace-nowrap py-1.5 pr-3">
                                        <span class="capitalize">{{ f.kind.replaceAll('_', ' ') }}</span>
                                        <span v-if="f.reference" class="ml-1 font-mono">{{ f.reference }}</span>
                                    </td>
                                    <td class="break-all py-1.5 pr-3 text-red-700 dark:text-red-300">{{ f.error }}</td>
                                    <td class="py-1.5 text-right">{{ f.attempts }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </CardContent>
            </Card>

            <!-- Initialization -->
            <Card>
                <CardHeader>
                    <CardTitle>Device initialization</CardTitle>
                    <CardDescription>Registers CloudOne with your VSDC. ZRA returns an SDC ID and MRC number, which appear on your invoices.</CardDescription>
                </CardHeader>
                <CardContent class="space-y-4">
                    <template v-if="company.vsdc_initialized">
                        <div class="grid grid-cols-2 gap-4 text-sm">
                            <div>
                                <p class="mb-1 text-xs text-muted-foreground">SDC ID</p>
                                <p class="font-mono font-medium">{{ company.vsdc_sdc_id ?? '—' }}</p>
                            </div>
                            <div>
                                <p class="mb-1 text-xs text-muted-foreground">MRC number</p>
                                <p class="font-mono font-medium">{{ company.vsdc_mrc_no ?? '—' }}</p>
                            </div>
                        </div>
                        <Separator />
                    </template>
                    <div class="flex items-center justify-between gap-4">
                        <p class="text-sm text-muted-foreground">
                            <template v-if="company.vsdc_initialized">Initialize again only if the device was reset or replaced.</template>
                            <template v-else-if="usesBridge">The bridge passes the request to your VSDC. The SDC ID shows here once the VSDC has answered.</template>
                            <template v-else>Initialize the device to start sending invoices to ZRA.</template>
                        </p>
                        <Button v-if="canManage"
                            :variant="company.vsdc_initialized ? 'outline' : 'default'"
                            :disabled="!canInitialize"
                            @click="initialize">
                            {{ company.vsdc_initialized ? 'Initialize again' : 'Initialize device' }}
                        </Button>
                    </div>
                    <InputError :message="($page.props.errors as Record<string, string>).vsdc" />
                </CardContent>
            </Card>

            <!-- ZRA code lists -->
            <Card>
                <CardHeader>
                    <CardTitle>Sending documents to ZRA</CardTitle>
                    <CardDescription>
                        When on, an invoice is sent to ZRA as soon as it is issued, and a bill as soon as it is approved. A document ZRA
                        cannot take yet is still issued, and the reason is shown; send it later with Submit to ZRA.
                    </CardDescription>
                </CardHeader>
                <CardContent class="flex items-center justify-between gap-4">
                    <p class="text-sm">
                        <template v-if="company.zra_auto_submit"><span class="font-medium">Automatic</span>: issued invoices and approved bills go straight to ZRA.</template>
                        <template v-else><span class="font-medium">Manual</span>: use Submit to ZRA on each invoice and bill.</template>
                    </p>
                    <Button v-if="canManage" variant="outline" @click="setAutoSubmit(!company.zra_auto_submit)">
                        {{ company.zra_auto_submit ? 'Switch to manual' : 'Send automatically' }}
                    </Button>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>ZRA code lists</CardTitle>
                    <CardDescription>
                        ZRA's item classifications and standard codes (such as credit note reasons), fetched from your VSDC.
                        Once fetched, invoices are checked against them before they are sent.
                    </CardDescription>
                </CardHeader>
                <CardContent class="space-y-4">
                    <div class="grid grid-cols-2 gap-4 text-sm">
                        <div>
                            <p class="mb-1 text-xs text-muted-foreground">Item classifications</p>
                            <p class="font-medium">{{ codeLists.item_classes.toLocaleString() }}</p>
                            <p class="text-xs text-muted-foreground">Last fetched {{ fmtDate(codeLists.item_classes_synced_at) }}</p>
                        </div>
                        <div>
                            <p class="mb-1 text-xs text-muted-foreground">Standard codes</p>
                            <p class="font-medium">{{ codeLists.codes.toLocaleString() }}</p>
                            <p class="text-xs text-muted-foreground">Last fetched {{ fmtDate(codeLists.codes_synced_at) }}</p>
                        </div>
                    </div>
                    <Separator />
                    <div class="flex items-center justify-between gap-4">
                        <p class="text-sm text-muted-foreground">
                            <template v-if="codeLists.waiting">Waiting for the VSDC bridge to fetch the lists from ZRA.</template>
                            <template v-else-if="!company.vsdc_initialized">Initialize the device first.</template>
                            <template v-else-if="!codeLists.item_classes_synced_at">Fetch the lists before sending your first invoice.</template>
                            <template v-else>Refresh now and then: only changes since the last fetch are downloaded.</template>
                        </p>
                        <Button v-if="canManage" variant="outline"
                            :disabled="!company.vsdc_initialized || codeLists.waiting"
                            @click="syncCodes">
                            {{ codeLists.item_classes_synced_at ? 'Refresh from ZRA' : 'Fetch from ZRA' }}
                        </Button>
                    </div>
                    <InputError :message="($page.props.errors as Record<string, string>).zra_codes" />
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Stock reported to ZRA</CardTitle>
                    <CardDescription>
                        Every stock movement of an inventory product with a ZRA classification is reported to ZRA, with the quantity left,
                        every few minutes. A product's first report is the stock it holds at that moment.
                    </CardDescription>
                </CardHeader>
                <CardContent class="space-y-4">
                    <div class="grid grid-cols-3 gap-4 text-sm">
                        <div>
                            <p class="mb-1 text-xs text-muted-foreground">Products reported</p>
                            <p class="font-medium">{{ stock.products }}</p>
                        </div>
                        <div>
                            <p class="mb-1 text-xs text-muted-foreground">Stock documents reported</p>
                            <p class="font-medium">{{ stock.reported }}</p>
                        </div>
                        <div>
                            <p class="mb-1 text-xs text-muted-foreground">Waiting</p>
                            <p class="font-medium">{{ stock.waiting }}</p>
                        </div>
                    </div>
                    <p v-if="stock.unclassified" class="text-sm text-amber-700 dark:text-amber-400">
                        {{ stock.unclassified }} inventory product(s) have no ZRA classification, so their stock is not reported yet.
                    </p>
                    <table v-if="stock.recent.length" class="w-full text-sm">
                        <thead>
                            <tr class="border-b text-left text-xs text-muted-foreground">
                                <th class="pb-2 font-medium">No.</th>
                                <th class="pb-2 font-medium">Type</th>
                                <th class="pb-2 font-medium">Date</th>
                                <th class="pb-2 font-medium">Document</th>
                                <th class="pb-2 font-medium">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in stock.recent" :key="r.sar_no" class="border-b last:border-0">
                                <td class="py-1.5 font-mono">{{ r.sar_no }}</td>
                                <td class="py-1.5">{{ r.type }}</td>
                                <td class="py-1.5">{{ r.date }}</td>
                                <td class="py-1.5 text-muted-foreground">{{ r.remark }}</td>
                                <td class="py-1.5 capitalize" :class="r.status === 'failed' ? 'text-destructive' : ''">{{ r.status }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <Separator />
                    <div class="flex items-center justify-between gap-4">
                        <p class="text-sm text-muted-foreground">
                            <template v-if="!company.vsdc_initialized">Initialize the device first.</template>
                            <template v-else>Stock is reported automatically. Report now to send it straight away.</template>
                        </p>
                        <Button v-if="canManage" variant="outline" :disabled="!company.vsdc_initialized" @click="reportStock">
                            Report stock now
                        </Button>
                    </div>
                    <InputError :message="($page.props.errors as Record<string, string>).zra_stock" />
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Purchases and imports from ZRA</CardTitle>
                    <CardDescription>
                        Sales other taxpayers reported with you as the buyer, and goods customs cleared for you. Accept or reject each one.
                    </CardDescription>
                </CardHeader>
                <CardContent class="flex items-center justify-between gap-4">
                    <p class="text-sm">
                        <span class="font-medium">{{ incoming.purchases }}</span> purchase(s) and
                        <span class="font-medium">{{ incoming.imports }}</span> imported item(s) waiting for your answer.
                    </p>
                    <Link href="/zra/incoming"><Button variant="outline">Review</Button></Link>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Your branch on ZRA</CardTitle>
                    <CardDescription>
                        What ZRA holds for your company: its branches, the items registered for this branch, and stock other
                        taxpayers reported to it.
                    </CardDescription>
                </CardHeader>
                <CardContent class="space-y-4">
                    <div class="grid grid-cols-2 gap-4 text-sm">
                        <div>
                            <p class="mb-1 text-xs text-muted-foreground">Items registered from CloudOne</p>
                            <p class="font-medium">{{ branchData.items.registered }}</p>
                        </div>
                        <div>
                            <p class="mb-1 text-xs text-muted-foreground">Confirmed in ZRA's list</p>
                            <p class="font-medium">{{ branchData.items.confirmed }}</p>
                        </div>
                    </div>
                    <table v-if="branchData.branches.length" class="w-full text-sm">
                        <thead>
                            <tr class="border-b text-left text-xs text-muted-foreground">
                                <th class="pb-2 font-medium">Branch</th>
                                <th class="pb-2 font-medium">Name</th>
                                <th class="pb-2 font-medium">Location</th>
                                <th class="pb-2 font-medium">Manager</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="b in branchData.branches" :key="b.bhf_id" class="border-b last:border-0">
                                <td class="py-1.5 font-mono">{{ b.bhf_id }}<span v-if="b.hq" class="ml-1 text-xs text-muted-foreground">(head office)</span></td>
                                <td class="py-1.5">{{ b.bhf_nm }}</td>
                                <td class="py-1.5 text-muted-foreground">{{ b.location }}</td>
                                <td class="py-1.5 text-muted-foreground">{{ b.mgr_nm }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <div v-if="branchData.received.length">
                        <p class="mb-2 text-xs font-semibold uppercase tracking-wider text-muted-foreground">Stock reported to you by others</p>
                        <table class="w-full text-sm">
                            <tbody>
                                <tr v-for="s in branchData.received" :key="`${s.cust_tpin}-${s.sar_no}`" class="border-b last:border-0">
                                    <td class="py-1.5">{{ s.ocrn_dt?.slice(0, 10) }}</td>
                                    <td class="py-1.5 font-mono">TPIN {{ s.cust_tpin }}</td>
                                    <td class="py-1.5">{{ s.tot_item_cnt }} item(s)</td>
                                    <td class="py-1.5 text-right">ZMW {{ Number(s.tot_amt).toLocaleString('en-ZM', { minimumFractionDigits: 2 }) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <Separator />
                    <div class="flex items-center justify-between gap-4">
                        <p class="text-sm text-muted-foreground">
                            <template v-if="branchData.waiting">Waiting for the VSDC bridge to fetch them from ZRA.</template>
                            <template v-else-if="!company.vsdc_initialized">Initialize the device first.</template>
                            <template v-else>Last fetched {{ fmtDate(branchData.synced_at) }}. Only changes since then are downloaded.</template>
                        </p>
                        <Button v-if="canManage" variant="outline" :disabled="!company.vsdc_initialized || branchData.waiting" @click="syncBranchData">
                            Fetch from ZRA
                        </Button>
                    </div>
                    <InputError :message="($page.props.errors as Record<string, string>).zra_branch_data" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
