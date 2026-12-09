<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\DashboardService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function __construct(private readonly DashboardService $service) {}

    public function summary(): JsonResponse
    {
        return response()->json($this->service->summary());
    }
}