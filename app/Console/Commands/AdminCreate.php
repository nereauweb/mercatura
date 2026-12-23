<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Creates an account of the admin panel. The password is generated here and
 * shown once on the terminal: it is never an argument (shell history), never
 * logged, and only its hash is stored. The core has no forced password change:
 * the owner replaces it with "Hai dimenticato la password?" on the storefront login.
 */
final class AdminCreate extends Command
{
    private const PASSWORD_LENGTH = 24;

    protected $signature = 'mercatura:admin-create
        {email : Address the account signs in with}
        {name : Name shown in the panel}';

    protected $description = 'Create an admin panel account with a random password, printed once';

    public function handle(): int
    {
        $data = ['email' => Str::lower(trim((string) $this->argument('email'))), 'name' => trim((string) $this->argument('name'))];
        $validator = Validator::make($data, ['email' => ['required', 'email', 'max:255'], 'name' => ['required', 'string', 'max:255']]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }
        if (User::query()->where('email', $data['email'])->exists()) {
            $this->error("An account with the address {$data['email']} already exists: nothing was changed.");

            return self::FAILURE;
        }
        if (Role::query()->where('name', 'admin')->where('guard_name', 'web')->doesntExist()) {
            $this->error('The admin role does not exist: run php artisan db:seed --class=CoreSeeder first.');

            return self::FAILURE;
        }

        // Letters and digits only: about 142 bits, and nothing a terminal or a chat would alter.
        $password = Str::password(self::PASSWORD_LENGTH, symbols: false);
        DB::transaction(function () use ($data, $password): void {
            User::query()->create([...$data, 'password' => Hash::make($password)])->assignRole('admin');
        });

        // Shown with --quiet too: it cannot be read again.
        $this->output->writeln([
            "Admin account created: {$data['name']} <{$data['email']}>",
            "Password (shown only now): {$password}",
            'Send it over a private channel and ask the owner to change it at the first access ("Hai dimenticato la password?" on the storefront login).',
        ], OutputInterface::VERBOSITY_QUIET);

        return self::SUCCESS;
    }
}
