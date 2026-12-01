<?php

namespace App\Http\Controllers;

use App\Services\Presence\StaffPresence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Laravel\Sanctum\PersonalAccessToken;

class StaffBroadcastAuthController extends Controller
{
    public function __invoke(Request $request): mixed
    {
        $request->validate([
            'socket_id' => ['required', 'string', 'regex:/\A[0-9]+\.[0-9]+\z/'],
            'channel_name' => ['required', 'string', 'max:200'],
        ]);

        // Only registered private staff channels may be signed.
        abort_unless(preg_match('/\Aprivate-(?:staff\.[1-9][0-9]*|staff-presence\.[1-9][0-9]*|staff-presence-managers)\z/', $request->string('channel_name')->toString()), 403);

        foreach (['app_id', 'key', 'secret'] as $credential) {
            abort_if(blank(config("broadcasting.connections.reverb.{$credential}")), 503, 'Staff realtime is not configured.');
        }

        $response = Broadcast::connection('reverb')->auth($request);
        if (str_starts_with($request->string('channel_name')->toString(), 'private-staff-presence')) {
            $token = $request->user()->currentAccessToken();
            abort_unless($token instanceof PersonalAccessToken, 401);
            app(StaffPresence::class)->authorize(
                $request->string('socket_id')->toString(), $request->string('channel_name')->toString(),
                $request->user(), $token,
            );
        }

        return $response;
    }
}
