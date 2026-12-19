<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\QueueMonitorController;
use App\Http\Controllers\InventoryPageController;
use App\Http\Controllers\ProductPageController;
use App\Http\Controllers\ReportPageController;
use App\Http\Controllers\FinancialPageController;
use App\Http\Controllers\BillsPageController;
use App\Http\Controllers\OrderDetailPageController;
use App\Http\Controllers\HrisPageController;
use App\Http\Controllers\ParcelPageController;
use App\Http\Controllers\WelcomeController;

Route::get('/', [WelcomeController::class, 'index'])->name('home');
// The previous homepage, set aside when the new one launched
Route::get('/classic', [WelcomeController::class, 'classic'])->name('home.classic');

// Public, read-only training pages. Screenshots contain fictional sample data.
Route::inertia('/demo/functionality', 'DemoFunctionality')->name('demo.functionality');
Route::inertia('/demo/functionality/dashboard', 'DemoFunctionality', ['guide' => 'dashboard'])->name('demo.dashboard');
Route::inertia('/demo/functionality/orders', 'DemoFunctionality', ['guide' => 'orders'])->name('demo.orders');
Route::inertia('/demo/functionality/deposit-control', 'DemoFunctionality', ['guide' => 'deposit-control'])->name('demo.deposit');
Route::inertia('/demo/functionality/financial', 'DemoFunctionality', ['guide' => 'financial'])->name('demo.financial');
Route::inertia('/demo/functionality/reports', 'DemoFunctionality', ['guide' => 'reports'])->name('demo.reports');
Route::get('/demo/functionality/reports/{report}', function (string $report) {
    abort_unless(in_array($report, [
        'orders', 'daily', 'monthly', 'products', 'pl',
        'financial', 'bills', 'inventory', 'heatmap', 'serving',
    ], true), 404);

    return \Inertia\Inertia::render('DemoFunctionality', ['guide' => 'reports-'.$report]);
})->name('demo.reports.guide');
Route::inertia('/demo/functionality/POS', 'DemoFunctionality', ['guide' => 'POS'])->name('demo.pos');
Route::get('/demo/functionality/POS/{guide}', function (string $guide) {
    abort_unless(in_array($guide, ['cancelOrder', 'pendingPayment', 'modifyOrder', 'gcash', 'receipt'], true), 404);

    return \Inertia\Inertia::render('DemoFunctionality', ['guide' => $guide]);
})->name('demo.pos.guide');

Route::get('/public/orders/{token}', [\App\Http\Controllers\PublicOrderController::class, 'show'])
    ->where('token', '[0-9a-f]{32}')
    ->name('public.orders.show');

Route::inertia('/printing-architecture', 'PrintingArchitecture')
    ->name('printing.architecture');

Route::inertia('/hi-tan', 'HiTan')
    ->name('hi.tan');

Route::inertia('/gumroadDescription', 'GumroadDescription')
    ->name('gumroad.description');

Route::get('menu/{id}', [MenuController::class, 'show'])
    ->where('id', '[0-9]+')
    ->name('menu.show');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('/reports/daily-sales/share', [\App\Http\Controllers\Api\V1\BakesDailySalesController::class, 'createShare'])
        ->middleware(['role:admin', 'throttle:10,1'])
        ->name('reports.daily-sales.share');

    Route::inertia('deposit-control', 'DepositControlPage')
        ->name('deposit-control.index')->middleware('role:cashier|admin|auditor');
    Route::inertia('deposit-control/history', 'DepositControlPage', ['historyView' => true])
        ->name('deposit-control.history')->middleware('role:cashier|admin|auditor');
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::inertia('reservations', 'Reservations')->name('reservations.index')->middleware('role:admin');
    Route::middleware('role:admin')->group(function () {
        Route::get('reservations/new', fn () => \Inertia\Inertia::render('reservations/ReservationForm', ['id' => null]))->name('reservations.create');
        Route::get('reservations/{reservation}', fn (int $reservation) => \Inertia\Inertia::render('reservations/ReservationDetail', ['id' => $reservation]))
            ->whereNumber('reservation')->name('reservations.show');
        Route::get('reservations/{reservation}/edit', fn (int $reservation) => \Inertia\Inertia::render('reservations/ReservationForm', ['id' => $reservation]))
            ->whereNumber('reservation')->name('reservations.edit');
    });

    Route::get('pos', [PosController::class, 'index'])
        ->name('pos.index')
        ->middleware('can:create orders');

    Route::get('kitchen', [QueueMonitorController::class, 'index'])
        ->name('kitchen.index')
        ->middleware('role_or_permission:update orders|staff');

    Route::inertia('schedule', 'Schedule')->name('schedule.index');
    Route::get('my-pay', [\App\Http\Controllers\MyPayPageController::class, 'index'])->name('my-pay.index');

    Route::get('inventory', [InventoryPageController::class, 'index'])
        ->name('inventory.index')
        ->middleware('can:view inventory');

    Route::get('products', [ProductPageController::class, 'index'])
        ->name('products.index')
        ->middleware('role:admin');

    Route::get('orders/{order}', [OrderDetailPageController::class, 'show'])
        ->name('orders.detail')
        ->middleware('can:view orders');

    Route::get('financial', [FinancialPageController::class, 'index'])
        ->name('financial.index')
        ->middleware(['can:view reports', 'role:admin|auditor']);

    Route::get('bills', [BillsPageController::class, 'index'])
        ->name('bills.index')
        ->middleware(['can:view reports', 'role:admin|auditor']);

    Route::get('bills/pay-bulk', [BillsPageController::class, 'bulk'])
        ->name('bills.pay-bulk')
        ->middleware(['can:view reports', 'role:admin|auditor']);

    Route::inertia('production-forecast', 'ProductionForecast')
        ->name('production.forecast')->middleware('can:view reports');

    Route::get('reports', [ReportPageController::class, 'index'])
        ->name('reports.index')
        ->middleware('can:view reports');

    Route::get('hris', [HrisPageController::class, 'index'])
        ->name('hris.index')
        ->middleware('role:admin');

    Route::get('distribution', [\App\Http\Controllers\DistributionPageController::class, 'index'])
        ->name('distribution.index')
        ->middleware('role:admin');

    // Tools — read-only SQL console (admin only)
    Route::get('tools/api', fn () => \Inertia\Inertia::render('Tools/ApiTester'))->name('tools.api')->middleware('role:admin');

    Route::get('tools', [\App\Http\Controllers\ToolsPageController::class, 'index'])
        ->name('tools.index')
        ->middleware('role:admin');

    // System documentation
    Route::get('documentation', fn () => \Inertia\Inertia::render('Documentation'))
        ->name('documentation.index')
        ->middleware('role:admin');
    Route::get('documentation/{module}', fn (string $module) => \Inertia\Inertia::render('Documentation/Detail', ['module' => $module]))
        ->name('documentation.detail')
        ->middleware('role:admin')
        ->where('module', '[a-z-]+');

    // Parcel Tracking
    Route::get('parcels', [ParcelPageController::class, 'index'])
        ->name('parcels.index');
    Route::get('parcels/{parcel}', [ParcelPageController::class, 'show'])
        ->name('parcels.show');

    // Stall Mapping
    Route::get('mapping', fn () => \Inertia\Inertia::render('Mapping'))
        ->name('mapping')
        ->middleware('role:admin');
});

require __DIR__.'/settings.php';
