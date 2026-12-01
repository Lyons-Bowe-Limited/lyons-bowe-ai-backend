<?php

namespace Tests\Unit;

use App\Support\StaffRealtimeOrigins;
use PHPUnit\Framework\TestCase;

class StaffRealtimeOriginsTest extends TestCase
{
    public function test_each_environment_has_only_its_explicit_staff_origin(): void
    {
        $this->assertSame(['http://localhost:3000'], StaffRealtimeOrigins::forEnvironment('local'));
        $this->assertSame(['http://localhost:3000'], StaffRealtimeOrigins::forEnvironment('testing'));
        $this->assertSame(['https://staging-team.lyonsbowe.ai'], StaffRealtimeOrigins::forEnvironment('staging'));
        $this->assertSame(['https://team.lyonsbowe.ai'], StaffRealtimeOrigins::forEnvironment('production'));
        $this->assertSame([], StaffRealtimeOrigins::forEnvironment('unknown'));
    }
}
