<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreVehicleRequest;
use App\Http\Requests\Api\V1\Admin\UpdateVehicleRequest;
use App\Http\Resources\Api\V1\Vehicle\VehicleResource;
use App\Models\Vehicle;
use App\Service\Admin\VehicleService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\Request;

class VehicleController extends Controller
{
    use ApiResponseTrait;

    public function __construct(public VehicleService $vehicleService) {}

    public function index(Request $request)
    {
        $perPage = $request->integer('per_page', 15);
        $vehicles = $this->vehicleService->getPaginated($request->all(), $perPage);

        return $this->successResponse([
            'items' => VehicleResource::collection($vehicles),
            'meta' => [
                'current_page' => $vehicles->currentPage(),
                'last_page' => $vehicles->lastPage(),
                'per_page' => $vehicles->perPage(),
                'total' => $vehicles->total(),
            ],
            'counts' => $this->vehicleService->getCounts(),
        ]);
    }

    public function store(StoreVehicleRequest $request)
    {
        $vehicle = $this->vehicleService->createVehicle($request->validated());

        return $this->successResponse(
            new VehicleResource($vehicle),
            __('messages.vehicle_saved_successfully'),
            201
        );
    }

    public function show($id)
    {
        return $this->successResponse(new VehicleResource(Vehicle::with('driver')->findOrFail($id)));
    }

    public function update(UpdateVehicleRequest $request, $id)
    {
        $vehicle = $this->vehicleService->updateVehicle(Vehicle::findOrFail($id), $request->validated());

        return $this->successResponse(
            new VehicleResource($vehicle),
            __('messages.vehicle_updated_successfully')
        );
    }

    public function destroy($id)
    {
        $this->vehicleService->deleteVehicle(Vehicle::findOrFail($id));

        return $this->successResponse(null, __('messages.vehicle_deleted_successfully'));
    }
}
