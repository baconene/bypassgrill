<?php

use App\Http\Controllers\Api\V1\BakesDailySalesController;
use App\Services\StoreWeather;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\HrisController;

Route::middleware('auth')->get('/user', function (Request $request) {
    return $request->user();
});

Route::get('/v1/bakes/daily-sales', BakesDailySalesController::class)
    ->middleware('throttle:20,1')
    ->name('api.bakes.daily-sales');

Route::get('/v1/bakes/shared-daily-sales', [BakesDailySalesController::class, 'shared'])
    ->middleware('throttle:20,1')
    ->name('api.bakes.shared-daily-sales');

Route::prefix('v1/mobile-pos')->group(function () {
    Route::post('/login', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'login']);
    Route::get('/bootstrap', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'bootstrap']);
    Route::post('/sync', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'sync']);
    Route::post('/payments', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'paymentStore']);
    Route::get('/orders', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'orderIndex']);
    Route::post('/orders/reconcile', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'orderReconcile']);
    Route::put('/orders/{id}', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'orderUpdate']);
    Route::post('/orders/{id}/cancel', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'orderCancel']);
    Route::post('/orders/{id}/print', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'orderPrint']);
    Route::get('/print-jobs/pending', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'printJobsPending']);
    Route::post('/print-jobs/{id}/claim', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'printJobClaim'])->whereNumber('id');
    Route::post('/print-jobs/{id}/failed', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'printJobFailed'])->whereNumber('id');
    Route::post('/number-pool', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'numberPool']);
    Route::get('/user', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'userInfo']);
    Route::get('/reservations', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'reservationIndex']);
    Route::post('/reservations', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'reservationStore']);
    Route::get('/deposit-controls', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'depositIndex']);
    Route::post('/deposit-controls', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'depositStore']);
    Route::post('/deposit-controls/{id}/close', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'depositClose']);
    Route::post('/deposit-controls/{id}/reconcile', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'depositReconcile']);
    Route::get('/inventory', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'inventoryIndex']);
    Route::post('/inventory/adjust', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'inventoryAdjust']);
    Route::get('/financial-transactions', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'financialIndex']);
    Route::get('/financial-summary', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'financialSummary']);
    Route::get('/financial-daily', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'financialDaily']);
    Route::get('/financial-periods', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'financialPeriods']);
    Route::get('/payment-tenders', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'paymentTenders']);
    Route::post('/financial-transactions', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'financialStore']);
    Route::get('/weather', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'weather']);
    Route::get('/reports/{type}', [\App\Http\Controllers\Api\V1\MobilePosController::class, 'report']);
});

Route::prefix('v1')->group(function () {
    Route::get('/tools/openapi.json', [\App\Http\Controllers\Api\V1\OpenApiController::class, 'spec'])->middleware(['auth','role:admin']);
    Route::get('/payment-tenders', [\App\Http\Controllers\Api\V1\PaymentTenderController::class, 'index']);
    Route::middleware(['auth','role:admin'])->group(function () {
        Route::get('/reservations', [\App\Http\Controllers\Api\V1\ReservationController::class, 'index']);
        Route::get('/reservations/menu', [\App\Http\Controllers\Api\V1\ReservationController::class, 'menu']);
        Route::get('/reservations/{reservation}', [\App\Http\Controllers\Api\V1\ReservationController::class, 'show'])->whereNumber('reservation');
        Route::post('/reservations', [\App\Http\Controllers\Api\V1\ReservationController::class, 'store']);
        Route::patch('/reservations/{reservation}', [\App\Http\Controllers\Api\V1\ReservationController::class, 'update']);
        Route::delete('/reservations/{reservation}', [\App\Http\Controllers\Api\V1\ReservationController::class, 'destroy']);
        Route::post('/reservations/{reservation}/checkout', [\App\Http\Controllers\Api\V1\ReservationController::class, 'checkout']);
    });
    // Homepage reservation requests (no login): pending until staff confirm
    Route::post('/reservation-requests', [\App\Http\Controllers\Api\V1\PublicReservationController::class, 'store'])
        ->middleware('throttle:5,60');

    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/categories/{category}', [CategoryController::class, 'show']);
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/products/search', [ProductController::class, 'search']);
    Route::get('/products/category/{categoryId}', [ProductController::class, 'byCategory']);
    Route::get('/products/{product}', [ProductController::class, 'show']);

        if (app()->environment('local')) {
            Route::get('/reports/heatmap', [ReportController::class, 'heatmap']);
        }

        Route::middleware('auth')->group(function () {
        // Team calendar: everyone signed in plots their own schedule; admins set operating days
        Route::get('/schedule', [\App\Http\Controllers\Api\V1\ScheduleController::class, 'index']);
        Route::post('/schedule/entries', [\App\Http\Controllers\Api\V1\ScheduleController::class, 'storeEntry']);
        Route::put('/schedule/entries/{entry}', [\App\Http\Controllers\Api\V1\ScheduleController::class, 'updateEntry']);
        Route::patch('/schedule/entries/{entry}/decision', [\App\Http\Controllers\Api\V1\ScheduleController::class, 'decideEntry'])->middleware('role:admin');
        Route::delete('/schedule/entries/{entry}', [\App\Http\Controllers\Api\V1\ScheduleController::class, 'destroyEntry']);
        Route::put('/schedule/days/{date}', [\App\Http\Controllers\Api\V1\ScheduleController::class, 'setDay']);
        Route::delete('/schedule/days/{date}', [\App\Http\Controllers\Api\V1\ScheduleController::class, 'clearDay']);

        Route::middleware('role:cashier|admin|auditor')->group(function () {
            Route::get('/shift-checklist', [\App\Http\Controllers\Api\V1\ShiftChecklistController::class, 'index']);
            Route::post('/shift-checklist', [\App\Http\Controllers\Api\V1\ShiftChecklistController::class, 'store']);
            Route::get('/service-day-notes', [\App\Http\Controllers\Api\V1\ServiceDayNoteController::class, 'show']);
            Route::post('/service-day-notes', [\App\Http\Controllers\Api\V1\ServiceDayNoteController::class, 'store']);
        });

        Route::prefix('deposit-controls')->middleware('role:cashier|admin|auditor')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\DepositControlController::class, 'index']);
            Route::middleware('role:cashier|admin')->group(function () {
                Route::post('/', [\App\Http\Controllers\Api\V1\DepositControlController::class, 'store']);
                Route::post('/{depositControl}/close', [\App\Http\Controllers\Api\V1\DepositControlController::class, 'close']);
                Route::post('/{depositControl}/reconcile', [\App\Http\Controllers\Api\V1\DepositControlController::class, 'reconcile']);
                Route::post('/{depositControl}/reopen', [\App\Http\Controllers\Api\V1\DepositControlController::class, 'reopen']);
                Route::post('/{depositControl}/adjustments', [\App\Http\Controllers\Api\V1\DepositAdjustmentController::class, 'store']);
                Route::post('/adjustments/{depositAdjustment}/approve', [\App\Http\Controllers\Api\V1\DepositAdjustmentController::class, 'approve']);
                Route::post('/adjustments/{depositAdjustment}/reject', [\App\Http\Controllers\Api\V1\DepositAdjustmentController::class, 'reject']);
                Route::post('/adjustments/{depositAdjustment}/cancel', [\App\Http\Controllers\Api\V1\DepositAdjustmentController::class, 'cancel']);
                Route::post('/adjustments/{depositAdjustment}/reopen', [\App\Http\Controllers\Api\V1\DepositAdjustmentController::class, 'reopen']);
                Route::post('/adjustments/{depositAdjustment}/keep', [\App\Http\Controllers\Api\V1\DepositAdjustmentController::class, 'keep']);
                Route::post('/adjustments/{depositAdjustment}/post', [\App\Http\Controllers\Api\V1\DepositAdjustmentController::class, 'post']);
                Route::delete('/{depositControl}', [\App\Http\Controllers\Api\V1\DepositControlController::class, 'destroy']);
            });
        });
        Route::post('/categories', [CategoryController::class, 'store']);
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);

        // Before the {product} routes, or the literal segment binds as a product id.
        Route::post('/products/recalculate-costs', [ProductController::class, 'recalculateCosts']);
        Route::post('/products', [ProductController::class, 'store']);
        Route::put('/products/{product}', [ProductController::class, 'update']);
        Route::post('/products/{product}', [ProductController::class, 'update']);
        Route::post('/products/{product}/calculate-cost', [ProductController::class, 'calculateCost']);
        Route::delete('/products/{product}', [ProductController::class, 'destroy']);

        Route::get('/orders/active', [OrderController::class, 'activeOrders']);
        Route::get('/orders/queue', [OrderController::class, 'queueOrders']);
        Route::patch('/orders/{order}/status', [OrderController::class, 'updateStatus']);
        Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);
        Route::apiResource('orders', OrderController::class);

        Route::post('/payments', [PaymentController::class, 'store']);
        Route::get('/orders/{orderId}/payments', [PaymentController::class, 'orderPayments']);
        Route::post('/payments/{payment}/refund', [PaymentController::class, 'refund']);
        Route::patch('/orders/{order}/payments/{payment}/tender', [PaymentController::class, 'correctTender'])->middleware('role:admin');

        Route::post('/inventory', [InventoryController::class, 'store']);
        Route::get('/inventory', [InventoryController::class, 'index']);
        Route::get('/inventory/low-stock', [InventoryController::class, 'lowStock']);
        Route::post('/inventory/adjust', [InventoryController::class, 'adjust']);
        Route::patch('/inventory/{ingredient}', [InventoryController::class, 'update']);
        Route::delete('/inventory/{ingredient}', [InventoryController::class, 'destroy']);
        Route::post('/inventory/transactions/{transaction}/undo', [InventoryController::class, 'undo']);
        Route::post('/inventory/transactions/{transaction}/undo-production', [InventoryController::class, 'undoProduction']);
        Route::post('/inventory/{ingredient}/produce', [InventoryController::class, 'produce']);
        Route::get('/inventory/{ingredient}/transactions', [InventoryController::class, 'transactions'])->withTrashed();
        Route::get('/inventory-cost-report', \App\Http\Controllers\Api\V1\InventoryReportController::class)->middleware('role:admin|auditor');

        Route::get('/weather', fn (StoreWeather $weather) => response()->json(
            $weather->forecast(CarbonImmutable::now(StoreWeather::TIMEZONE)),
        ));
        Route::get('/reports/predictions', [ReportController::class, 'predictions']);
        Route::get('/reports/predictions/export', [ReportController::class, 'exportPredictions']);
        Route::post('/reports/predictions/replay', [ReportController::class, 'replayPredictions'])->middleware('throttle:2,10');
        Route::get('/reports/production-forecast', [ReportController::class, 'productionForecast']);
        Route::get('/reports/operating-review', [ReportController::class, 'operatingReview']);
        Route::put('/reports/operating-staffing', [ReportController::class, 'storeOperatingStaffing']);
        Route::get('/reports/sales-insights', [ReportController::class, 'salesInsights']);
        Route::get('/reports/daily-sales', [ReportController::class, 'dailySales']);
        Route::get('/reports/monthly-sales', [ReportController::class, 'monthlySales']);
        Route::get('/reports/product-sales', [ReportController::class, 'productSales']);
        Route::get('/reports/product-daily-sales', [ReportController::class, 'productDailySales']);
        Route::get('/reports/inventory-valuation', [ReportController::class, 'inventoryValuation']);
        Route::get('/reports/inventory-transactions', [ReportController::class, 'inventoryTransactions']);
        Route::get('/reports/profit-loss', [ReportController::class, 'profitLoss']);
        Route::get('/reports/daily-chart', [ReportController::class, 'dailyChart']);
        Route::get('/reports/monthly-chart', [ReportController::class, 'monthlyChart']);
        Route::get('/reports/heatmap', [ReportController::class, 'heatmap']);
        Route::get('/reports/analytics', [ReportController::class, 'analytics']);
        Route::get('/reports/ft-breakdown', [ReportController::class, 'ftBreakdown']);
        Route::get('/reports/serving-time', [ReportController::class, 'servingTime']);
        Route::get('/reports/serving-time-orders', [ReportController::class, 'servingTimeOrders']);
        Route::patch('/reports/serving-time-orders/{order}', [ReportController::class, 'updateOrderServingTime']);

        Route::get('/payment-tenders/all', [\App\Http\Controllers\Api\V1\PaymentTenderController::class, 'all']);
        Route::post('/payment-tenders', [\App\Http\Controllers\Api\V1\PaymentTenderController::class, 'store']);
        Route::put('/payment-tenders/{paymentTender}', [\App\Http\Controllers\Api\V1\PaymentTenderController::class, 'update']);
        Route::delete('/payment-tenders/{paymentTender}', [\App\Http\Controllers\Api\V1\PaymentTenderController::class, 'destroy']);

        Route::get('/financial-transactions', [\App\Http\Controllers\Api\V1\FinancialTransactionController::class, 'index']);
        Route::get('/financial-transactions/summary', [\App\Http\Controllers\Api\V1\FinancialTransactionController::class, 'summary']);
        Route::get('/financial-transactions/daily', [\App\Http\Controllers\Api\V1\FinancialTransactionController::class, 'daily']);
        Route::get('/financial-transactions/weekly-cash-flow', [\App\Http\Controllers\Api\V1\FinancialTransactionController::class, 'weeklyCashFlow']);
        Route::get('/financial-transactions/periods', [\App\Http\Controllers\Api\V1\FinancialTransactionController::class, 'periods']);
        Route::post('/financial-transactions', [\App\Http\Controllers\Api\V1\FinancialTransactionController::class, 'store']);
        Route::patch('/financial-transactions/{financialTransaction}', [\App\Http\Controllers\Api\V1\FinancialTransactionController::class, 'update']);
        Route::delete('/financial-transactions/{financialTransaction}', [\App\Http\Controllers\Api\V1\FinancialTransactionController::class, 'destroy']);

        Route::get('/bills/dashboard', [\App\Http\Controllers\Api\V1\BillController::class, 'dashboard']);
        Route::post('/bills/categories', [\App\Http\Controllers\Api\V1\BillController::class, 'categories']);
        Route::get('/bills/summary', [\App\Http\Controllers\Api\V1\BillController::class, 'summary']);
        Route::get('/bills/forecast', [\App\Http\Controllers\Api\V1\BillController::class, 'forecast']);
        Route::get('/bills/payable', [\App\Http\Controllers\Api\V1\BillController::class, 'payable']);
        Route::post('/bills/pay-bulk', [\App\Http\Controllers\Api\V1\BillController::class, 'payBulk']);
        Route::get('/bills', [\App\Http\Controllers\Api\V1\BillController::class, 'index']);
        Route::post('/bills', [\App\Http\Controllers\Api\V1\BillController::class, 'store']);
        Route::put('/bills/{bill}', [\App\Http\Controllers\Api\V1\BillController::class, 'update']);
        Route::delete('/bills/{bill}', [\App\Http\Controllers\Api\V1\BillController::class, 'destroy']);
        Route::post('/bills/{bill}/pay', [\App\Http\Controllers\Api\V1\BillController::class, 'pay']);
        Route::post('/bills/{bill}/installments/{installment}/pay', [\App\Http\Controllers\Api\V1\BillController::class, 'payInstallment']);

        Route::get('/parcels', [\App\Http\Controllers\Api\V1\ParcelController::class, 'index']);
        Route::get('/parcels/{parcel}', [\App\Http\Controllers\Api\V1\ParcelController::class, 'show']);
        Route::post('/parcels', [\App\Http\Controllers\Api\V1\ParcelController::class, 'store']);
        Route::put('/parcels/{parcel}', [\App\Http\Controllers\Api\V1\ParcelController::class, 'update']);
        Route::delete('/parcels/{parcel}', [\App\Http\Controllers\Api\V1\ParcelController::class, 'destroy']);
        Route::post('/parcels/{parcel}/items', [\App\Http\Controllers\Api\V1\ParcelController::class, 'storeItem']);
        Route::put('/parcels/{parcel}/items/{item}', [\App\Http\Controllers\Api\V1\ParcelController::class, 'updateItem']);
        Route::delete('/parcels/{parcel}/items/{item}', [\App\Http\Controllers\Api\V1\ParcelController::class, 'destroyItem']);
        Route::patch('/parcels/{parcel}/items/{item}/toggle', [\App\Http\Controllers\Api\V1\ParcelController::class, 'toggleItem']);

        Route::get('/print-service/settings', [\App\Http\Controllers\Api\V1\PrintServiceController::class, 'getSettings']);
        Route::post('/print-service/settings', [\App\Http\Controllers\Api\V1\PrintServiceController::class, 'saveSettings']);
        Route::post('/print-service/test', [\App\Http\Controllers\Api\V1\PrintServiceController::class, 'testConnection']);
        Route::post('/print-service/clear-config-cache', function () {
            abort_unless(auth()->user()?->hasRole('admin'), 403);
            \Illuminate\Support\Facades\Artisan::call('config:clear');
            \Illuminate\Support\Facades\Artisan::call('cache:clear');
            return response()->json(['ok' => true, 'message' => 'Config and app cache cleared. Broadcasting driver is now: ' . config('broadcasting.default')]);
        });

        // Salaries and payroll: admins only. Employees see their own on the My Pay page.
        Route::middleware('role:admin')->group(function () {
            Route::get('/hris/employees', [HrisController::class, 'employees']);
            Route::post('/hris/employees', [HrisController::class, 'storeEmployee']);
            Route::put('/hris/employees/{employee}', [HrisController::class, 'updateEmployee']);
            Route::delete('/hris/employees/{employee}', [HrisController::class, 'destroyEmployee']);

            Route::get('/hris/payroll', [HrisController::class, 'payrollRecords']);
            Route::get('/hris/payroll-report', [HrisController::class, 'payrollReport'])->middleware('role:admin');
            Route::post('/hris/payroll', [HrisController::class, 'storePayroll']);
            Route::post('/hris/payroll/bulk-release', [HrisController::class, 'bulkReleasePayroll'])->middleware('role:admin');
            Route::post('/hris/payroll/{payrollRecord}/pay', [HrisController::class, 'markPayrollPaid']);
            Route::delete('/hris/payroll/{payrollRecord}', [HrisController::class, 'destroyPayroll']);
        });

        Route::get('/print-jobs', [\App\Http\Controllers\Api\V1\PrintJobController::class, 'index']);
        Route::post('/print-jobs', [\App\Http\Controllers\Api\V1\PrintJobController::class, 'store']);
        Route::post('/print-jobs/test-channels', [\App\Http\Controllers\Api\V1\PrintJobController::class, 'testChannels']);
        Route::post('/print-jobs/test-notification', [\App\Http\Controllers\Api\V1\PrintJobController::class, 'testNotification']);
        Route::post('/print-jobs/{printJob}/ack', [\App\Http\Controllers\Api\V1\PrintJobController::class, 'acknowledge']);
        Route::post('/print-jobs/{printJob}/retry', [\App\Http\Controllers\Api\V1\PrintJobController::class, 'retry']);

        Route::get('/shareholders', [\App\Http\Controllers\Api\V1\ShareholderController::class, 'index']);
        Route::post('/shareholders', [\App\Http\Controllers\Api\V1\ShareholderController::class, 'store']);
        Route::put('/shareholders/{shareholder}', [\App\Http\Controllers\Api\V1\ShareholderController::class, 'update']);
        Route::delete('/shareholders/{shareholder}', [\App\Http\Controllers\Api\V1\ShareholderController::class, 'destroy']);

        Route::get('/royalty-rules', [\App\Http\Controllers\Api\V1\RoyaltyRuleController::class, 'index']);
        Route::post('/royalty-rules', [\App\Http\Controllers\Api\V1\RoyaltyRuleController::class, 'store']);
        Route::put('/royalty-rules/{royaltyRule}', [\App\Http\Controllers\Api\V1\RoyaltyRuleController::class, 'update']);
        Route::delete('/royalty-rules/{royaltyRule}', [\App\Http\Controllers\Api\V1\RoyaltyRuleController::class, 'destroy']);

        Route::get('/product-ownerships', [\App\Http\Controllers\Api\V1\ProductOwnershipController::class, 'index']);
        Route::put('/product-ownerships/{productId}', [\App\Http\Controllers\Api\V1\ProductOwnershipController::class, 'update']);
        Route::delete('/product-ownerships/{productId}', [\App\Http\Controllers\Api\V1\ProductOwnershipController::class, 'destroy']);

        Route::get('/incentive-rules', [\App\Http\Controllers\Api\V1\IncentiveRuleController::class, 'index']);
        Route::post('/incentive-rules', [\App\Http\Controllers\Api\V1\IncentiveRuleController::class, 'store']);
        Route::put('/incentive-rules/{incentiveRule}', [\App\Http\Controllers\Api\V1\IncentiveRuleController::class, 'update']);
        Route::delete('/incentive-rules/{incentiveRule}', [\App\Http\Controllers\Api\V1\IncentiveRuleController::class, 'destroy']);

        Route::get('/distribution/preview', [\App\Http\Controllers\Api\V1\DistributionController::class, 'preview']);
        Route::get('/distribution/trend', [\App\Http\Controllers\Api\V1\DistributionController::class, 'trend']);
        Route::get('/distribution/export', [\App\Http\Controllers\Api\V1\DistributionController::class, 'export']);
        Route::get('/distribution/royalty-analytics', [\App\Http\Controllers\Api\V1\DistributionController::class, 'royaltyAnalytics']);
        Route::get('/distribution/snapshots', [\App\Http\Controllers\Api\V1\DistributionController::class, 'snapshots']);
        Route::get('/distribution/snapshots/{snapshot}', [\App\Http\Controllers\Api\V1\DistributionController::class, 'showSnapshot']);
        Route::post('/distribution/snapshots', [\App\Http\Controllers\Api\V1\DistributionController::class, 'storeSnapshot']);
        Route::post('/distribution/snapshots/{snapshot}/payout', [\App\Http\Controllers\Api\V1\DistributionController::class, 'recordPayout']);

        // Stall Rental (isolated, no FK to POS)
        Route::get('/rental/stalls', [\App\Http\Controllers\Api\V1\RentalController::class, 'stallsIndex']);
        Route::patch('/rental/stalls/{stall}', [\App\Http\Controllers\Api\V1\RentalController::class, 'stallUpdate']);
        Route::get('/rental/tenants', [\App\Http\Controllers\Api\V1\RentalController::class, 'tenantsIndex']);
        Route::post('/rental/tenants', [\App\Http\Controllers\Api\V1\RentalController::class, 'tenantStore']);
        Route::put('/rental/tenants/{tenant}', [\App\Http\Controllers\Api\V1\RentalController::class, 'tenantUpdate']);
        Route::delete('/rental/tenants/{tenant}', [\App\Http\Controllers\Api\V1\RentalController::class, 'tenantDestroy']);
        Route::get('/rental/schedules/day', [\App\Http\Controllers\Api\V1\RentalController::class, 'schedulesDay']);
        Route::get('/rental/schedules/calendar', [\App\Http\Controllers\Api\V1\RentalController::class, 'schedulesCalendar']);
        Route::get('/rental/schedules/timeline', [\App\Http\Controllers\Api\V1\RentalController::class, 'schedulesTimeline']);
        Route::post('/rental/schedules', [\App\Http\Controllers\Api\V1\RentalController::class, 'scheduleStore']);
        Route::put('/rental/schedules/{schedule}', [\App\Http\Controllers\Api\V1\RentalController::class, 'scheduleUpdate']);
        Route::delete('/rental/schedules/{schedule}', [\App\Http\Controllers\Api\V1\RentalController::class, 'scheduleDestroy']);
        Route::get('/rental/stats', [\App\Http\Controllers\Api\V1\RentalController::class, 'stats']);

        Route::get('/tools/tables', [\App\Http\Controllers\Api\V1\ToolsController::class, 'tables']);
        Route::get('/tools/tables/{table}/columns', [\App\Http\Controllers\Api\V1\ToolsController::class, 'columns'])
            ->where('table', '[A-Za-z0-9_]+');
        Route::post('/tools/query', [\App\Http\Controllers\Api\V1\ToolsController::class, 'query']);
    });
});
