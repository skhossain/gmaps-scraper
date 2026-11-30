<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/** Creates an admin account (first start on an empty database). */
class CreateAdmin extends Command
{
    protected $signature = 'crm:create-admin {username}';

    protected $description = 'Create an admin user';

    public function handle(): int
    {
        $name = $this->argument('username');
        if (! preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $name)) {
            $this->error('Username must be 3-32 characters (letters, numbers, _ . -).');

            return self::FAILURE;
        }
        if (User::whereRaw('lower(username) = ?', [strtolower($name)])->exists()) {
            $this->error('That username exists. Use crm:set-password to change its password.');

            return self::FAILURE;
        }
        $password = $this->secret('Password (min 8 characters)');
        if (strlen((string) $password) < 8 || $password !== $this->secret('Repeat it')) {
            $this->error('Too short, or the two entries differ.');

            return self::FAILURE;
        }
        User::create(['username' => $name, 'password' => $password, 'role' => 'admin', 'permissions' => []]);
        $this->info("Admin {$name} created.");

        return self::SUCCESS;
    }
}
