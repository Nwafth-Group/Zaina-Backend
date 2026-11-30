<?php

namespace App\Jobs;

use App\Service\Transport\TransportPlanService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Replans one service date. Unique per date until it starts, so a burst of booking edits plans once.
 */
class PlanTransportForDateJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public function __construct(public string $date) {}

    public function uniqueId(): string
    {
        return $this->date;
    }

    public function handle(TransportPlanService $plans): void
    {
        $plans->planDate($this->date);
    }
}
