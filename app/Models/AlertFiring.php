<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One time an alert fired, with the message that was sent.
 */
class AlertFiring extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'alert_id',
        'value',
        'title',
        'message',
        'written_by_ai',
        'fired_at',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'float',
            'written_by_ai' => 'boolean',
            'fired_at' => 'datetime',
        ];
    }

    public function alert(): BelongsTo
    {
        return $this->belongsTo(Alert::class);
    }
}
