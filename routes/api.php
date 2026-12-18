<?php

use App\Http\Controllers\Api\V1\BakesDailySalesController;
use App\Http\Controllers\Api\V1\BillController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\DepositAdjustmentController;
use App\Http\Controllers\Api\V1\DepositControlController;
use App\Http\Controllers\Api\V1\DistributionController;
use App\Http\Controllers\Api\V1\FinancialTransactionController;
use App\Http\Controllers\Api\V1\HrisController;
use App\Http\Controllers\Api\V1\IncentiveRuleController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\InventoryReportController;
use App\Http\Controllers\Api\V1\MobilePosController;
use App\Http\Controllers\Api\V1\OpenApiController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\ParcelController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PaymentTenderController;
use App\Http\Controllers\Api\V1\PrintJobController;
use App\Http\Controllers\Api\V1\PrintServiceController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductOwnershipController;
use App\Http\Controllers\Api\V1\PublicReservationController;
use App\Http\Controllers\Api\V1\RentalController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ReservationController;
use App\Http\Controllers\Api\V1\RoyaltyRuleController;
use App\Http\Controllers\Api\V1\ServiceDayNoteController;
use App\Http\Controllers\Api\V1\ShareholderController;
use App\Http\Controllers\Api\V1\ShiftChecklistController;
use App\Http\Controllers\Api\V1\ToolsController;
use App\Services\StoreWeather;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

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
    Route::post('/login', [MobilePosController::class, 'login']);
    Route::get('/bootstrap', [MobilePosController::class, 'bootstrap']);
    Route::post('/sync', [MobilePosController::class, 'sync']);
    Route::post('/payments', [MobilePosController::class, 'paymentStore']);
    Route::get('/orders', [MobilePosController::class, 'orderIndex']);
    Route::post('/orders/reconcile', [MobilePosController::class, 'orderReconcile']);
    Route::put('/orders/{id}', [MobilePosController::class, 'orderUpdate']);
    Route::post('/orders/{id}/cancel', [MobilePosController::class, 'orderCancel']);
    Route::post('/orders/{id}/print', [MobilePosController::class, 'orderPrint']);
    Route::get('/print-jobs/pending', [MobilePosController::class, 'printJobsPending']);
    Route::post('/print-jobs/{id}/claim', [MobilePosController::class, 'printJobClaim'])->whereNumber('id');
    Route::post('/print-jobs/{id}/failed', [MobilePosController::class, 'printJobFailed'])->whereNumber('id');
    Route::post('/number-pool', [MobilePosController::class, 'numberPool']);
    Route::get('/user', [MobilePosController::class, 'userInfo']);
    Route::get('/reservations', [MobilePosController::class, 'reservationIndex']);
    Route::post('/reservations', [MobilePosController::class, 'reservationStore']);
    Route::get('/deposit-controls', [MobilePosController::class, 'depositIndex']);
    Route::post('/deposit-controls', [MobilePosController::class, 'depositStore']);
    Route::post('/deposit-controls/{id}/close', [MobilePosController::class, 'depositClose']);
    Route::post('/deposit-controls/{id}/reconcile', [MobilePosController::class, 'depositReconcile']);
    Route::get('/inventory', [MobilePosController::class, 'inventoryIndex']);
    Route::post('/inventory/adjust', [MobilePosController::class, 'inventoryAdjust']);
    Route::get('/financial-transactions', [MobilePosController::class, 'financialIndex']);
    Route::get('/financial-summary', [MobilePosController::class, 'financialSummary']);
    Route::get('/financial-daily', [MobilePosController::class, 'financialDaily']);
    Route::get('/financial-periods', [MobilePosController::class, 'financialPeriods']);
    Route::get('/payment-tenders', [MobilePosController::class, 'paymentTenders']);
    Route::post('/financial-transactions', [MobilePosController::class, 'financialStore']);
    Route::get('/weather', [MobilePosController::class, 'weather']);
    Route::get('/reports/{type}', [MobilePosController::class, 'report']);
});

Route::prefix('v1')->group(function () {
    Route::get('/tools/openapi.json', [OpenApiController::class, 'spec'])->middleware(['auth', 'role:admin']);
    Route::get('/payment-tenders', [PaymentTenderController::class, 'index']);
    Route::middleware(['auth', 'role:admin'])->group(function () {
        Route::get('/reservations', [ReservationController::class, 'index']);
        Route::get('/reservations/menu', [ReservationController::class, 'menu']);
        Route::get('/reservations/{reservation}', [ReservationController::class, 'show'])->whereNumber('reservation');
        Route::post('/reservations', [ReservationController::class, 'store']);
        Route::patch('/reservations/{reservation}', [ReservationController::class, 'update']);
        Route::delete('/reservations/{reservation}', [ReservationController::class, 'destroy']);
        Route::post('/reservations/{reservation}/checkout', [ReservationController::class, 'checkout']);
    });
    // Homepage reservation requests (no login): pending until staff confirm
    Route::post('/reservation-requests', [PublicReservationController::class, 'store'])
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
        Route::middleware('role:cashier|admin|auditor')->group(function () {
            Route::get('/shift-checklist', [ShiftChecklistController::class, 'index']);
            Route::post('/shift-checklist', [ShiftChecklistController::class, 'store']);
            Route::get('/service-day-notes', [ServiceDayNoteController::class, 'show']);
            Route::post('/service-day-notes', [ServiceDayNoteController::class, 'store']);
        });

        Route::prefix('deposit-controls')->middleware('role:cashier|admin|auditor')->group(function () {
            Route::get('/', [DepositControlController::class, 'index']);
            Route::middleware('role:cashier|admin')->group(function () {
                Route::post('/', [DepositControlController::class, 'store']);
                Route::post('/{depositControl}/close', [DepositControlController::class, 'close']);
                Route::post('/{depositControl}/reconcile', [DepositControlController::class, 'reconcile']);
                Route::post('/{depositControl}/reopen', [DepositControlController::class, 'reopen']);
                Route::post('/{depositControl}/adjustments', [DepositAdjustmentController::class, 'store']);
                Route::post('/adjustments/{depositAdjustment}/approve', [DepositAdjustmentController::class, 'approve']);
                Route::post('/adjustments/{depositAdjustment}/reject', [DepositAdjustmentController::class, 'reject']);
                Route::post('/adjustments/{depositAdjustment}/cancel', [DepositAdjustmentController::class, 'cancel']);
                Route::post('/adjustments/{depositAdjustment}/reopen', [DepositAdjustmentController::class, 'reopen']);
                Route::post('/adjustments/{depositAdjustment}/keep', [DepositAdjustmentController::class, 'keep']);
                Route::post('/adjustments/{depositAdjustment}/post', [DepositAdjustmentController::class, 'post']);
                Route::delete('/{depositControl}', [DepositControlController::class, 'destroy']);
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
        Route::get('/inventory-cost-report', InventoryReportController::class)->middleware('role:admin|auditor');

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

        Route::get('/payment-tenders/all', [PaymentTenderController::class, 'all']);
        Route::post('/payment-tenders', [PaymentTenderController::class, 'store']);
        Route::put('/payment-tenders/{paymentTender}', [PaymentTenderController::class, 'update']);
        Route::delete('/payment-tenders/{paymentTender}', [PaymentTenderController::class, 'destroy']);

        Route::get('/financial-transactions', [FinancialTransactionController::class, 'index']);
        Route::get('/financial-transactions/summary', [FinancialTransactionController::class, 'summary']);
        Route::get('/financial-transactions/daily', [FinancialTransactionController::class, 'daily']);
        Route::get('/financial-transactions/weekly-cash-flow', [FinancialTransactionController::class, 'weeklyCashFlow']);
        Route::get('/financial-transactions/periods', [FinancialTransactionController::class, 'periods']);
        Route::post('/financial-transactions', [FinancialTransactionController::class, 'store']);
        Route::patch('/financial-transactions/{financialTransaction}', [FinancialTransactionController::class, 'update']);
        Route::delete('/financial-transactions/{financialTransaction}', [FinancialTransactionController::class, 'destroy']);

        Route::get('/bills/dashboard', [BillController::class, 'dashboard']);
        Route::post('/bills/categories', [BillController::class, 'categories']);
        Route::get('/bills/summary', [BillController::class, 'summary']);
        Route::get('/bills/forecast', [BillController::class, 'forecast']);
        Route::get('/bills/payable', [BillController::class, 'payable']);
        Route::post('/bills/pay-bulk', [BillController::class, 'payBulk']);
        Route::get('/bills', [BillController::class, 'index']);
        Route::post('/bills', [BillController::class, 'store']);
        Route::put('/bills/{bill}', [BillController::class, 'update']);
        Route::delete('/bills/{bill}', [BillController::class, 'destroy']);
        Route::post('/bills/{bill}/pay', [BillController::class, 'pay']);
        Route::post('/bills/{bill}/installments/{installment}/pay', [BillController::class, 'payInstallment']);

        Route::get('/parcels', [ParcelController::class, 'index']);
        Route::get('/parcels/{parcel}', [ParcelController::class, 'show']);
        Route::post('/parcels', [ParcelController::class, 'store']);
        Route::put('/parcels/{parcel}', [ParcelController::class, 'update']);
        Route::delete('/parcels/{parcel}', [ParcelController::class, 'destroy']);
        Route::post('/parcels/{parcel}/items', [ParcelController::class, 'storeItem']);
        Route::put('/parcels/{parcel}/items/{item}', [ParcelController::class, 'updateItem']);
        Route::delete('/parcels/{parcel}/items/{item}', [ParcelController::class, 'destroyItem']);
        Route::patch('/parcels/{parcel}/items/{item}/toggle', [ParcelController::class, 'toggleItem']);

        Route::get('/print-service/settings', [PrintServiceController::class, 'getSettings']);
        Route::post('/print-service/settings', [PrintServiceController::class, 'saveSettings']);
        Route::post('/print-service/test', [PrintServiceController::class, 'testConnection']);
        Route::post('/print-service/clear-config-cache', function () {
            abort_unless(auth()->user()?->hasRole('admin'), 403);
            Artisan::call('config:clear');
            Artisan::call('cache:clear');

            return response()->json(['ok' => true, 'message' => 'Config and app cache cleared. Broadcasting driver is now: '.config('broadcasting.default')]);
        });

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

        Route::get('/print-jobs', [PrintJobController::class, 'index']);
        Route::post('/print-jobs', [PrintJobController::class, 'store']);
        Route::post('/print-jobs/test-channels', [PrintJobController::class, 'testChannels']);
        Route::post('/print-jobs/test-notification', [PrintJobController::class, 'testNotification']);
        Route::post('/print-jobs/{printJob}/ack', [PrintJobController::class, 'acknowledge']);
        Route::post('/print-jobs/{printJob}/retry', [PrintJobController::class, 'retry']);

        Route::get('/shareholders', [ShareholderController::class, 'index']);
        Route::post('/shareholders', [ShareholderController::class, 'store']);
        Route::put('/shareholders/{shareholder}', [ShareholderController::class, 'update']);
        Route::delete('/shareholders/{shareholder}', [ShareholderController::class, 'destroy']);

        Route::get('/royalty-rules', [RoyaltyRuleController::class, 'index']);
        Route::post('/royalty-rules', [RoyaltyRuleController::class, 'store']);
        Route::put('/royalty-rules/{royaltyRule}', [RoyaltyRuleController::class, 'update']);
        Route::delete('/royalty-rules/{royaltyRule}', [RoyaltyRuleController::class, 'destroy']);

        Route::get('/product-ownerships', [ProductOwnershipController::class, 'index']);
        Route::put('/product-ownerships/{productId}', [ProductOwnershipController::class, 'update']);
        Route::delete('/product-ownerships/{productId}', [ProductOwnershipController::class, 'destroy']);

        Route::get('/incentive-rules', [IncentiveRuleController::class, 'index']);
        Route::post('/incentive-rules', [IncentiveRuleController::class, 'store']);
        Route::put('/incentive-rules/{incentiveRule}', [IncentiveRuleController::class, 'update']);
        Route::delete('/incentive-rules/{incentiveRule}', [IncentiveRuleController::class, 'destroy']);

        Route::get('/distribution/preview', [DistributionController::class, 'preview']);
        Route::get('/distribution/trend', [DistributionController::class, 'trend']);
        Route::get('/distribution/export', [DistributionController::class, 'export']);
        Route::get('/distribution/royalty-analytics', [DistributionController::class, 'royaltyAnalytics']);
        Route::get('/distribution/snapshots', [DistributionController::class, 'snapshots']);
        Route::get('/distribution/snapshots/{snapshot}', [DistributionController::class, 'showSnapshot']);
        Route::post('/distribution/snapshots', [DistributionController::class, 'storeSnapshot']);
        Route::post('/distribution/snapshots/{snapshot}/payout', [DistributionController::class, 'recordPayout']);

        // Stall Rental (isolated, no FK to POS)
        Route::get('/rental/stalls', [RentalController::class, 'stallsIndex']);
        Route::patch('/rental/stalls/{stall}', [RentalController::class, 'stallUpdate']);
        Route::get('/rental/tenants', [RentalController::class, 'tenantsIndex']);
        Route::post('/rental/tenants', [RentalController::class, 'tenantStore']);
        Route::put('/rental/tenants/{tenant}', [RentalController::class, 'tenantUpdate']);
        Route::delete('/rental/tenants/{tenant}', [RentalController::class, 'tenantDestroy']);
        Route::get('/rental/schedules/day', [RentalController::class, 'schedulesDay']);
        Route::get('/rental/schedules/calendar', [RentalController::class, 'schedulesCalendar']);
        Route::get('/rental/schedules/timeline', [RentalController::class, 'schedulesTimeline']);
        Route::post('/rental/schedules', [RentalController::class, 'scheduleStore']);
        Route::put('/rental/schedules/{schedule}', [RentalController::class, 'scheduleUpdate']);
        Route::delete('/rental/schedules/{schedule}', [RentalController::class, 'scheduleDestroy']);
        Route::get('/rental/stats', [RentalController::class, 'stats']);

        Route::get('/tools/tables', [ToolsController::class, 'tables']);
        Route::get('/tools/tables/{table}/columns', [ToolsController::class, 'columns'])
            ->where('table', '[A-Za-z0-9_]+');
        Route::post('/tools/query', [ToolsController::class, 'query']);
    });
});
