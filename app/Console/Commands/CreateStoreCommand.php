<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\StockLocation;
use App\Models\Store;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Membuat toko baru beserta admin pertamanya secara manual dari CLI.
 *
 * Toko baru tidak bisa dibuat dari aplikasi; hanya operator server yang
 * menjalankan perintah ini. Data toko baru terpisah penuh dari toko lain.
 */
class CreateStoreCommand extends Command
{
    protected $signature = 'app:create-store';

    protected $description = 'Buat toko baru beserta akun administrator pertamanya secara interaktif';

    public function handle(): int
    {
        $storeName = trim((string) $this->ask('Nama toko'));
        $name = trim((string) $this->ask('Nama tampilan administrator'));
        $username = trim((string) $this->ask('Username login administrator'));
        $password = (string) $this->secret('Password administrator (minimal 8 karakter)');
        $passwordConfirmation = (string) $this->secret('Konfirmasi password administrator');

        $validator = Validator::make([
            'store_name' => $storeName,
            'name' => $name,
            'username' => $username,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ], [
            'store_name' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'alpha_dash', 'min:3', 'max:64', 'unique:users,username'],
            'password' => ['required', 'string', 'min:8', 'max:128', 'confirmed'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        [$store, $admin] = DB::transaction(function () use ($storeName, $name, $username, $password): array {
            $store = Store::query()->create([
                'name' => $storeName,
                'is_active' => true,
            ]);

            // Lokasi stok bawaan store; gudang luar ditambah admin
            // utama lewat API setelah toko berjalan.
            StockLocation::withoutGlobalScopes()->create([
                'store_id' => $store->id,
                'type' => StockLocation::TYPE_STORE,
                'name' => 'Store',
                'is_active' => true,
            ]);

            $user = new User;
            $user->store_id = $store->id;
            $user->name = $name;
            $user->username = $username;
            $user->password = $password;
            $user->role = User::ROLE_ADMINISTRATOR;
            $user->is_active = true;
            $user->auth_version = 1;
            $user->save();

            AuditLog::query()->create([
                'store_id' => $store->id,
                'actor_id' => $user->id,
                'target_id' => $user->id,
                'action' => 'store.created',
                'changes' => [
                    'after' => [
                        'store_name' => $store->name,
                        'admin_name' => $user->name,
                        'username' => $user->username,
                        'role' => $user->role,
                        'is_active' => $user->is_active,
                    ],
                ],
            ]);

            return [$store, $user];
        });

        $this->info("Toko '{$store->name}' berhasil dibuat (ID: {$store->id}) dengan administrator '{$admin->username}' (ID: {$admin->id}).");

        return self::SUCCESS;
    }
}
