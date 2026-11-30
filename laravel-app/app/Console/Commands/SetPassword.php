<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/** Sets a user's password from the server (e.g. after importing from the old app). */
class SetPassword extends Command
{
    protected $signature = 'crm:set-password {username} {--temporary : The user must change it at next sign-in}';

    protected $description = "Set a user's password";

    public function handle(): int
    {
        $user = User::whereRaw('lower(username) = ?', [strtolower($this->argument('username'))])->first();
        if (! $user) {
            $this->error('No such user. Users: '.User::orderBy('id')->pluck('username')->join(', '));

            return self::FAILURE;
        }
        $password = $this->secret('New password (min 8 characters)');
        if (strlen((string) $password) < 8 || $password !== $this->secret('Repeat it')) {
            $this->error('Too short, or the two entries differ.');

            return self::FAILURE;
        }
        $user->forceFill(['password' => $password, 'must_change_password' => (bool) $this->option('temporary')])->save();
        $this->info("Password set for {$user->username}.");

        return self::SUCCESS;
    }
}
