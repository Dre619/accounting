<?php

use App\Http\Controllers\Admin\CompaniesController as AdminCompaniesController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\PaymentsController as AdminPaymentsController;
use App\Http\Controllers\Admin\ManualController as AdminManualController;
use App\Http\Controllers\Admin\SettingsController as AdminSettingsController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\ManualController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\BillController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\JournalEntryController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\RecurringInvoiceController;
use App\Http\Controllers\ZraVsdcController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\Settings\TeamController;
use App\Http\Controllers\TeamInvitationController;
use App\Models\SubscriptionPlan;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Fortify\Features;

// Resolved per request, not at route-registration time: this file is also loaded by
// artisan (migrate, config:cache), where subscription_plans may not exist yet.
Route::get('/', fn () => Inertia::render('Welcome', [
    'canRegister' => Features::enabled(Features::registration()),
    'plans'       => SubscriptionPlan::active()->get()->map(fn (SubscriptionPlan $plan) => [
        'name'        => $plan->name,
        'popular'     => $plan->sort_order == 2,
        'price'       => $plan->price_monthly,
        'features'    => $plan->features,
        'description' => $plan->description,
    ])->all(),
]))->name('home');

Route::get('/brochure', fn () => view('brochure'))->name('brochure');

// User manual — public, and equally reachable once signed in.
Route::get('/manual', [ManualController::class, 'index'])->name('manual');

Route::middleware(['auth', 'verified'])->group(function () {
    // Company setup — shown when user has no company yet
    Route::get('setup', [CompanyController::class, 'create'])->name('company.create');
    Route::post('setup', [CompanyController::class, 'store'])->name('company.store');
    Route::post('companies/{company}/switch', [CompanyController::class, 'switch'])->name('company.switch');

    // All routes below require a company to be selected
    Route::middleware(\App\Http\Middleware\EnsureCompanySelected::class)->group(function () {

        // Billing (accessible even without active subscription)
        Route::get('billing', [BillingController::class, 'plans'])->name('billing.plans');
        Route::get('billing/{plan}/checkout', [BillingController::class, 'checkout'])->name('billing.checkout');
        Route::post('billing/verify-online', [BillingController::class, 'verifyOnline'])->name('billing.verify-online');
        Route::post('billing/upload-proof', [BillingController::class, 'uploadProof'])->name('billing.upload-proof');
        Route::get('billing/status', [BillingController::class, 'status'])->name('billing.status');

        // App routes — also require an active subscription or trial
        Route::middleware(\App\Http\Middleware\EnsureActiveSubscription::class)->group(function () {
            Route::get('dashboard', DashboardController::class)->name('dashboard');

            Route::resource('contacts', ContactController::class);

            // CRM (Business plan)
            Route::middleware('plan.feature:crm')->group(function () {
                Route::post('contacts/{contact}/activities', [\App\Http\Controllers\ActivityController::class, 'store'])->name('activities.store');
                Route::post('opportunities/{opportunity}/activities', [\App\Http\Controllers\ActivityController::class, 'storeForOpportunity'])->name('opportunities.activities.store');
                Route::delete('activities/{activity}', [\App\Http\Controllers\ActivityController::class, 'destroy'])->name('activities.destroy');

                Route::get('tasks', [\App\Http\Controllers\TaskController::class, 'index'])->name('tasks.index');
                Route::post('tasks', [\App\Http\Controllers\TaskController::class, 'store'])->name('tasks.store');
                Route::put('tasks/{task}', [\App\Http\Controllers\TaskController::class, 'update'])->name('tasks.update');
                Route::post('tasks/{task}/complete', [\App\Http\Controllers\TaskController::class, 'complete'])->name('tasks.complete');
                Route::delete('tasks/{task}', [\App\Http\Controllers\TaskController::class, 'destroy'])->name('tasks.destroy');

                Route::resource('opportunities', \App\Http\Controllers\OpportunityController::class);
                Route::post('opportunities/{opportunity}/won', [\App\Http\Controllers\OpportunityController::class, 'won'])->name('opportunities.won');
                Route::post('opportunities/{opportunity}/lost', [\App\Http\Controllers\OpportunityController::class, 'lost'])->name('opportunities.lost');
                Route::post('opportunities/{opportunity}/convert', [\App\Http\Controllers\OpportunityController::class, 'convert'])->name('opportunities.convert');
            });

            Route::resource('invoices', InvoiceController::class);
            Route::post('invoices/{invoice}/send', [InvoiceController::class, 'send'])->name('invoices.send');
            Route::post('invoices/{invoice}/issue-and-pay', [InvoiceController::class, 'issueAndPay'])->name('invoices.issue-and-pay');
            Route::post('invoices/{invoice}/items/{item}/zra-code', [\App\Http\Controllers\ZraLineCodeController::class, 'invoice'])->whereNumber('item')->name('invoices.items.zra-code');
            Route::post('invoices/{invoice}/void', [InvoiceController::class, 'void'])->name('invoices.void');
            Route::get('invoices/{invoice}/print', [InvoiceController::class, 'print'])->name('invoices.print');

            Route::get('invoices/{invoice}/credit-notes/create', [\App\Http\Controllers\CreditNoteController::class, 'create'])->name('credit-notes.create');
            Route::post('invoices/{invoice}/credit-notes', [\App\Http\Controllers\CreditNoteController::class, 'store'])->name('credit-notes.store');
            Route::get('credit-notes/{creditNote}', [\App\Http\Controllers\CreditNoteController::class, 'show'])->name('credit-notes.show');
            Route::get('credit-notes/{creditNote}/print', [\App\Http\Controllers\CreditNoteController::class, 'print'])->name('credit-notes.print');

            Route::resource('sales-orders', \App\Http\Controllers\SalesOrderController::class);
            Route::get('sales-orders/{salesOrder}/print', [\App\Http\Controllers\SalesOrderController::class, 'print'])->name('sales-orders.print');
            Route::post('sales-orders/{salesOrder}/send', [\App\Http\Controllers\SalesOrderController::class, 'send'])->name('sales-orders.send');
            Route::post('sales-orders/{salesOrder}/accept', [\App\Http\Controllers\SalesOrderController::class, 'accept'])->name('sales-orders.accept');
            Route::post('sales-orders/{salesOrder}/cancel', [\App\Http\Controllers\SalesOrderController::class, 'cancel'])->name('sales-orders.cancel');
            Route::post('sales-orders/{salesOrder}/convert', [\App\Http\Controllers\SalesOrderController::class, 'convertToInvoice'])->name('sales-orders.convert');

            Route::middleware('plan.feature:bills')->group(function () {
                Route::resource('bills', BillController::class);
                Route::post('bills/{bill}/approve', [BillController::class, 'approve'])->name('bills.approve');
                Route::post('bills/{bill}/void', [BillController::class, 'void'])->name('bills.void');
                Route::get('bills/{bill}/print', [BillController::class, 'print'])->name('bills.print');
                Route::post('bills/{bill}/zra-submit', [BillController::class, 'submitZra'])->name('bills.zra-submit');
                Route::post('bills/{bill}/items/{item}/zra-code', [\App\Http\Controllers\ZraLineCodeController::class, 'bill'])->whereNumber('item')->name('bills.items.zra-code');

                Route::resource('purchase-orders', \App\Http\Controllers\PurchaseOrderController::class);
                Route::get('purchase-orders/{purchaseOrder}/print', [\App\Http\Controllers\PurchaseOrderController::class, 'print'])->name('purchase-orders.print');
                Route::post('purchase-orders/{purchaseOrder}/send', [\App\Http\Controllers\PurchaseOrderController::class, 'send'])->name('purchase-orders.send');
                Route::post('purchase-orders/{purchaseOrder}/cancel', [\App\Http\Controllers\PurchaseOrderController::class, 'cancel'])->name('purchase-orders.cancel');
                Route::post('purchase-orders/{purchaseOrder}/convert', [\App\Http\Controllers\PurchaseOrderController::class, 'convertToBill'])->name('purchase-orders.convert');
            });

            Route::get('payments/open-documents', [PaymentController::class, 'openDocuments'])->name('payments.open-documents');
            Route::post('payments/{payment}/allocate', [PaymentController::class, 'allocate'])->name('payments.allocate');
            Route::get('payments/{payment}/print', [PaymentController::class, 'print'])->name('payments.print');
            Route::resource('payments', PaymentController::class)->except(['edit', 'update']);

            Route::resource('accounts', AccountController::class);

            // Products & inventory (Growth+)
            Route::middleware('plan.feature:inventory')->group(function () {
                Route::get('item-classes/suggest', [\App\Http\Controllers\ZraItemClassController::class, 'suggest'])->name('item-classes.suggest');
                Route::resource('products', \App\Http\Controllers\ProductController::class);
                Route::post('products/{product}/adjust', [\App\Http\Controllers\ProductController::class, 'adjust'])->name('products.adjust');
            });

            // Journal entries (Business only)
            Route::middleware('plan.feature:journals')->prefix('journal')->name('journal.')->group(function () {
                Route::get('/', [JournalEntryController::class, 'index'])->name('index');
                Route::get('create', [JournalEntryController::class, 'create'])->name('create');
                Route::post('/', [JournalEntryController::class, 'store'])->name('store');
                Route::get('{entry}', [JournalEntryController::class, 'show'])->name('show');
                Route::post('{entry}/post', [JournalEntryController::class, 'post'])->name('post');
                Route::delete('{entry}', [JournalEntryController::class, 'destroy'])->name('destroy');
            });

            // Tax — turnover tax return (available on all plans; gated by regime in the UI)
            Route::get('tax/turnover', [\App\Http\Controllers\TaxController::class, 'turnoverTax'])->name('tax.turnover');
            Route::post('tax/turnover/post', [\App\Http\Controllers\TaxController::class, 'postTurnoverTax'])->name('tax.turnover.post');
            Route::post('tax/turnover/rates', [\App\Http\Controllers\TaxController::class, 'storeRate'])->name('tax.turnover.rates.store');
            Route::delete('tax/turnover/rates/{taxRate}', [\App\Http\Controllers\TaxController::class, 'destroyRate'])->name('tax.turnover.rates.destroy');

            // Reports
            Route::prefix('reports')->name('reports.')->group(function () {
                Route::get('/', [ReportController::class, 'index'])->name('index');
                // P&L — all plans
                Route::get('profit-loss', [ReportController::class, 'profitLoss'])->name('profit-loss');
                Route::get('profit-loss/print', [ReportController::class, 'profitLossPrint'])->name('profit-loss.print');
                Route::get('profit-loss/csv', [ReportController::class, 'profitLossCsv'])->name('profit-loss.csv');
                // Inventory valuation — requires the inventory feature
                Route::middleware('plan.feature:inventory')->group(function () {
                    Route::get('inventory-valuation', [ReportController::class, 'inventoryValuation'])->name('inventory-valuation');
                    Route::get('inventory-valuation/csv', [ReportController::class, 'inventoryValuationCsv'])->name('inventory-valuation.csv');
                    Route::get('stock-movements', [ReportController::class, 'stockMovements'])->name('stock-movements');
                    Route::get('stock-movements/csv', [ReportController::class, 'stockMovementsCsv'])->name('stock-movements.csv');
                });
                // Advanced reports — Growth+
                Route::middleware('plan.feature:reports_advanced')->group(function () {
                    Route::get('balance-sheet', [ReportController::class, 'balanceSheet'])->name('balance-sheet');
                    Route::get('balance-sheet/print', [ReportController::class, 'balanceSheetPrint'])->name('balance-sheet.print');
                    Route::get('balance-sheet/csv', [ReportController::class, 'balanceSheetCsv'])->name('balance-sheet.csv');
                    Route::get('vat-summary', [ReportController::class, 'vatSummary'])->name('vat-summary');
                    Route::get('vat-summary/print', [ReportController::class, 'vatSummaryPrint'])->name('vat-summary.print');
                    Route::get('vat-summary/csv', [ReportController::class, 'vatSummaryCsv'])->name('vat-summary.csv');
                    Route::get('aged-receivables', [ReportController::class, 'agedReceivables'])->name('aged-receivables');
                    Route::get('aged-payables', [ReportController::class, 'agedPayables'])->name('aged-payables');
                });
            });

            // Recurring invoices (Growth+)
            Route::middleware('plan.feature:recurring')->group(function () {
                Route::resource('recurring', RecurringInvoiceController::class);
                Route::post('recurring/{recurring}/run', [RecurringInvoiceController::class, 'run'])->name('recurring.run');
            });

            // Email invoice
            Route::post('invoices/{invoice}/email', [InvoiceController::class, 'email'])->name('invoices.email');

            // ZRA Smart Invoice / VSDC (Business only)
            Route::middleware('plan.feature:zra_vsdc')->group(function () {
                Route::post('invoices/{invoice}/zra-submit', [ZraVsdcController::class, 'submit'])->name('invoices.zra-submit');
                Route::post('credit-notes/{creditNote}/zra-submit', [\App\Http\Controllers\CreditNoteController::class, 'submitZra'])->name('credit-notes.zra-submit');
                Route::post('settings/vsdc/initialize', [ZraVsdcController::class, 'initialize'])->name('vsdc.initialize');

                Route::get('zra', [ZraVsdcController::class, 'index'])->name('zra.index');
                Route::put('zra', [ZraVsdcController::class, 'update'])->name('zra.update');
                Route::get('zra/bridge/installer', [ZraVsdcController::class, 'installer'])->name('zra.bridge.installer');
                Route::post('zra/bridge/setup-code', [ZraVsdcController::class, 'setupCode'])->name('zra.bridge.setup-code');
                Route::post('zra/bridge/retry', [ZraVsdcController::class, 'retryFailed'])->name('zra.bridge.retry');
                Route::post('zra/bridge/resend-logged', [ZraVsdcController::class, 'resendLogged'])->name('zra.bridge.resend-logged');
                Route::post('zra/codes/sync', [ZraVsdcController::class, 'syncCodes'])->name('zra.codes.sync');
                Route::post('zra/branch-data/sync', [ZraVsdcController::class, 'syncBranchData'])->name('zra.branch-data.sync');
                Route::post('zra/stock/report', [ZraVsdcController::class, 'reportStock'])->name('zra.stock.report');
                Route::post('zra/auto-submit', [ZraVsdcController::class, 'autoSubmit'])->name('zra.auto-submit');
                Route::get('zra/incoming', [\App\Http\Controllers\ZraIncomingController::class, 'index'])->name('zra.incoming');
                Route::post('zra/incoming/sync', [\App\Http\Controllers\ZraIncomingController::class, 'sync'])->name('zra.incoming.sync');
                Route::post('zra/purchases/{purchase}/bill', [\App\Http\Controllers\ZraIncomingController::class, 'recordAsBill'])->name('zra.purchases.bill');
                Route::post('zra/purchases/{purchase}/reject', [\App\Http\Controllers\ZraIncomingController::class, 'rejectPurchase'])->name('zra.purchases.reject');
                Route::post('zra/imports/{import}/decide', [\App\Http\Controllers\ZraIncomingController::class, 'decideImport'])->name('zra.imports.decide');
                Route::post('contacts/{contact}/zra-check', [ZraVsdcController::class, 'checkTaxpayer'])->name('contacts.zra-check');
                Route::get('zra/item-classes', [\App\Http\Controllers\ZraItemClassController::class, 'search'])->name('zra.item-classes.search');
                Route::post('zra/item-classes/select', [\App\Http\Controllers\ZraItemClassController::class, 'select'])->name('zra.item-classes.select');
            });

            // Employees & Payroll (Business only)
            Route::middleware('plan.feature:payroll')->group(function () {
                Route::resource('employees', EmployeeController::class)->except(['show']);
                Route::resource('payroll', PayrollController::class)->except(['edit', 'update']);
                Route::post('payroll/{payroll}/approve', [PayrollController::class, 'approve'])->name('payroll.approve');
                Route::get('payroll/{payroll}/payslips/{payslip}/print', [PayrollController::class, 'printPayslip'])->name('payroll.payslip.print');
            });

        });
    });
});

// Admin routes
Route::middleware(['auth', \App\Http\Middleware\EnsureAdmin::class])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/', AdminDashboardController::class)->name('dashboard');
        Route::get('payments', [AdminPaymentsController::class, 'index'])->name('payments.index');
        Route::post('payments/{payment}/approve', [AdminPaymentsController::class, 'approve'])->name('payments.approve');
        Route::post('payments/{payment}/reject', [AdminPaymentsController::class, 'reject'])->name('payments.reject');
        Route::get('payments/{payment}/proof', [AdminPaymentsController::class, 'proof'])->name('payments.proof');
        Route::get('companies', [AdminCompaniesController::class, 'index'])->name('companies.index');
        Route::get('companies/{company}/vsdc', [AdminCompaniesController::class, 'vsdc'])->name('companies.vsdc');
        Route::put('companies/{company}/vsdc', [AdminCompaniesController::class, 'updateVsdc'])->name('companies.vsdc.update');
        Route::post('companies/{company}/vsdc/initialize', [AdminCompaniesController::class, 'initializeVsdc'])->name('companies.vsdc.initialize');
        Route::post('companies/{company}/vsdc/bridge-token', [AdminCompaniesController::class, 'issueBridgeToken'])->name('companies.vsdc.bridge-token');
        Route::post('companies/{company}/vsdc/retry', [AdminCompaniesController::class, 'retryBridgeFailures'])->name('companies.vsdc.retry');
        Route::post('companies/{company}/vsdc/resend-logged', [AdminCompaniesController::class, 'resendBridgeLogged'])->name('companies.vsdc.resend-logged');
        Route::post('companies/{company}/vsdc/setup-code', [AdminCompaniesController::class, 'issueBridgeSetupCode'])->name('companies.vsdc.setup-code');
        Route::get('companies/{company}/vsdc/installer', [AdminCompaniesController::class, 'downloadBridgeInstaller'])->name('companies.vsdc.installer');

        // Admin settings — profile, security & appearance (same backend, admin layout)
        Route::get('settings/profile',    [AdminSettingsController::class, 'profile'])->name('settings.profile');
        Route::get('settings/security',   [AdminSettingsController::class, 'security'])->name('settings.security');
        Route::get('settings/appearance', [AdminSettingsController::class, 'appearance'])->name('settings.appearance');

        // Admin settings — platform, plans, users
        Route::get('settings/platform', [AdminSettingsController::class, 'platform'])->name('settings.platform');
        Route::post('settings/platform', [AdminSettingsController::class, 'updatePlatform'])->name('settings.platform.update');
        Route::get('settings/plans', [AdminSettingsController::class, 'plans'])->name('settings.plans');
        Route::patch('settings/plans/{plan}', [AdminSettingsController::class, 'updatePlan'])->name('settings.plans.update');
        // Admin settings — user manual
        Route::get('settings/manual', [AdminManualController::class, 'index'])->name('settings.manual');
        Route::post('settings/manual', [AdminManualController::class, 'store'])->name('settings.manual.store');
        Route::post('settings/manual/preview', [AdminManualController::class, 'preview'])->name('settings.manual.preview');
        Route::post('settings/manual/reorder', [AdminManualController::class, 'reorder'])->name('settings.manual.reorder');
        Route::put('settings/manual/{section}', [AdminManualController::class, 'update'])->name('settings.manual.update');
        Route::delete('settings/manual/{section}', [AdminManualController::class, 'destroy'])->name('settings.manual.destroy');
        Route::post('settings/manual/{section}/images', [AdminManualController::class, 'uploadImage'])->name('settings.manual.images.store');
        Route::put('settings/manual/images/{image}', [AdminManualController::class, 'updateImage'])->name('settings.manual.images.update');
        Route::delete('settings/manual/images/{image}', [AdminManualController::class, 'destroyImage'])->name('settings.manual.images.destroy');

        Route::get('settings/users', [AdminSettingsController::class, 'users'])->name('settings.users');
        Route::post('settings/users/{user}/toggle-admin', [AdminSettingsController::class, 'toggleAdmin'])->name('settings.users.toggle-admin');
        Route::delete('settings/users/{user}', [AdminSettingsController::class, 'destroyUser'])->name('settings.users.destroy');
    });

require __DIR__.'/settings.php';
