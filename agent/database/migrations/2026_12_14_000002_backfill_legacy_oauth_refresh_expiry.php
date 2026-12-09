<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Some early upgrades retained refresh tokens whose refresh_expires_at was
 * null. Null cannot mean "never expires": the pre-review policy was 30 days,
 * so backfill it from the row's creation time. Rows that have no refresh token
 * remain null. The runtime also applies the same fallback for hosts that have
 * not run this migration yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cmf_agent_oauth_tokens')
            || ! Schema::hasColumn('cmf_agent_oauth_tokens', 'refresh_token_hash')
            || ! Schema::hasColumn('cmf_agent_oauth_tokens', 'refresh_expires_at')) {
            return;
        }

        DB::table('cmf_agent_oauth_tokens')
            ->whereNotNull('refresh_token_hash')
            ->whereNull('refresh_expires_at')
            ->select(['id', 'created_at'])
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $expiresAt = $row->created_at !== null
                        ? \Illuminate\Support\Carbon::parse($row->created_at)->addDays(30)
                        : now();

                    DB::table('cmf_agent_oauth_tokens')
                        ->where('id', $row->id)
                        ->whereNull('refresh_expires_at')
                        ->update(['refresh_expires_at' => $expiresAt]);
                }
            });
    }

    public function down(): void
    {
        // Expiry metadata is deliberately irreversible; removing it would
        // resurrect the null-means-forever ambiguity.
    }
};
