<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\TransportLegOverride;
use App\Models\TransportSetting;
use App\Service\Transport\TransportPlanExporter;
use App\Service\Transport\TransportPlanReader;
use App\Service\Transport\TransportPlanService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class TransportPlanController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        public TransportPlanService $planService,
        public TransportPlanReader $planReader,
    ) {}

    /**
     * The automatic bus plan of one service date. Built on first view.
     */
    public function show(Request $request)
    {
        $request->validate(['service_date' => 'nullable|date']);
        $date = Carbon::parse($request->input('service_date', Carbon::today()->toDateString()))->toDateString();

        $plan = $this->planReader->forDate($date);
        if (! $plan['is_planned']) {
            @set_time_limit(180);
            $this->planService->planDate($date);
            $plan = $this->planReader->forDate($date);
        }

        return $this->successResponse($plan);
    }

    /**
     * Rebuild the plan now instead of waiting for the next automatic run.
     */
    public function replan(Request $request)
    {
        $request->validate(['service_date' => 'required|date']);
        $date = Carbon::parse($request->input('service_date'))->toDateString();

        @set_time_limit(180);
        $this->planService->planDate($date);

        return $this->successResponse(
            $this->planReader->forDate($date),
            __('messages.transport_plan_rebuilt_successfully')
        );
    }

    /**
     * Booking-window and plan-lock rules, as set by the owner.
     */
    public function settings()
    {
        return $this->successResponse(TransportSetting::current());
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            TransportSetting::BOOKING_MIN_LEAD_HOURS => 'required|integer|min:0|max:168',
            TransportSetting::PLAN_LOCK_TIME => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ]);

        TransportSetting::store($data);

        return $this->successResponse(TransportSetting::current(), __('messages.transport_settings_saved'));
    }

    /**
     * Excel sheet of the day for the drivers: every bus, trip and stop with who gets on and off.
     */
    public function exportDrivers(Request $request, TransportPlanExporter $exporter)
    {
        $request->validate(['service_date' => 'required|date']);

        return $exporter->drivers(Carbon::parse($request->input('service_date'))->toDateString());
    }

    /**
     * Excel sheet of the day for the workers: when and where each one is picked up and brought back.
     */
    public function exportWorkers(Request $request, TransportPlanExporter $exporter)
    {
        $request->validate(['service_date' => 'required|date']);

        return $exporter->workers(Carbon::parse($request->input('service_date'))->toDateString());
    }

    /**
     * What a manual decision would do, without changing anything.
     */
    public function previewManual(Request $request)
    {
        $data = $this->validateManual($request);

        return $this->successResponse($this->planService->previewManualChange(
            $data['service_date'],
            [$data['leg_key']],
            $data['mode'],
            $data['vehicle_id'] ?? null,
            (int) ($data['allow_minutes'] ?? 0),
        ));
    }

    /**
     * Place a worker on a chosen bus, or mark the leg as arranged outside the buses.
     * Refused when it would not fit or would leave somebody else without a bus.
     */
    public function storeManual(Request $request)
    {
        $data = $this->validateManual($request);

        $preview = $this->planService->applyManualChange(
            $data['service_date'],
            [$data['leg_key']],
            $data['mode'],
            $data['vehicle_id'] ?? null,
            (int) ($data['allow_minutes'] ?? 0),
            $data['note'] ?? null,
            $request->user()?->id,
        );

        if (! $preview['ok']) {
            return response()->json([
                'success' => false,
                'message' => __('messages.transport_manual_'.$preview['reason']),
                'data' => $preview,
            ], 422);
        }

        return $this->successResponse(
            $this->planReader->forDate($data['service_date']),
            __('messages.transport_manual_saved')
        );
    }

    /**
     * Give a leg back to the automatic planner.
     */
    public function destroyManual(Request $request)
    {
        $data = $request->validate([
            'service_date' => 'required|date',
            'leg_key' => 'required|string|max:255',
        ]);

        $this->planService->removeManualChange($data['service_date'], [$data['leg_key']]);

        return $this->successResponse(
            $this->planReader->forDate($data['service_date']),
            __('messages.transport_manual_removed')
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validateManual(Request $request): array
    {
        return $request->validate([
            'service_date' => 'required|date',
            'leg_key' => 'required|string|max:255',
            'mode' => 'required|in:'.TransportLegOverride::MODE_VEHICLE.','.TransportLegOverride::MODE_EXTERNAL,
            'vehicle_id' => 'required_if:mode,'.TransportLegOverride::MODE_VEHICLE.'|nullable|integer|exists:vehicles,id',
            'allow_minutes' => 'nullable|integer|min:0|max:180',
            'note' => 'nullable|string|max:255',
        ]);
    }
}
