<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { AlertCircle, CheckCircle2, Copy, Download, RefreshCw, XCircle } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Separator } from '@/components/ui/separator';
import AdminLayout from '@/layouts/admin/AdminLayout.vue';
import * as adminCompanies from '@/routes/admin/companies';
import * as adminCompaniesVsdc from '@/routes/admin/companies/vsdc';

interface Company {
    id: number;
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
    token_hint: string | null;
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

const props = defineProps<{ company: Company; bridge: Bridge; newBridgeToken: string | null; newSetupCode: string | null }>();

const modeLabels: Record<string, string> = { log: 'Log only', sandbox: 'Sandbox', live: 'Live' };
const showAdvanced = ref(false);

const form = useForm({
    vsdc_mode:       props.company.vsdc_mode ?? 'direct',
    vsdc_url:        props.company.vsdc_url        ?? '',
    vsdc_bhf_id:     props.company.vsdc_bhf_id     ?? '',
    vsdc_dvc_srl_no: props.company.vsdc_dvc_srl_no ?? '',
});

const usesBridge = computed(() => props.company.vsdc_mode === 'bridge');

const canInitialize = computed(() =>
    !!props.company.vsdc_bhf_id && (usesBridge.value ? props.bridge.has_token : !!props.company.vsdc_url),
);

const installCommand = computed(() =>
    `cloudone-vsdc-bridge.exe install --server ${props.bridge.server_url} --token ${props.newBridgeToken ?? 'cvb_…'} --mode log`,
);

const copied = ref<string | null>(null);

async function copy(text: string, what: string) {
    await navigator.clipboard.writeText(text);
    copied.value = what;
    setTimeout(() => (copied.value = null), 2000);
}

function fmtDate(iso: string | null) {
    return iso ? new Date(iso).toLocaleString() : '—';
}

function save() {
    form.put(adminCompaniesVsdc.update.url(props.company.id), { preserveScroll: true });
}

function initialize() {
    const message = usesBridge.value
        ? 'Queue the initialization request for the bridge agent to send to the VSDC?'
        : 'Send initialization request to the VSDC device now?';

    if (confirm(message)) {
        router.post(adminCompaniesVsdc.initialize.url(props.company.id), {}, { preserveScroll: true });
    }
}

function issueToken() {
    if (props.bridge.has_token && !confirm('Replace the bridge token? The agent currently installed stops working until it is reinstalled with the new token.')) {
        return;
    }

    router.post(adminCompaniesVsdc.bridgeToken.url(props.company.id), {}, { preserveScroll: true });
}

function retryFailed() {
    router.post(adminCompaniesVsdc.retry.url(props.company.id), {}, { preserveScroll: true });
}

function resendLogged() {
    if (props.bridge.mode === 'log' && !confirm('The bridge is still in Log only mode, so these will only be logged again. Resend anyway?')) {
        return;
    }

    router.post(adminCompaniesVsdc.resendLogged.url(props.company.id), {}, { preserveScroll: true });
}

function issueSetupCode() {
    router.post(adminCompaniesVsdc.setupCode.url(props.company.id), {}, { preserveScroll: true });
}
</script>

<template>
    <Head :title="`VSDC — ${company.name}`" />
    <AdminLayout>
        <div class="max-w-3xl space-y-6">
            <div class="flex items-center justify-between">
                <div>
                    <h1 class="text-2xl font-bold">VSDC — {{ company.name }}</h1>
                    <p v-if="company.tpin" class="text-sm text-muted-foreground mt-0.5">TPIN: {{ company.tpin }}</p>
                </div>
                <Button variant="outline" size="sm" @click="router.get(adminCompanies.index.url())">
                    ← Companies
                </Button>
            </div>

            <!-- Status banner -->
            <div v-if="company.vsdc_initialized"
                class="flex items-center gap-3 rounded-lg border px-4 py-3 text-sm"
                :class="company.vsdc_status === 'online'
                    ? 'border-green-200 bg-green-50 text-green-800 dark:border-green-800 dark:bg-green-950 dark:text-green-200'
                    : company.vsdc_status === 'offline'
                        ? 'border-red-200 bg-red-50 text-red-800 dark:border-red-800 dark:bg-red-950 dark:text-red-200'
                        : 'border-amber-200 bg-amber-50 text-amber-800'">
                <CheckCircle2 v-if="company.vsdc_status === 'online'" class="h-4 w-4 shrink-0" />
                <XCircle v-else-if="company.vsdc_status === 'offline'" class="h-4 w-4 shrink-0" />
                <AlertCircle v-else class="h-4 w-4 shrink-0" />
                <span>
                    Device initialized ·
                    <span class="font-medium capitalize">{{ company.vsdc_status ?? 'status unknown' }}</span>
                    <template v-if="company.vsdc_last_seen_at">
                        · Last seen {{ fmtDate(company.vsdc_last_seen_at) }}
                    </template>
                </span>
            </div>
            <div v-else class="flex items-center gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                <AlertCircle class="h-4 w-4 shrink-0" />
                <span v-if="usesBridge">VSDC not yet initialized. Save the settings, set up the bridge on the client's computer with the installer below, then click <strong>Initialize Device</strong> (in Log only mode it is only logged).</span>
                <span v-else>VSDC not yet initialized. Save credentials then click <strong>Initialize Device</strong>.</span>
            </div>

            <!-- Connection card -->
            <Card>
                <CardHeader>
                    <CardTitle>Connection</CardTitle>
                    <CardDescription>How CloudOne reaches this company's VSDC.</CardDescription>
                </CardHeader>
                <CardContent class="space-y-4">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="flex cursor-pointer gap-3 rounded-lg border p-3 text-sm"
                            :class="form.vsdc_mode === 'direct' ? 'border-primary bg-primary/5' : ''">
                            <input v-model="form.vsdc_mode" type="radio" value="direct" class="mt-1" />
                            <span>
                                <span class="font-medium">Direct</span>
                                <span class="block text-xs text-muted-foreground">The server calls the VSDC itself. Use when the VSDC is reachable from the server, e.g. hosted on the VPS.</span>
                            </span>
                        </label>
                        <label class="flex cursor-pointer gap-3 rounded-lg border p-3 text-sm"
                            :class="form.vsdc_mode === 'bridge' ? 'border-primary bg-primary/5' : ''">
                            <input v-model="form.vsdc_mode" type="radio" value="bridge" class="mt-1" />
                            <span>
                                <span class="font-medium">Bridge</span>
                                <span class="block text-xs text-muted-foreground">A bridge agent on the client's PC relays requests to a VSDC on their own network. No ports to open.</span>
                            </span>
                        </label>
                    </div>
                    <InputError :message="form.errors.vsdc_mode" />

                    <div v-if="form.vsdc_mode === 'direct'" class="space-y-2">
                        <Label for="vsdc_url">VSDC URL <span class="text-destructive">*</span></Label>
                        <Input id="vsdc_url" v-model="form.vsdc_url" placeholder="http://192.168.1.x:8080" />
                        <p class="text-xs text-muted-foreground">Base URL of the VSDC instance, as reachable from this server.</p>
                        <InputError :message="form.errors.vsdc_url" />
                    </div>
                    <p v-else class="rounded-md bg-muted/50 px-3 py-2 text-xs text-muted-foreground">
                        In bridge mode the VSDC address is set on the bridge agent (<code>--vsdc</code>), on the PC next to the VSDC.
                    </p>

                    <div class="grid grid-cols-2 gap-4">
                        <div class="space-y-2">
                            <Label for="vsdc_bhf_id">Branch ID <span class="text-destructive">*</span></Label>
                            <Input id="vsdc_bhf_id" v-model="form.vsdc_bhf_id" placeholder="000" maxlength="3" class="font-mono" />
                            <InputError :message="form.errors.vsdc_bhf_id" />
                        </div>
                        <div class="space-y-2">
                            <Label for="vsdc_dvc_srl_no">Device Serial No.</Label>
                            <Input id="vsdc_dvc_srl_no" v-model="form.vsdc_dvc_srl_no" placeholder="DEVICE123" class="font-mono" />
                            <InputError :message="form.errors.vsdc_dvc_srl_no" />
                        </div>
                    </div>
                    <div class="flex justify-end pt-2">
                        <Button @click="save" :disabled="form.processing">
                            {{ form.processing ? 'Saving…' : 'Save Settings' }}
                        </Button>
                    </div>
                </CardContent>
            </Card>

            <!-- Bridge agent card -->
            <Card v-if="usesBridge">
                <CardHeader>
                    <CardTitle class="flex items-center gap-2">
                        Bridge Agent
                        <span class="inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium"
                            :class="bridge.online ? 'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-200' : 'bg-muted text-muted-foreground'">
                            <span class="h-1.5 w-1.5 rounded-full" :class="bridge.online ? 'bg-green-500' : 'bg-gray-400'" />
                            {{ bridge.online ? 'Online' : bridge.seen_at ? 'Offline' : 'Never connected' }}
                        </span>
                    </CardTitle>
                    <CardDescription>The CloudOne VSDC Bridge runs as a Windows service on the PC next to the VSDC.</CardDescription>
                </CardHeader>
                <CardContent class="space-y-5">
                    <div class="grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
                        <div>
                            <p class="text-muted-foreground text-xs mb-1">Mode</p>
                            <p class="font-medium">
                                <span v-if="bridge.mode" class="rounded px-1.5 py-0.5 text-xs font-semibold"
                                    :class="bridge.mode === 'live' ? 'bg-green-100 text-green-800' : bridge.mode === 'sandbox' ? 'bg-blue-100 text-blue-800' : 'bg-amber-100 text-amber-800'">
                                    {{ modeLabels[bridge.mode] }}
                                </span>
                                <span v-else>—</span>
                            </p>
                        </div>
                        <div>
                            <p class="text-muted-foreground text-xs mb-1">Last seen</p>
                            <p class="font-medium">{{ fmtDate(bridge.seen_at) }}</p>
                        </div>
                        <div>
                            <p class="text-muted-foreground text-xs mb-1">Computer</p>
                            <p class="font-mono font-medium">{{ bridge.host ?? '—' }}</p>
                        </div>
                        <div>
                            <p class="text-muted-foreground text-xs mb-1">Agent version</p>
                            <p class="font-mono font-medium">{{ bridge.version ?? '—' }}</p>
                        </div>
                    </div>

                    <p v-if="bridge.mode === 'log'" class="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:bg-amber-950 dark:text-amber-100">
                        The bridge is in <strong>Log only</strong> mode: requests reach the client's PC and are written to its log, but nothing is sent to ZRA.
                        Switch to Sandbox or Live on that PC (Start menu → <em>CloudOne VSDC Bridge</em>).
                    </p>

                    <!-- Easy setup -->
                    <div class="space-y-3 rounded-lg border p-4">
                        <p class="text-sm font-medium">{{ bridge.has_token ? 'Set up on another computer' : 'Set up the client\'s computer' }}</p>
                        <ol class="list-decimal space-y-1 pl-5 text-sm text-muted-foreground">
                            <li>Download the installer below and send it to the client (it's made for <strong>{{ company.name }}</strong>).</li>
                            <li>On the computer that runs the VSDC, they double-click it and click <strong>Yes</strong> when Windows asks.</li>
                            <li>The setup page opens in their browser: <strong>Connect</strong>, choose <strong>Log only</strong> to start, then <strong>Install</strong>.</li>
                        </ol>
                        <div class="flex flex-wrap items-center gap-2">
                            <a v-if="bridge.download_available" :href="adminCompaniesVsdc.installer.url(company.id)">
                                <Button><Download class="mr-2 h-4 w-4" /> Download installer for {{ company.name }}</Button>
                            </a>
                            <span v-else class="text-xs text-muted-foreground">
                                The installer isn't built on this server yet: run <code>bridge/build.ps1</code>.
                            </span>
                            <Button variant="outline" @click="issueSetupCode">Get a setup code</Button>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            Each download or code works once, within 7 days, and replaces any earlier unused one.
                            Using it disconnects any computer set up before.
                            <template v-if="bridge.setup_code_expires_at"> An unused code is valid until {{ fmtDate(bridge.setup_code_expires_at) }}.</template>
                        </p>

                        <div v-if="newSetupCode" class="flex items-center gap-3 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
                            <span>Setup code:</span>
                            <code class="text-lg font-bold tracking-widest">{{ newSetupCode }}</code>
                            <Button size="sm" variant="outline" @click="copy(newSetupCode, 'code')">
                                <Copy class="mr-1 h-3.5 w-3.5" /> {{ copied === 'code' ? 'Copied' : 'Copy' }}
                            </Button>
                            <span class="text-xs">Server address: <code>{{ bridge.server_url }}</code></span>
                        </div>
                    </div>

                    <!-- Advanced: manual token for command-line installs -->
                    <div class="text-sm">
                        <button type="button" class="text-xs text-muted-foreground underline" @click="showAdvanced = !showAdvanced">
                            {{ showAdvanced ? 'Hide' : 'Show' }} advanced: command-line install with a token
                        </button>
                        <div v-if="showAdvanced || newBridgeToken" class="mt-3 space-y-3">
                            <p class="text-xs text-muted-foreground">Token: <span class="font-mono">{{ bridge.has_token ? `…${bridge.token_hint}` : 'not issued' }}</span></p>
                            <div v-if="newBridgeToken" class="space-y-3 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
                                <p class="font-medium">Copy this token now. It won't be shown again.</p>
                                <div class="flex items-center gap-2">
                                    <code class="flex-1 break-all rounded bg-white/70 px-2 py-1.5 font-mono text-xs dark:bg-black/30">{{ newBridgeToken }}</code>
                                    <Button size="sm" variant="outline" @click="copy(newBridgeToken, 'token')">
                                        <Copy class="mr-1 h-3.5 w-3.5" /> {{ copied === 'token' ? 'Copied' : 'Copy' }}
                                    </Button>
                                </div>
                                <p>In <strong>Command Prompt (Run as administrator)</strong> on the VSDC computer:</p>
                                <div class="flex items-start gap-2">
                                    <code class="flex-1 break-all rounded bg-white/70 px-2 py-1.5 font-mono text-xs dark:bg-black/30">{{ installCommand }}</code>
                                    <Button size="sm" variant="outline" @click="copy(installCommand, 'command')">
                                        <Copy class="mr-1 h-3.5 w-3.5" /> {{ copied === 'command' ? 'Copied' : 'Copy' }}
                                    </Button>
                                </div>
                            </div>
                            <Button size="sm" variant="outline" @click="issueToken">
                                {{ bridge.has_token ? 'Replace token' : 'Issue bridge token' }}
                            </Button>
                        </div>
                    </div>

                    <Separator />

                    <!-- Queue -->
                    <div class="space-y-3">
                        <div class="flex items-center justify-between">
                            <p class="text-sm font-medium">Requests</p>
                            <div class="flex gap-2">
                                <Button v-if="bridge.queue.logged > 0" size="sm" variant="outline" @click="resendLogged">
                                    <RefreshCw class="mr-1 h-3.5 w-3.5" /> Resend logged
                                </Button>
                                <Button v-if="bridge.queue.failed > 0" size="sm" variant="outline" @click="retryFailed">
                                    <RefreshCw class="mr-1 h-3.5 w-3.5" /> Retry failed
                                </Button>
                            </div>
                        </div>
                        <div class="grid grid-cols-5 gap-3 text-center text-sm">
                            <div class="rounded-md border p-2">
                                <p class="text-lg font-semibold">{{ bridge.queue.queued }}</p>
                                <p class="text-xs text-muted-foreground">Waiting</p>
                            </div>
                            <div class="rounded-md border p-2">
                                <p class="text-lg font-semibold">{{ bridge.queue.delivering }}</p>
                                <p class="text-xs text-muted-foreground">With agent</p>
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
                                    <th class="py-1.5 font-medium text-right">Attempts</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="f in bridge.recent_failures" :key="f.id" class="border-b align-top last:border-0">
                                    <td class="py-1.5 pr-3 whitespace-nowrap">
                                        <span class="capitalize">{{ f.kind.replace('_', ' ') }}</span>
                                        <span v-if="f.reference" class="font-mono"> {{ f.reference }}</span>
                                    </td>
                                    <td class="py-1.5 pr-3 break-all text-red-700 dark:text-red-300">{{ f.error }}</td>
                                    <td class="py-1.5 text-right">{{ f.attempts }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </CardContent>
            </Card>

            <!-- Initialization card -->
            <Card>
                <CardHeader>
                    <CardTitle>Device Initialization</CardTitle>
                    <CardDescription>Calls <code class="text-xs">/initializer/selectInitInfo</code> on the VSDC and stores the returned SDC ID and MRC number.</CardDescription>
                </CardHeader>
                <CardContent class="space-y-4">
                    <template v-if="company.vsdc_initialized">
                        <div class="grid grid-cols-2 gap-4 text-sm">
                            <div>
                                <p class="text-muted-foreground text-xs mb-1">SDC ID</p>
                                <p class="font-mono font-medium">{{ company.vsdc_sdc_id ?? '—' }}</p>
                            </div>
                            <div>
                                <p class="text-muted-foreground text-xs mb-1">MRC Number</p>
                                <p class="font-mono font-medium">{{ company.vsdc_mrc_no ?? '—' }}</p>
                            </div>
                        </div>
                        <Separator />
                    </template>
                    <div class="flex items-center justify-between gap-4">
                        <p class="text-sm text-muted-foreground">
                            <template v-if="company.vsdc_initialized">Re-initialize if the device has been reset or replaced.</template>
                            <template v-else-if="usesBridge">The request is relayed by the bridge agent; this page shows the SDC ID once the VSDC has answered.</template>
                            <template v-else>Initialize the device to activate ZRA Smart Invoice for this company.</template>
                        </p>
                        <Button
                            :variant="company.vsdc_initialized ? 'outline' : 'default'"
                            :disabled="!canInitialize"
                            @click="initialize">
                            {{ company.vsdc_initialized ? 'Re-initialize' : 'Initialize Device' }}
                        </Button>
                    </div>
                    <InputError :message="($page.props.errors as Record<string,string>).vsdc" />
                </CardContent>
            </Card>
        </div>
    </AdminLayout>
</template>
