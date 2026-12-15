<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\People\Models\Role;
use App\Domain\People\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Creates a platform superadmin. A new production server has no accounts, and
 * DatabaseSeeder's superadmin has a published password, so it is never seeded
 * there.
 *
 * The password is only ever asked for, never an option: an option would be left
 * in the shell history and visible in the process list.
 */
class CreatePlatformAdmin extends Command
{
    protected $signature = 'platform:create-admin
        {--name= : Full name}
        {--username= : Sign-in name}
        {--email= : Email address, used for password resets}';

    protected $description = 'Create a platform superadmin (belongs to no school)';

    public function handle(): int
    {
        $role = Role::query()->whereNull('school_id')->where('slug', Role::SUPER_ADMIN)->first();

        if ($role === null) {
            $this->error('The superadmin role does not exist yet. Run `php artisan db:seed --force` first.');

            return self::FAILURE;
        }

        $input = [
            'name' => trim((string) ($this->option('name') ?? $this->ask('Full name'))),
            'username' => strtolower(trim((string) ($this->option('username') ?? $this->ask('Username')))),
            'email' => strtolower(trim((string) ($this->option('email') ?? $this->ask('Email')))),
            'password' => (string) $this->secret('Password (at least 12 characters)'),
            'password_confirmation' => (string) $this->secret('Password again'),
        ];

        // Plain unique rules, so soft-deleted accounts count too: both columns
        // are unique platform-wide in the database whatever their state.
        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:120'],
            'username' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9._-]+$/', 'unique:users,username'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', Password::min(12)],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::INVALID;
        }

        DB::transaction(function () use ($input, $role): void {
            $user = User::query()->create([
                'school_id' => null,
                'name' => $input['name'],
                'username' => $input['username'],
                'email' => $input['email'],
                'password' => $input['password'],
                'is_active' => true,
            ]);

            $user->roles()->attach($role->id, ['school_id' => null]);
        });

        $this->info("Superadmin \"{$input['username']}\" created. Sign in at ".config('elimupass.apps.admin_url').'.');

        return self::SUCCESS;
    }
}
