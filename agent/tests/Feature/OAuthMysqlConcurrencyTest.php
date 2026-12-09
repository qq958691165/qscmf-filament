<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\SanctumServiceProvider;
use Livewire\Livewire;
use Packstub\Agents\Facades\Agents;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthAuthCode;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthChain;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthClient;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthToken;
use Quansitech\Cmf\Agent\OAuth\AuthorizationRevoker;
use Quansitech\Cmf\Agent\OAuth\OAuthIssuer;
use Quansitech\Cmf\Agent\OAuth\Support\Pkce;
use Quansitech\Cmf\Agent\Pages\AgentGuide;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\RegisteredTestTool;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * Opt-in real MySQL: two physical connections for lock probes plus a forked
 * two-worker revoke race. Expected 1205 probe timeouts prove blocking; the
 * revoke case proves both workers complete and produce one audit event.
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

    private function configureMysql(bool $runLatestMigrations = true): void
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

        if ($runLatestMigrations) {
            $this->runLatestMigrations();
        }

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

    private function runLatestMigrations(): void
    {
        (require __DIR__.'/../../database/migrations/2026_12_14_000001_enforce_binary_user_type_collation.php')->up();
        (require __DIR__.'/../../database/migrations/2026_12_14_000002_backfill_legacy_oauth_refresh_expiry.php')->up();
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

    public function test_mysql_oauth_losing_refresh_grant_permanently_revokes_existing_chain(): void
    {
        $this->configureMysql();
        $issued = $this->issueToken();
        $chainId = (string) $issued['chain']->chain_id;
        $client = OAuthClient::query()->where('client_id', $issued['client']['client_id'])->firstOrFail();
        $client->forceFill(['grant_types' => ['authorization_code']])->save();

        $this->refresh($issued['client'], $issued['refresh'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'unauthorized_client');

        $this->assertGrantEnded($chainId);
        $client->forceFill(['grant_types' => ['authorization_code', 'refresh_token']])->save();

        $this->refresh($issued['client'], $issued['refresh'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        $this->assertGrantEnded($chainId);
        $this->assertSame(1, OAuthToken::query()->where('chain_id', $chainId)->count());
        $this->trace('refresh_grant_removal_revoked_existing_chain', [
            'first_error' => 'unauthorized_client',
            'after_restore' => 'invalid_grant',
            'oauth_rows' => 1,
            'live_pats' => 0,
        ]);
    }

    public function test_mysql_oauth_migrations_backfill_null_refresh_and_enforce_binary_user_type(): void
    {
        $this->configureMysql(runLatestMigrations: false);
        $createdAt = now()->subDays(40)->startOfSecond();

        $this->assertNotSame('utf8mb4_bin', $this->userTypeCollation('cmf_agent_oauth_tokens'));

        DB::table('cmf_agent_oauth_tokens')->insert([
            [
                'client_id' => 'legacy-with-refresh',
                'user_id' => 1,
                'user_type' => 'LegacyUser',
                'access_token_id' => null,
                'refresh_token_hash' => hash('sha256', 'legacy-refresh'),
                'scopes' => json_encode(['read', 'offline_access']),
                'tools' => json_encode([]),
                'abilities' => json_encode(['read']),
                'chain_id' => null,
                'expires_at' => null,
                'refresh_expires_at' => null,
                'revoked_at' => null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ],
            [
                'client_id' => 'legacy-without-refresh',
                'user_id' => 1,
                'user_type' => 'LegacyUser',
                'access_token_id' => null,
                'refresh_token_hash' => null,
                'scopes' => json_encode(['read']),
                'tools' => json_encode([]),
                'abilities' => json_encode(['read']),
                'chain_id' => null,
                'expires_at' => null,
                'refresh_expires_at' => null,
                'revoked_at' => null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ],
        ]);

        $this->runLatestMigrations();
        $this->runLatestMigrations();

        foreach (['cmf_agent_oauth_chains', 'cmf_agent_oauth_tokens', 'cmf_agent_oauth_codes'] as $table) {
            $this->assertSame('utf8mb4_bin', $this->userTypeCollation($table), $table.' user_type must be binary-collated');
        }

        $backfilled = DB::table('cmf_agent_oauth_tokens')
            ->where('client_id', 'legacy-with-refresh')
            ->value('refresh_expires_at');
        $this->assertNotNull($backfilled);
        $this->assertTrue(Carbon::parse($backfilled)->equalTo($createdAt->copy()->addDays(OAuthToken::LEGACY_REFRESH_TTL_DAYS)));
        $this->assertNull(
            DB::table('cmf_agent_oauth_tokens')->where('client_id', 'legacy-without-refresh')->value('refresh_expires_at'),
        );
    }

    public function test_mysql_oauth_binary_user_type_isolates_lists_and_revokes(): void
    {
        $this->configureMysql();
        $actor = $this->createActor('binary');
        $upperClient = $this->registerClient('Binary Upper Client', 'https://upper.example.test/callback');
        $lowerClient = $this->registerClient('Binary Lower Client', 'https://lower.example.test/callback');
        $issued = $this->authorizeGrant($actor, $upperClient, 'read offline_access');
        $lowerType = strtolower($actor->getMorphClass());
        $this->assertNotSame($actor->getMorphClass(), $lowerType);

        $lowerChain = OAuthChain::query()->create([
            'chain_id' => 'lower-type-chain',
            'client_id' => $lowerClient['client_id'],
            'user_id' => $actor->getKey(),
            'user_type' => $lowerType,
        ]);
        OAuthToken::query()->create([
            'client_id' => $lowerClient['client_id'],
            'user_id' => $actor->getKey(),
            'user_type' => $lowerType,
            'access_token_id' => $issued['row']->access_token_id,
            'refresh_token_hash' => null,
            'scopes' => ['read'],
            'tools' => ['registered_test_tool'],
            'abilities' => ['read', 'tool:registered_test_tool'],
            'chain_id' => $lowerChain->chain_id,
            'expires_at' => now()->addHour(),
            'refresh_expires_at' => null,
            'revoked_at' => null,
        ]);

        $this->actingAs($actor, 'web');
        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertSee('Binary Upper Client')
            ->assertSee('upper.example.test')
            ->assertDontSee('Binary Lower Client')
            ->assertDontSee('lower.example.test');

        $this->get('/agent-connect')
            ->assertOk()
            ->assertDontSee('Binary Upper Client')
            ->assertDontSee('upper.example.test')
            ->assertDontSee($actor->email)
            ->assertDontSee($issued['chain']->chain_id);

        $this->assertFalse(
            Livewire::test(AgentGuide::class)->instance()->revokeAuthorization((int) $lowerChain->getKey()),
        );
        $this->assertNull($lowerChain->fresh()->revoked_at);
        $this->assertNull($issued['chain']->fresh()->revoked_at);
        $this->assertSame(0, DB::table('cmf_agent_oauth_events')->where('type', 'revoke_ui')->count());

        $this->assertTrue(
            Livewire::test(AgentGuide::class)->instance()->revokeAuthorization((int) $issued['chain']->getKey()),
        );
        $this->assertNotNull($issued['chain']->fresh()->revoked_at);
        $this->assertNull($lowerChain->fresh()->revoked_at);

        $event = DB::table('cmf_agent_oauth_events')->where('type', 'revoke_ui')->sole();
        $meta = json_decode((string) $event->meta, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame((int) $issued['chain']->getKey(), $meta['chain_row_id'] ?? null);
        $this->assertSame($issued['chain']->chain_id, $meta['chain_id'] ?? null);
    }

    public function test_mysql_oauth_null_refresh_history_lists_rotates_and_revokes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 10:00:00 UTC'));
        $this->configureMysql();
        $actor = $this->createActor('null-history');
        $client = $this->registerClient('Legacy Null Client', 'https://legacy-null.example.test/callback');
        $issued = $this->authorizeGrant($actor, $client, 'read offline_access');

        $this->expireOnlyAccess($issued['row']);
        OAuthToken::query()->whereKey($issued['row']->getKey())->update([
            'refresh_expires_at' => null,
            'created_at' => now()->subDays(2),
        ]);

        $this->actingAs($actor, 'web');
        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertSee('Legacy Null Client')
            ->assertSee('legacy-null.example.test');

        $rotated = $this->refresh($client, (string) $issued['refresh'])->assertOk();
        $rows = OAuthToken::query()->where('chain_id', $issued['chain']->chain_id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertNull($rows[0]->refresh_expires_at);
        $this->assertTrue($rows[1]->refresh_expires_at?->equalTo(now()->addDay()));

        $this->actingAs($actor, 'web');
        $this->assertTrue(
            Livewire::test(AgentGuide::class)->instance()->revokeAuthorization((int) $issued['chain']->getKey()),
        );
        $this->assertNotNull($issued['chain']->fresh()->revoked_at);
        $this->assertSame(0, PersonalAccessToken::query()->count());
        $this->assertSame(1, DB::table('cmf_agent_oauth_events')->where('type', 'revoke_ui')->count());

        $expired = $this->authorizeGrant($actor, $client, 'read offline_access');
        $this->expireOnlyAccess($expired['row']);
        OAuthToken::query()->whereKey($expired['row']->getKey())->update([
            'refresh_expires_at' => null,
            'created_at' => now()->subDays(OAuthToken::LEGACY_REFRESH_TTL_DAYS + 1),
        ]);
        $this->refresh($client, (string) $expired['refresh'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');
        $this->assertNotNull($rotated->json('access_token'));
    }

    public function test_mysql_oauth_refresh_ttl_lifecycle_preserves_old_expiry_until_rotation(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 10:00:00 UTC'));
        $this->configureMysql();
        config(['cmf-agent.oauth.refresh_token_ttl_days' => 2]);
        $actor = $this->createActor('ttl');
        $client = $this->registerClient('TTL Client', 'https://ttl.example.test/callback');
        $issued = $this->authorizeGrant($actor, $client, 'read offline_access');
        $originalExpiry = $issued['row']->refresh_expires_at?->copy();
        $this->assertNotNull($originalExpiry);
        $this->assertTrue($originalExpiry->equalTo(now()->addDays(2)));

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00 UTC'));
        config(['cmf-agent.oauth.refresh_token_ttl_days' => 5]);
        $this->assertTrue($issued['row']->fresh()->refresh_expires_at?->equalTo($originalExpiry));

        $this->refresh($client, (string) $issued['refresh'])->assertOk();
        $rows = OAuthToken::query()->where('chain_id', $issued['chain']->chain_id)->orderBy('id')->get();
        $this->assertTrue($rows[0]->refresh_expires_at?->equalTo($originalExpiry));
        $this->assertTrue($rows[1]->refresh_expires_at?->equalTo(now()->addDays(5)));
    }

    public function test_mysql_oauth_real_http_livewire_consent_scope_list_and_revoke(): void
    {
        $this->configureMysql();
        $actor = $this->createActor('http-livewire');
        $client = $this->registerClient('HTTP Flow Client', 'https://http-flow.example.test/callback');
        $verifier = Pkce::random(50);
        $challenge = Pkce::challenge($verifier);
        $this->actingAs($actor, 'web');

        $consent = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'mysql-http',
        ]))->assertOk()
            ->assertSee(__('Authorize :client', ['client' => 'HTTP Flow Client']))
            ->assertSee(__('Read access'))
            ->assertSee('name="decision" value="approve"', false)
            ->assertDontSee('name="tools[]"', false);

        $expanded = $this->post('/oauth/authorize', [
            'decision' => 'approve',
            ...$this->consentNonceField($consent),
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read write',
            'state' => 'mysql-http',
        ])->assertRedirect();
        parse_str((string) parse_url((string) $expanded->headers->get('Location'), PHP_URL_QUERY), $error);
        $this->assertSame('invalid_scope', $error['error'] ?? null);
        $this->assertSame(0, OAuthChain::query()->count());

        $issued = $this->authorizeGrant($actor, $client, 'read offline_access');
        $this->assertSame(['registered_test_tool'], $issued['row']->tools);
        $this->actingAs($actor, 'web');
        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertSee('HTTP Flow Client')
            ->assertSee('http-flow.example.test');
        $this->get('/agent-connect')
            ->assertOk()
            ->assertDontSee('HTTP Flow Client')
            ->assertDontSee('http-flow.example.test')
            ->assertDontSee($actor->email);

        $this->assertTrue(
            Livewire::test(AgentGuide::class)->instance()->revokeAuthorization((int) $issued['chain']->getKey()),
        );
        $this->assertNotNull($issued['chain']->fresh()->revoked_at);
    }

    public function test_mysql_oauth_concurrent_revoke_ui_transitions_and_audits_once(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required for the concurrent revoke process test.');
        }

        $this->configureMysql();
        $actor = $this->createActor('concurrent-revoke');
        $client = $this->registerClient('Concurrent Revoke Client', 'https://concurrent-revoke.example.test/callback');
        $issued = $this->authorizeGrant($actor, $client, 'read offline_access');
        $chainRowId = (int) $issued['chain']->getKey();
        $actorId = (int) $actor->getKey();

        DB::purge('w34_oauth_del');
        DB::purge('w34_oauth_ref');
        DB::setDefaultConnection('w34_oauth_del');

        $prefix = sys_get_temp_dir().'/agent-oauth-revoke-'.bin2hex(random_bytes(8));
        $readyFiles = [$prefix.'-ready-0', $prefix.'-ready-1'];
        $startFiles = [$prefix.'-start-0', $prefix.'-start-1'];
        $attemptFiles = [$prefix.'-attempt-0', $prefix.'-attempt-1'];
        $resultFiles = [$prefix.'-result-0', $prefix.'-result-1'];
        $pids = [];
        $children = [];
        $lockConnection = null;

        try {
            foreach ([0, 1] as $index) {
                $pid = pcntl_fork();
                $this->assertNotSame(-1, $pid, 'Could not fork concurrent revoke worker.');

                if ($pid === 0) {
                    try {
                        DB::purge('w34_oauth_del');
                        DB::purge('w34_oauth_ref');
                        DB::setDefaultConnection('w34_oauth_del');
                        $owner = (new TestUser)->forceFill(['id' => $actorId]);
                        file_put_contents($readyFiles[$index], 'ready');

                        $deadline = microtime(true) + 10;
                        while (! is_file($startFiles[$index]) && microtime(true) < $deadline) {
                            usleep(25_000);
                        }

                        if (! is_file($startFiles[$index])) {
                            throw new \RuntimeException('Parent did not release the revoke start barrier.');
                        }

                        file_put_contents($attemptFiles[$index], 'attempting');
                        $result = app(OAuthIssuer::class)->revokeAuthorizationForOwner($chainRowId, $owner);
                        $outcome = $result === null
                            ? 'not_found'
                            : ($result['transitioned'] ? 'transitioned' : 'duplicate');
                        file_put_contents($resultFiles[$index], $outcome);
                        exit(0);
                    } catch (\Throwable $exception) {
                        file_put_contents($resultFiles[$index], 'error:'.$exception::class);
                        exit(1);
                    }
                }

                $pids[$index] = $pid;
                $children[] = $pid;
            }

            $this->waitForFiles($readyFiles, 10);
            $lockConnection = DB::connection('w34_oauth_del');
            $lockConnection->beginTransaction();
            OAuthChain::query()->whereKey($chainRowId)->lockForUpdate()->firstOrFail();

            foreach ($startFiles as $file) {
                file_put_contents($file, 'start');
            }

            $this->waitForFiles($attemptFiles, 10);
            usleep(250_000);
            $lockConnection->commit();

            foreach ($pids as $index => $pid) {
                $status = 0;
                pcntl_waitpid($pid, $status);
                $this->assertTrue(pcntl_wifexited($status), 'Concurrent revoke worker '.$index.' must exit normally.');
                $this->assertSame(0, pcntl_wexitstatus($status), 'Concurrent revoke worker '.$index.' failed.');
                $children = array_values(array_diff($children, [$pid]));
            }

            $outcomes = array_map(static fn (string $file): string => (string) file_get_contents($file), $resultFiles);
            sort($outcomes);
            $this->assertSame(['duplicate', 'transitioned'], $outcomes);

            DB::purge('w34_oauth_del');
            DB::reconnect('w34_oauth_del');
            DB::setDefaultConnection('w34_oauth_del');
            $this->assertNotNull(OAuthChain::query()->whereKey($chainRowId)->value('revoked_at'));
            $this->assertSame(0, PersonalAccessToken::query()->count());
            $this->assertSame(1, DB::table('cmf_agent_oauth_events')->where('type', 'revoke_ui')->count());
            $this->trace('concurrent_revoke_serialised_and_audited_once', [
                'workers' => 2,
                'outcomes' => $outcomes,
                'revoke_ui_events' => 1,
            ]);
        } finally {
            if ($lockConnection?->transactionLevel() > 0) {
                $lockConnection->rollBack();
            }

            foreach ($children as $pid) {
                if (function_exists('posix_kill')) {
                    @posix_kill($pid, SIGKILL);
                }
                pcntl_waitpid($pid, $status);
            }

            foreach ([...$readyFiles, ...$startFiles, ...$attemptFiles, ...$resultFiles] as $file) {
                @unlink($file);
            }
        }
    }

    public function test_mysql_oauth_concurrent_pending_submit_consumes_exactly_once(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required for the concurrent consent process test.');
        }

        $this->configureMysql();

        $prefix = sys_get_temp_dir().'/agent-oauth-consent-'.bin2hex(random_bytes(8));
        $sessionPath = $prefix.'-sessions';
        $cachePath = $prefix.'-cache';
        mkdir($sessionPath, 0777, true);
        mkdir($cachePath, 0777, true);

        config([
            'app.debug' => true,
            'session.driver' => 'file',
            'session.files' => $sessionPath,
            'session.block' => false,
            'cache.default' => 'file',
            'cache.stores.file.path' => $cachePath,
            'cache.stores.file.lock_path' => $cachePath,
        ]);
        $this->app['session']->forgetDrivers();
        $this->app['cache']->forgetDriver('file');

        $actor = $this->createActor('concurrent-consent');
        $client = $this->registerClient('Concurrent Consent Client', 'https://concurrent-consent.example.test/callback');
        $verifier = Pkce::random(50);
        $challenge = Pkce::challenge($verifier);
        $this->app['auth']->guard('web')->login($actor);
        $this->app['auth']->shouldUse('web');

        $consent = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'concurrent-state',
        ]))->assertOk();

        $cookieName = (string) config('session.cookie');
        $rawCookie = $consent->getCookie($cookieName, false);
        $decryptedCookie = $consent->getCookie($cookieName);
        $this->assertNotNull($rawCookie, 'The consent GET must establish a session cookie.');
        $this->assertNotNull($decryptedCookie, 'The session cookie must be decryptable.');
        $sessionId = (string) $decryptedCookie->getValue();
        $csrf = (string) $this->app['session']->token();
        $this->assertNotSame('', $csrf);

        $payload = [
            '_token' => $csrf,
            'decision' => 'approve',
            ...$this->consentNonceField($consent),
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'concurrent-state',
        ];

        DB::purge('w34_oauth_del');
        DB::purge('w34_oauth_ref');
        DB::setDefaultConnection('w34_oauth_del');

        $readyFiles = [$prefix.'-ready-0', $prefix.'-ready-1'];
        $startFiles = [$prefix.'-start-0', $prefix.'-start-1'];
        $resultFiles = [$prefix.'-result-0', $prefix.'-result-1'];
        $pids = [];
        $children = [];

        try {
            foreach ([0, 1] as $index) {
                $pid = pcntl_fork();
                $this->assertNotSame(-1, $pid, 'Could not fork concurrent consent worker.');

                if ($pid === 0) {
                    try {
                        DB::purge('w34_oauth_del');
                        DB::purge('w34_oauth_ref');
                        DB::setDefaultConnection('w34_oauth_del');
                        $this->app['auth']->forgetGuards();
                        $this->app['session']->forgetDrivers();
                        file_put_contents($readyFiles[$index], 'ready');

                        $deadline = microtime(true) + 10;
                        while (! is_file($startFiles[$index]) && microtime(true) < $deadline) {
                            usleep(5_000);
                        }

                        if (! is_file($startFiles[$index])) {
                            throw new \RuntimeException('Parent did not release the consent start barrier.');
                        }

                        $request = HttpRequest::create(
                            'http://localhost/oauth/authorize',
                            'POST',
                            $payload,
                            [$cookieName => $rawCookie->getValue()],
                            [],
                            ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml', 'REMOTE_ADDR' => '127.0.0.1'],
                        );
                        $kernel = $this->app->make(HttpKernel::class);
                        $response = $kernel->handle($request);
                        $kernel->terminate($request, $response);
                        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
                        file_put_contents($resultFiles[$index], json_encode([
                            'status' => $response->getStatusCode(),
                            'error' => $query['error'] ?? null,
                            'has_code' => isset($query['code']),
                        ], JSON_THROW_ON_ERROR));
                        exit(0);
                    } catch (\Throwable $exception) {
                        file_put_contents($resultFiles[$index], json_encode([
                            'status' => 500,
                            'error' => 'worker_exception',
                            'exception' => $exception::class,
                        ], JSON_THROW_ON_ERROR));
                        exit(1);
                    }
                }

                $pids[$index] = $pid;
                $children[] = $pid;
            }

            $this->waitForFiles($readyFiles, 10);
            foreach ($startFiles as $file) {
                file_put_contents($file, 'start');
            }

            foreach ($pids as $index => $pid) {
                $status = 0;
                pcntl_waitpid($pid, $status);
                $this->assertTrue(pcntl_wifexited($status), 'Concurrent consent worker '.$index.' must exit normally.');
                $this->assertSame(0, pcntl_wexitstatus($status), 'Concurrent consent worker '.$index.' failed.');
                $children = array_values(array_diff($children, [$pid]));
            }

            $results = array_map(
                static fn (string $file): array => json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR),
                $resultFiles,
            );
            $successes = array_values(array_filter($results, static fn (array $result): bool => ($result['has_code'] ?? false) === true));
            $rejections = array_values(array_filter($results, static fn (array $result): bool => ($result['error'] ?? null) === 'invalid_request'));

            $detail = json_encode($results, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $this->assertCount(1, $successes, 'Exactly one concurrent request may receive a code: '.$detail);
            $this->assertCount(1, $rejections, 'Exactly one concurrent request must lose the pending-request race: '.$detail);
            $this->assertSame(1, OAuthAuthCode::query()->count());
            $this->assertSame(1, OAuthChain::query()->count());

            DB::purge('w34_oauth_del');
            DB::reconnect('w34_oauth_del');
            $this->app['auth']->forgetGuards();
            $this->app['session']->forgetDrivers();
            $duplicateRequest = HttpRequest::create(
                'http://localhost/oauth/authorize',
                'POST',
                $payload,
                [$cookieName => $rawCookie->getValue()],
                [],
                ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml', 'REMOTE_ADDR' => '127.0.0.1'],
            );
            $kernel = $this->app->make(HttpKernel::class);
            $duplicateResponse = $kernel->handle($duplicateRequest);
            $kernel->terminate($duplicateRequest, $duplicateResponse);
            parse_str((string) parse_url((string) $duplicateResponse->headers->get('Location'), PHP_URL_QUERY), $duplicateQuery);
            $this->assertSame('invalid_request', $duplicateQuery['error'] ?? null);
            $this->assertArrayNotHasKey('code', $duplicateQuery);
            $this->assertSame(1, OAuthAuthCode::query()->count());
            $this->assertSame(1, OAuthChain::query()->count());

            $lock = Cache::store('file')->lock('session:'.$sessionId, 5);
            $this->assertTrue($lock->get(), 'The session lock must be released after both requests settle.');
            $lock->release();

            $this->trace('concurrent_pending_consumed_once', [
                'workers' => 2,
                'successes' => count($successes),
                'rejections' => count($rejections),
                'codes' => OAuthAuthCode::query()->count(),
                'chains' => OAuthChain::query()->count(),
            ]);
        } finally {
            foreach ($children as $pid) {
                if (function_exists('posix_kill')) {
                    @posix_kill($pid, SIGKILL);
                }
                pcntl_waitpid($pid, $status);
            }

            foreach ([...$readyFiles, ...$startFiles, ...$resultFiles] as $file) {
                @unlink($file);
            }
            app('files')->deleteDirectory($sessionPath);
            app('files')->deleteDirectory($cachePath);
        }
    }

    public function test_mysql_oauth_session_lock_releases_and_isolates_sessions(): void
    {
        $this->configureMysql();

        $prefix = sys_get_temp_dir().'/agent-oauth-session-lock-'.bin2hex(random_bytes(8));
        $sessionPath = $prefix.'-sessions';
        $cachePath = $prefix.'-cache';
        mkdir($sessionPath, 0777, true);
        mkdir($cachePath, 0777, true);

        config([
            'app.debug' => true,
            'session.driver' => 'file',
            'session.files' => $sessionPath,
            'session.block' => false,
            'cache.default' => 'file',
            'cache.stores.file.path' => $cachePath,
            'cache.stores.file.lock_path' => $cachePath,
        ]);
        $this->app['session']->forgetDrivers();
        $this->app['cache']->forgetDriver('file');

        $actor = $this->createActor('session-lock');
        $client = $this->registerClient('Session Lock Client', 'https://session-lock.example.test/callback');
        $cookieName = (string) config('session.cookie');
        $route = Route::getRoutes()->getByName('cmf-agent.oauth.authorize.submit');
        $this->assertNotNull($route);
        $defaultLockSeconds = $route->locksFor();
        $defaultWaitSeconds = $route->waitsFor();

        try {
            $exceptionConsent = $this->consentSession($actor, $client, 'exception-state');
            $originalAgents = Agents::getFacadeRoot();
            Agents::swap(new class {
                public function allows(?string $ability): bool
                {
                    throw new \RuntimeException('Intentional consent failure.');
                }
            });

            try {
                $exceptionResponse = $this->submitConsent($exceptionConsent, $cookieName);
            } finally {
                Agents::swap($originalAgents);
            }

            $this->assertSame(500, $exceptionResponse->getStatusCode());
            $this->assertSessionLockIsFree($exceptionConsent['session_id']);

            $retry = $this->submitConsent($exceptionConsent, $cookieName);
            $this->assertConsentSuccess($retry);

            $isolatedConsent = $this->consentSession($actor, $client, 'isolated-state-1');
            $blockedConsent = $this->consentSession($actor, $client, 'isolated-state-2');
            $route->block($defaultLockSeconds, 1);
            $held = $this->holdSessionLock($isolatedConsent['session_id']);

            try {
                $independent = $this->submitConsent($blockedConsent, $cookieName);
            } finally {
                $held->release();
            }

            $this->assertConsentSuccess($independent);

            $timeoutConsent = $this->consentSession($actor, $client, 'timeout-state');
            $held = $this->holdSessionLock($timeoutConsent['session_id']);

            try {
                $timeoutResponse = $this->submitConsent($timeoutConsent, $cookieName);
            } finally {
                $held->release();
            }

            $this->assertSame(500, $timeoutResponse->getStatusCode());
            $this->assertSessionLockIsFree($timeoutConsent['session_id']);

            $timeoutRetry = $this->submitConsent($timeoutConsent, $cookieName);
            $this->assertConsentSuccess($timeoutRetry);
            $this->assertSame(3, OAuthAuthCode::query()->count());
            $this->assertSame(3, OAuthChain::query()->count());

            $this->trace('session_lock_released_and_isolated', [
                'exception_status' => $exceptionResponse->getStatusCode(),
                'timeout_status' => $timeoutResponse->getStatusCode(),
                'codes' => OAuthAuthCode::query()->count(),
                'chains' => OAuthChain::query()->count(),
            ]);
        } finally {
            if ($route !== null) {
                $route->block($defaultLockSeconds, $defaultWaitSeconds);
            }

            app('files')->deleteDirectory($sessionPath);
            app('files')->deleteDirectory($cachePath);
        }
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

    /**
     * @return array{
     *   actor: TestUser,
     *   client: array<string, mixed>,
     *   id: int,
     *   refresh: string,
     *   token: TestResponse,
     *   row: OAuthToken,
     *   chain: OAuthChain
     * }
     */
    private function issueToken(?TestUser $actor = null, ?array $client = null, string $scope = 'read offline_access'): array
    {
        $actor ??= $this->createActor('issue');
        $client ??= $this->registerClient();

        return $this->authorizeGrant($actor, $client, $scope);
    }

    /**
     * @param  array<string, mixed>  $client
     * @return array{
     *   actor: TestUser,
     *   client: array<string, mixed>,
     *   id: int,
     *   refresh: string,
     *   token: TestResponse,
     *   row: OAuthToken,
     *   chain: OAuthChain
     * }
     */
    private function authorizeGrant(TestUser $actor, array $client, string $scope = 'read offline_access'): array
    {
        $verifier = Pkce::random(50);
        $challenge = Pkce::challenge($verifier);
        $this->actingAs($actor, 'web');
        $consent = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
            'scope' => $scope, 'state' => 'st',
        ]))->assertOk();
        $code = $this->post('/oauth/authorize', [
            'decision' => 'approve', ...$this->consentNonceField($consent), 'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0], 'response_type' => 'code',
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
            'scope' => $scope, 'state' => 'st',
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
        $row = OAuthToken::query()->where('access_token_id', (int) $id)->firstOrFail();
        $chain = OAuthChain::query()->where('chain_id', $row->chain_id)->firstOrFail();
        $this->trace('issued_real_refresh_token', ['nonempty_refresh' => true]);

        return [
            'actor' => $actor,
            'client' => $client,
            'id' => (int) $id,
            'refresh' => $refresh,
            'token' => $token,
            'row' => $row,
            'chain' => $chain,
        ];
    }

    private function createActor(string $suffix): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Test actor '.$suffix,
            'email' => $suffix.'@example.test',
            'password' => 'test-only',
            'abilities' => ['manage_agent_tokens'],
        ]);
    }

    /** @return array<string, mixed> */
    private function registerClient(string $name = 'Test Client', string $redirect = 'https://client.test/callback'): array
    {
        return $this->postJson('/oauth/register', [
            'client_name' => $name,
            'redirect_uris' => [$redirect],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201)->json();
    }

    private function expireOnlyAccess(OAuthToken $row): void
    {
        OAuthToken::query()->whereKey($row->getKey())->update(['expires_at' => now()->subMinute()]);
        PersonalAccessToken::query()->whereKey($row->access_token_id)->update(['expires_at' => now()->subMinute()]);
    }

    private function userTypeCollation(string $table): string
    {
        $column = DB::selectOne(
            'SELECT COLLATION_NAME AS collation_name FROM information_schema.COLUMNS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, 'user_type'],
        );

        return (string) ($column->collation_name ?? '');
    }

    /** @param list<string> $files */
    private function waitForFiles(array $files, int $timeoutSeconds): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (microtime(true) < $deadline) {
            if (collect($files)->every(static fn (string $file): bool => is_file($file))) {
                return;
            }

            usleep(25_000);
        }

        $this->fail('Timed out waiting for concurrent revoke workers to reach the lock.');
    }

    /**
     * @param  array<string, mixed>  $client
     * @return array{
     *   payload: array<string, mixed>,
     *   raw_cookie: string,
     *   session_id: string
     * }
     */
    private function consentSession(TestUser $actor, array $client, string $state): array
    {
        $verifier = Pkce::random(50);
        $challenge = Pkce::challenge($verifier);
        $this->app['auth']->forgetGuards();
        $this->app['auth']->guard('web')->login($actor);
        $this->app['auth']->shouldUse('web');
        $this->app['session']->forgetDrivers();

        $response = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => $state,
        ]))->assertOk();

        $cookieName = (string) config('session.cookie');
        $rawCookie = $response->getCookie($cookieName, false);
        $decryptedCookie = $response->getCookie($cookieName);
        $this->assertNotNull($rawCookie);
        $this->assertNotNull($decryptedCookie);

        return [
            'payload' => [
                '_token' => (string) $this->app['session']->token(),
                'decision' => 'approve',
                ...$this->consentNonceField($response),
                'client_id' => $client['client_id'],
                'redirect_uri' => $client['redirect_uris'][0],
                'response_type' => 'code',
                'code_challenge' => $challenge,
                'code_challenge_method' => 'S256',
                'scope' => 'read',
                'state' => $state,
            ],
            'raw_cookie' => (string) $rawCookie->getValue(),
            'session_id' => (string) $decryptedCookie->getValue(),
        ];
    }

    /** @param array{payload: array<string, mixed>, raw_cookie: string, session_id: string} $consent */
    private function submitConsent(array $consent, string $cookieName): \Symfony\Component\HttpFoundation\Response
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $request = HttpRequest::create(
            'http://localhost/oauth/authorize',
            'POST',
            $consent['payload'],
            [$cookieName => $consent['raw_cookie']],
            [],
            ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml', 'REMOTE_ADDR' => '127.0.0.1'],
        );
        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    private function assertSessionLockIsFree(string $sessionId): void
    {
        $lock = Cache::store('file')->lock('session:'.$sessionId, 5);
        $this->assertTrue($lock->get(), 'The session lock must be released.');
        $lock->release();
    }

    private function holdSessionLock(string $sessionId): \Illuminate\Contracts\Cache\Lock
    {
        $lock = Cache::store('file')->lock('session:'.$sessionId, 10);
        $this->assertTrue($lock->get());

        return $lock;
    }

    private function assertConsentSuccess(\Symfony\Component\HttpFoundation\Response $response): void
    {
        $this->assertSame(302, $response->getStatusCode());
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query);
        $this->assertArrayNotHasKey('error', $query);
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
            'mode' => 'real_mysql_oauth', 'point' => $point,
        ] + $details, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
    }
}
