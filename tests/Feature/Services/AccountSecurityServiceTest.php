<?php

namespace Tests\Feature\Services;

use App\Exceptions\AccountSecurityException;
use App\Jobs\SendSecurityCode;
use App\Models\AuditLog;
use App\Models\Otp;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\AccountSecurity;
use App\Services\Auth\AuthenticationService;
use App\Services\Otp\CacheDriver;
use App\Services\Otp\DatabaseDriver;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AccountSecurityServiceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        User::query()->delete();
        parent::tearDown();
    }

    public function test_stale_password_authentication_cannot_issue_token_or_create_web_login(): void
    {
        $user = User::factory()->create();
        $snapshot = app(AuthenticationService::class)->passwordLogin($user->email, 'password', 'sanctum');
        app(AccountSecurity::class)->revoke($user);
        $this->expectException(AuthenticationException::class);
        $snapshot->createToken('stale', ['admin']);
    }

    public function test_stale_snapshot_cannot_establish_web_session(): void
    {
        $user = User::factory()->create();
        $snapshot = $user->fresh();
        app(AccountSecurity::class)->revoke($user);
        $this->expectException(AuthenticationException::class);
        app(AccountSecurity::class)->loginWeb($snapshot, app('session')->driver());
    }

    public function test_audit_sql_failure_does_not_roll_back_revocation(): void
    {
        $user = User::factory()->create();
        $user->createToken('old');
        AuditLog::creating(fn () => DB::statement('select * from nonexistent_security_audit_fixture'));
        app(AccountSecurity::class)->revoke($user);
        $this->assertSame(1, $user->fresh()->auth_version);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_strict_audit_failure_rolls_back_its_identity_mutation(): void
    {
        $user = User::factory()->create(['name' => 'Before']);
        config(['boilerplate.audit.enabled' => false]);
        try {
            DB::transaction(function () use ($user): void {
                $user->update(['name' => 'After']);
                app(AuditLogger::class)->logStrict('auth.identity_changed', $user);
            });
            $this->fail('Strict audit must reject disabled configuration.');
        } catch (\LogicException) {
            $this->assertSame('Before', $user->fresh()->name);
        }
    }

    public function test_strict_audit_writes_in_same_transaction_and_redacts_credentials(): void
    {
        $user = User::factory()->create();
        $log = DB::transaction(fn () => app(AuditLogger::class)->logStrict('auth.identity_changed', $user,
            ['metadata' => ['challenge_code' => '123456', 'state' => 'synthetic-state', 'reason' => 'fixture']]));
        $this->assertSame('[REDACTED]', $log->metadata['challenge_code']);
        $this->assertSame('[REDACTED]', $log->metadata['state']);
        $this->assertSame('fixture', $log->metadata['reason']);
    }

    public function test_password_reset_token_cannot_be_replayed_and_revokes_tokens(): void
    {
        $user = User::factory()->create();
        $user->createToken('old');
        $token = Password::createToken($user);
        $input = ['email' => $user->email, 'token' => $token, 'password' => 'Newpassword123'];
        app(AuthenticationService::class)->resetPassword($input);
        $this->assertSame(0, $user->tokens()->count());
        $this->expectException(ValidationException::class);
        app(AuthenticationService::class)->resetPassword($input);
    }

    public function test_login_otp_drivers_replace_previous_codes_and_consume_once(): void
    {
        config(['boilerplate.auth.otp_cache_store' => 'array']);
        foreach ([new DatabaseDriver, new CacheDriver] as $driver) {
            $old = $driver->create('atomic@example.com');
            $new = $driver->create('atomic@example.com');
            if ($old !== $new) {
                $this->assertFalse($driver->verify('atomic@example.com', $old));
            }
            $this->assertTrue($driver->verify('atomic@example.com', $new));
            $this->assertFalse($driver->verify('atomic@example.com', $new));
        }
    }

    public function test_encrypted_security_mail_job_survives_worker_retry_without_changing_account(): void
    {
        $user = User::factory()->create(['password' => null]);
        $challenge = Otp::create([
            'identifier' => 'queue-fixture', 'purpose' => 'password_setup', 'user_id' => $user->id,
            'auth_version' => 0, 'token' => DatabaseDriver::digest('queue-fixture', '654321'), 'expires_at' => now()->addMinutes(10),
        ]);
        config(['queue.default' => 'database']);
        SendSecurityCode::dispatch($challenge->id, '654321');
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertStringNotContainsString('654321', DB::table('jobs')->value('payload'));
        $calls = 0;
        Mail::shouldReceive('to')->andReturnUsing(function () use (&$calls): mixed {
            $calls++;
            if ($calls === 1) {
                throw new \RuntimeException('Synthetic mail transport outage.');
            }

            return new class
            {
                public function send($mail): void {}
            };
        });
        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--max-jobs' => 2, '--sleep' => 0]);
        $this->assertSame(2, $calls);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertNull($user->fresh()->password);
        $this->assertSame(0, $user->fresh()->auth_version);
    }

    public function test_strict_audit_rejects_queued_or_outside_transaction_writes(): void
    {
        $user = User::factory()->create();
        try {
            app(AuditLogger::class)->logStrict('auth.identity_changed', $user);
            $this->fail('Strict audit must require a transaction.');
        } catch (\LogicException) {
        }
        config(['boilerplate.audit.queue' => true]);
        $this->expectException(\LogicException::class);
        DB::transaction(fn () => app(AuditLogger::class)->logStrict('auth.identity_changed', $user));
    }

    public function test_strict_audit_rejects_a_separate_connection_without_committing_business_changes(): void
    {
        $user = User::factory()->create(['name' => 'Before']);
        config(['database.connections.audit_other' => config('database.connections.sqlite'), 'boilerplate.audit.connection' => 'audit_other']);
        try {
            DB::transaction(function () use ($user): void {
                $user->update(['name' => 'After']);
                app(AuditLogger::class)->logStrict('auth.identity_changed', $user);
            });
            $this->fail('Different audit connection must reject strict writes.');
        } catch (\LogicException) {
            $this->assertSame('Before', $user->fresh()->name);
        }
    }

    public function test_upgrade_preserves_legacy_hash_and_refuses_unsafe_nullable_rollback(): void
    {
        $user = User::factory()->create();
        $hash = $user->password;
        $user->createToken('legacy');
        $migration = require glob(database_path('migrations/*_add_account_security_state.php'))[0];
        $migration->down();
        DB::table('otps')->insert([
            'id' => (string) Str::ulid(), 'identifier' => $user->email,
            'token' => '123456', 'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $migration->up();
        $this->assertSame($hash, $user->fresh()->password);
        $this->assertSame(0, $user->fresh()->auth_version);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(0, Otp::query()->count());
        $user->update(['password' => null]);
        try {
            $migration->down();
            $this->fail('Unsafe downgrade must not invent a password.');
        } catch (\RuntimeException) {
            $this->assertNull($user->fresh()->password);
        }
    }

    public function test_inactive_user_cannot_issue_new_tokens(): void
    {
        $user = User::factory()->create(['is_active' => false]);
        $this->expectException(AccountSecurityException::class);
        $user->createToken('forbidden');
    }
}
