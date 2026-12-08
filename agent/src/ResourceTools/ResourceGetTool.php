<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\ResourceTools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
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

        $id = $this->resolveKeyValue($request->get('id'));

        if ($id === null) {
            throw new ToolRejection($this->keyIsInteger()
                ? '参数 id 必须是正整数。'
                : '参数 id 格式不合法（字符串主键仅限安全白名单形态）。');
        }

        // 记录与其并发版本必须在“资源查询连接上的同一条 SQL”里读取：
        // 版本以相关子查询并入记录查询，天然同一快照——不跨语句、也不落到资源查询连接之外，
        // 杜绝“旧记录 + 新版本”的组合令牌导致过期令牌覆盖他人提交。
        $query = static::$resource::getEloquentQuery();
        $includeVersion = $this->versionIncluded();

        return $this->guardVersionedRead($includeVersion, function () use ($query, $actor, $id, $includeVersion): array {
            // 先应用全局作用域（可能包含字段投影 / 过滤），再清空作用域表避免重复应用；
            // 之后读取“最终投影”并在同一条已带作用域的 SQL 上追加版本子查询。
            $scoped = $query->applyScopes()->withoutGlobalScopes();
            $hasExplicitProjection = $scoped->getQuery()->columns !== null;
            $this->addVersionColumn($scoped, static::$resource::getModel(), $includeVersion);

            $record = $scoped->whereKey($id)->first();

            if ($record === null) {
                throw new ToolRejection('记录不存在或无权访问。');
            }

            if (Gate::forUser($actor)->denies('view', $record)) {
                throw new ToolRejection('无权查看该记录。');
            }

            $projected = $hasExplicitProjection ? $this->projectedFieldNamesFromRecord($record) : null;

            $payload = [
                'resource' => $this->slug(),
                'label' => $this->label(),
                'columns' => $this->filteredColumns($projected),
                'record' => $this->serialize($record, $projected),
            ];

            if ($includeVersion && ! $this->options()->columnsBypassHits((string) $record->getKeyName())) {
                $payload['version'] = (int) ($record->getAttribute('__agent_version') ?? 0);
            }

            if ($this->snapshotIncluded()) {
                $payload['snapshot'] = $this->recordSnapshot($record);
            }

            return $payload;
        });
    }
}
