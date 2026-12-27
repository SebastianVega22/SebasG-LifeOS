<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class CreateSuperAdmin extends Command
{
    protected $signature = 'lifeos:super-admin
        {email : Email of the account to promote or create}
        {--name= : Name used when creating a new account}
        {--password= : Password used when creating a new account (random if omitted)}';

    protected $description = 'Create or promote a VeyraLife user to super admin';

    public function handle(): int
    {
        $email = Str::lower((string) $this->argument('email'));
        $user = User::query()->where('email', $email)->first();

        if ($user) {
            $user->forceFill([
                'role' => UserRole::SuperAdmin->value,
                'is_active' => true,
            ])->save();

            $this->info("{$user->email} is now a super admin.");

            return self::SUCCESS;
        }

        $password = $this->option('password') ?: Str::password(16, symbols: false);

        $user = User::create([
            'name' => $this->option('name') ?: Str::before($email, '@'),
            'email' => $email,
            'password' => $password,
            'role' => UserRole::SuperAdmin->value,
            'is_active' => true,
        ]);

        $this->info("Super admin created for {$user->email}.");
        if (! $this->option('password')) {
            $this->line("Temporary password: {$password}");
        }

        return self::SUCCESS;
    }
}
