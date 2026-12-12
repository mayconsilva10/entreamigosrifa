<?php

namespace Database\Factories;

use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlatformAuditLog>
 */
class PlatformAuditLogFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'platform_admin_id' => PlatformAdmin::factory(),
            'action' => 'login',
            'ip' => fake()->ipv4(),
            'user_agent' => 'PHPUnit',
        ];
    }
}
