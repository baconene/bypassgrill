<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ServiceDayNotes;
use App\Services\StoreWeather;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ServiceDayNoteController extends Controller
{
    public function __construct(private ServiceDayNotes $notes) {}

    public function show(Request $request): JsonResponse
    {
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date']
            ?? CarbonImmutable::now(StoreWeather::TIMEZONE)->toDateString();

        return response()->json([
            'date' => $date,
            'note' => $this->notes->forDates([$date])[$date] ?? null,
            'options' => ServiceDayNotes::options(),
        ]);
    }

    /** Tonight's note by the shift (admin or cashier); earlier dates by an admin only. */
    public function store(Request $request): JsonResponse
    {
        $today = CarbonImmutable::now(StoreWeather::TIMEZONE)->toDateString();
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'tags' => ['required', 'array', 'min:1'],
            'tags.*' => ['string', Rule::in(array_keys(ServiceDayNotes::TAGS))],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $user = $request->user();
        abort_unless($user->hasRole('admin') || ($data['date'] === $today && $user->hasRole('cashier')), 403);

        return response()->json([
            'date' => $data['date'],
            'note' => $this->notes->save($data['date'], $data['tags'], $data['note'] ?? null, $user->id),
            'options' => ServiceDayNotes::options(),
        ]);
    }
}
