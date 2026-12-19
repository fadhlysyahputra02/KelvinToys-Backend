<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Store;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CreateAdminCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:create-admin';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Buat akun administrator di toko pertama secara interaktif dengan input password tersembunyi';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $name = trim((string) $this->ask('Nama tampilan administrator'));
        $username = trim((string) $this->ask('Username login administrator'));
        $password = (string) $this->secret('Password administrator (minimal 8 karakter)');
        $passwordConfirmation = (string) $this->secret('Konfirmasi password administrator');

        $validator = Validator::make([
            'name' => $name,
            'username' => $username,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ], [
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

        $admin = DB::transaction(function () use ($name, $username, $password): User {
            // Instalasi kosong: toko pertama dibuat dari nama toko di konfigurasi.
            $store = Store::query()->orderBy('id')->first()
                ?? Store::query()->create([
                    'name' => trim((string) config('invoice.store.name', 'Kelvin Toys')) ?: 'Kelvin Toys',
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
                'action' => 'admin.bootstrapped',
                'changes' => [
                    'after' => [
                        'name' => $user->name,
                        'username' => $user->username,
                        'role' => $user->role,
                        'is_active' => $user->is_active,
                    ],
                ],
            ]);

            return $user;
        });

        $this->info("Akun administrator '{$admin->username}' berhasil dibuat (ID: {$admin->id}).");

        return self::SUCCESS;
    }
}
