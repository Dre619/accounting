<?php

namespace App\Jobs;

use App\Models\CreditNote;
use App\Services\ZraVsdcService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SubmitZraCreditNoteJob implements ShouldQueue
{
    use Queueable, InteractsWithQueue, SerializesModels;

    public int $tries = 5;
    public array $backoff = [60, 120, 300, 600];

    public function __construct(public readonly CreditNote $creditNote) {}

    public function handle(ZraVsdcService $service): void
    {
        $this->creditNote->load(['company', 'contact', 'invoice', 'items.taxRate', 'items.goodsCode', 'items.serviceCode']);

        // A retry after a success that was not acknowledged must not report the refund twice.
        if ($this->creditNote->zra_submitted_at) {
            return;
        }

        $service->submitCreditNote($this->creditNote);
    }

    public function failed(\Throwable $e): void
    {
        logger()->error('ZRA credit note submission failed', [
            'credit_note_id' => $this->creditNote->id,
            'error'          => $e->getMessage(),
        ]);
    }
}
