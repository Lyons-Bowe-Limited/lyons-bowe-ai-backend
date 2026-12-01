<?php

namespace App\Support;

class StaffRealtimeOrigins
{
    /** @return list<string> */
    public static function forEnvironment(string $environment): array
    {
        return match ($environment) {
            'local', 'testing' => ['http://localhost:3000'],
            'staging' => ['https://staging-team.lyonsbowe.ai'],
            'production' => ['https://team.lyonsbowe.ai'],
            default => [], // Unknown environments must explicitly be configured here.
        };
    }
}
