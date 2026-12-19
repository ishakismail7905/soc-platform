<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserAdminService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** The way back in when the only Super Admin is locked out and nobody can press "Unlock". */
class UnlockUser extends Command
{
    protected $signature = 'soc:unlock-user {email : The locked account\'s email}';

    protected $description = 'Unlock a locked account from the command line (logged as USER_UNLOCKED)';

    public function handle(UserAdminService $users): int
    {
        $user = User::where('email', Str::lower(trim($this->argument('email'))))->first();

        if ($user === null) {
            $this->error('No account has that email.');

            return self::FAILURE;
        }

        if ($user->locked_at === null) {
            $this->error('That account is not locked.');

            return self::FAILURE;
        }

        $users->unlock($user, null, ['via' => 'command_line']);
        $this->info("Unlocked {$user->email}.");

        return self::SUCCESS;
    }
}
