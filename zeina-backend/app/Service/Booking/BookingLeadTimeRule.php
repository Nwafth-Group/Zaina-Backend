<?php

namespace App\Service\Booking;

use App\Models\Service;
use App\Models\TransportSetting;
use Illuminate\Support\Carbon;

/**
 * When a customer may still book a time, so the transport plan is known early enough:
 *
 * - normally at least 24 hours (a setting) before the booking starts;
 * - on a service opened for same-day booking, until its closing time, and then only for a
 *   start at least its lead hours (3 by default) after that closing time.
 *
 * Bookings created from the admin portal are not limited by this rule.
 */
class BookingLeadTimeRule
{
    private const TIMEZONE = 'Africa/Cairo';

    /**
     * @param  array<int, string>  $dates
     * @return string|null a message for the customer, or null when the time can be booked
     */
    public function violation(Service $service, array $dates, string $startTime, ?Carbon $now = null): ?string
    {
        $now = ($now ?? Carbon::now(self::TIMEZONE))->copy()->setTimezone(self::TIMEZONE);
        $today = $now->toDateString();
        $isArabic = app()->getLocale() === 'ar';
        $rules = $service->rules;

        foreach ($dates as $date) {
            $date = Carbon::parse($date, self::TIMEZONE)->toDateString();
            $start = Carbon::parse($date, self::TIMEZONE)->setTimeFromTimeString($startTime);

            if ($date === $today) {
                // Whether today is open at all, and until when, is checked by the service's same-day rules.
                $closing = $rules?->same_day_cutoff_time;
                $gap = (int) ($rules?->same_day_lead_time_hours ?? 3);
                if ($closing && $gap > 0) {
                    $earliest = Carbon::parse($date, self::TIMEZONE)->setTimeFromTimeString($closing)->addHours($gap);
                    if ($start->lt($earliest)) {
                        return $isArabic
                            ? "حجوزات اليوم نفسه متاحة للمواعيد من {$earliest->format('H:i')} فصاعداً (بعد وقت الإغلاق بـ {$gap} ساعات)."
                            : "Same-day bookings are available from {$earliest->format('H:i')} onwards ({$gap} hours after closing time).";
                    }
                }

                continue;
            }

            $leadHours = TransportSetting::current()[TransportSetting::BOOKING_MIN_LEAD_HOURS];
            if ($leadHours > 0 && $now->copy()->addHours($leadHours)->gt($start)) {
                return $isArabic
                    ? "يجب الحجز قبل بدء الموعد بـ {$leadHours} ساعة على الأقل."
                    : "Bookings must be made at least {$leadHours} hours before the start time.";
            }
        }

        return null;
    }
}
