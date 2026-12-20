<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppNotification extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'store_id',
        'user_id',
        'type',
        'title',
        'body',
        'target_type',
        'target_id',
        'target_path',
        'dedupe_key',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'user_id' => 'integer',
            'target_id' => 'integer',
            'read_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Payload item notifikasi untuk API dan broadcast (kontrak frontend).
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => (int) $this->id,
            'type' => $this->type,
            'title' => $this->title,
            'body' => $this->body,
            'target_type' => $this->target_type,
            'target_id' => $this->target_id !== null ? (int) $this->target_id : null,
            'target_path' => $this->target_path,
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
