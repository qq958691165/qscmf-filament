<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Defensive follow-up to 2026_12_10_000001.
 *
 * A host that already ran the first release of that migration has codes and
 * tokens without a chain_id column, so the issuer's chain logic cannot run and
 * every new authorization / refresh fails. This migration:
 *   - creates the per-authorization chain table when it is missing,
 *   - adds the chain_id columns when they are missing,
 *   - backfills a chain row for existing grants that already carry a chain id,
 *   - and revokes every legacy authorization that has no chain id (it cannot be
 *     grouped for reuse detection reliably), forcing a fresh authorization.
 *
 * On a fresh install the base migration already created all of this, so every
 * step here is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cmf_agent_oauth_chains')) {
            Schema::create('cmf_agent_oauth_chains', function (Blueprint $table): void {
                $table->id();
                $table->string('chain_id', 64)->unique();
                $table->string('client_id', 64)->index();
                $table->unsignedBigInteger('user_id');
                $table->string('user_type');
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('cmf_agent_oauth_codes', 'chain_id')) {
            Schema::table('cmf_agent_oauth_codes', function (Blueprint $table): void {
                $table->string('chain_id', 64)->nullable()->index();
            });
        }

        if (! Schema::hasColumn('cmf_agent_oauth_tokens', 'chain_id')) {
            Schema::table('cmf_agent_oauth_tokens', function (Blueprint $table): void {
                $table->string('chain_id', 64)->nullable()->index();
            });
        }

        $this->backfillChains();
        $this->revokeLegacyAuthorizations();
    }

    /**
     * Give every already-chained grant a chain row so refresh/revoke can lock it.
     * Chains are seeded from BOTH the code and token tables: a code issued by the
     * first release carries a chain id before it is exchanged, and skipping it would
     * leave a live, unexchanged code whose chain row refresh and revocation can
     * never lock.
     */
    public function backfillChains(): void
    {
        $now = now();
        $seen = [];

        $sources = [];

        if (Schema::hasTable('cmf_agent_oauth_tokens') && Schema::hasColumn('cmf_agent_oauth_tokens', 'chain_id')) {
            $sources[] = 'cmf_agent_oauth_tokens';
        }

        if (Schema::hasTable('cmf_agent_oauth_codes') && Schema::hasColumn('cmf_agent_oauth_codes', 'chain_id')) {
            $sources[] = 'cmf_agent_oauth_codes';
        }

        foreach ($sources as $table) {
            $rows = DB::table($table)
                ->whereNotNull('chain_id')
                ->select(['chain_id', 'client_id', 'user_id', 'user_type'])
                ->get();

            foreach ($rows as $row) {
                $chainId = (string) $row->chain_id;

                if ($chainId === '' || isset($seen[$chainId])) {
                    continue;
                }

                $seen[$chainId] = true;

                if (DB::table('cmf_agent_oauth_chains')->where('chain_id', $chainId)->exists()) {
                    continue;
                }

                DB::table('cmf_agent_oauth_chains')->insert([
                    'chain_id' => $chainId,
                    'client_id' => (string) $row->client_id,
                    'user_id' => $row->user_id,
                    'user_type' => (string) $row->user_type,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    /** Revoke grants that predate chain ids: they cannot be safely grouped. */
    public function revokeLegacyAuthorizations(): void
    {
        if (Schema::hasTable('cmf_agent_oauth_tokens') && Schema::hasColumn('cmf_agent_oauth_tokens', 'chain_id')) {
            // Marking the OAuth row revoked is not enough: the access token is an ordinary
            // Sanctum personal access token, and the MCP guard authenticates it directly
            // without consulting this table. Delete the exact PATs minted by the legacy
            // grants we are revoking (and only those), so an upgrade actually ends their
            // access while unrelated personal access tokens stay valid.
            $legacyAccessTokenIds = DB::table('cmf_agent_oauth_tokens')
                ->whereNull('chain_id')
                ->whereNotNull('access_token_id')
                ->pluck('access_token_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            if ($legacyAccessTokenIds !== []) {
                $patTable = class_exists(\Laravel\Sanctum\PersonalAccessToken::class)
                    ? (new \Laravel\Sanctum\PersonalAccessToken)->getTable()
                    : 'personal_access_tokens';

                if (Schema::hasTable($patTable)) {
                    DB::table($patTable)->whereIn('id', $legacyAccessTokenIds)->delete();
                }
            }

            DB::table('cmf_agent_oauth_tokens')
                ->whereNull('chain_id')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);
        }

        if (Schema::hasTable('cmf_agent_oauth_codes') && Schema::hasColumn('cmf_agent_oauth_codes', 'chain_id')) {
            DB::table('cmf_agent_oauth_codes')
                ->whereNull('chain_id')
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Deliberately leave the columns and chain rows in place: dropping them would
        // destroy grant history and is not needed to roll back the defensive behaviour.
    }
};
