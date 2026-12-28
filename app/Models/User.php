<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use InvalidArgumentException;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['store_id', 'stock_location_id', 'name', 'username', 'password'])]
#[Hidden(['password', 'remember_token', 'auth_version'])]
class User extends Authenticatable
{
    public const ROLE_ADMINISTRATOR = 'administrator';

    public const ROLE_SALES = 'sales';

    /** Admin gudang luar: terikat satu stock_location type=external. */
    public const ROLE_ADMIN_GUDANG = 'admin_gudang';

    /**
     * Akses lapangan yang boleh digabung dalam satu akun karyawan,
     * sekaligus urutan kanonis payload `accesses` dan prioritas role
     * utama (`users.role`): sales dulu, lalu admin_gudang. Role
     * gudang lama (`warehouse`) sudah dihapus dan akunnya diubah
     * menjadi admin_gudang lewat migrasi. Administrator tidak
     * termasuk: admin utama tidak masuk pivot karyawan.
     *
     * @var list<string>
     */
    public const EMPLOYEE_ACCESSES = [
        self::ROLE_SALES,
        self::ROLE_ADMIN_GUDANG,
    ];

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'stock_location_id' => 'integer',
            'is_active' => 'boolean',
            'auth_version' => 'integer',
            'password' => 'hashed',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function stockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class);
    }

    /**
     * Baris pivot akses karyawan. Nama relasi sengaja bukan
     * `accesses` agar tidak tertukar dengan field payload API
     * `accesses` (array string dari accessList()).
     */
    public function accessRecords(): HasMany
    {
        return $this->hasMany(UserAccess::class);
    }

    /**
     * Normalisasi daftar akses: hanya nilai karyawan yang dikenal,
     * tanpa duplikat, urut kanonis EMPLOYEE_ACCESSES.
     *
     * @param  array<int, mixed>  $accesses
     * @return list<string>
     */
    public static function normalizeAccesses(array $accesses): array
    {
        return array_values(array_filter(
            self::EMPLOYEE_ACCESSES,
            fn (string $access): bool => in_array($access, $accesses, true),
        ));
    }

    /**
     * Role utama untuk daftar akses (disimpan di users.role demi
     * kompatibilitas aplikasi lama yang membaca satu role).
     *
     * @param  array<int, mixed>  $accesses
     */
    public static function primaryRoleFor(array $accesses): string
    {
        $normalized = self::normalizeAccesses($accesses);

        if ($normalized === []) {
            throw new InvalidArgumentException('Akun karyawan wajib punya minimal satu akses.');
        }

        return $normalized[0];
    }

    /**
     * Daftar akses karyawan akun ini, urut kanonis.
     *
     * Sumber kebenaran adalah pivot user_accesses dan dibaca segar
     * dari database pada instance request berjalan (relasi yang
     * sudah ter-eager-load dipakai apa adanya), sehingga pencabutan
     * akses oleh admin langsung berlaku pada request berikutnya
     * tanpa perlu mencabut sesi atau akses lain akun itu.
     *
     * Fallback legacy: akun role tunggal lama yang pivot-nya kosong
     * (belum ter-backfill migrasi / dibuat jalur lama) dianggap
     * memegang akses sesuai role-nya. Administrator selalu [].
     *
     * @return list<string>
     */
    public function accessList(): array
    {
        if ($this->isAdministrator()) {
            return [];
        }

        $records = $this->relationLoaded('accessRecords')
            ? $this->accessRecords
            : $this->accessRecords()->get(['access']);

        $accesses = self::normalizeAccesses($records->pluck('access')->all());

        if ($accesses === [] && in_array($this->role, self::EMPLOYEE_ACCESSES, true)) {
            return [$this->role];
        }

        return $accesses;
    }

    public function hasAccess(string $access): bool
    {
        return in_array($access, $this->accessList(), true);
    }

    /**
     * Tetapkan akses karyawan akun ini sekaligus role utama dan
     * ikatan gudang luarnya, lalu simpan pivot-nya.
     *
     * `stock_location_id` hanya dipertahankan bila akses
     * admin_gudang ikut; tanpa akses itu selalu dikosongkan.
     * Pemanggil bertanggung jawab memvalidasi gudang luarnya milik
     * store yang sama dan aktif sebelum memanggil ini.
     *
     * @param  array<int, mixed>  $accesses
     * @return list<string> akses ternormalisasi yang tersimpan
     */
    public function syncAccesses(array $accesses, ?int $stockLocationId = null): array
    {
        $normalized = self::normalizeAccesses($accesses);

        if ($normalized === []) {
            throw new InvalidArgumentException('Akun karyawan wajib punya minimal satu akses.');
        }

        $this->role = $normalized[0];
        $this->stock_location_id = in_array(self::ROLE_ADMIN_GUDANG, $normalized, true)
            ? $stockLocationId
            : null;
        $this->save();

        $this->accessRecords()
            ->whereNotIn('access', $normalized)
            ->delete();

        foreach ($normalized as $access) {
            $this->accessRecords()->firstOrCreate(['access' => $access]);
        }

        // Relasi ter-cache (bila ada) tidak boleh menyajikan akses lama.
        $this->unsetRelation('accessRecords');

        return $normalized;
    }

    /**
     * Akun karyawan: bukan administrator, dan memegang akses pivot
     * atau role karyawan legacy.
     */
    public function scopeEmployees(Builder $query): Builder
    {
        return $query
            ->where('role', '!=', self::ROLE_ADMINISTRATOR)
            ->where(function (Builder $q): void {
                $q->whereIn('role', self::EMPLOYEE_ACCESSES)
                    ->orWhereHas('accessRecords', function (Builder $accessQuery): void {
                        $accessQuery->whereIn('access', self::EMPLOYEE_ACCESSES);
                    });
            });
    }

    /**
     * Akun yang memegang salah satu akses karyawan tertentu, lewat
     * pivot maupun role tunggal legacy (fallback yang sama dengan
     * accessList()). Administrator tidak pernah cocok.
     *
     * @param  string|list<string>  $accesses
     */
    public function scopeWithAccess(Builder $query, string|array $accesses): Builder
    {
        $wanted = self::normalizeAccesses(is_array($accesses) ? $accesses : [$accesses]);

        if ($wanted === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where('role', '!=', self::ROLE_ADMINISTRATOR)
            ->where(function (Builder $q) use ($wanted): void {
                $q->whereIn('role', $wanted)
                    ->orWhereHas('accessRecords', function (Builder $accessQuery) use ($wanted): void {
                        $accessQuery->whereIn('access', $wanted);
                    });
            });
    }

    public function isAdministrator(): bool
    {
        return $this->role === self::ROLE_ADMINISTRATOR;
    }

    public function isSales(): bool
    {
        return $this->hasAccess(self::ROLE_SALES);
    }

    public function isAdminGudang(): bool
    {
        return $this->hasAccess(self::ROLE_ADMIN_GUDANG);
    }

    /**
     * Role lapangan yang dikunci satu perangkat saat login (semua
     * akun karyawan, termasuk multi-akses). Administrator tidak
     * dibatasi.
     */
    public function isSingleDeviceRole(): bool
    {
        return $this->accessList() !== [];
    }

    /**
     * Public-safe user payload for API responses.
     *
     * `role` adalah role utama (kompatibilitas aplikasi lama);
     * `accesses` daftar lengkap akses karyawan (administrator: []).
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'role' => $this->role,
            'accesses' => $this->accessList(),
            'is_active' => $this->is_active,
            'store_id' => $this->store_id !== null ? (int) $this->store_id : null,
            'store' => $this->store?->toApiArray(),
            'stock_location_id' => $this->stock_location_id !== null ? (int) $this->stock_location_id : null,
            'stock_location' => $this->stock_location_id !== null
                ? $this->stockLocation?->toApiArray()
                : null,
            // Admin gudang hasil konversi gudang lama bisa belum
            // terikat gudang luar; frontend menampilkan penugasan
            // oleh admin utama dan backend menolak checklist/stok.
            'admin_gudang_unbound' => $this->isAdminGudang()
                && $this->stock_location_id === null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
