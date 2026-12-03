<?php

namespace App\Console\Commands;

use App\Models\User;
use App\UserRole;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Idempotently creates the initial System Administrator for a fresh deployment.
 *
 * The password is read from the ADMIN_PASSWORD environment variable (or
 * --password-env=NAME), never from a command-line argument, so it does not
 * appear in shell history or process listings. Existing users are never
 * modified.
 */
class CreateSystemAdministrator extends Command
{
    protected $signature = 'qualiforge:create-admin
        {--email= : Administrator e-mail (default: ADMIN_EMAIL env)}
        {--name=System Administrator : Display name}
        {--password-env=ADMIN_PASSWORD : Name of the env variable holding the password}';

    protected $description = 'Create the initial System Administrator account if it does not exist';

    public function handle(): int
    {
        $email = $this->option('email') ?: env('ADMIN_EMAIL');
        $password = env($this->option('password-env'));

        if (blank($email) || blank($password)) {
            $this->warn('ADMIN_EMAIL / ADMIN_PASSWORD not set: no administrator created.');

            return self::SUCCESS;
        }

        $validator = Validator::make(
            ['email' => $email, 'password' => $password],
            ['email' => ['required', 'email', 'max:255'], 'password' => ['required', 'string', 'min:12']]
        );

        if ($validator->fails()) {
            $this->error(implode(' ', $validator->errors()->all()));

            return self::FAILURE;
        }

        if (User::where('email', $email)->exists()) {
            $this->info('An account with this e-mail already exists; nothing changed.');

            return self::SUCCESS;
        }

        $user = new User([
            'name' => $this->option('name'),
            'email' => $email,
            'password' => $password,
            'role' => UserRole::SYSTEM_ADMINISTRATOR,
            'company_id' => null,
            'is_active' => true,
        ]);
        $user->email_verified_at = now();
        $user->save();

        $this->info("System Administrator created: {$email}");

        return self::SUCCESS;
    }
}
