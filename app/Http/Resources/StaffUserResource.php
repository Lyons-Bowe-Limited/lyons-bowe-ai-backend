<?php

namespace App\Http\Resources;

use App\Models\StaffUser;
use App\Services\StaffAuthorisationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StaffUserResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $authorisation = app(StaffAuthorisationService::class);
        $now = now();

        return [
            'id' => $this->id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'full_name' => trim($this->first_name.' '.$this->last_name),
            'email' => $this->email,
            'role' => $authorisation->role($this->resource),
            'status' => $this->status,
            'last_login_at' => $this->last_login_at?->toISOString(),
            'last_active_at' => $this->last_active_at?->toISOString(),
            'is_active_now' => $this->status === StaffUser::STATUS_ACTIVE
                && $this->last_active_at !== null
                && $this->last_active_at->betweenIncluded($now->copy()->subMinutes(5), $now),
            'activated_at' => $this->activated_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'office_access' => null,
            'service_access' => null,
            'permissions' => $authorisation->permissions($this->resource)->all(),
        ];
    }
}
