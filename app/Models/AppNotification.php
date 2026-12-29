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
     * `created_at`/`read_at` diserialisasi eksplisit Asia/Jakarta
     * (offset +07:00), mis. `2026-12-29T13:36:00+07:00`, agar tidak
     * ambigu: instant tersimpan UTC (sesi database dipin +00:00,
     * lihat config/database.php) dan frontend cukup menghormati
     * offset-nya tanpa menebak zona dari label +00:00/Z.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        $tz = (string) config('invoice.display_timezone', 'Asia/Jakarta');

        return [
            'id' => (int) $this->id,
            'type' => $this->type,
            'title' => $this->title,
            'body' => $this->body,
            'target_type' => $this->target_type,
            'target_id' => $this->target_id !== null ? (int) $this->target_id : null,
            'target_path' => $this->target_path,
            'read_at' => $this->read_at?->copy()->setTimezone($tz)->toIso8601String(),
            'created_at' => $this->created_at?->copy()->setTimezone($tz)->toIso8601String(),
        ];
    }
}
