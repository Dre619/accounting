<?php

namespace App\Services\Vsdc;

use App\Models\Bill;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\ZraStockReport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns stock movements into the stock in/out documents ZRA receives
 * (stock/saveStockItems), each under the branch's next stored-and-released number.
 *
 * A product is reported once it can be: it tracks stock and has a ZRA classification.
 * Its first report is the stock it holds at that moment (an adjustment in, or out when
 * negative); its movements up to then count as covered by it. From then on every
 * movement is reported, one document per invoice, bill, credit note or adjustment.
 */
class ZraStockReporter
{
    /**
     * Create the stock reports for what has not been reported yet, in order.
     *
     * @return Collection<int, ZraStockReport> the reports created now
     */
    public function prepare(Company $company): Collection
    {
        return DB::transaction(function () use ($company) {
            $reports = $this->startProducts($company);

            $pending = StockMovement::query()
                ->where('stock_movements.company_id', $company->id)
                ->whereNull('stock_movements.zra_stock_report_id')
                ->join('products', 'products.id', '=', 'stock_movements.product_id')
                ->whereNotNull('products.zra_stock_since')
                ->whereColumn('stock_movements.id', '>', 'products.zra_stock_after_movement_id')
                ->where('stock_movements.quantity', '!=', 0)
                ->orderBy('stock_movements.id')
                ->select('stock_movements.*')
                ->get();

            // One document per source, direction and day; a movement with no source (an
            // adjustment) is a document of its own.
            $groups = $pending->groupBy(fn (StockMovement $m) => implode('|', [
                $m->sourceable_type ? $m->sourceable_type.'#'.$m->sourceable_id : 'own#'.$m->id,
                self::typeOf($m),
                $m->movement_date->toDateString(),
            ]));

            foreach ($groups as $movements) {
                $first = $movements->first();
                $type = self::typeOf($first);
                $source = $first->sourceable;

                $report = $this->newReport($company, $type, $first->movement_date->toDateString(), $source, $this->remarkFor($source, $first));
                if (in_array($type, ['03', '12'], true)) {
                    $report->update(['org_sar_no' => $this->originalSarNo($company, $source) ?? $report->sar_no]);
                }

                StockMovement::whereIn('id', $movements->pluck('id'))->update(['zra_stock_report_id' => $report->id]);
                $reports->push($report);
            }

            return $reports;
        });
    }

    /** The stock in/out type (code list 4.15) of a movement. */
    public static function typeOf(StockMovement $movement): string
    {
        $in = (float) $movement->quantity > 0;

        return match ($movement->type) {
            'sale'     => $in ? '03' : '11',
            'purchase' => $in ? '02' : '12',
            'return'   => $in ? '03' : '12',
            'transfer' => $in ? '04' : '13',
            default    => $in ? '06' : '16', // opening, adjustment
        };
    }

    /**
     * The lines of a report: [product, quantity (positive), unit price] per movement,
     * or per product for the stock a product held when it was first reported.
     *
     * @return Collection<int, array{product: Product, qty: float, price: float}>
     */
    public function lines(ZraStockReport $report): Collection
    {
        $movements = $report->movements()->with('product')->orderBy('id')->get();

        if ($movements->isNotEmpty()) {
            return $movements->map(fn (StockMovement $m) => [
                'product' => $m->product,
                'qty'     => abs((float) $m->quantity),
                'price'   => (float) $m->unit_cost,
            ]);
        }

        // A first report: the products started with it, at their stock and cost then.
        $products = Product::whereIn('id', array_column($report->opening_lines ?? [], 'product_id'))->get()->keyBy('id');

        return collect($report->opening_lines ?? [])
            ->filter(fn (array $l) => $products->has($l['product_id']))
            ->map(fn (array $l) => ['product' => $products[$l['product_id']], 'qty' => (float) $l['qty'], 'price' => (float) $l['price']])
            ->values();
    }

    // ── internals ────────────────────────────────────────────────────────────

    /**
     * Start reporting the products that can be reported and are not yet: one report for
     * the stock they hold (and one for any held below zero).
     *
     * @return Collection<int, ZraStockReport>
     */
    private function startProducts(Company $company): Collection
    {
        $reports = collect();

        $products = Product::query()
            ->where('company_id', $company->id)
            ->where('type', 'inventory')
            ->whereNull('zra_stock_since')
            ->with(['goodsCode', 'serviceCode'])
            ->get()
            ->filter(fn (Product $p) => $p->itemClsCd() !== null);

        if ($products->isEmpty()) {
            return $reports;
        }

        foreach ([['06', fn ($q) => $q > 0], ['16', fn ($q) => $q < 0]] as [$type, $holds]) {
            $held = $products->filter(fn (Product $p) => $holds((float) $p->quantity_on_hand));
            if ($held->isEmpty()) {
                continue;
            }

            $report = $this->newReport($company, $type, now()->toDateString(), null, 'Stock on hand when ZRA stock reporting started');
            $report->update(['opening_lines' => $held->map(fn (Product $p) => [
                'product_id' => $p->id,
                'qty'        => abs((float) $p->quantity_on_hand),
                'price'      => round((float) $p->average_cost, 4),
            ])->values()->all()]);
            $reports->push($report);
        }

        foreach ($products as $product) {
            $product->forceFill([
                'zra_stock_since'             => now(),
                'zra_stock_after_movement_id' => (int) StockMovement::where('product_id', $product->id)->max('id'),
            ])->save();
        }

        return $reports;
    }

    private function newReport(Company $company, string $type, string $date, $source, string $remark): ZraStockReport
    {
        $next = (int) Company::whereKey($company->id)->lockForUpdate()->value('vsdc_last_sar_no') + 1;
        Company::whereKey($company->id)->update(['vsdc_last_sar_no' => $next]);
        $company->setAttribute('vsdc_last_sar_no', $next)->syncOriginalAttribute('vsdc_last_sar_no');

        $report = new ZraStockReport([
            'company_id' => $company->id,
            'sar_no'     => $next,
            'org_sar_no' => $next,
            'sar_ty_cd'  => $type,
            'ocrn_dt'    => $date,
            'remark'     => mb_substr($remark, 0, 400),
        ]);
        if ($source) {
            $report->sourceable()->associate($source);
        }
        $report->save();

        return $report;
    }

    /** The sarNo of the stock document a return undoes: the sale a credit note credits, or the document a void reverses. */
    private function originalSarNo(Company $company, $source): ?int
    {
        if (! $source) {
            return null;
        }

        $original = $source instanceof CreditNote ? $source->invoice : $source;

        return ZraStockReport::query()
            ->where('company_id', $company->id)
            ->where('sourceable_type', $original->getMorphClass())
            ->where('sourceable_id', $original->getKey())
            ->whereNotIn('sar_ty_cd', ['03', '12'])
            ->orderBy('sar_no')
            ->value('sar_no');
    }

    private function remarkFor($source, StockMovement $movement): string
    {
        return match (true) {
            $source instanceof Invoice    => "Invoice {$source->invoice_number}",
            $source instanceof Bill       => 'Bill '.($source->bill_number ?: "#{$source->id}"),
            $source instanceof CreditNote => "Credit note {$source->credit_note_number}",
            default                       => $movement->description ?: 'Stock adjustment',
        };
    }
}
