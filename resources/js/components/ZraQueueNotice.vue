<script setup lang="ts">
import { AlertCircle, Clock, FileText } from 'lucide-vue-next';

export interface ZraQueue {
    status: 'queued' | 'delivering' | 'succeeded' | 'failed' | 'logged';
    dry_run?: boolean;
    attempts: number;
    error: string | null;
    next_attempt_at: string | null;
    updated_at: string | null;
}

defineProps<{ queue: ZraQueue | null }>();
</script>

<template>
    <!-- Waiting for the company's VSDC bridge agent -->
    <div v-if="queue && (queue.status === 'queued' || queue.status === 'delivering')"
        class="flex items-start gap-2 rounded-md border border-blue-200 bg-blue-50 px-4 py-2 text-sm text-blue-800 dark:border-blue-800 dark:bg-blue-950 dark:text-blue-200">
        <Clock class="mt-0.5 h-4 w-4 shrink-0" />
        <div>
            <p v-if="queue.dry_run">Test run: waiting for the VSDC bridge to log it. It is not sent to ZRA.</p>
            <p v-else-if="queue.status === 'delivering'">Being sent to ZRA by the VSDC bridge…</p>
            <p v-else-if="queue.attempts === 0">Waiting for the VSDC bridge to send this to ZRA.</p>
            <p v-else>
                The VSDC could not be reached ({{ queue.attempts }} attempt{{ queue.attempts === 1 ? '' : 's' }}).
                Retrying automatically<template v-if="queue.next_attempt_at"> after {{ new Date(queue.next_attempt_at).toLocaleTimeString() }}</template>.
            </p>
            <p v-if="queue.status === 'queued' && queue.error" class="mt-0.5 text-xs opacity-80 break-all">{{ queue.error }}</p>
        </div>
    </div>

    <!-- Needs attention -->
    <div v-else-if="queue && queue.status === 'failed'"
        class="flex items-start gap-2 rounded-md border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-800 dark:border-red-800 dark:bg-red-950 dark:text-red-200">
        <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" />
        <div>
            <p class="font-medium">ZRA submission failed</p>
            <p class="text-xs break-all">{{ queue.error }}</p>
            <p class="mt-1 text-xs opacity-80">Fix the cause, then use “Submit to ZRA” again.</p>
        </div>
    </div>

    <!-- Bridge in log-only (test) mode -->
    <div v-else-if="queue && queue.status === 'logged'"
        class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
        <FileText class="mt-0.5 h-4 w-4 shrink-0" />
        <div>
            <p class="font-medium">{{ queue.dry_run ? 'Test run logged by the VSDC bridge' : 'Logged by the VSDC bridge' }}, not sent to ZRA</p>
            <p class="text-xs">
                The bridge is in Log only mode<template v-if="queue.dry_run"> and the device is not initialised yet</template>.
                Use “Submit to ZRA” again once the bridge is set to Sandbox or Live<template v-if="queue.dry_run"> and the device is initialised</template>.
            </p>
        </div>
    </div>
</template>
