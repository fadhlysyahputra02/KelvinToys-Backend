<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductImport extends Model
{
    use BelongsToStore;

    public const MODE_SKIP_DUPLICATES = 'skip_duplicates';

    public const MODE_UPDATE_EXISTING = 'update_existing';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'store_id',
        'actor_id',
        'idempotency_key',
        'payload_hash',
        'mode',
        'file_name',
        'status',
        'summary',
        'rows',
    ];

    protected function casts(): array
    {
        return [
            'actor_id' => 'integer',
            'summary' => 'array',
            'rows' => 'array',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
