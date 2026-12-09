<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MySQL's default utf8mb4 collation is case-insensitive. Morph types are PHP
 * class names, so "User" and "user" must remain different principals even when
 * their numeric ids match. Runtime owner queries also compare with BINARY so
 * this protection exists before and after the migration.
 *
 * SQLite compares text case-sensitively and has no equivalent ALTER operation,
 * so this migration is intentionally a no-op there.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = [
        'cmf_agent_oauth_chains',
        'cmf_agent_oauth_tokens',
        'cmf_agent_oauth_codes',
    ];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'user_type')) {
                continue;
            }

            $column = DB::selectOne(
                'SELECT COLLATION_NAME AS collation_name FROM information_schema.COLUMNS '
                .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, 'user_type'],
            );

            if (strcasecmp((string) ($column->collation_name ?? ''), 'utf8mb4_bin') === 0) {
                continue;
            }

            DB::statement(
                'ALTER TABLE `'.$table.'` MODIFY COLUMN `user_type` '
                .'VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
            );
        }
    }

    public function down(): void
    {
        // Never reintroduce case-insensitive principal isolation on rollback.
    }
};
