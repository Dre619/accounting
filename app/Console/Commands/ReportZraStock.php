<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\PlanFeatures;
use App\Services\ZraVsdcService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Report stock movements to ZRA for every company using Smart Invoice. Runs every few
 * minutes; a company with nothing new to report costs one query.
 */
class ReportZraStock extends Command
{
    protected $signature = 'zra:report-stock {--company= : Only this company id}';
    protected $description = 'Report stock movements and quantities to ZRA through each company\'s VSDC';

    public function handle(ZraVsdcService $vsdc): int
    {
        $companies = Company::query()
            ->where('vsdc_initialized', true)
            ->when($this->option('company'), fn ($q, $id) => $q->whereKey($id))
            ->get()
            ->filter(fn (Company $c) => $c->isVsdcReady() && $this->hasSmartInvoice($c));

        $failed = 0;
        foreach ($companies as $company) {
            try {
                $sent = $vsdc->reportStock($company);
                if ($sent > 0) {
                    $this->line("{$company->name}: {$sent} stock document(s) sent or queued.");
                }
            } catch (Throwable $e) {
                $failed++;
                Log::warning("zra:report-stock: company #{$company->id} ({$company->name}): {$e->getMessage()}");
                $this->error("{$company->name}: {$e->getMessage()}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function hasSmartInvoice(Company $company): bool
    {
        if ($company->isOnTrial()) {
            return true;
        }

        $plan = $company->activeSubscription?->plan;

        return $plan !== null && PlanFeatures::has($plan->slug, 'zra_vsdc');
    }
}
