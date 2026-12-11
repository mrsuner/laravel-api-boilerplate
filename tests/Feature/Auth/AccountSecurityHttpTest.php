<?php

namespace Tests\Feature\Auth;

use App\Enums\SecurityPurpose;
use App\Mail\SecurityCode;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\SecurityChallengeService;
use App\Services\Otp\Contracts\OtpService;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AccountSecurityHttpTest extends TestCase
{
    private Process $server;

    private string $directory;

    private string $origin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = base_path('.agent-tmp/account-access-phase01/http-'.bin2hex(random_bytes(5)));
        mkdir($this->directory, 0700, true);
        mkdir($this->directory.'/views');
        touch($this->directory.'/database.sqlite');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $this->directory.'/database.sqlite', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->origin = 'http://'.$address;
        $environment = [
            'APP_ENV' => 'local', 'APP_DEBUG' => 'false', 'APP_KEY' => config('app.key'),
            'APP_URL' => $this->origin, 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->directory.'/database.sqlite', 'DB_URL' => false,
            'SESSION_DRIVER' => 'database', 'SESSION_DOMAIN' => '127.0.0.1', 'SESSION_SECURE_COOKIE' => 'false',
            'SANCTUM_STATEFUL_DOMAINS' => $address, 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
            'LOG_CHANNEL' => 'stderr', 'AUTH_RATE_LIMIT_ENABLED' => 'false', 'AUTH_PASSWORD_REQUIRE_MIXED_CASE' => 'false',
            'BCRYPT_ROUNDS' => '4', 'ADMIN_IP_WHITELIST_ENABLED' => 'false',
            'APP_CONFIG_CACHE' => $this->directory.'/config.php', 'APP_ROUTES_CACHE' => $this->directory.'/routes.php',
            'VIEW_COMPILED_PATH' => $this->directory.'/views', 'XDEBUG_MODE' => 'off',
        ];
        $this->server = new Process([PHP_BINARY, '-S', $address, '-t', 'public', 'public/index.php'], base_path(), $environment);
        $this->server->start();
        file_put_contents(base_path('.agent-tmp/account-access-phase01/process-history.jsonl'), json_encode([
            'type' => 'http', 'pid' => $this->server->getPid(), 'address' => $address, 'status' => 'started',
        ]).PHP_EOL, FILE_APPEND | LOCK_EX);
        $ready = false;
        for ($i = 0; $i < 100; $i++) {
            $connection = @stream_socket_client('tcp://'.$address, $errno, $error, 0.1);
            if ($connection) {
                fclose($connection);
                $ready = true;
                break;
            }
            usleep(20000);
        }
        $this->assertTrue($ready, 'Task-local HTTP server must start.');
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            $pid = $this->server->getPid();
            $this->server->stop(1);
            file_put_contents(base_path('.agent-tmp/account-access-phase01/process-history.jsonl'), json_encode([
                'type' => 'http', 'pid' => $pid, 'status' => 'stopped',
            ]).PHP_EOL, FILE_APPEND | LOCK_EX);
            $this->assertFalse($this->server->isRunning());
        }
        DB::disconnect();
        if (isset($this->directory)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    private function browser(): Client
    {
        $client = new Client(['base_uri' => $this->origin, 'cookies' => new CookieJar, 'http_errors' => false,
            'headers' => ['Origin' => $this->origin, 'Accept' => 'application/json']]);
        $this->assertSame(204, $client->get('/sanctum/csrf-cookie')->getStatusCode());

        return $client;
    }

    private function sendPost(Client $browser, string $path, array $input = []): int
    {
        $token = $browser->getConfig('cookies')->getCookieByName('XSRF-TOKEN')->getValue();

        return $browser->post($path, ['json' => $input, 'headers' => ['X-XSRF-TOKEN' => rawurldecode($token)]])->getStatusCode();
    }

    private function login(Client $browser, User $user): void
    {
        if ($user->password === null) {
            $code = app(OtpService::class)->create($user->email);
            $this->assertSame(200, $this->sendPost($browser, '/api/v1/auth/web/otp/verify', ['email' => $user->email, 'token' => $code]));
        } else {
            $this->assertSame(200, $this->sendPost($browser, '/api/v1/auth/web/login', ['email' => $user->email, 'password' => 'password']));
        }
        $this->assertSame(200, $browser->get('/api/v1/me')->getStatusCode());
    }

    public static function revocationCases(): array
    {
        return [['logout-all'], ['change-password'], ['reset-password'], ['ban'], ['setup-password']];
    }

    #[DataProvider('revocationCases')]
    public function test_two_real_cookie_jars_and_two_tokens_are_revoked(string $operation): void
    {
        $user = User::factory()->create($operation === 'setup-password' ? ['password' => null] : []);
        $first = $this->browser();
        $second = $this->browser();
        $this->login($first, $user);
        $this->login($second, $user);
        $tokenA = $user->createToken('one')->plainTextToken;
        $tokenB = $user->createToken('two', ['admin'])->plainTextToken;
        if ($operation === 'logout-all') {
            $this->assertSame(200, $this->sendPost($first, '/api/v1/auth/account/logout-all'));
        } elseif ($operation === 'change-password') {
            $this->assertSame(200, $this->sendPost($first, '/api/v1/auth/web/change-password', [
                'current_password' => 'password', 'password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123',
            ]));
        } elseif ($operation === 'reset-password') {
            $this->assertSame(200, $this->sendPost($first, '/api/v1/auth/web/reset-password', [
                'email' => $user->email, 'token' => Password::createToken($user),
                'password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123',
            ]));
        } elseif ($operation === 'ban') {
            Role::create(['name' => 'admin']);
            $admin = User::factory()->create();
            $admin->addRole('admin');
            $adminClient = new Client(['base_uri' => $this->origin, 'http_errors' => false, 'headers' => [
                'Authorization' => 'Bearer '.$admin->createToken('internal', ['admin'])->plainTextToken, 'Accept' => 'application/json',
            ]]);
            $this->assertSame(200, $adminClient->patch('/internal/admin/v1/users/'.$user->id.'/ban')->getStatusCode());
            $this->assertSame(403, $second->get('/api/v1/me')->getStatusCode());
            $this->assertSame(200, $adminClient->patch('/internal/admin/v1/users/'.$user->id.'/unban')->getStatusCode());
            $this->assertTrue($user->fresh()->is_active);
        } else {
            // Each jar has a distinct context: select the first jar's encrypted session cookie through the app encrypter.
            $cookie = $first->getConfig('cookies')->getCookieByName(config('session.cookie'))->getValue();
            $decrypted = app('encrypter')->decrypt(rawurldecode($cookie), false);
            $sessionId = substr($decrypted, strpos($decrypted, '|') + 1);
            $row = DB::table('sessions')->where('id', $sessionId)->first();
            $data = config('session.serialization', 'php') === 'json' ? json_decode(base64_decode($row->payload), true) : unserialize(base64_decode($row->payload), ['allowed_classes' => false]);
            Mail::fake();
            $challenge = app(SecurityChallengeService::class)->issue($user, hash('sha256', 'web:'.$data['auth_context']['web']), SecurityPurpose::PasswordSetup, null);
            $code = Mail::sent(SecurityCode::class)->last()->code;
            $this->assertSame(200, $this->sendPost($first, '/api/v1/auth/account/password', [
                'challenge_id' => $challenge['challenge_id'], 'challenge_code' => $code,
                'password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123',
            ]));
        }
        $this->assertContains($first->get('/api/v1/me')->getStatusCode(), [401, 403]);
        $this->assertContains($second->get('/api/v1/me')->getStatusCode(), [401, 403]);
        foreach ([$tokenA, $tokenB] as $token) {
            $client = new Client(['base_uri' => $this->origin, 'http_errors' => false,
                'headers' => ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']]);
            $this->assertSame(401, $client->get('/api/v1/me')->getStatusCode());
        }
        $this->assertNull($user->fresh()->remember_token);
    }

    public function test_real_csrf_and_admin_bearer_boundary(): void
    {
        Role::create(['name' => 'admin']);
        $admin = User::factory()->create();
        $admin->addRole('admin');
        $browser = $this->browser();
        $this->assertSame(419, $browser->post('/api/v1/auth/web/login', ['json' => ['email' => $admin->email, 'password' => 'password']])->getStatusCode());
        $this->login($browser, $admin);
        $this->assertSame(403, $browser->get('/internal/admin/v1/auth/me')->getStatusCode());
        $wildcard = new Client(['base_uri' => $this->origin, 'http_errors' => false, 'headers' => [
            'Authorization' => 'Bearer '.$admin->createToken('public')->plainTextToken, 'Accept' => 'application/json',
        ]]);
        $this->assertSame(403, $wildcard->get('/internal/admin/v1/auth/me')->getStatusCode());
    }
}
