<?php

declare(strict_types=1);

namespace Tests\Mcp;

use App\Mcp\Servers\InvestbrainServer;
use App\Mcp\Tools\ListNotificationsTool;
use App\Mcp\Tools\MarkNotificationsReadTool;
use App\Models\User;
use App\Notifications\ImportFailedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationToolsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_lists_only_the_users_own_notifications(): void
    {
        $this->user->notify(new ImportFailedNotification('Mine.'));
        User::factory()->create()->notify(new ImportFailedNotification('Not mine.'));

        InvestbrainServer::actingAs($this->user)
            ->tool(ListNotificationsTool::class, [])
            ->assertOk()
            ->assertSee('"body":"Mine."')
            ->assertDontSee('Not mine.')
            ->assertSee('"total":1');
    }

    public function test_can_list_only_unread_notifications(): void
    {
        $this->user->notify(new ImportFailedNotification('Already read.'));
        $this->user->notifications()->first()->markAsRead();
        $this->user->notify(new ImportFailedNotification('Still unread.'));

        InvestbrainServer::actingAs($this->user)
            ->tool(ListNotificationsTool::class, ['unread_only' => true])
            ->assertOk()
            ->assertSee('Still unread.')
            ->assertDontSee('Already read.')
            ->assertSee('"unread_total":1');
    }

    public function test_can_mark_specific_notifications_as_read(): void
    {
        $this->user->notify(new ImportFailedNotification('Read me.'));
        $this->user->notify(new ImportFailedNotification('Leave me.'));
        $readMe = $this->user->notifications()->where('data->body', 'Read me.')->first();

        InvestbrainServer::actingAs($this->user)
            ->tool(MarkNotificationsReadTool::class, ['notification_ids' => [$readMe->id]])
            ->assertOk()
            ->assertSee('Marked 1 notification as read.');

        $this->assertTrue($readMe->fresh()->read());
        $this->assertSame(1, $this->user->unreadNotifications()->count());
    }

    public function test_can_mark_every_notification_as_read(): void
    {
        $this->user->notify(new ImportFailedNotification('One.'));
        $this->user->notify(new ImportFailedNotification('Two.'));

        InvestbrainServer::actingAs($this->user)
            ->tool(MarkNotificationsReadTool::class, ['all' => true])
            ->assertOk()
            ->assertSee('Marked 2 notifications as read.');

        $this->assertSame(0, $this->user->unreadNotifications()->count());
    }

    public function test_cannot_mark_someone_elses_notification_as_read(): void
    {
        $otherUser = User::factory()->create();
        $otherUser->notify(new ImportFailedNotification('Theirs.'));
        $theirs = $otherUser->notifications()->first();

        InvestbrainServer::actingAs($this->user)
            ->tool(MarkNotificationsReadTool::class, ['notification_ids' => [$theirs->id]])
            ->assertOk()
            ->assertSee('No unread notifications matched.');

        $this->assertTrue($theirs->fresh()->unread());
    }

    public function test_requires_ids_or_all(): void
    {
        InvestbrainServer::actingAs($this->user)
            ->tool(MarkNotificationsReadTool::class, [])
            ->assertHasErrors();
    }
}
