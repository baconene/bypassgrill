<?php

namespace App\Http\Controllers;

use App\Models\AccountingSetting;
use Inertia\Inertia;
use Inertia\Response;

class BillsPageController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('BillsPage', [
            'accountingStartDay' => AccountingSetting::startDay(),
        ]);
    }

    /** Step-by-step flow for paying several bills at once: pick the bills, confirm, choose the tender. */
    public function bulk(): Response
    {
        return Inertia::render('BillsBulkPay', [
            'accountingStartDay' => AccountingSetting::startDay(),
        ]);
    }
}
