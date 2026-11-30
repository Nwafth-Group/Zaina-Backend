<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\CustomFormRequest;

class UpdateServiceZoneRequest extends CustomFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'                      => ['required', 'string', 'max:255'],
            'governorate'               => ['nullable', 'string', 'max:255'],
            'city'                      => ['nullable', 'string', 'max:255'],
            'polygon_coordinates'       => ['required', 'array', 'min:3'],
            'polygon_coordinates.*.lat' => ['required', 'numeric'],
            'polygon_coordinates.*.lng' => ['required', 'numeric'],
            'status'                    => ['required', 'in:active,inactive'],
            'departure_point_id'        => ['nullable', 'integer', 'exists:departure_points,id'],
            'service_ids'               => ['nullable', 'array'],
            'service_ids.*'             => ['exists:services,id'],
        ];
    }
}
