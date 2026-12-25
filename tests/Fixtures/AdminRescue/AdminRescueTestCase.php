<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\TestHandler;
use Sunmingyang\FilamentKit\Tests\TestCase;

abstract class AdminRescueTestCase extends TestCase
{
    protected TestHandler $auditLogHandler;

    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            ActionsServiceProvider::class,
            FormsServiceProvider::class,
            InfolistsServiceProvider::class,
            NotificationsServiceProvider::class,
            SchemasServiceProvider::class,
            TablesServiceProvider::class,
        ]);
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('auth.providers.users.model', RescueAppAuthAdmin::class);
        $app['config']->set('session.driver', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createRescueTables();
        $this->auditLogHandler = $this->attachAuditLogHandler('rescue_audit_test');
        config()->set('filament-kit.admin_rescue.audit_log_channel', 'rescue_audit_test');
    }

    protected function tearDown(): void
    {
        Auth::logout();

        parent::tearDown();
    }

    protected function createRescueTables(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('rescue_morph_passkeys');
        Schema::dropIfExists('rescue_has_many_passkeys');
        Schema::dropIfExists('rescue_app_auth_admins');
        Schema::dropIfExists('rescue_hashed_cast_admins');
        Schema::dropIfExists('rescue_minimal_admins');
        Schema::dropIfExists('rescue_merchant_users');
        Schema::dropIfExists('rescue_ordinary_users');

        Schema::create('rescue_app_auth_admins', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->text('app_authentication_secret')->nullable();
            $table->text('app_authentication_recovery_codes')->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->boolean('is_platform')->default(false);
            $table->string('role')->nullable();
            $table->timestamps();
        });

        Schema::create('rescue_hashed_cast_admins', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->timestamps();
        });

        Schema::create('rescue_minimal_admins', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->text('totp_secret')->nullable();
            $table->text('totp_recovery_codes')->nullable();
            $table->timestamp('totp_confirmed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('rescue_merchant_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('rescue_ordinary_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('rescue_morph_passkeys', function (Blueprint $table): void {
            $table->id();
            $table->morphs('authenticatable');
            $table->string('name');
            $table->string('credential_id');
            $table->timestamps();
        });

        Schema::create('rescue_has_many_passkeys', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('name');
            $table->string('credential_id');
            $table->timestamps();
        });

        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    protected function attachAuditLogHandler(string $channelName): TestHandler
    {
        $handler = new TestHandler;

        config()->set("logging.channels.{$channelName}", [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
        ]);

        Log::forgetChannel($channelName);
        $logger = Log::channel($channelName)->getLogger();
        $logger->setHandlers([$handler]);

        return $handler;
    }

    protected function dumpAuditLogs(): string
    {
        $chunks = [];

        foreach ($this->auditLogHandler->getRecords() as $record) {
            $chunks[] = json_encode([
                'message' => $record->message,
                'context' => $record->context,
                'extra' => $record->extra,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }

        return implode("\n", $chunks);
    }
}
