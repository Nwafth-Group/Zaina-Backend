<?php

namespace App\Service\Transport;

use App\Models\CompanyInfo;
use App\Models\TransportLeg;
use App\Models\TransportTrip;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Excel files of the automatic plan, the way drivers and workers are told about their day.
 * Written as an HTML table that Excel opens, like the other exports of the portal.
 */
class TransportPlanExporter
{
    public function drivers(string $date): StreamedResponse
    {
        $legs = $this->legs($date);
        $pickups = $legs->whereNotNull('pickup_stop_id')->groupBy('pickup_stop_id');
        $dropoffs = $legs->whereNotNull('dropoff_stop_id')->groupBy('dropoff_stop_id');

        $trips = TransportTrip::with(['stops', 'vehicle', 'driver'])
            ->whereDate('service_date', $date)
            ->orderBy('vehicle_id')
            ->orderBy('planned_start_time')
            ->get();

        $names = fn ($group): string => $group ? $group->map(fn (TransportLeg $leg): string => (string) $leg->worker?->name)->filter()->implode('، ') : '';

        $rows = [];
        foreach ($trips as $trip) {
            $driver = $trip->driver ?? $trip->vehicle?->driver;
            $driverText = $driver ? $driver->name.' ('.$driver->mobile.')' : 'بلا سائق';
            $tripWindow = $this->time($trip->planned_start_time).' - '.$this->time($trip->planned_end_time);

            $rows[] = [
                '__group' => ($trip->vehicle?->name ?? '—').' — السائق: '.$driverText.' | الرحلة '.$trip->sequence.' ('.$tripWindow.')',
            ];

            foreach ($trip->stops as $stop) {
                $on = $pickups->get($stop->id);
                $off = $dropoffs->get($stop->id);
                $customerLeg = $stop->location_type === 'customer' ? ($off?->first() ?? $on?->first()) : null;
                $booking = $customerLeg ? ($off?->first() ? $customerLeg->toBooking : $customerLeg->fromBooking) : null;

                $locationText = match ($stop->location_type) {
                    'depot' => 'المقر · '.$stop->label,
                    'point' => 'نقطة تجمّع · '.$stop->label,
                    default => trim($this->customerName($booking).' — '.$stop->label, ' —'),
                };

                $rows[] = [
                    $stop->sequence,
                    ['value' => $this->time($stop->planned_arrival_time), 'ltr' => true],
                    $locationText,
                    $names($on) ?: '—',
                    $names($off) ?: '—',
                    $stop->load_after,
                ];
            }
        }

        return $this->stream(
            "transport_drivers_{$date}.xls",
            'كشف السائقين',
            $date,
            ['#', 'الوقت', 'المحطة والعنوان', 'يصعد', 'ينزل', 'الحمولة'],
            $rows,
        );
    }

    public function workers(string $date): StreamedResponse
    {
        $rows = [];
        $grouped = $this->legs($date)
            ->sortBy([['worker_id', 'asc'], ['pickup_earliest', 'asc']])
            ->groupBy('worker_id');

        foreach ($grouped as $workerLegs) {
            $first = $workerLegs->first();
            $workerName = $first->worker?->name ?? '—';
            $workerPhone = $first->worker?->phone_number ? ' ('.$first->worker->phone_number.')' : '';

            $rows[] = [
                '__group' => $workerName.$workerPhone,
            ];

            foreach ($workerLegs as $leg) {
                $booking = $leg->type === TransportLeg::TYPE_OUTBOUND ? $leg->toBooking : $leg->fromBooking;
                $pickupPlace = $leg->pickupStop?->location_type === 'customer' ? 'عند العميل' : $leg->pickupStop?->label;
                $dropoffPlace = $leg->dropoffStop?->location_type === 'customer' ? 'عند العميل' : $leg->dropoffStop?->label;
                $customerInfo = trim($this->customerName($booking).' — '.($booking?->address?->formatted_address ?? ''), ' —');

                $rows[] = [
                    match ($leg->type) {
                        TransportLeg::TYPE_OUTBOUND => 'ذهاب إلى العميل',
                        TransportLeg::TYPE_TRANSFER => 'تنقّل إلى عميل آخر',
                        default => 'عودة',
                    },
                    match ($leg->status) {
                        'planned' => $leg->vehicle?->name,
                        'external' => 'خارج الحافلات',
                        default => 'لم تُحدَّد حافلة بعد',
                    },
                    trim($this->time($leg->planned_pickup_time).' · '.$pickupPlace, ' ·') ?: '—',
                    trim($this->time($leg->planned_dropoff_time).' · '.$dropoffPlace, ' ·') ?: '—',
                    $customerInfo ?: '—',
                    ['value' => $this->time($leg->service_start).' - '.$this->time($leg->service_end), 'ltr' => true],
                ];
            }
        }

        return $this->stream(
            "transport_workers_{$date}.xls",
            'كشف العاملين',
            $date,
            ['المشوار', 'الحافلة', 'الركوب', 'النزول', 'العميل والعنوان', 'وقت الخدمة'],
            $rows,
        );
    }

    /**
     * @return Collection<int, TransportLeg>
     */
    private function legs(string $date)
    {
        return TransportLeg::with([
            'worker:id,name,phone_number',
            'vehicle:id,name',
            'pickupStop',
            'dropoffStop',
            'toBooking.customer',
            'toBooking.address',
            'fromBooking.customer',
            'fromBooking.address',
        ])->whereDate('service_date', $date)->get();
    }

    /**
     * @param  array<int, string>  $columns
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function stream(string $filename, string $title, string $date, array $columns, array $rows): StreamedResponse
    {
        $company = CompanyInfo::first()?->name_ar ?? 'زينة للخدمات المنزلية';
        $day = Carbon::parse($date)->locale('ar')->isoFormat('dddd، D MMMM YYYY');
        $issued = now()->locale('ar')->isoFormat('D MMMM YYYY - h:mm A');
        $cell = fn ($value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
        $span = count($columns);

        return response()->stream(function () use ($company, $title, $day, $issued, $columns, $rows, $cell, $span): void {
            echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">';
            echo '<head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"><style>';
            echo 'body { font-family: "Segoe UI", Tahoma, Arial, sans-serif; direction: rtl; }';
            echo 'table { border-collapse: collapse; } th, td { border: 1px solid #CBD5E1; padding: 8px 10px; text-align: right; vertical-align: middle; }';
            echo '.brand { background-color: #E91E63; color: #FFFFFF; font-size: 18px; font-weight: bold; text-align: center; }';
            echo '.meta { background-color: #FDF2F4; color: #881337; font-weight: bold; text-align: center; }';
            echo '.head { background-color: #BE185D; color: #FFFFFF; font-weight: bold; text-align: center; }';
            echo '.group { background-color: #FCE7F3; color: #831843; font-weight: bold; font-size: 13px; text-align: right; }';
            echo '.spacer td { border: none; background-color: #FFFFFF; height: 28px; padding: 10px; font-size: 16px; }';
            echo '.even { background-color: #F8FAFC; } .text { mso-number-format:"\@"; }';
            echo '</style></head><body dir="rtl"><table>';
            echo '<tr><td class="brand" colspan="'.$span.'">'.$cell($company.' - '.$title).'</td></tr>';
            echo '<tr><td class="meta" colspan="'.$span.'">'.$cell('يوم الخدمة: '.$day.' | صدر في: '.$issued).'</td></tr>';
            echo '<tr>';
            foreach ($columns as $column) {
                echo '<th class="head">'.$cell($column).'</th>';
            }
            echo '</tr>';
            $rowIdx = 0;
            $hasGroup = false;
            foreach ($rows as $row) {
                if (isset($row['__group'])) {
                    if ($hasGroup) {
                        echo '<tr class="spacer"><td colspan="'.$span.'">&nbsp;</td></tr>';
                        echo '<tr class="spacer"><td colspan="'.$span.'">&nbsp;</td></tr>';
                    }
                    $hasGroup = true;
                    echo '<tr><td class="group" colspan="'.$span.'">'.$cell($row['__group']).'</td></tr>';
                    $rowIdx = 0;
                    continue;
                }
                echo '<tr class="'.($rowIdx % 2 ? 'even' : '').'">';
                foreach ($row as $value) {
                    if (is_array($value)) {
                        $dir = ! empty($value['ltr']) ? ' dir="ltr"' : '';
                        echo '<td class="text"'.$dir.'>'.$cell($value['value'] ?? '').'</td>';
                    } else {
                        echo '<td class="text">'.$cell($value).'</td>';
                    }
                }
                echo '</tr>';
                $rowIdx++;
            }
            if ($rows === []) {
                echo '<tr><td colspan="'.$span.'" style="text-align:center">'.$cell('لا توجد رحلات لهذا اليوم').'</td></tr>';
            }
            echo '</table></body></html>';
        }, 200, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    private function customerName($booking): ?string
    {
        $customer = $booking?->customer;
        if (! $customer) {
            return null;
        }

        return $customer->full_name
            ?? (trim(($customer->first_name ?? '').' '.($customer->last_name ?? '')) ?: null)
            ?? $customer->name;
    }

    private function time(?string $time): string
    {
        return $time ? Carbon::parse($time)->format('h:i A') : '';
    }
}
