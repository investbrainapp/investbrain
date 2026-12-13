<?php

declare(strict_types=1);

namespace Tests;

use App\Models\DatabaseNotification;
use App\Models\User;
use App\Notifications\ImportFailedNotification;
use App\Notifications\ImportSucceededNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

class NotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_results_appear_in_the_bell(): void
    {
        $user = User::factory()->create();

        $user->notify(new ImportSucceededNotification);
        $user->notify(new ImportFailedNotification('The file has no Transactions sheet.'));

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertSee('Import finished')
            ->assertSee('Import failed')
            ->assertSee('The file has no Transactions sheet.')
            ->assertSee('2 unread notifications')
            ->assertDontSee('Nothing but dust and cobwebs.');
    }

    public function test_the_bell_only_shows_the_users_own_notifications(): void
    {
        User::factory()->create()->notify(new ImportFailedNotification('Someone else\'s import failed.'));

        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertSee('Nothing but dust and cobwebs.')
            ->assertDontSee('Someone else\'s import failed.');
    }

    public function test_opening_a_notification_marks_it_read_and_follows_its_link(): void
    {
        $user = User::factory()->create();
        $user->notify(new ImportSucceededNotification);
        $notification = $user->notifications()->first();

        Livewire::actingAs($user)
            ->test('partials.nav-bar')
            ->call('openNotification', $notification->id)
            ->assertRedirect(route('import-export'));

        $this->assertTrue($notification->fresh()->read());
    }

    public function test_a_user_cannot_open_someone_elses_notification(): void
    {
        $owner = User::factory()->create();
        $owner->notify(new ImportSucceededNotification);
        $notification = $owner->notifications()->first();

        Livewire::actingAs(User::factory()->create())
            ->test('partials.nav-bar')
            ->call('openNotification', $notification->id)
            ->assertStatus(404);

        $this->assertTrue($notification->fresh()->unread());
    }

    public function test_mark_all_read_only_affects_the_users_own_notifications(): void
    {
        $user = User::factory()->create();
        $user->notify(new ImportSucceededNotification);
        $user->notify(new ImportSucceededNotification);

        $otherUser = User::factory()->create();
        $otherUser->notify(new ImportSucceededNotification);

        Livewire::actingAs($user)
            ->test('partials.nav-bar')
            ->call('markAllAsRead');

        $this->assertSame(0, $user->unreadNotifications()->count());
        $this->assertSame(1, $otherUser->unreadNotifications()->count());
    }

    public function test_the_notifications_page_lists_every_notification(): void
    {
        $user = User::factory()->create();
        $user->notify(new ImportFailedNotification('First failure.'));
        $user->notify(new ImportFailedNotification('Second failure.'));
        $user->notifications()->first()->markAsRead();

        $this->actingAs($user)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSeeLivewire('notification-list')
            ->assertSee('First failure.')
            ->assertSee('Second failure.');
    }

    public function test_old_read_notifications_are_pruned_and_unread_ones_are_kept(): void
    {
        $user = User::factory()->create();
        $user->notify(new ImportFailedNotification('Old and read.'));
        $user->notify(new ImportFailedNotification('Old and unread.'));
        $user->notify(new ImportFailedNotification('Recently read.'));

        $user->notifications()->where('data->body', 'Old and read.')->update(['read_at' => now()->subDays(DatabaseNotification::RETENTION_DAYS + 1)]);
        $user->notifications()->where('data->body', 'Old and unread.')->update(['created_at' => now()->subDays(DatabaseNotification::RETENTION_DAYS + 1)]);
        $user->notifications()->where('data->body', 'Recently read.')->update(['read_at' => now()]);

        $this->artisan('model:prune', ['--model' => [DatabaseNotification::class]])->assertSuccessful();

        $this->assertEqualsCanonicalizing(
            ['Old and unread.', 'Recently read.'],
            $user->notifications()->get()->pluck('data.body')->all(),
        );
    }

    public function test_deleting_a_user_deletes_their_notifications(): void
    {
        $user = User::factory()->create();
        $user->notify(new ImportSucceededNotification);

        $user->delete();

        $this->assertSame(0, DatabaseNotification::count());
    }
}
