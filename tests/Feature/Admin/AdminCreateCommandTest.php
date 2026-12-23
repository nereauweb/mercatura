<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use Database\Seeders\CoreSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminCreateCommandTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreSeeder::class);
    }

    public function test_it_creates_an_admin_and_prints_the_password_once_and_never_logs_it(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });

        [$exitCode, $output] = $this->runCommandFor('Nuovo.Admin@Example.com', 'Nuovo Admin');

        $this->assertSame(0, $exitCode, $output);
        $user = User::query()->where('email', 'nuovo.admin@example.com')->sole();
        $this->assertSame('Nuovo Admin', $user->name);
        $this->assertTrue($user->canAccessPanel(Filament::getPanel('admin')));
        $this->assertSame(1, preg_match('/^Password \(shown only now\): ([A-Za-z0-9]{24})$/m', $output, $match), $output);
        $this->assertTrue(Hash::check($match[1], $user->password));
        $this->assertSame(1, substr_count($output, $match[1]), 'printed once');
        $this->assertStringNotContainsString($match[1], implode("\n", $logged));

        [, $second] = $this->runCommandFor('altro.admin@example.com', 'Altro');
        $this->assertStringNotContainsString($match[1], $second, 'a new password every time');
    }

    public function test_an_existing_address_is_refused_and_left_unchanged(): void
    {
        $user = User::query()->create(['name' => 'Cliente', 'email' => 'cliente@example.com', 'password' => Hash::make('segreta-123')]);
        $user->assignRole('customer');

        [$exitCode, $output] = $this->runCommandFor('CLIENTE@example.com', 'Admin');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('already exists', $output);
        $this->assertStringNotContainsString('Password', $output);
        $user = User::query()->where('email', 'cliente@example.com')->sole();
        $this->assertSame('Cliente', $user->name);
        $this->assertFalse($user->hasRole('admin'));
        $this->assertTrue(Hash::check('segreta-123', $user->password));
    }

    public function test_an_invalid_address_or_an_empty_name_is_refused(): void
    {
        $users = User::query()->count();
        $this->assertSame(1, $this->runCommandFor('non-un-indirizzo', 'Admin')[0]);
        $this->assertSame(1, $this->runCommandFor('admin2@example.com', ' ')[0]);
        $this->assertSame($users, User::query()->count());
    }

    public function test_the_password_is_shown_with_quiet_too(): void
    {
        $exitCode = Artisan::call('mercatura:admin-create', ['email' => 'quiet@example.com', 'name' => 'Quiet', '--quiet' => true]);
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Password (shown only now)', Artisan::output());
    }

    /** @return array{0: int, 1: string} */
    private function runCommandFor(string $email, string $name): array
    {
        $exitCode = Artisan::call('mercatura:admin-create', ['email' => $email, 'name' => $name]);

        return [$exitCode, Artisan::output()];
    }
}
