<?php

namespace App\Http\Middleware;

use App\Models\Device;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDeviceToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (! is_string($token) || $token === '') {
            return response()->json([
                'message' => 'Missing device bearer token.',
                'error' => 'device_token_missing',
            ], 401);
        }

        $device = Device::findByPlaintextToken($token);

        if ($device === null) {
            return response()->json([
                'message' => 'Invalid, inactive, or revoked device token.',
                'error' => 'device_token_invalid',
            ], 401);
        }

        $device->loadMissing('config');
        $request->attributes->set('device', $device);

        return $next($request);
    }
}
