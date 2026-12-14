<?php

declare(strict_types=1);

namespace Tests\Mcp;

use App\Mcp\Servers\InvestbrainServer;
use App\Mcp\Tools\CreateAlertTool;
use App\Mcp\Tools\DeleteAlertTool;
use App\Mcp\Tools\ListAlertsTool;
use App\Mcp\Tools\ShowAlertTool;
use App\Mcp\Tools\UpdateAlertTool;
use App\Models\Alert;
use App\Models\MarketData;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AlertToolsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_lists_only_the_users_own_alerts(): void
    {
        Alert::factory()->for($this->user)->create(['symbol' => 'NVDA']);
        Alert::factory()->create(['symbol' => 'MSFT']);

        InvestbrainServer::actingAs($this->user)
            ->tool(ListAlertsTool::class, [])
            ->assertOk()
            ->assertSee('NVDA falls below $180.00')
            ->assertDontSee('MSFT')
            ->assertSee('"total":1');
    }

    public function test_shows_an_alert_with_its_recent_firings(): void
    {
        $alert = Alert::factory()->for($this->user)->create();
        $alert->firings()->create(['value' => 179, 'title' => 'AAPL fell below $180.00', 'message' => 'AAPL is at $179.00.', 'fired_at' => now()]);

        InvestbrainServer::actingAs($this->user)
            ->tool(ShowAlertTool::class, ['alert_id' => $alert->id])
            ->assertOk()
            ->assertSee('AAPL is at $179.00.');
    }

    public function test_cannot_see_change_or_delete_someone_elses_alert(): void
    {
        $alert = Alert::factory()->create();

        foreach ([ShowAlertTool::class, UpdateAlertTool::class, DeleteAlertTool::class] as $tool) {
            InvestbrainServer::actingAs($this->user)
                ->tool($tool, ['alert_id' => $alert->id, 'enabled' => false])
                ->assertHasErrors(['Alert not found.']);
        }

        $this->assertTrue($alert->fresh()->enabled);
    }

    public function test_creates_a_price_alert(): void
    {
        MarketData::getMarketData('AAPL');

        InvestbrainServer::actingAs($this->user)
            ->tool(CreateAlertTool::class, [
                'type' => Alert::TYPE_PRICE,
                'symbol' => 'AAPL',
                'direction' => Alert::DIRECTION_ABOVE,
                'threshold' => 250,
                'repeat' => Alert::REPEAT_ONCE,
            ])
            ->assertOk()
            ->assertSee('AAPL rises above $250.00');

        $this->assertSame($this->user->id, Alert::sole()->user_id);
    }

    public function test_refuses_an_ai_watch_when_ai_is_off(): void
    {
        config(['services.ai_chat_enabled' => false]);

        InvestbrainServer::actingAs($this->user)
            ->tool(CreateAlertTool::class, ['type' => Alert::TYPE_AI_WATCH, 'prompt' => 'Any of my holdings announces a dividend cut'])
            ->assertHasErrors(['AI features are off on this server, so AI watches can\'t be created.']);

        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_turns_an_alert_off_and_deletes_it(): void
    {
        $alert = Alert::factory()->for($this->user)->create();

        InvestbrainServer::actingAs($this->user)
            ->tool(UpdateAlertTool::class, ['alert_id' => $alert->id, 'enabled' => false])
            ->assertOk()
            ->assertSee('"enabled":false');

        InvestbrainServer::actingAs($this->user)
            ->tool(DeleteAlertTool::class, ['alert_id' => $alert->id])
            ->assertOk()
            ->assertSee('Alert deleted.');

        $this->assertDatabaseCount('alerts', 0);
    }
}
