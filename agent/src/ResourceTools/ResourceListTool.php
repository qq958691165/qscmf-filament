<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\ResourceTools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Quansitech\Cmf\Agent\ToolRejection;

/**
 * 列出某个 Filament Resource 的记录（只读、分页、白名单等值过滤）。
 *
 * 由 ResourceToolRegistry 生成具体子类，工具名 {resourceSlug}_list。
 *
 * 记录集与总数均来自 resource::getEloquentQuery()，对有逐记录授权/作用域的 Resource，
 * 其查询本身已限制可见范围（见建议C）。
 */
#[IsReadOnly]
abstract class ResourceListTool extends ResourceAgentTool
{
    protected string $name = 'resource_list';


    protected string $description = '列出资源记录（只读）。';

    public function title(): string
    {
        return __('List :resource', ['resource' => $this->pluralLabel()]);
    }


    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->integer()->min(1)->default(1),
            'per_page' => $schema->integer()->min(1)->max($this->options()->perPageMax)->default($this->options()->perPage),
            'filters' => $schema->object(),
        ];
    }

    protected function execute(Request $request): array
    {
        $actor = $this->requireActor();
        $modelClass = static::$resource::getModel();

        if (Gate::forUser($actor)->denies('viewAny', $modelClass)) {
            throw new ToolRejection('无权访问该资源。');
        }

        $perPage = $this->options()->resolvePerPage((int) ($request->get('per_page') ?: $this->options()->perPage));
        $page = max(1, (int) ($request->get('page') ?: 1));

        $query = static::$resource::getEloquentQuery();
        $query = $this->applyFilters($query, $request->get('filters'));

        $titleAttribute = static::$resource::getRecordTitleAttribute() ?? (new $modelClass)->getKeyName();
        $query->orderBy($titleAttribute);

        $includeVersion = $this->versionIncluded();

        // 当页记录与其并发版本必须在“资源查询连接上的同一条 SQL”里读取：
        // 版本以相关子查询并入记录查询，天然属于同一快照——既不做跨语句两次读，
        // 也不落到资源查询连接之外（杜绝“旧记录 + 新版本”的跨连接错配导致并发覆盖）。
        return $this->guardVersionedRead($includeVersion, function () use ($query, $modelClass, $page, $perPage, $includeVersion): array {
            // 先把 Eloquent 全局作用域（其中可能定义字段投影 / 过滤条件）应用一次；
            // 随后清空作用域表，确保后续 get()/count() 不再重复应用（过滤不会被叠加两次）。
            $scoped = $query->applyScopes()->withoutGlobalScopes();

            // 总数在“已带作用域过滤”的同一查询上统计。
            $total = (clone $scoped)->count();

            // 作用域应用后再读取最终投影，保证版本子查询落在同一条已带作用域的 SQL 上，
            // 不会像之前那样被作用域里的 select() 覆盖而丢失。
            $hasExplicitProjection = $scoped->getQuery()->columns !== null;
            $this->addVersionColumn($scoped, $modelClass, $includeVersion);

            $records = $scoped->forPage($page, $perPage)->get();

            // 以“实际查询返回的字段名”（hydrate 后模型属性）推导投影，兼容 AS / 隐式别名 / 表达式等任意别名写法；
            // 无记录时退回 SQL 文本解析（仅影响空页 columns 元数据）。
            $projected = null;

            if ($hasExplicitProjection) {
                $first = $records->first();

                $projected = $first !== null
                    ? $this->projectedFieldNamesFromRecord($first)
                    : $this->projectedFieldNames($scoped->getQuery()->columns, $scoped->getQuery()->getGrammar(), $scoped->getConnection()->getDriverName());
            }

            $rows = $records->map(function ($record) use ($includeVersion, $projected): array {
                $row = $this->serialize($record, $projected);

                // 版本字段按写功能开关输出；缺版本行统一回退 0（与 get 保持一致，绝不整页省略字段）。
                if ($includeVersion && ! $this->options()->columnsBypassHits((string) $record->getKeyName())) {
                    $row['version'] = (int) ($record->getAttribute('__agent_version') ?? 0);
                }

                if ($this->snapshotIncluded()) {
                    $row['snapshot'] = $this->recordSnapshot($record);
                }

                return $row;
            })->all();

            return [
                'resource' => $this->slug(),
                'label' => $this->pluralLabel(),
                'columns' => $this->filteredColumns($projected),
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'records' => $rows,
            ];
        });
    }

    /**
     * @param  Builder  $query
     * @return Builder
     */
    private function applyFilters(Builder $query, mixed $filters): Builder
    {
        if ($filters === null || $filters === []) {
            return $query;
        }

        if (! is_array($filters)) {
            throw new ToolRejection('filters 必须是对象（键值对）。');
        }

        $allowed = $this->options()->allowedFilters;

        foreach ($filters as $field => $value) {
            $field = (string) $field;

            if (! in_array($field, $allowed, true)) {
                throw new ToolRejection("不允许的过滤字段：{$field}");
            }

            // 执行层兜底：即使 allowed_filters 配置里误留了 bypass 字段，也绝不允许作为 where 条件。
            if ($this->options()->columnsBypassHits($field)) {
                throw new ToolRejection("不允许的过滤字段：{$field}");
            }

            // 建议C：非标量（null / 数组等）值不再静默丢弃（会放宽查询范围），而是明确拒绝。
            if (! is_scalar($value)) {
                throw new ToolRejection("过滤字段 {$field} 的值必须是标量。");
            }

            $query->where($field, $value);
        }

        return $query;
    }
}
