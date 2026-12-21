<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class CreateAdminUserCommand extends Command
{
    protected $signature = 'garden:create-admin
                            {--name= : Full name of the administrator}
                            {--email= : Administrator email address}
                            {--password= : Strong password (min 12 characters; prompted securely if omitted)}';

    protected $description = 'Provision or update a production Smart Garden dashboard administrator account.';

    public function handle(): int
    {
        $name = (string) ($this->option('name') ?: $this->ask('Administrator name'));
        $email = strtolower(trim((string) ($this->option('email') ?: $this->ask('Administrator email'))));
        $password = (string) ($this->option('password') ?: $this->secret('Password (minimum 12 characters)'));

        if (! $this->option('password')) {
            $confirm = (string) $this->secret('Confirm password');
            if ($password !== $confirm) {
                $this->error('Passwords do not match.');

                return self::FAILURE;
            }
        }

        $validator = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $password],
            [
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'email' => ['required', 'email', 'max:255'],
                'password' => ['required', 'string', 'min:12'],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $err) {
                $this->error($err);
            }

            return self::FAILURE;
        }

        if ($email === 'admin@smart-garden.local' && app()->isProduction()) {
            $this->error('Refusing to create placeholder demo email admin@smart-garden.local in production.');

            return self::FAILURE;
        }

        $user = User::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => $password,
                'role' => 'admin',
            ],
        );

        $this->info("Administrator account ready: {$user->email} (ID: {$user->id})");

        return self::SUCCESS;
    }
}
