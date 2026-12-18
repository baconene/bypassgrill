<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\ForecastSetting;
use App\Services\ForecastReplayComparison;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ForecastSettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/Predictions', ['saved' => ForecastSetting::policy()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $values = $request->validate(ForecastSetting::rules());
        ForecastSetting::updateOrCreate(['id' => 1], ['values' => array_map('intval', $values)]);

        return back()->with('success', 'Prediction settings saved.');
    }

    public function compare(Request $request, ForecastReplayComparison $comparison): JsonResponse
    {
        return response()->json($comparison->compare($request->validate(ForecastSetting::rules())));
    }
}
