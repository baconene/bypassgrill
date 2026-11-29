<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * End-of-shift notes. Staff tag what made a night unusual; tagged nights are left out of the forecast's training
 * because they say more about that night than about normal demand, and repeating causes can later become factors.
 */
class ServiceDayNotes
{
    /** Tag => [label, whether the night is left out of training] */
    public const TAGS = [
        'nothing_unusual' => ['Nothing unusual', false],
        'closed_early' => ['Closed early', true],
        'opened_late' => ['Opened late', true],
        'short_staffed' => ['Short-staffed', true],
        'ran_out_of_stock' => ['Ran out of stock', true],
        'brownout' => ['Brownout or no water', true],
        'heavy_rain' => ['Heavy rain during service', false],
        'event_nearby' => ['Event nearby', true],
        'big_group_order' => ['Big group or catering order', true],
        'other' => ['Something else', true],
    ];

    /** @return array<string, array{tags: list<string>, note: ?string, unusual: bool}> */
    public function forDates(array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        return DB::table('service_day_notes')->whereIn('service_date', $dates)->get(['service_date', 'tags', 'note'])
            ->mapWithKeys(function ($row) {
                $tags = json_decode($row->tags, true) ?: [];

                return [substr((string) $row->service_date, 0, 10) => ['tags' => $tags, 'note' => $row->note, 'unusual' => self::unusual($tags)]];
            })->all();
    }

    /** Dates tagged with anything that leaves them out of training. */
    public function unusualDates(): array
    {
        return DB::table('service_day_notes')->get(['service_date', 'tags'])
            ->filter(fn ($row) => self::unusual(json_decode($row->tags, true) ?: []))
            ->map(fn ($row) => substr((string) $row->service_date, 0, 10))->values()->all();
    }

    public function save(string $date, array $tags, ?string $note, ?int $userId): array
    {
        $tags = array_values(array_unique(array_intersect($tags, array_keys(self::TAGS))));
        $now = now();
        DB::table('service_day_notes')->upsert([[
            'service_date' => $date, 'tags' => json_encode($tags), 'note' => $note ?: null,
            'user_id' => $userId, 'created_at' => $now, 'updated_at' => $now,
        ]], ['service_date'], ['tags', 'note', 'user_id', 'updated_at']);

        return $this->forDates([$date])[$date];
    }

    public static function unusual(array $tags): bool
    {
        foreach ($tags as $tag) {
            if (self::TAGS[$tag][1] ?? false) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{key: string, label: string, leaves_out: bool}> */
    public static function options(): array
    {
        return array_map(fn ($key, $tag) => ['key' => $key, 'label' => $tag[0], 'leaves_out' => $tag[1]], array_keys(self::TAGS), self::TAGS);
    }

    /** Short text for exports: the tags, then the free note. */
    public static function describe(?array $note): string
    {
        if ($note === null) {
            return '';
        }
        $parts = array_map(fn ($tag) => self::TAGS[$tag][0] ?? $tag, $note['tags']);
        if ($note['note']) {
            $parts[] = $note['note'];
        }

        return implode('; ', $parts);
    }
}
