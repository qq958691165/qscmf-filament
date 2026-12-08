<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\ResourceTools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Quansitech\Cmf\Agent\ToolRejection;

/**
 * 按 ID 查看某个 Filament Resource 的单条记录（只读）。
 *
 * 由 ResourceToolRegistry 生成具体子类，工具名 {resourceSlug}_get。
 */
#[IsReadOnly]
abstract class ResourceGetTool extends ResourceAgentTool
{
    protected string $name = 'resource_get';


    protected string $description = '按 ID 查看单条记录（只读）。';

    public function title(): string
    {
        return __(':resource detail', ['resource' => $this->label()]);
    }


    public function schema(JsonSchema $schema): array
    {
        // 首版 get/update 仅支持整数主键；字符串主键仅开放 list。
        $id = $schema->integer()->min(1);

        return ['id' => $id->required()];
    }

    protected function execute(Request $request): array
    {
        $actor = $this->requireActor();
        $modelClass = static::$resource::getModel();

        $id = $this->resolveKeyValue($request->get('id'));

        if ($id === null) {
            throw new ToolRejection($this->keyIsInteger()
                ? '参数 id 必须是正整数。'
                : '参数 id 格式不合法（字符串主键仅限安全白名单形态）。');
        }

        $includeVersion = $this->versionIncluded();
        $snapshotIncluded = $this->snapshotIncluded();

        return $this->guardVersionedRead($includeVersion, function () use ($actor, $modelClass, $id, $includeVersion, $snapshotIncluded): array {
            // 未启用写工具 / 非默认连接：保持原有单次读取路径（行为与查询次数完全不变）。
            if (! $snapshotIncluded) {
                // 记录与版本必须在“资源查询连接上的同一条 SQL”里读取，杜绝“旧记录 + 新版本”的组合令牌。
                $scoped = static::$resource::getEloquentQuery()->applyScopes()->withoutGlobalScopes();
                $hasExplicitProjection = $scoped->getQuery()->columns !== null;
                $this->addVersionColumn($scoped, $modelClass, $includeVersion);

                $record = $scoped->whereKey($id)->first();

                if ($record === null) {
                    throw new ToolRejection('记录不存在或无权访问。');
                }

                $this->trustedRecordKey($record);

                if (Gate::forUser($actor)->denies('view', $record)) {
                    throw new ToolRejection('无权查看该记录。');
                }

                $projected = $hasExplicitProjection ? $this->projectedFieldNamesFromRecord($record) : null;

                return $this->buildGetPayload($record, $projected, $includeVersion);
            }

            // 启用写工具：让“输出记录体”与“输出快照”绑定同一次受保护的数据库读取状态，
            // 而不是靠“读取前后各取一次完整快照再比对端点等值”——后者无法排除 A→B→A 的 ABA 交错
            // （body 读到 B、端点前后都是 A，快照哈希相等即通过，返回 body(B)+snapshot(A)）。
            // 依据资源是否显式投影分两种方案：
            //  1) 无显式投影：输出记录体本身就是“纯主表完整记录（table.* + 版本子查询）”，
            //     快照直接由该次读取到的模型生成 → 记录体与快照同源；普通写入即便在任意时刻
            //     发生，也绝不会拼出“记录体(B) + 快照(A)”。
            //  2) 显式投影：输出记录体只含脱敏/计算列，无法据此重建完整记录作快照；改用同连接事务
            //     + 行锁：先在锁内读取完整真实记录（快照来源），再在同一事务内读取输出投影，
            //     二者来自同一受保护状态（行锁阻止并发写入在两次读取之间提交）。
            $shapeQuery = static::$resource::getEloquentQuery()->applyScopes()->withoutGlobalScopes();

            if ($shapeQuery->getQuery()->columns === null) {
                $scoped = static::$resource::getEloquentQuery()->applyScopes()->withoutGlobalScopes();
                $this->addVersionColumn($scoped, $modelClass, $includeVersion);

                $record = $scoped->whereKey($id)->first();

                if ($record === null) {
                    throw new ToolRejection('记录不存在或无权访问。');
                }

                $this->trustedRecordKey($record);

                if (Gate::forUser($actor)->denies('view', $record)) {
                    throw new ToolRejection('无权查看该记录。');
                }

                // 记录体即完整真实记录，快照直接由同一模型生成，二者必然同源。
                $snapshot = $this->recordSnapshot($record);

                if ($snapshot === null) {
                    throw new ToolRejection('记录不存在或无权访问。');
                }

                return $this->buildGetPayload($record, null, $includeVersion, $snapshot);
            }

            return DB::transaction(function () use ($actor, $modelClass, $id, $includeVersion): array {
                // ① 行锁内读取完整真实记录（快照来源）。可见性由②的输出投影查询裁决。
                $full = $this->fullRecordForSnapshot(new $modelClass, $id, true);

                if (! $full instanceof Model) {
                    throw new ToolRejection('记录不存在或无权访问。');
                }

                // ② 投影也必须是 current read：RR 下普通 SELECT 可能沿用外层旧 read view。
                // 与①共用事务和行锁，不能混用 FOR UPDATE 与 consistent read。
                $scoped = static::$resource::getEloquentQuery()->applyScopes()->withoutGlobalScopes();
                $this->addVersionColumn($scoped, $modelClass, $includeVersion);

                $record = $scoped->whereKey($id)->lockForUpdate()->first();

                if ($record === null) {
                    throw new ToolRejection('记录不存在或无权访问。');
                }

                $this->trustedRecordKey($record);

                if (Gate::forUser($actor)->denies('view', $record)) {
                    throw new ToolRejection('无权查看该记录。');
                }

                $snapshot = $this->recordSnapshot($full);

                if ($snapshot === null) {
                    throw new ToolRejection('记录不存在或无权访问。');
                }

                $projected = $this->projectedFieldNamesFromRecord($record);

                return $this->buildGetPayload($record, $projected, $includeVersion, $snapshot);
            });
        });
    }

    /**
     * 组装 get 输出；快照仅在“与输出记录体同源”时传入。
     *
     * @param  array<string, true>|null  $projected
     * @return array<string, mixed>
     */
    private function buildGetPayload(Model $record, ?array $projected, bool $includeVersion, ?string $snapshot = null): array
    {
        $payload = [
            'resource' => $this->slug(),
            'label' => $this->label(),
            'columns' => $this->filteredColumns($projected),
            'record' => $this->serialize($record, $projected),
        ];

        if ($includeVersion && ! $this->options()->columnsBypassHits((string) $record->getKeyName())) {
            $payload['version'] = (int) ($record->getAttribute('__agent_version') ?? 0);
        }

        if ($snapshot !== null) {
            $payload['snapshot'] = $snapshot;
        }

        return $payload;
    }
}
