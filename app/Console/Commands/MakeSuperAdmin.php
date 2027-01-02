<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class MakeSuperAdmin extends Command
{
    protected $signature = 'admin:make {email} {--name=Super Admin} {--password=} {--generate : Set a new random password and print it once} {--remove}';

    protected $description = 'Make a login the one platform Super Admin (other logins lose the role)';

    public function handle(): int
    {
        $email = strtolower(trim($this->argument('email')));
        $only = strtolower(trim((string) config('app.super_admin_email')));

        if ($this->option('remove')) {
            User::where('email', $email)->update(['is_super_admin' => false]);
            $this->info("{$email} is no longer a super admin.");

            return self::SUCCESS;
        }
        if ($only !== '' && $email !== $only) {
            $this->error("SUPER_ADMIN_EMAIL in .env is {$only}. Only that email can be the Super Admin.");

            return self::FAILURE;
        }

        $password = $this->option('password') ?: ($this->option('generate') ? Str::password(16, symbols: false) : null);
        $user = User::where('email', $email)->first();
        if (! $user && ! $password) {
            $this->error('No user with this email. Pass --generate (or --password=...) to create it.');

            return self::FAILURE;
        }
        $user ??= new User(['name' => $this->option('name'), 'email' => $email]);
        if ($password) {
            $user->password = $password;
        }
        $user->forceFill(['is_super_admin' => true])->save();

        // One owner: client, reseller or old admin logins lose the role.
        $demoted = User::where('is_super_admin', true)->whereKeyNot($user->id)->update(['is_super_admin' => false]);

        $this->info("{$email} is the Super Admin.".($demoted ? " Removed the role from {$demoted} other login(s)." : ''));
        if ($password && ! $this->option('password')) {
            $this->line("New password (shown once): {$password}");
        }

        return self::SUCCESS;
    }
}
