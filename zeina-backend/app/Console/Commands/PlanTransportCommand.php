<?php

namespace App\Console\Commands;

use App\Service\Transport\TransportPlanService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class PlanTransportCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'transport:plan {date? : Service date (Y-m-d). Defaults to today and the coming days.} {--days=2 : How many days to plan when no date is given}';

    /**
     * @var string
     */
    protected $description = 'Build the automatic bus plan (trips, stops and worker legs) from the bookings';

    public function handle(TransportPlanService $plans): int
    {
        $dates = [];
        if ($this->argument('date')) {
            $dates[] = Carbon::parse($this->argument('date'))->toDateString();
        } else {
            for ($offset = 0; $offset < max(1, (int) $this->option('days')); $offset++) {
                $dates[] = Carbon::today()->addDays($offset)->toDateString();
            }
        }

        foreach ($dates as $date) {
            $plan = $plans->planDate($date);
            $stats = $plan->stats ?? [];
            $this->info(sprintf(
                '%s: %d trips, %d/%d legs planned, %d unserved',
                $date,
                $stats['trips'] ?? 0,
                $stats['legs_planned'] ?? 0,
                $stats['legs_total'] ?? 0,
                $stats['legs_unserved'] ?? 0,
            ));
        }

        return self::SUCCESS;
    }
}
