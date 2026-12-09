<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The authenticated Agent setup page lists one user's authorization chains.
 * Add a composite lookup index without duplicating an equivalent index that a
 * host may already have created.
 */
return new class extends Migration
{
    private const TABLE = 'cmf_agent_oauth_chains';

    private const INDEX = 'cmf_agent_oauth_chains_user_type_user_id_index';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)
            || ! Schema::hasColumn(self::TABLE, 'user_type')
            || ! Schema::hasColumn(self::TABLE, 'user_id')
            || Schema::hasIndex(self::TABLE, self::INDEX)
            || Schema::hasIndex(self::TABLE, ['user_type', 'user_id'])) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->index(['user_type', 'user_id'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        $index = collect(Schema::getIndexes(self::TABLE))->first(
            static fn (array $index): bool => $index['name'] === self::INDEX
                && $index['columns'] === ['user_type', 'user_id'],
        );

        if ($index === null) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropIndex(self::INDEX);
        });
    }
};
