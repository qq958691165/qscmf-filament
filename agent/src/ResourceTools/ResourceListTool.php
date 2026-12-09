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

        $filters = $request->get('filters');
        $titleAttribute = static::$resource::getRecordTitleAttribute() ?? (new $modelClass)->getKeyName();

        // 需要多条读取时都重建查询：applyScopes()/withoutGlobalScopes() 作用于同一 builder 后，
        // 作用域表会被清空，复用会丢失作用域，因此每次读取都用全新查询。
        $newQuery = function () use ($filters, $titleAttribute): Builder {
            $query = static::$resource::getEloquentQuery();
            $query = $this->applyFilters($query, $filters);
            $query->orderBy($titleAttribute);

            return $query;
        };

        $includeVersion = $this->versionIncluded();
        $snapshotIncluded = $this->snapshotIncluded();

        return $this->guardVersionedRead($includeVersion, function () use ($newQuery, $modelClass, $page, $perPage, $includeVersion, $snapshotIncluded): array {
            // 未启用写工具 / 非默认连接：保持原有单次读取路径（行为与查询次数完全不变）。
            if (! $snapshotIncluded) {
                $scoped = $newQuery()->applyScopes()->withoutGlobalScopes();

                // 总数在“已带作用域过滤”的同一查询上统计。
                $total = (clone $scoped)->count();

                $hasExplicitProjection = $scoped->getQuery()->columns !== null;
                $this->addVersionColumn($scoped, $modelClass, $includeVersion);

                $records = $scoped->forPage($page, $perPage)->get();

                return $this->buildListPayload($records, $scoped, $hasExplicitProjection, $includeVersion, $page, $perPage, $total, null);
            }

            // 启用写工具：让“当页输出记录体”与“逐行输出快照”绑定同一次受保护的数据库读取状态，
            // 而不是靠“读取前后各取一次完整快照再比对端点”（会被 A→B→A 的 ABA 交错绕过）。
            // 依据资源是否显式投影分两种方案：
            //  1) 无显式投影：输出页本身即“纯主表完整记录（table.* + 版本子查询）”，
            //     逐行快照直接由该页读取到的模型生成 → 行体与快照同源。
            //  2) 显式投影：输出页只含脱敏/计算列；用同连接事务 + 行锁：先在锁内批量读取当页完整真实
            //     记录作快照来源，再在同一事务内读取输出投影页，二者来自同一受保护状态。
            //  投影未含主键（无法可靠重载）→ 本页一律不输出快照（fail closed）。
            $shapeQuery = $newQuery()->applyScopes()->withoutGlobalScopes();

            if ($shapeQuery->getQuery()->columns === null) {
                $scoped = $newQuery()->applyScopes()->withoutGlobalScopes();
                $total = (clone $scoped)->count();
                $this->addVersionColumn($scoped, $modelClass, $includeVersion);

                $records = $scoped->forPage($page, $perPage)->get();

                $snapshotsByKey = [];

                foreach ($records as $record) {
                    $key = $record->getKey();

                    if (is_int($key) || is_string($key)) {
                        $snapshotsByKey[(string) $key] = $this->recordSnapshot($record);
                    }
                }

                return $this->buildListPayload($records, $scoped, false, $includeVersion, $page, $perPage, $total, $snapshotsByKey);
            }

            return DB::transaction(function () use ($newQuery, $modelClass, $page, $perPage, $includeVersion): array {
                // 总数（含作用域过滤）。
                $countQuery = $newQuery()->applyScopes()->withoutGlobalScopes();
                $total = (clone $countQuery)->count();

                // ① 当页主键（投影查询，不含版本列），用于锁定完整真实记录。
                $keyQuery = $newQuery()->applyScopes()->withoutGlobalScopes()->forPage($page, $perPage);
                $this->addTrustedIdentity($keyQuery);
                $keyRecords = $keyQuery->get();

                $keys = [];
                $keysReady = true;

                foreach ($keyRecords as $keyRecord) {
                    $key = $this->trustedRecordKey($keyRecord);

                    if (! is_int($key) && ! is_string($key)) {
                        $keysReady = false;
                        break;
                    }

                    $keys[] = $key;
                }

                // ② 行锁内批量读取当页完整真实记录作为逐行快照来源（纯主表）；投影未含主键则整体不输出快照。
                $snapshotsByKey = $keysReady ? $this->fullSnapshotsByKeys($modelClass, $keys, true) : null;

                // ③ 投影页也使用 current read，避免 RR 下 count()/外层事务建立的旧 read view。
                $scoped = $newQuery()->applyScopes()->withoutGlobalScopes();
                $hasExplicitProjection = $scoped->getQuery()->columns !== null;
                $this->addVersionColumn($scoped, $modelClass, $includeVersion);

                $records = $scoped->forPage($page, $perPage)->lockForUpdate()->get();

                return $this->buildListPayload($records, $scoped, $hasExplicitProjection, $includeVersion, $page, $perPage, $total, $snapshotsByKey);
            });
        });
    }

    /**
     * 组装 list 输出；$snapshotsByKey 为 null 时不输出快照（未启用写工具或投影未含主键）。
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, \Illuminate\Database\Eloquent\Model>  $records
     * @param  array<string, ?string>|null  $snapshotsByKey
     * @return array<string, mixed>
     */
    private function buildListPayload($records, Builder $scoped, bool $hasExplicitProjection, bool $includeVersion, int $page, int $perPage, int $total, ?array $snapshotsByKey): array
    {
        // 以“实际查询返回的字段名”（hydrate 后模型属性）推导投影，兼容 AS / 隐式别名 / 表达式等任意别名写法；
        // 无记录时退回 SQL 文本解析（仅影响空页 columns 元数据）。
        $projected = null;

        if ($hasExplicitProjection) {
            $first = $records->first();

            $projected = $first !== null
                ? $this->projectedFieldNamesFromRecord($first)
                : $this->projectedFieldNames($scoped->getQuery()->columns, $scoped->getQuery()->getGrammar(), $scoped->getConnection()->getDriverName());
        }

        $rows = $records->map(function ($record) use ($includeVersion, $projected, $snapshotsByKey): array {
            $row = $this->serialize($record, $projected);

            // 版本字段按写功能开关输出；缺版本行统一回退 0（与 get 保持一致，绝不整页省略字段）。
            if ($includeVersion && ! $this->options()->columnsBypassHits((string) $record->getKeyName())) {
                $row['version'] = (int) ($record->getAttribute('__agent_version') ?? 0);
            }

            if ($snapshotsByKey !== null) {
                $key = $record->getKey();

                if ((is_int($key) || is_string($key))
                    && array_key_exists((string) $key, $snapshotsByKey)
                    && $snapshotsByKey[(string) $key] !== null) {
                    $row['snapshot'] = $snapshotsByKey[(string) $key];
                }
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
    }

    /**
     * 比较两批主键集合是否一致（顺序无关）。
     *
     * @param  array<int|string>  $left
     * @param  array<int|string>  $right
     */
    private function sameKeySet(array $left, array $right): bool
    {
        if (count($left) !== count($right)) {
            return false;
        }

        sort($left);
        sort($right);

        return $left === $right;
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
