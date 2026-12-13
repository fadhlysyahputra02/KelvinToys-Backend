<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    /**
     * Return basic service health status without querying the database or exposing internals.
     */
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'service' => 'kelvin-toys-api',
                'status' => 'ok',
            ],
        ]);
    }
}
