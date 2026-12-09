<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\SanctumServiceProvider;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthChain;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthToken;
use Quansitech\Cmf\Agent\OAuth\AuthorizationRevoker;
use Quansitech\Cmf\Agent\OAuth\OAuthIssuer;
use Quansitech\Cmf\Agent\OAuth\Support\Pkce;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\RegisteredTestTool;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * Opt-in real MySQL: two physical connections, lock probes then sequential recovery.
 * Expected 1205 probe timeouts prove blocking only, NOT a complete concurrent race.
 * The runner gives each case its own newly created, disposable schema and process.
 */
final class OAuthMysqlConcurrencyTest extends TestCase
{
    private string $previousDefault = 'testing';

    private bool $mysqlConfigured = false;

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), SanctumServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cmf-agent.enable_packstub_mcp', true);
        $app['config']->set('cmf-agent.agent_access', true);
        $app['config']->set('packstub-agents.mcp.enabled', true);
        $app['config']->set('cmf-agent.tools', [RegisteredTestTool::class]);
        $app['config']->set('cmf-agent.oauth.enabled', true);
        $app['config']->set('cmf-agent.oauth.dynamic_client_registration', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $user): bool => in_array('manage_agent_tokens', $user->abilities, true));
    }

    protected function tearDown(): void
    {
        try {
            if ($this->mysqlConfigured) {
                foreach (['w34_oauth_del', 'w34_oauth_ref'] as $name) {
                    $connection = DB::connection($name);
                    while ($connection->transactionLevel() > 0) {
                        $connection->rollBack();
                    }
                    DB::purge($name);
                }
            }
        } finally {
            DB::setDefaultConnection($this->previousDefault);
            parent::tearDown();
        }
    }

    private function configureMysql(): void
    {
        if (! getenv('AGENT_RR_DATABASE')) {
            $this->markTestSkipped('Opt-in real MySQL test: run tests/mysql-oauth-runner.php.');
        }

        $database = (string) getenv('AGENT_RR_DATABASE');
        $this->assertMatchesRegularExpression('/^agent_rr_test_[a-f0-9]{16}$/', $database);
        $this->assertSame($this->name(), getenv('AGENT_RR_CASE'), 'Use the runner: one case per fresh disposable schema/process.');

        $mysql = [
            'driver' => 'mysql', 'host' => getenv('AGENT_RR_HOST'), 'port' => 3306,
            'database' => $database, 'username' => getenv('AGENT_RR_USER'),
            'password' => getenv('AGENT_RR_PASSWORD'), 'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
        ];
        config(['database.connections.w34_oauth_del' => $mysql, 'database.connections.w34_oauth_ref' => $mysql]);
        $this->previousDefault = DB::getDefaultConnection();
        $this->mysqlConfigured = true;
        DB::setDefaultConnection('w34_oauth_del');

        $this->assertSame($database, DB::connection('w34_oauth_del')->selectOne('SELECT DATABASE() AS name')->name);
        $existingTables = array_map(
            static fn ($row) => (string) current((array) $row),
            DB::connection('w34_oauth_del')->select('SHOW TABLES'),
        );
        $this->assertSame([], $existingTables, 'The runner must supply a newly created empty schema.');
        (require __DIR__.'/../Fixtures/migrations/2025_01_01_000000_create_users_table.php')->up();
        (require dirname((new \ReflectionClass(SanctumServiceProvider::class))->getFileName(), 2).'/database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php')->up();
        (require __DIR__.'/../../database/migrations/2026_12_10_000001_create_cmf_agent_oauth_tables.php')->up();

        $ids = [];
        foreach (['w34_oauth_del', 'w34_oauth_ref'] as $name) {
            DB::connection($name)->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::connection($name)->statement('SET SESSION innodb_lock_wait_timeout = 2');
            $info = DB::connection($name)->selectOne('SELECT VERSION() AS version, @@session.transaction_isolation AS isolation_level, CONNECTION_ID() AS connection_id');
            $this->trace('connection', ['connection' => $name] + (array) $info);
            $this->assertSame('REPEATABLE-READ', $info->isolation_level);
            $ids[] = $info->connection_id;
        }
        $this->assertNotSame($ids[0], $ids[1], '两个连接必须是不同的物理 MySQL 连接');
    }

    public function test_mysql_oauth_delete_lock_first_serialises_refresh(): void
    {
        $this->configureMysql();
        $issued = $this->issueToken();
        $chainId = (string) OAuthToken::query()->where('access_token_id', $issued['id'])->value('chain_id');
        $pat = PersonalAccessToken::query()->findOrFail($issued['id']);
        $del = DB::connection('w34_oauth_del');
        $ref = DB::connection('w34_oauth_ref');

        $del->beginTransaction();
        $this->deleteThroughModel($pat);
        $this->assertGrantEnded($chainId);
        $this->trace('delete_holds_uncommitted_chain_lock', ['path' => 'PersonalAccessToken::delete -> deleting/prelock -> DELETE -> deleted/revokeChainForDeletedPat']);
        $ref->beginTransaction();
        $blocked = false;

        try {
            DB::setDefaultConnection('w34_oauth_ref');
            OAuthChain::query()->where('chain_id', $chainId)->lockForUpdate()->first();
        } catch (QueryException $exception) {
            $blocked = true;
            $this->assertStringContainsString('Lock wait timeout', $exception->getMessage());
            $this->assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));
            $this->trace('refresh_chain_lock_probe_blocked', ['mysql_error' => 1205, 'expected_probe_timeout' => true]);
        } finally {
            $ref->rollBack();
        }

        $this->assertTrue($blocked, '删除侧先持 chain 行锁时，刷新侧必须串行等待而不是并发推进');
        DB::setDefaultConnection('w34_oauth_del');
        $del->commit();
        $this->trace('delete_committed_probe_rolled_back');

        DB::setDefaultConnection('w34_oauth_ref');
        $this->assertRefreshCannotResurrect($issued['client'], $issued['refresh'], $chainId);
    }

    public function test_mysql_oauth_refresh_lock_first_serialises_delete(): void
    {
        $this->configureMysql();
        $issued = $this->issueToken();
        $chainId = (string) OAuthToken::query()->where('access_token_id', $issued['id'])->value('chain_id');
        $pat = PersonalAccessToken::query()->findOrFail($issued['id']);
        $del = DB::connection('w34_oauth_del');
        $ref = DB::connection('w34_oauth_ref');

        $ref->beginTransaction();
        DB::setDefaultConnection('w34_oauth_ref');
        OAuthChain::query()->where('chain_id', $chainId)->lockForUpdate()->first();
        $this->trace('refresh_side_holds_chain_lock', ['path' => 'OAuthChain::lockForUpdate (probe setup, not yet OAuthIssuer::refresh)']);
        $del->beginTransaction();
        $blocked = false;

        try {
            DB::setDefaultConnection('w34_oauth_del');
            $this->deleteThroughModel($pat);
        } catch (QueryException $exception) {
            $blocked = true;
            $this->assertStringContainsString('Lock wait timeout', $exception->getMessage());
            $this->assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));
            $this->trace('real_delete_prelock_blocked', ['mysql_error' => 1205, 'expected_probe_timeout' => true]);
        } finally {
            $del->rollBack();
        }

        $this->assertTrue($blocked, '刷新侧先持 chain 行锁时，删除侧必须串行等待而不是并发撤销');
        $this->assertNotNull(PersonalAccessToken::query()->find($issued['id']));
        $this->assertNull(OAuthChain::query()->where('chain_id', $chainId)->value('revoked_at'));

        DB::setDefaultConnection('w34_oauth_ref');
        $rotated = app(OAuthIssuer::class)->refresh($issued['client']['client_id'], 'Test Client', $issued['refresh']);
        $this->assertIsString($rotated['refresh_token']);
        $this->assertNotSame('', $rotated['refresh_token']);
        $this->assertNotSame($issued['id'], (int) $rotated['token']->access_token_id);
        $this->assertNull(PersonalAccessToken::query()->find($issued['id']));
        $this->assertNotNull(PersonalAccessToken::query()->find($rotated['token']->access_token_id));
        $this->assertSame(1, PersonalAccessToken::query()->count());
        $ref->commit();
        $this->trace('real_refresh_rotated_and_committed', ['path' => 'OAuthIssuer::refresh -> revokeAccessTokenId -> issue', 'live_pats' => 1]);

        DB::setDefaultConnection('w34_oauth_del');
        $newPat = PersonalAccessToken::query()->findOrFail($rotated['token']->access_token_id);
        $del->beginTransaction();
        $this->deleteThroughModel($newPat);
        $del->commit();
        $this->assertGrantEnded($chainId);
        $this->trace('successor_pat_deleted_and_chain_revoked', ['path' => 'PersonalAccessToken::delete -> deleting/prelock -> DELETE -> deleted/revokeChainForDeletedPat']);

        DB::setDefaultConnection('w34_oauth_ref');
        $this->assertRefreshCannotResurrect($issued['client'], $rotated['refresh_token'], $chainId);
    }

    /** Use the actual Eloquent delete; the hook proves the package's deleting listener was entered. */
    private function deleteThroughModel(PersonalAccessToken $pat): void
    {
        $enteredPrelock = false;
        $previousHook = AuthorizationRevoker::$prelockTestHook;
        AuthorizationRevoker::$prelockTestHook = function (PersonalAccessToken $deleting) use ($pat, &$enteredPrelock): void {
            $this->assertSame($pat->getKey(), $deleting->getKey());
            $this->assertSame($pat->getConnection(), $deleting->getConnection());
            $enteredPrelock = true;
            $this->trace('package_deleting_prelock_entered', ['connection' => $deleting->getConnection()->getName()]);
        };

        try {
            $this->assertTrue($pat->delete());
        } finally {
            AuthorizationRevoker::$prelockTestHook = $previousHook;
            $this->assertTrue($enteredPrelock, 'Actual model deletion must enter the package prelock listener.');
        }
    }

    private function assertGrantEnded(string $chainId): void
    {
        $this->assertNotNull(OAuthChain::query()->where('chain_id', $chainId)->value('revoked_at'));
        $this->assertSame(0, OAuthToken::query()->where('chain_id', $chainId)->whereNull('revoked_at')->count());
        $this->assertSame(0, PersonalAccessToken::query()->count(), 'No PAT may survive in this isolated case schema.');
    }

    /** @param array<string, mixed> $client */
    private function assertRefreshCannotResurrect(array $client, string $refreshToken, string $chainId): void
    {
        $this->assertNotSame('', $refreshToken);
        $this->assertGrantEnded($chainId);
        $rowsBefore = OAuthToken::query()->count();
        $response = $this->refresh($client, $refreshToken)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertGrantEnded($chainId);
        $this->assertSame($rowsBefore, OAuthToken::query()->count(), 'Rejected refresh must not mint a successor OAuth token.');
        $this->trace('nonempty_refresh_rejected_no_resurrection', [
            'path' => 'POST /oauth/token -> TokenController::refreshToken -> OAuthIssuer::refresh',
            'http_status' => $response->getStatusCode(), 'error' => $response->json('error'),
            'chain_revoked' => true, 'live_pats' => 0, 'new_oauth_rows' => 0,
        ]);
    }

    /** @return array{client: array, id: int, refresh: string} */
    private function issueToken(): array
    {
        $client = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['https://client.test/callback'],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201)->json();

        $actor = TestUser::query()->create([
            'name' => 'Test actor', 'email' => 'actor@example.test',
            'password' => 'test-only', 'abilities' => ['manage_agent_tokens'],
        ]);
        $verifier = Pkce::random(50);
        $challenge = Pkce::challenge($verifier);
        $this->actingAs($actor, 'web');
        $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
            'scope' => 'read offline_access', 'state' => 'st',
        ]))->assertOk();
        $code = $this->post('/oauth/authorize', [
            'decision' => 'approve', 'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0], 'response_type' => 'code',
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
            'scope' => 'read offline_access', 'state' => 'st',
        ])->assertRedirect();
        parse_str((string) parse_url((string) $code->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query);

        $token = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $client['client_id'],
            'code' => $query['code'], 'redirect_uri' => $client['redirect_uris'][0],
            'code_verifier' => $verifier,
        ])->assertOk();
        $refresh = $token->json('refresh_token');
        $this->assertIsString($refresh, 'offline_access must issue a real refresh token.');
        $this->assertNotSame('', $refresh);
        [$id] = explode('|', (string) $token->json('access_token'), 2);
        $this->assertSame(1, PersonalAccessToken::query()->count());
        $this->trace('issued_real_refresh_token', ['nonempty_refresh' => true]);

        return ['client' => $client, 'id' => (int) $id, 'refresh' => $refresh];
    }

    /** @param array<string, mixed> $client */
    private function refresh(array $client, string $refreshToken): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token', 'client_id' => $client['client_id'],
            'refresh_token' => $refreshToken,
        ], ['Accept' => 'application/json']);
    }

    /** @param array<string, mixed> $details */
    private function trace(string $point, array $details = []): void
    {
        fwrite(STDOUT, json_encode([
            'case' => $this->name(), 'schema' => getenv('AGENT_RR_DATABASE'),
            'mode' => 'lock_probe_then_sequential_recovery', 'point' => $point,
        ] + $details, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
    }
}
