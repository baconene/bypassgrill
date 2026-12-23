<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\OperatingDay;
use App\Models\StaffSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The team calendar. Admins decide which days the store operates; everyone plots their own leave,
 * time out and working hours. Everyone can see the whole calendar so cover can be planned.
 */
class ScheduleController extends Controller
{
    /** One month (or any range up to ~6 weeks) of operating days and schedule entries. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['month' => 'nullable|date_format:Y-m']);
        $month = CarbonImmutable::createFromFormat('!Y-m', $data['month'] ?? now()->format('Y-m'));
        // The grid shows the weeks around the month too, Sunday to Saturday
        $from = $month->startOfMonth()->startOfWeek(CarbonImmutable::SUNDAY);
        $to = $month->endOfMonth()->endOfWeek(CarbonImmutable::SATURDAY);

        $days = OperatingDay::whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get()
            ->mapWithKeys(fn (OperatingDay $d) => [substr((string) $d->date, 0, 10) => ['is_open' => $d->is_open, 'note' => $d->note]]);

        $entries = StaffSchedule::with('user:id,name')
            ->whereDate('start_date', '<=', $to->toDateString())
            ->whereDate('end_date', '>=', $from->toDateString())
            ->orderBy('start_date')->orderBy('start_time')
            ->get()
            ->map(fn (StaffSchedule $e) => $this->format($e));

        $user = $request->user();

        return response()->json([
            'month' => $month->format('Y-m'),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => $days,
            'entries' => $entries,
            'people' => $this->isAdmin($user)
                ? User::orderBy('name')->get(['id', 'name'])
                : [['id' => $user->id, 'name' => $user->name]],
            'can_manage_days' => $this->isAdmin($user),
            'me' => $user->id,
            // Admins land on a team overview of the next seven days, whatever month the calendar shows
            'summary' => $this->isAdmin($user) ? $this->weekSummary() : null,
            'pending_approvals' => $this->isAdmin($user)
                ? StaffSchedule::with('user:id,name')->where('approval_status', 'pending')
                    ->orderBy('start_date')->orderBy('id')->get()->map(fn (StaffSchedule $e) => $this->format($e))->values()
                : [],
        ]);
    }

    /** Today and the six days after it: operating status, every entry, and the team on the roster. */
    private function weekSummary(): array
    {
        $from = CarbonImmutable::today();
        $to = $from->addDays(6);

        $days = OperatingDay::whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get()
            ->mapWithKeys(fn (OperatingDay $d) => [substr((string) $d->date, 0, 10) => ['is_open' => $d->is_open, 'note' => $d->note]]);

        $entries = StaffSchedule::with('user:id,name')
            ->whereDate('start_date', '<=', $to->toDateString())
            ->whereDate('end_date', '>=', $from->toDateString())
            ->orderBy('start_time')
            ->get();

        // The roster is everyone in a store role, plus anyone (an admin, say) who plotted time this week
        $roster = User::whereHas('roles', fn ($q) => $q->whereIn('name', ['staff', 'cashier', 'kitchen']))->get(['id', 'name'])
            ->merge($entries->pluck('user')->filter())
            ->unique('id')
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
            ->values();

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => $days,
            'entries' => $entries->map(fn (StaffSchedule $e) => $this->format($e))->values(),
            'roster' => $roster,
        ];
    }

    public function storeEntry(Request $request): JsonResponse
    {
        $entry = new StaffSchedule(['created_by' => $request->user()->id]);
        $entry->fill($this->validated($request, null));
        $entry->save();

        return response()->json($this->format($entry->load('user:id,name')), 201);
    }

    public function updateEntry(Request $request, StaffSchedule $entry): JsonResponse
    {
        $entry = DB::transaction(function () use ($request, $entry) {
            $entry = StaffSchedule::query()->lockForUpdate()->findOrFail($entry->id);
            $this->authorizeEntry($request, $entry);
            $entry->fill($this->validated($request, $entry));
            $entry->forceFill([
                'approval_status' => 'pending',
                'approval_version' => $entry->approval_version + 1,
                'reviewed_by' => null,
                'reviewed_at' => null,
            ])->save();

            return $entry;
        });

        return response()->json($this->format($entry->fresh()->load('user:id,name')));
    }

    public function decideEntry(Request $request, StaffSchedule $entry): JsonResponse
    {
        abort_unless($this->isAdmin($request->user()), 403, 'Only an administrator can approve or reject schedules.');
        $data = $request->validate([
            'approval_status' => ['required', Rule::in(['approved', 'rejected'])],
            'approval_version' => 'required|integer|min:1',
        ]);

        $entry = DB::transaction(function () use ($request, $entry, $data) {
            $entry = StaffSchedule::query()->lockForUpdate()->findOrFail($entry->id);
            abort_unless($entry->approval_status === 'pending' && $entry->approval_version === (int) $data['approval_version'], 409, 'This request has changed or already been reviewed. Refresh the schedule.');
            $entry->forceFill([
                'approval_status' => $data['approval_status'],
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ])->save();

            return $entry;
        });

        return response()->json($this->format($entry->load('user:id,name')));
    }

    public function destroyEntry(Request $request, StaffSchedule $entry): JsonResponse
    {
        DB::transaction(function () use ($request, $entry) {
            $entry = StaffSchedule::query()->lockForUpdate()->findOrFail($entry->id);
            $this->authorizeEntry($request, $entry);
            abort_if($entry->approval_status === 'approved' && ! $this->isAdmin($request->user()), 403, 'Ask an administrator to remove an approved schedule.');
            $entry->delete();
        });

        return response()->json(null, 204);
    }

    /** Admin: mark a date as operating or closed, with an optional note. */
    public function setDay(Request $request, string $date): JsonResponse
    {
        abort_unless($this->isAdmin($request->user()), 403, 'Only an admin can set operating days.');
        $date = $this->parseDate($date);
        $data = $request->validate([
            'is_open' => 'required|boolean',
            'note' => 'nullable|string|max:160',
        ]);

        $day = OperatingDay::updateOrCreate(['date' => $date], [
            'is_open' => $data['is_open'],
            'note' => isset($data['note']) && trim($data['note']) !== '' ? trim($data['note']) : null,
            'updated_by' => $request->user()->id,
        ]);

        return response()->json(['date' => $date, 'is_open' => $day->is_open, 'note' => $day->note]);
    }

    /** Admin: clear a date back to "not set". */
    public function clearDay(Request $request, string $date): JsonResponse
    {
        abort_unless($this->isAdmin($request->user()), 403, 'Only an admin can set operating days.');
        OperatingDay::where('date', $this->parseDate($date))->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?StaffSchedule $entry): array
    {
        $data = $request->validate([
            'user_id' => 'nullable|integer|exists:users,id',
            'type' => ['required', Rule::in(StaffSchedule::TYPES)],
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'start_time' => 'nullable|date_format:H:i|required_with:end_time',
            'end_time' => 'nullable|date_format:H:i|required_with:start_time',
            'note' => 'nullable|string|max:255',
        ]);

        $user = $request->user();
        // Only admins plot for other people; everyone else always plots for themselves
        $ownerId = $this->isAdmin($user) ? (int) ($data['user_id'] ?? $entry?->user_id ?? $user->id) : ($entry?->user_id ?? $user->id);

        if (CarbonImmutable::parse($data['start_date'])->diffInDays(CarbonImmutable::parse($data['end_date'])) > 92) {
            throw ValidationException::withMessages(['end_date' => 'Keep one entry to three months or less.']);
        }
        if ($data['type'] === 'shift' && empty($data['start_time'])) {
            throw ValidationException::withMessages(['start_time' => 'Add the hours for a working shift.']);
        }
        if (! empty($data['start_time']) && $data['end_time'] <= $data['start_time']) {
            throw ValidationException::withMessages(['end_time' => 'The end time must be after the start time.']);
        }

        return [
            'user_id' => $ownerId,
            'type' => $data['type'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'start_time' => $data['start_time'] ?? null,
            'end_time' => $data['end_time'] ?? null,
            'note' => isset($data['note']) && trim($data['note']) !== '' ? trim($data['note']) : null,
        ];
    }

    private function authorizeEntry(Request $request, StaffSchedule $entry): void
    {
        $user = $request->user();
        abort_unless($entry->user_id === $user->id || $this->isAdmin($user), 403, 'You can only change your own schedule.');
    }

    private function isAdmin(?User $user): bool
    {
        return (bool) $user?->hasRole('admin');
    }

    private function parseDate(string $date): string
    {
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) !== false, 404);

        return $date;
    }

    private function format(StaffSchedule $e): array
    {
        return [
            'id' => $e->id,
            'user_id' => $e->user_id,
            'user_name' => $e->user?->name,
            'type' => $e->type,
            'start_date' => $e->start_date->toDateString(),
            'end_date' => $e->end_date->toDateString(),
            'start_time' => $e->start_time ? substr($e->start_time, 0, 5) : null,
            'end_time' => $e->end_time ? substr($e->end_time, 0, 5) : null,
            'note' => $e->note,
            'approval_status' => $e->approval_status,
            'approval_version' => $e->approval_version,
            'reviewed_by' => $e->reviewed_by,
            'reviewed_at' => $e->reviewed_at?->toDateTimeString(),
        ];
    }
}
