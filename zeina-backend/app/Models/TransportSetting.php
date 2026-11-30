<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransportSetting extends Model
{
    /** Customers must book at least this many hours before the booking starts. 0 switches the rule off. */
    public const BOOKING_MIN_LEAD_HOURS = 'booking_min_lead_hours';

    /** Time of the day before at which the next day's plan is locked and its file is final. */
    public const PLAN_LOCK_TIME = 'plan_lock_time';

    public const DEFAULTS = [
        self::BOOKING_MIN_LEAD_HOURS => '24',
        self::PLAN_LOCK_TIME => '18:00',
    ];

    protected $fillable = ['key', 'value'];

    /**
     * @return array{booking_min_lead_hours: int, plan_lock_time: string}
     */
    public static function current(): array
    {
        $stored = static::query()->pluck('value', 'key')->all();
        $values = array_merge(self::DEFAULTS, array_filter($stored, fn ($value): bool => $value !== null && $value !== ''));

        return [
            self::BOOKING_MIN_LEAD_HOURS => max(0, (int) $values[self::BOOKING_MIN_LEAD_HOURS]),
            self::PLAN_LOCK_TIME => substr((string) $values[self::PLAN_LOCK_TIME], 0, 5),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function store(array $values): void
    {
        foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
            static::updateOrCreate(['key' => $key], ['value' => (string) $value]);
        }
    }
}
