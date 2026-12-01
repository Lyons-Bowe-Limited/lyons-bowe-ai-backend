<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;

class StaffBroadcastAuthController extends Controller
{
    public function __invoke(Request $request): mixed
    {
        $request->validate([
            'socket_id' => ['required', 'string', 'regex:/\A[0-9]+\.[0-9]+\z/'],
            'channel_name' => ['required', 'string', 'max:200'],
        ]);

        // This endpoint only signs private staff channels, never public/presence channels.
        abort_unless(preg_match('/\Aprivate-staff\.[1-9][0-9]*\z/', $request->string('channel_name')->toString()), 403);

        foreach (['app_id', 'key', 'secret'] as $credential) {
            abort_if(blank(config("broadcasting.connections.reverb.{$credential}")), 503, 'Staff realtime is not configured.');
        }

        return Broadcast::connection('reverb')->auth($request);
    }
}
