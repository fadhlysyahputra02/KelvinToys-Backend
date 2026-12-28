<?php

namespace Database\Factories;

use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'store_id' => Store::query()->orderBy('id')->value('id')
                ?? Store::query()->create(['name' => 'Kelvin Toys', 'is_active' => true])->id,
            'name' => fake()->name(),
            'username' => fake()->unique()->userName(),
            'password' => static::$password ??= Hash::make('password'),
            'role' => User::ROLE_SALES,
            'is_active' => true,
            'auth_version' => 1,
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Akun karyawan factory selalu punya baris pivot sesuai
     * role/aksesnya, sama seperti akun yang dibuat lewat API.
     * Administrator tidak masuk pivot.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (User $user): void {
            if (in_array($user->role, User::EMPLOYEE_ACCESSES, true)
                && $user->accessRecords()->doesntExist()) {
                $user->syncAccesses(
                    [$user->role],
                    $user->stock_location_id !== null ? (int) $user->stock_location_id : null,
                );
            }
        });
    }

    /**
     * Akun karyawan multi-akses, mis. ['sales', 'warehouse'] atau
     * ['sales', 'admin_gudang'] dengan gudang luarnya.
     *
     * @param  list<string>  $accesses
     */
    public function accesses(array $accesses, ?int $stockLocationId = null): static
    {
        $normalized = User::normalizeAccesses($accesses);

        return $this->state(fn (array $attributes) => [
            'role' => User::primaryRoleFor($normalized),
            'stock_location_id' => in_array(User::ROLE_ADMIN_GUDANG, $normalized, true)
                ? $stockLocationId
                : null,
        ])->afterCreating(function (User $user) use ($normalized, $stockLocationId): void {
            $user->syncAccesses($normalized, $stockLocationId);
        });
    }

    public function administrator(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => User::ROLE_ADMINISTRATOR,
        ]);
    }

    public function sales(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => User::ROLE_SALES,
        ]);
    }

    public function warehouse(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => User::ROLE_WAREHOUSE,
        ]);
    }

    public function adminGudang(?int $stockLocationId = null): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => User::ROLE_ADMIN_GUDANG,
            'stock_location_id' => $stockLocationId,
        ]);
    }

    public function inStore(Store $store): static
    {
        return $this->state(fn (array $attributes) => [
            'store_id' => $store->id,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
