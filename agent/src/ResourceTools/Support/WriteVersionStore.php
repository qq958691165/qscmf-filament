<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\ResourceTools\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Quansitech\Cmf\Agent\ToolRejection;

/**
 * 写工具的并发版本存储：按 (模型类, 记录主键) 维护一个严格单调递增的整数版本。
 *
 * 设计要点：
 *  - 版本与业务记录表解耦（独立表），使 updated_at 可以保留真实修改时间——绝不写入未来、不随连续写入漂移；
 *  - 同一连接上事务内 lockForUpdate 读并 +1，保证同一秒内的两次写入也严格区分（第二次拿旧版本必冲突）；
 *  - 首次写入前 insertOrIgnore 占位 version=0，避免并发下“无行可锁”导致双插入。
 */
final class WriteVersionStore
{
    /**
     * 版本表名的唯一来源：运行时读写与迁移建表共用此常量，
     * 彻底避免“配置自定义表名 → 迁移仍只建默认表”导致的不一致。
     */
    public const TABLE = 'cmf_agent_write_versions';

    public function table(): string
    {
        return self::TABLE;
    }

    /** 读取当前版本（不存在时 0）。用于 get/list 回显与无变更判断；不写库、不加锁。 */
    public function current(Model $record): int
    {
        $this->assertDefaultConnection($record);

        $key = $this->recordKey($record);

        if ($key === null) {
            return 0;
        }

        return $this->guard(function () use ($record, $key): int {
            $row = $this->connection($record)->table(self::TABLE)
                ->where('resource', $record::class)
                ->where('record_key', $key)
                ->first();

            return $row === null ? 0 : (int) $row->version;
        });
    }

    /**
     * 批量读取版本（list 用，一条 whereIn 查询）。
     *
     * @param  list<int|string>  $keys
     * @return array<string, int>
     */
    public function versionsFor(string $modelClass, array $keys): array
    {
        $this->assertDefaultConnection(new $modelClass);

        $keys = array_values(array_map('strval', $keys));

        if ($keys === []) {
            return [];
        }

        return $this->guard(function () use ($modelClass, $keys): array {
            $connection = (new $modelClass)->getConnection();

            $rows = $connection->table(self::TABLE)
                ->where('resource', $modelClass)
                ->whereIn('record_key', $keys)
                ->get();

            $out = [];

            foreach ($rows as $row) {
                $out[(string) $row->record_key] = (int) $row->version;
            }

            return $out;
        });
    }

    /**
     * 构造“版本相关子查询”：作为资源查询上同一条 SQL 的一部分读取 version，
     * 使 list/get 的记录与版本来自同一快照，可跨任意命名连接（版本表需与资源查询/写入连接同库）。
     */
    public function versionSubquery(
        \Illuminate\Database\ConnectionInterface $connection,
        string $modelClass,
        string $qualifiedKeyColumn,
    ): \Illuminate\Database\Query\Builder {
        return $connection->table(self::TABLE.' as agent_version')
            ->select('agent_version.version')
            ->where('agent_version.resource', $modelClass)
            ->whereColumn('agent_version.record_key', $qualifiedKeyColumn)
            ->limit(1);
    }

    /**
     * 事务内校验期望版本并原子 +1，返回新版本。必须在模型连接的写事务内调用。
     */
    public function verifyAndBump(Model $record, ?int $expected): int
    {
        $this->assertDefaultConnection($record);

        $key = $this->recordKey($record);

        if ($key === null) {
            throw new ToolRejection('记录缺少主键，无法分配并发版本。');
        }

        $resource = $record::class;

        return $this->guard(function () use ($record, $key, $resource, $expected): int {
            $connection = $this->connection($record);

            // 占位：并发首次写入时也能锁到一行，避免双插入（唯一键兜底）。
            $connection->table(self::TABLE)->insertOrIgnore([
                'resource' => $resource,
                'record_key' => $key,
                'version' => 0,
            ]);

            $row = $connection->table(self::TABLE)
                ->where('resource', $resource)
                ->where('record_key', $key)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                throw new ToolRejection('无法读取并发版本，请重试。');
            }

            $actual = (int) $row->version;

            if ($expected !== null && $expected !== $actual) {
                throw new ToolRejection('记录已被他人修改，请重新读取后再试。');
            }

            $new = $actual + 1;

            $connection->table(self::TABLE)
                ->where('id', $row->id)
                ->update(['version' => $new]);

            return $new;
        });
    }

    /**
     * 基础设施错误（如版本表尚未迁移）不应被上层吞成通用「工具执行失败。」：
     * 统一转成可诊断的 ToolRejection（fail-closed），让调用方能看到真实原因。
     */
    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (QueryException $e) {
            throw new ToolRejection('并发版本存储不可用（请确认已执行 cmf-agent 迁移后重试）。');
        }
    }

    /**
     * 版本表只在默认连接创建（见迁移 2026_12_12_000001）：非默认连接资源不提供写工具，
     * 任何到达版本存储的调用都视为程序错误，显式拒绝而不是伪装成“迁移未执行”。
     */
    private function assertDefaultConnection(Model $record): void
    {
        if ($record->getConnection()->getName() !== DB::getDefaultConnection()) {
            throw new ToolRejection('非默认数据库连接资源不提供写版本存储（仅默认连接支持 create/update）。');
        }
    }

    private function recordKey(Model $record): ?string
    {
        $key = $record->getKey();

        return $key === null ? null : (string) $key;
    }

    private function connection(Model $record)
    {
        return $record->getConnection();
    }
}
