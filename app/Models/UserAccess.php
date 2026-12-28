<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu akses lapangan milik akun karyawan (pivot user_accesses).
 *
 * Nilai `access` sama dengan konstanta role karyawan di User:
 * sales, warehouse, admin_gudang. Administrator tidak pernah punya
 * baris di tabel ini.
 */
class UserAccess extends Model
{
    protected $fillable = [
        'user_id',
        'access',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
