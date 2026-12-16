<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnalyticsEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_analytics_module_handles_empty_database(): void
    {
        $user = User::factory()->create();

        $data = app(AnalyticsService::class)->build(now()->startOfYear()->toDateString(), now()->toDateString(), 0);
        $this->assertSame(0.0, (float) $data['overview']['revenue']);
        $this->assertSame(0, $data['documents']['summary']['total']);
        $this->assertNotEmpty($data['meta']['months']);
        $this->assertNotEmpty($data['insights']);

        $this->actingAs($user)
            ->get('/analytics')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Analytics/Index')
                ->where('analytics.overview.revenue', 0)
                ->where('analytics.overview.workforce_total', 0)
                ->has('analytics.finance.monthly')
                ->has('analytics.operations.fuel_monthly')
                ->has('analytics.hr.attendance_monthly')
                ->has('analytics.inventory.bbm_monthly')
                ->has('analytics.documents.expiry_monthly'));
    }
}
