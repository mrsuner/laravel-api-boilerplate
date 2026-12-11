<?php

namespace Tests\Feature\Auth;

use App\Enums\SecurityPurpose;
use App\Mail\SecurityCode;
use App\Models\AuditLog;
use App\Models\Otp;
use App\Models\User;
use App\Services\Auth\AccountSecurity;
use App\Services\Auth\SecurityChallengeService;
use App\Services\Otp\CacheDriver;
use App\Services\Otp\DatabaseDriver;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AccountSecurityConcurrencyTest extends TestCase
{
    private string $directory;

    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('STARTER_TEST_PG') !== '1') {
            $this->markTestSkipped('Requires an isolated starter_auth_test PostgreSQL instance.');
        }
        $port = (int) getenv('STARTER_TEST_PG_PORT');
        $this->assertGreaterThan(1024, $port);
        config(['database.default' => 'pgsql', 'database.connections.pgsql.url' => null,
            'database.connections.pgsql.host' => '127.0.0.1', 'database.connections.pgsql.port' => $port,
            'database.connections.pgsql.database' => 'starter_auth_test', 'database.connections.pgsql.username' => 'postgres',
            'database.connections.pgsql.password' => '', 'queue.default' => 'sync', 'mail.default' => 'array']);
        DB::purge('pgsql');
        $this->assertSame('starter_auth_test', DB::connection()->getDatabaseName());
        Artisan::call('migrate:fresh', ['--force' => true]);
        Mail::fake();
        $this->directory = base_path('.agent-tmp/account-access-phase01/pg-'.bin2hex(random_bytes(5)));
        mkdir($this->directory, 0700, true);
        file_put_contents($this->directory.'/worker.php', $this->workerCode());
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
        if (isset($this->directory)) {
            foreach (glob($this->directory.'/*') as $path) {
                unlink($path);
            }
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    private function startWorker(string $action, User $user, string $code = ''): array
    {
        $id = (string) count($this->processes);
        $process = new Process([PHP_BINARY, $this->directory.'/worker.php', base_path(), $action, $user->id, $code, $this->directory.'/'.$id], base_path(), [
            'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'APP_DEBUG' => 'false', 'XDEBUG_MODE' => 'off',
            'DB_CONNECTION' => 'pgsql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) config('database.connections.pgsql.port'),
            'DB_DATABASE' => 'starter_auth_test', 'DB_USERNAME' => 'postgres', 'DB_PASSWORD' => '', 'DB_URL' => false,
            'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'stderr',
            'STARTER_TEST_REDIS_PORT' => getenv('STARTER_TEST_REDIS_PORT') ?: '0',
        ]);
        $process->setTimeout(12);
        $process->start();
        file_put_contents(base_path('.agent-tmp/account-access-phase01/process-history.jsonl'), json_encode([
            'type' => 'postgres-worker', 'pid' => $process->getPid(), 'action' => $action, 'status' => 'started',
        ]).PHP_EOL, FILE_APPEND | LOCK_EX);
        $this->processes[] = $process;
        $this->waitFor(fn () => file_exists($this->directory.'/'.$id.'.ready'), 'Worker did not reach its barrier. '.$process->getErrorOutput());

        return [$process, $this->directory.'/'.$id];
    }

    private function waitFor(callable $condition, string $message): void
    {
        for ($i = 0; $i < 200; $i++) {
            if ($condition()) {
                return;
            } usleep(10000);
        }
        $this->fail($message);
    }

    private function release(array $worker): void
    {
        touch($worker[1].'.go');
    }

    private function finish(array $worker): string
    {
        $pid = $worker[0]->getPid();
        $worker[0]->wait();
        file_put_contents(base_path('.agent-tmp/account-access-phase01/process-history.jsonl'), json_encode([
            'type' => 'postgres-worker', 'pid' => $pid, 'status' => 'stopped',
        ]).PHP_EOL, FILE_APPEND | LOCK_EX);
        $this->assertSame(0, $worker[0]->getExitCode(), $worker[0]->getErrorOutput());

        return trim($worker[0]->getOutput());
    }

    public function test_database_login_otp_has_exactly_one_winner(): void
    {
        $user = User::factory()->create();
        $code = (new DatabaseDriver)->create($user->email);
        $a = $this->startWorker('otp', $user, $code);
        $b = $this->startWorker('otp', $user, $code);
        $this->release($a);
        $this->release($b);
        $results = [$this->finish($a), $this->finish($b)];
        sort($results);
        $this->assertSame(['ok', 'rejected'], $results);
    }

    public function test_postgres_user_lock_serializes_issuance_and_revocation(): void
    {
        $user = User::factory()->create();
        $login = $this->startWorker('hold-login', $user);
        $revoke = $this->startWorker('revoke', $user);
        $this->release($revoke);
        $this->waitFor(fn () => DB::table('pg_stat_activity')->where('application_name', 'starter-auth-revoke')->where('wait_event_type', 'Lock')->exists(), 'Revocation must wait on the user row lock.');
        $this->release($login);
        $this->assertSame('ok', $this->finish($login));
        $this->assertSame('ok', $this->finish($revoke));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(1, $user->fresh()->auth_version);
    }

    public function test_snapshot_captured_before_revocation_cannot_issue_after_commit(): void
    {
        $user = User::factory()->create();
        $worker = $this->startWorker('stale-issue', $user);
        app(AccountSecurity::class)->revoke($user);
        $this->release($worker);
        $this->assertSame('rejected', $this->finish($worker));
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_two_password_resets_cannot_reuse_the_same_broker_token(): void
    {
        $user = User::factory()->create();
        $code = Password::createToken($user);
        $a = $this->startWorker('reset', $user, $code);
        $b = $this->startWorker('reset', $user, $code);
        $this->release($a);
        $this->release($b);
        $results = [$this->finish($a), $this->finish($b)];
        sort($results);
        $this->assertSame(['ok', 'rejected'], $results);
        $this->assertSame(1, $user->fresh()->auth_version);
    }

    public function test_database_security_challenge_has_exactly_one_winner(): void
    {
        $user = User::factory()->create(['password' => null]);
        $data = app(SecurityChallengeService::class)->issue($user, 'fixture-context', SecurityPurpose::PasswordSetup, null);
        $code = Mail::sent(SecurityCode::class)->last()->code;
        $input = $data['challenge_id'].'|'.$code;
        $a = $this->startWorker('security-code', $user, $input);
        $b = $this->startWorker('security-code', $user, $input);
        $this->release($a);
        $this->release($b);
        $results = [$this->finish($a), $this->finish($b)];
        sort($results);
        $this->assertSame(['ok', 'rejected'], $results);
        $this->assertNotNull(Otp::findOrFail($data['challenge_id'])->consumed_at);
    }

    public function test_postgres_audit_sql_error_cannot_undo_committed_revocation(): void
    {
        $user = User::factory()->create();
        $user->createToken('old');
        AuditLog::creating(fn () => DB::statement('select * from nonexistent_security_audit_fixture'));
        app(AccountSecurity::class)->revoke($user);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(1, $user->fresh()->auth_version);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_redis_login_code_has_exactly_one_winner_across_processes(): void
    {
        if (! getenv('STARTER_TEST_REDIS_PORT')) {
            $this->markTestSkipped('Requires task-local Redis.');
        }
        config(['database.redis.default.host' => '127.0.0.1', 'database.redis.default.port' => (int) getenv('STARTER_TEST_REDIS_PORT'),
            'database.redis.default.password' => null, 'database.redis.default.database' => 0,
            'cache.stores.auth_redis' => ['driver' => 'redis', 'connection' => 'default'], 'boilerplate.auth.otp_cache_store' => 'auth_redis']);
        $user = User::factory()->create();
        $code = (new CacheDriver)->create($user->email);
        $a = $this->startWorker('redis-otp', $user, $code);
        $b = $this->startWorker('redis-otp', $user, $code);
        $this->release($a);
        $this->release($b);
        $results = [$this->finish($a), $this->finish($b)];
        sort($results);
        $this->assertSame(['ok', 'rejected'], $results);
    }

    private function workerCode(): string
    {
        return <<<'WORKER'
<?php
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.url' => null, 'mail.default' => 'array',
    'queue.default' => 'sync', 'boilerplate.auth.password.uncompromised' => false]);
$action = $argv[2];
Illuminate\Support\Facades\DB::statement("set application_name = 'starter-auth-".$action."'");
$user = App\Models\User::findOrFail($argv[3]);
if ($action === 'hold-login') {
    Illuminate\Support\Facades\DB::beginTransaction();
    $user = app(App\Services\Auth\AuthenticationService::class)->passwordLogin($user->email, 'password', 'sanctum');
}
file_put_contents($argv[5].'.ready', 'ready');
$deadline = microtime(true) + 8;
while (! file_exists($argv[5].'.go')) { if (microtime(true) > $deadline) { exit(2); } usleep(10000); }
try {
    if ($action === 'otp' || $action === 'redis-otp') {
        if ($action === 'redis-otp') {
            config(['database.redis.default.host' => '127.0.0.1', 'database.redis.default.port' => (int) getenv('STARTER_TEST_REDIS_PORT'),
                'database.redis.default.password' => null, 'database.redis.default.database' => 0,
                'cache.stores.auth_redis' => ['driver' => 'redis', 'connection' => 'default'], 'boilerplate.auth.otp_cache_store' => 'auth_redis']);
            $driver = new App\Services\Otp\CacheDriver;
        } else { $driver = new App\Services\Otp\DatabaseDriver; }
        echo $driver->verify($user->email, $argv[4]) ? 'ok' : 'rejected';
    } elseif ($action === 'security-code') {
        [$id, $code] = explode('|', $argv[4]);
        app(App\Services\Auth\AccountSecurity::class)->locked($user, fn ($locked) =>
            app(App\Services\Auth\SecurityChallengeService::class)->verify($locked, 'fixture-context', App\Enums\SecurityPurpose::PasswordSetup, null,
                ['challenge_id' => $id, 'challenge_code' => $code]));
        echo 'ok';
    } elseif ($action === 'reset') {
        app(App\Services\Auth\AuthenticationService::class)->resetPassword(['email' => $user->email, 'token' => $argv[4], 'password' => 'Newpassword123']);
        echo 'ok';
    } elseif ($action === 'revoke') {
        app(App\Services\Auth\AccountSecurity::class)->revoke($user); echo 'ok';
    } else {
        $user->createToken('worker');
        if ($action === 'hold-login') { Illuminate\Support\Facades\DB::commit(); }
        echo 'ok';
    }
} catch (Illuminate\Auth\AuthenticationException|Illuminate\Validation\ValidationException|App\Exceptions\AccountSecurityException $e) {
    echo 'rejected';
}
WORKER;
    }
}
