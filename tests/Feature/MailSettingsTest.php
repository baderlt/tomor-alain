<?php

namespace Tests\Feature;

use App\Models\NotificationChannel;
use App\Models\User;
use App\Services\MailConfigurationService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class MailSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_admin_can_save_encrypted_smtp_settings_and_keep_the_saved_password(): void
    {
        $admin = User::query()->where('email', 'admin@example.com')->firstOrFail();
        $password = 'gmail-app-password-1234';

        $this->actingAs($admin)->put(route('admin.settings.mail'), [
            'smtp_enabled' => '1',
            'smtp_host' => 'smtp.gmail.com',
            'smtp_port' => '587',
            'smtp_username' => 'weshspprt@gmail.com',
            'smtp_password' => $password,
            'smtp_encryption' => 'tls',
            'smtp_from_address' => 'weshspprt@gmail.com',
            'smtp_from_name' => 'Maison Atlas',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $channel = NotificationChannel::query()
            ->where('code', NotificationChannel::SMTP_MAIL)
            ->firstOrFail();

        $this->assertTrue($channel->is_active);
        $this->assertSame('smtp.gmail.com', $channel->settings['host']);
        $this->assertSame($password, $channel->settings['password']);
        $rawSettings = (string) DB::table('notification_channels')->where('id', $channel->id)->value('settings');
        $this->assertStringNotContainsString($password, $rawSettings);

        $this->get(route('admin.settings.edit'))
            ->assertOk()
            ->assertSee('href="#settings-mail"', false)
            ->assertSee('smtp.gmail.com')
            ->assertDontSee($password);

        $this->put(route('admin.settings.mail'), [
            'smtp_enabled' => '1',
            'smtp_host' => 'smtp.gmail.com',
            'smtp_port' => '587',
            'smtp_username' => 'weshspprt@gmail.com',
            'smtp_password' => '',
            'smtp_encryption' => 'tls',
            'smtp_from_address' => 'weshspprt@gmail.com',
            'smtp_from_name' => 'Updated Store',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $settings = $channel->fresh()->settings;
        $this->assertSame($password, $settings['password']);
        $this->assertSame('Updated Store', $settings['from_name']);
    }

    public function test_saved_smtp_settings_are_applied_only_while_email_is_sent(): void
    {
        NotificationChannel::query()->create([
            'code' => NotificationChannel::SMTP_MAIL,
            'is_active' => true,
            'settings' => [
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'weshspprt@gmail.com',
                'password' => 'gmail-app-password-1234',
                'encryption' => 'tls',
                'from_address' => 'weshspprt@gmail.com',
                'from_name' => 'Maison Atlas',
            ],
        ]);

        $previousDefault = config('mail.default');
        $previousFrom = config('mail.from');

        app(MailConfigurationService::class)->run(function (): void {
            $this->assertSame('admin_smtp', config('mail.default'));
            $this->assertSame('smtp.gmail.com', config('mail.mailers.admin_smtp.host'));
            $this->assertSame(587, config('mail.mailers.admin_smtp.port'));
            $this->assertSame('weshspprt@gmail.com', config('mail.mailers.admin_smtp.username'));
            $this->assertSame('gmail-app-password-1234', config('mail.mailers.admin_smtp.password'));
            $this->assertNull(config('mail.mailers.admin_smtp.scheme'));
            $this->assertSame('weshspprt@gmail.com', config('mail.from.address'));
            $this->assertSame('Maison Atlas', config('mail.from.name'));
        });

        $this->assertSame($previousDefault, config('mail.default'));
        $this->assertSame($previousFrom, config('mail.from'));
        $this->assertNull(config('mail.mailers.admin_smtp'));
    }

    public function test_disabling_admin_smtp_uses_the_environment_mail_configuration(): void
    {
        $admin = User::query()->where('email', 'admin@example.com')->firstOrFail();
        $channel = NotificationChannel::query()->create([
            'code' => NotificationChannel::SMTP_MAIL,
            'is_active' => true,
            'settings' => $this->smtpSettings(),
        ]);

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'environment.smtp.test',
            'mail.from.address' => 'environment@example.com',
            'mail.from.name' => 'Environment Mail',
        ]);

        $this->actingAs($admin)->put(route('admin.settings.mail'), [
            'smtp_host' => 'smtp.gmail.com',
            'smtp_port' => '587',
            'smtp_username' => 'weshspprt@gmail.com',
            'smtp_password' => '',
            'smtp_encryption' => 'tls',
            'smtp_from_address' => 'weshspprt@gmail.com',
            'smtp_from_name' => 'Maison Atlas',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertFalse($channel->fresh()->is_active);

        app(MailConfigurationService::class)->run(function (): void {
            $this->assertSame('smtp', config('mail.default'));
            $this->assertSame('environment.smtp.test', config('mail.mailers.smtp.host'));
            $this->assertSame('environment@example.com', config('mail.from.address'));
            $this->assertNull(config('mail.mailers.admin_smtp'));
        });
    }

    public function test_admin_smtp_configuration_is_restored_when_sending_fails(): void
    {
        NotificationChannel::query()->create([
            'code' => NotificationChannel::SMTP_MAIL,
            'is_active' => true,
            'settings' => $this->smtpSettings(),
        ]);

        $previousDefault = config('mail.default');
        $previousFrom = config('mail.from');

        try {
            app(MailConfigurationService::class)->run(
                fn () => throw new RuntimeException('Simulated mail failure')
            );
            $this->fail('The simulated mail failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated mail failure', $exception->getMessage());
        }

        $this->assertSame($previousDefault, config('mail.default'));
        $this->assertSame($previousFrom, config('mail.from'));
        $this->assertNull(config('mail.mailers.admin_smtp'));
    }

    private function smtpSettings(): array
    {
        return [
            'host' => 'smtp.gmail.com',
            'port' => 587,
            'username' => 'weshspprt@gmail.com',
            'password' => 'gmail-app-password-1234',
            'encryption' => 'tls',
            'from_address' => 'weshspprt@gmail.com',
            'from_name' => 'Maison Atlas',
        ];
    }
}
