<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Notifications\DatabaseNotification as BaseDatabaseNotification;

/**
 * A notification shown in the bell. Its data always holds a title, body, icon and optional link.
 *
 * @property array{title: string, body: string, icon: string, link: string|null} $data
 */
class DatabaseNotification extends BaseDatabaseNotification
{
    use MassPrunable;

    /**
     * Number of days read notifications are kept for.
     */
    public const RETENTION_DAYS = 90;

    public function prunable(): Builder
    {
        return static::whereNotNull('read_at')
            ->where('read_at', '<', now()->subDays(static::RETENTION_DAYS));
    }
}
