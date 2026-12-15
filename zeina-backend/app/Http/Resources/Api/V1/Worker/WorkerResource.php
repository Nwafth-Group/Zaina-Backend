<?php

namespace App\Http\Resources\Api\V1\Worker;

use App\Http\Resources\Api\V1\Media\MediaResource;
use App\Http\Resources\Api\V1\Service\ServiceResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkerResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $media = $this->media ? ($this->media->where('collection', 'worker/image')->first() ?? $this->media->first()) : null;

        $services = $this->relationLoaded('services') ? $this->services : $this->services()->get();
        $assignedServices = $services->map(fn($s) => [
            'id' => $s->id,
            'name_ar' => $s->name_ar,
            'name_en' => $s->name_en,
            'service_code' => $s->service_code,
        ])->values()->all();

        $primaryService = $services->first();
        $assignedService = $primaryService ? [
            'id' => $primaryService->id,
            'name_ar' => $primaryService->name_ar,
            'name_en' => $primaryService->name_en,
            'service_code' => $primaryService->service_code,
        ] : null;

        $team = $this->relationLoaded('team') ? $this->team : $this->team()->first();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'phone_number' => $this->phone_number,
            'nationality' => $this->nationality,
            'id_number' => $this->id_number,
            'address' => $this->address,
            'gender' => $this->gender,
            'rating' => $this->avg_rating,
            'status' => $this->status,
            'has_active_bookings' => $this->hasUpcomingOrInProgressBookings(),
            'active_bookings_count' => $this->activeBookingsCount(),
            'can_change_status' => !$this->hasUpcomingOrInProgressBookings(),
            'cannot_change_status_reason' => $this->hasUpcomingOrInProgressBookings()
                ? (app()->getLocale() === 'ar'
                    ? 'لا يمكن تغيير حالة العامل لوجود خدمات قيد التنفيذ أو قادمة مسندة إليه'
                    : 'Cannot change worker status while having upcoming or in-progress bookings')
                : null,
            'team_id' => $this->team_id,
            'team' => $team ? [
                'id' => $team->id,
                'name_ar' => $team->name_ar,
                'name_en' => $team->name_en,
                'code' => $team->code,
            ] : null,
            'assigned_service' => $assignedService,
            'assigned_services' => $assignedServices,
            'services' => $assignedServices,
            'work_days' => $this->getEffectiveWorkDays(),
            'max_daily_hours' => (int) ($this->max_daily_hours ?? 8),
            'departure_point_id' => $this->departure_point_id,
            'vacation_days' => $this->getVacationDays(),
            'image' => $media ? (new MediaResource($media))->getFileUrl() : null,
        ];
    }
}
