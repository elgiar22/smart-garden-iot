<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Alert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AlertController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Alert::query()
            ->with(['device:id,uid,name,location,is_synthetic', 'acknowledgedByUser:id,name,email'])
            ->latest('triggered_at');

        if ($request->filled('device_id')) {
            $query->where('device_id', (int) $request->query('device_id'));
        }

        if ($request->filled('status') && in_array($request->query('status'), ['active', 'acknowledged', 'resolved'], true)) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('severity') && in_array($request->query('severity'), ['info', 'warning', 'critical'], true)) {
            $query->where('severity', $request->query('severity'));
        }

        $limit = min(max((int) $request->query('limit', 100), 10), 500);
        $alerts = $query->limit($limit)->get();

        return response()->json([
            'alerts' => $alerts,
            'counts' => [
                'active' => Alert::query()->where('status', 'active')->count(),
                'acknowledged' => Alert::query()->where('status', 'acknowledged')->count(),
                'resolved' => Alert::query()->where('status', 'resolved')->count(),
                'critical_active' => Alert::query()->where('status', 'active')->where('severity', 'critical')->count(),
            ],
        ]);
    }

    public function acknowledge(Request $request, Alert $alert): JsonResponse
    {
        if ($alert->status === 'resolved') {
            return response()->json([
                'message' => 'Resolved alerts cannot be acknowledged.',
            ], 422);
        }

        $alert->forceFill([
            'status' => 'acknowledged',
            'acknowledged_at' => now(),
            'acknowledged_by' => $request->user()?->id,
        ])->save();

        return response()->json(['alert' => $alert->fresh(['device:id,uid,name', 'acknowledgedByUser:id,name'])]);
    }

    public function resolve(Alert $alert): JsonResponse
    {
        $alert->forceFill([
            'status' => 'resolved',
            'resolved_at' => now(),
        ])->save();

        return response()->json(['alert' => $alert->fresh(['device:id,uid,name'])]);
    }
}
