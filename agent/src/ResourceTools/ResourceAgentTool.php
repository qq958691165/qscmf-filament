<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\ResourceTools;

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Quansitech\Cmf\Agent\CmfAgentTool;
use Quansitech\Cmf\Agent\ToolRejection;
use Throwable;

/**
 * 由 Filament Resource 自动生成的只读 MCP 工具的共同父类。
 *
 * 具体子类（{slug}_list / {slug}_get）由 ResourceToolRegistry 生成并落盘，都是本类的真实 final 子类，
 * 因此可像手写工具一样被 Packstub 当作 class-string 处理（tools/list、令牌勾选清单等）。
 *
 * 权限两层（阻断1）：
 *  - 注册层 shouldRegister(): 用 viewAny（Resource/Policy 期望“对模型类”的 viewAny）。
 *  - 执行层（ResourceListTool/ResourceGetTool 的 execute）：list→viewAny，get→view($user,$record)。
 */
abstract class ResourceAgentTool extends CmfAgentTool
{
    /** @var class-string<\Filament\Resources\Resource> */
    protected static string $resource;

    private ?string $identityAlias = null;

    /** 最近一次 addTrustedIdentity() 是否真的往 SELECT 列表追加了内部主键别名。 */
    private bool $identityInjected = false;

    protected function addTrustedIdentity(Builder $query): void
    {
        // SELECT *：真实主键本来就在结果里，无需追加，也不能凭别名判断身份。
        if ($query->getQuery()->columns === null) {
            $this->identityInjected = false;

            return;
        }

        $this->identityAlias ??= '__cmf_identity_'.bin2hex(random_bytes(16));
        $this->identityInjected = true;
        $grammar = $query->getQuery()->getGrammar();
        $query->selectRaw($grammar->wrap($query->getModel()->getQualifiedKeyName()).' as '.$grammar->wrap($this->identityAlias));
    }

    /**
     * 把全局作用域只应用一次并固化，再追加内部真实主键别名。
     *
     * 直接对未应用作用域的 Builder 注入别名并不成立：全局作用域在查询执行时才生效，
     * 作用域里的 select()/selectRaw()（例如 `selectRaw('quantity as id, title')`）会改写
     * SELECT 列表，把已注入的内部主键覆盖掉，模型主键于是变成投影值（评审反例：update 写入
     * A 却回显 id=2）。这里与 ResourceGetTool 采用同一做法：先 applyScopes() 让作用域落到
     * 查询上，再 withoutGlobalScopes() 阻止执行期二次应用，最后在最终 SELECT 列表上注入别名。
     */
    protected function finalScopedQuery(Builder $query): Builder
    {
        $final = $query->applyScopes()->withoutGlobalScopes();
        $this->addTrustedIdentity($final);

        return $final;
    }

    /**
     * 解析模型对外可见主键。
     *
     * @param  bool  $requireVerifiable  写后回显等场景：必须能由内部别名证明真实主键；
     *                                   最近一次注入确实发生过却拿不到别名列时保守拒绝。
     */
    protected function trustedRecordKey(Model $record, bool $requireVerifiable = false): mixed
    {
        if ($this->identityAlias === null) {
            return $record->getKey();
        }

        $attributes = $record->getAttributes();

        if (! array_key_exists($this->identityAlias, $attributes)) {
            if ($requireVerifiable && $this->identityInjected) {
                throw new ToolRejection('资源投影未包含内部真实主键，已保守拒绝读取。');
            }

            return $record->getKey(); // Full-record queries carry no projection alias.
        }

        $real = $attributes[$this->identityAlias];
        $projected = $record->getKey();

        if ($real === null || ($projected !== null && (string) $projected !== (string) $real)) {
            throw new ToolRejection('资源投影主键不可信，已保守拒绝读取。');
        }

        return $projected; // Missing public key remains non-updatable, even when an internal key exists.
    }

    public function shouldRegister(): bool
    {
        if ($this->resourceIsExcluded()
            || (($this instanceof ResourceGetTool || $this instanceof ResourceUpdateTool) && ! $this->keyIsInteger())
            || ($this instanceof ResourceWriteTool && ! $this->resourceIsOnDefaultConnection())) {
            return false;
        }

        if (! parent::shouldRegister()) {
            return false;
        }

        $actor = auth()->user();

        if (! $actor instanceof Authenticatable) {
            return false;
        }

        try {
            $model = static::$resource::getModel();
        } catch (Throwable) {
            return false;
        }

        // 阻断3：请求期再按“当前面板是否真的注册了该 Resource”收紧白名单——
        // 生成期不再依赖面板，避免面板资源尚未 discover 时工具丢失；这里补上成员校验。
        if (! $this->resourceIsOnPanel()) {
            return false;
        }

        return $this->registrationAllows($actor, $model);
    }

    /**
     * 注册层权限：默认只要求 viewAny（对模型类）。写工具子类会在此基础上追加 create / update。
     *
     * 注意：参数是模型类名（class-string），不是模型实例——viewAny 正好期望类名；
     * 需要实例的 update 由写工具子类自行 new 出来。
     */
    protected function registrationAllows(Authenticatable $actor, string $modelClass): bool
    {
        try {
            return Gate::forUser($actor)->allows('viewAny', $modelClass);
        } catch (Throwable) {
            return false;
        }
    }

    public function resourceIsOnPanel(): bool
    {
        try {
            $panel = Filament::getCurrentPanel();

            if (! $panel instanceof Panel) {
                $panel = Filament::getPanel((string) config('cmf-agent.panel', 'admin'));
            }
        } catch (Throwable) {
            return false;
        }

        if (! $panel instanceof Panel) {
            return false;
        }

        try {
            return in_array(static::$resource, $panel->getResources(), true);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 取当前认证用户；缺失时抛 ToolRejection（在 HandlesToolResponses 层被脱敏为工具错误）。
     */
    protected function requireActor(): Authenticatable
    {
        // 调用期双重检查：即使令牌早于 exclude 配置下发，也在执行入口拒绝被排除的资源。
        if ($this->resourceIsExcluded() || (($this instanceof ResourceGetTool || $this instanceof ResourceUpdateTool) && ! $this->keyIsInteger())) {
            throw new ToolRejection('该资源未对 Agent 开放。');
        }

        // 非默认连接资源不开放任何写工具（create/update）：即使缓存了旧工具描述或旧授权，
        // 也在执行入口 fail closed，绝不进入业务写入或访问版本表。
        if ($this instanceof ResourceWriteTool && ! $this->resourceIsOnDefaultConnection()) {
            throw new ToolRejection('该资源不在默认数据库连接，Agent 写工具未开放（非默认连接仅支持 list/get）。');
        }

        $actor = auth()->user();

        if (! $actor instanceof Authenticatable) {
            throw new ToolRejection('未认证。');
        }

        return $actor;
    }

    /** 该资源是否被 resource_tools.exclude 排除（发现期与调用期共用同一判定）。 */
    public function resourceIsExcluded(): bool
    {
        $exclude = array_map('strval', (array) config('cmf-agent.resource_tools.exclude', []));

        return in_array(static::$resource, $exclude, true);
    }

    /** 首版只解析整数主键；字符串主键不开放 get/update。 */
    protected function resolveKeyValue(mixed $id): ?int
    {
        return $this->keyIsInteger() ? $this->strictPositiveInt($id) : null;
    }

    /** 模型主键是否为整数自增（决定主键解析与 schema 类型）。 */
    protected function keyIsInteger(): bool
    {
        try {
            $model = static::$resource::getEloquentQuery()->getModel();
        } catch (Throwable) {
            return false;
        }

        return (string) $model->getKeyType() === 'int';
    }

    private function strictPositiveInt(mixed $id): ?int
    {
        if (is_int($id)) {
            return $id > 0 ? $id : null;
        }

        if (! is_string($id)) {
            return null;
        }

        $trim = trim($id);

        if ($trim === '' || ! ctype_digit($trim)) {
            return null;
        }

        // 拒绝超出 int 范围的纯数字字符串（否则 (int) 会溢出成另一个整数）。
        $value = filter_var($trim, FILTER_VALIDATE_INT);

        if ($value === false || $value <= 0) {
            return null;
        }

        return $value;
    }

    /**
     * @return array<string, string>
     */
    protected function columns(): array
    {
        return $this->options()->columnsFor(static::$resource);
    }

    protected function slug(): string
    {
        return ResourceToolRegistry::slugFor(static::$resource);
    }

    /**
     * 该工具绑定的资源类（展示 slug 可能相同，但资源标识始终可靠，供测试/诊断使用）。
     *
     * @return class-string<\Filament\Resources\Resource>
     */
    public function resourceClass(): string
    {
        return static::$resource;
    }

    protected function label(): string
    {
        try {
            return (string) static::$resource::getModelLabel();
        } catch (Throwable) {
            return $this->slug();
        }
    }

    protected function pluralLabel(): string
    {
        try {
            return (string) static::$resource::getPluralModelLabel();
        } catch (Throwable) {
            return $this->label();
        }
    }

    /**
     * 把一条记录序列化为“列名 => 值”。敏感字段检查在**最终响应**统一执行（阻断2）：
     * 仅返回通过逐段检查的列，绝不因为某列是关系属性就整体放行。
     *
     * @return array<string, mixed>
     */
    protected function serialize(Model $record, ?array $allowedFields = null): array
    {
        $this->trustedRecordKey($record);

        // 阻断2（第五轮）：主键也走与普通字段相同的敏感字段检查与叶值归一化，
        // 避免声明在 $hidden / 硬禁名单中的自定义主键绕过约束直接进入响应。
        $keyName = (string) $record->getKeyName();
        [$keyAllowed, $keyValue] = $this->safeValue($record, $keyName);
        $keyIncluded = $allowedFields === null || isset($allowedFields[strtolower($keyName)]);
        $keyBypassed = $this->options()->columnsBypassHits($keyName);
        $row = ($keyAllowed && $keyIncluded && ! $keyBypassed) ? [$keyName => $keyValue] : [];

        foreach ($this->columns() as $attribute => $label) {
            $attribute = (string) $attribute;

            if ($attribute === '' || array_key_exists($attribute, $row)) {
                continue;
            }

            // 逐路径兜底：即使列清单构建阶段漏配，序列化最终出口也绝不输出 bypass 字段。
            if ($this->options()->columnsBypassHits($attribute)) {
                continue;
            }

            // 资源查询用了显式投影时，只输出投影覆盖的字段，避免投影之外的列
            // （如原投影未选的 status）被序列化泄露。
            if ($allowedFields !== null) {
                $first = strtolower(explode('.', $attribute)[0]);

                if (! isset($allowedFields[$first])) {
                    continue;
                }
            }

            [$allowed, $value] = $this->safeValue($record, $attribute);

            if ($allowed) {
                $row[$attribute] = $value;
            }
        }

        return $row;
    }

    /**
     * 沿字段路径逐级读取，并在每一级实际模型上检查敏感字段（含关联模型自身的 $hidden / 硬禁字段）。
     *
     * @return array{bool, mixed}
     */
    protected function safeValue(Model $record, string $path): array
    {
        if ($this->options()->columnsBypassHits($path)) {
            return [false, null];
        }

        $segments = explode('.', $path);
        $current = $record;
        $value = null;

        foreach ($segments as $index => $segment) {
            $segment = (string) $segment;

            if (! $current instanceof Model || $segment === '') {
                return [false, null];
            }

            if ($this->options()->isSensitiveSegment($segment, $current)) {
                return [false, null];
            }

            $value = $current->getAttribute($segment);

            if ($index !== count($segments) - 1) {
                $current = $value;
            }
        }

        return $this->normalizeLeaf($value);
    }

    /**
     * 阻断2：末段值只能是标量或 null。关联集合 / JSON cast / 访问器返回的对象或数组一律拒绝，
     * 避免整块结构化数据绕过逐段敏感字段检查进入最终响应。确需结构化字段时，请改用明确的子字段投影。
     *
     * @return array{bool, mixed}
     */
    private function normalizeLeaf(mixed $value): array
    {
        if ($value === null) {
            return [true, null];
        }

        if (is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return [true, $value];
        }

        if ($value instanceof \DateTimeInterface) {
            return [true, $value->format(\DateTimeInterface::ATOM)];
        }

        if ($value instanceof \BackedEnum) {
            return $this->normalizeLeaf($value->value);
        }

        if ($value instanceof \UnitEnum) {
            return [true, $value->name];
        }

        // 结构化对象（Eloquent 模型 / 集合 / JSON cast / Arrayable / JsonSerializable）一律拒绝：
        // Eloquent Model 实现了 __toString() 因而属于 Stringable，若不先拦截会把整个关联模型
        // toJson() 后当作叶值泄露。确需结构化字段时请改用明确的子字段投影。
        if ($value instanceof \Illuminate\Database\Eloquent\Model
            || $value instanceof \Illuminate\Contracts\Support\Arrayable
            || $value instanceof \JsonSerializable) {
            return [false, null];
        }

        // 阻断2（第五轮）：不再接受任意 Stringable —— 访问器返回的自定义值对象可借 __toString()
        // 把整块数据序列化为字符串，从而绕过逐段敏感字段检查。仅保留上面明确支持的日期/枚举等类型，
        // 其余 Stringable/对象一律要求显式子字段投影。
        return [false, null];
    }

    /**
     * 执行“带版本子查询”的读操作：版本表缺失（如未迁移）时 fail-closed 成可诊断错误，
     * 而不是把基础设施错误吞成通用「工具执行失败。」。写关闭（无版本子查询）时保留原始错误。
     */
    protected function guardVersionedRead(bool $includeVersion, callable $fn): mixed
    {
        try {
            return $fn();
        } catch (QueryException $e) {
            if ($includeVersion && str_contains($e->getMessage(), \Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE)) {
                throw new ToolRejection('并发版本存储不可用（请确认已执行 cmf-agent 迁移后重试）。');
            }

            throw $e;
        }
    }

    /**
     * 在资源查询上追加“版本列”，且绝不破坏资源已有的字段投影。
     *
     *  - 无显式投影（columns === null）：补默认列 table.* 后追加版本子查询；
     *  - 有显式投影：只追加版本子查询，绝不新增/覆盖其它列（保留投影别名与作用域）；
     *  - 显式投影未含主键：跳过版本子查询（version 回退 0），不报错。
     *
     * 返回是否已追加版本列。
     */
    protected function addVersionColumn(Builder $query, string $modelClass, bool $includeVersion): bool
    {
        $this->addTrustedIdentity($query);

        if (! $includeVersion) {
            return false;
        }

        $columns = $query->getQuery()->columns;
        $model = $query->getModel();
        $keyName = $model->getKeyName();
        $projected = $this->projectedFieldNames($columns, $query->getQuery()->getGrammar(), $query->getConnection()->getDriverName());

        // 仅在“完全没有显式投影”时补默认列；已有投影（含 table.* / select('*')）一律不新增 table.*，
        // 避免重复列覆盖资源自己做的脱敏投影（如 'public-title' AS title）。
        if ($columns === null) {
            $query->addSelect($model->getTable().'.*');
        }

        $keyIncluded = $projected === null || isset($projected[strtolower($keyName)]);

        if (! $keyIncluded) {
            return false;
        }

        $query->selectSub(
            $this->versionStore()->versionSubquery(
                $query->getConnection(),
                $modelClass,
                $model->qualifyColumn($keyName),
            ),
            '__agent_version',
        );

        return true;
    }

    /**
     * 解析资源查询显式投影，返回“输出顶层字段名集合”（小写）；无显式投影或含 * 时返回 null（表示全部）。
     *
     * @param  array<int, mixed>|null  $columns
     * @return array<string, true>|null
     */
    protected function projectedFieldNames(?array $columns, ?\Illuminate\Database\Grammar $grammar = null, ?string $driver = null): ?array
    {
        if ($columns === null) {
            return null;
        }

        $names = [];

        foreach ($columns as $column) {
            // 必须先把 Expression（DB::raw 等）按其 grammar 求值成 SQL 文本，Expression 无 __toString。
            if ($column instanceof \Illuminate\Contracts\Database\Query\Expression) {
                $column = $grammar !== null ? (string) $column->getValue($grammar) : '';
            }

            $sql = trim((string) $column);

            if ($sql === '') {
                continue;
            }

            foreach ($this->splitTopLevelColumnList($sql, $driver) as $segment) {
                $sql = trim($segment);

                if ($sql === '') {
                    continue;
                }

                if ($sql === '*') {
                    return null;
                }

                // 显式 AS 别名：'public-title' AS title / count(*) AS total
                if (preg_match('/\bas\s+[`"\[]?([a-zA-Z0-9_]+)[`"\]]?\s*$/i', $sql, $m) === 1) {
                    $names[strtolower($m[1])] = true;
                    continue;
                }

                // SQLite / MySQL 支持的隐式别名（无 AS）：'public-title' title / count(*) total。
                // 要求别名前有空白，避免把 table.column 误判成别名。
                if (preg_match('/\s+[`"\[]?([a-zA-Z0-9_]+)[`"\]]?\s*$/i', $sql, $m) === 1) {
                    $names[strtolower($m[1])] = true;
                    continue;
                }

                $parts = explode('.', preg_replace('/\s+.*$/', '', $sql) ?? $sql);
                $leaf = trim((string) end($parts), "`\"[] ");

                if ($leaf === '*') {
                    return null;
                }

                if ($leaf !== '') {
                    $names[strtolower($leaf)] = true;
                }
            }
        }

        return $names;
    }

    /**
     * 按顶层逗号切分一条投影 SQL，忽略括号内（函数参数）与引号/标识符内的逗号。
     *
     * @return array<int, string>
     */
    private function splitTopLevelColumnList(string $sql, ?string $driver = null): array
    {
        $close = ["'" => "'", '"' => '"', '`' => '`', '[' => ']'];
        $segments = [];
        $current = '';
        $depth = 0;
        $len = strlen($sql);
        $quoteClose = null;
        // SQLite 字符串字面量不使用反斜杠转义（用双写单引号 '' 表示单引号）；MySQL 等方言反斜杠是转义符。
        $backslashEscapes = $driver === null || ! in_array(strtolower((string) $driver), ['sqlite', 'sqlite3'], true);

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($quoteClose !== null) {
                $current .= $ch;

                if ($backslashEscapes && $ch === chr(92) && $i + 1 < $len) {
                    $current .= $sql[++$i];
                } elseif ($ch === $quoteClose) {
                    // SQL 双写引号/括号转义（'' "" `` ]]）。
                    if ($i + 1 < $len && $sql[$i + 1] === $quoteClose) {
                        $current .= $sql[++$i];
                    } else {
                        $quoteClose = null;
                    }
                }

                continue;
            }

            if (isset($close[$ch])) {
                $quoteClose = $close[$ch];
                $current .= $ch;
            } elseif ($ch === '(') {
                $depth++;
                $current .= $ch;
            } elseif ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                $current .= $ch;
            } elseif ($ch === ',' && $depth === 0) {
                $segments[] = trim($current);
                $current = '';
            } else {
                $current .= $ch;
            }
        }

        $tail = trim($current);

        if ($tail !== '') {
            $segments[] = $tail;
        }

        return $segments;
    }

    /**
     * 以“实际查询返回的字段名”（hydrate 后模型的属性名）推导投影允许字段集合。
     *
     * 相比解析 SQL 文本，这一步天然兼容任意别名写法（AS / 隐式别名 / 函数表达式等），
     * 是投影校验的最终依据；排除内部版本列 __agent_version。返回小写键集合。
     *
     * @return array<string, true>
     */
    protected function projectedFieldNamesFromRecord(Model $record): array
    {
        $names = [];

        foreach (array_keys($record->getAttributes()) as $attribute) {
            $attribute = strtolower((string) $attribute);

            if ($attribute === '' || $attribute === '__agent_version' || $attribute === $this->identityAlias) {
                continue;
            }

            $names[$attribute] = true;
        }

        return $names;
    }

    /**
     * 资源列元数据按显式投影过滤（仅当有显式投影时）；无投影返回全部列。
     *
     * @param  array<string, true>|null  $allowedFields
     * @return array<string, string>
     */
    protected function filteredColumns(?array $allowedFields): array
    {
        $columns = $this->columns();

        if ($allowedFields === null) {
            return $columns;
        }

        $filtered = [];

        foreach ($columns as $attribute => $label) {
            $first = strtolower(explode('.', (string) $attribute)[0]);

            if (isset($allowedFields[$first])) {
                $filtered[$attribute] = $label;
            }
        }

        return $filtered;
    }

    /**
     * 写工具并发版本存储（独立于记录表，updated_at 保持真实时间）。
     */
    protected function versionStore(): \Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore
    {
        return new \Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore;
    }

    /**
     * 仅在写工具启用时才在 get/list 回传 version（只读部署默认关闭写工具，不引入对版本表的依赖）。
     */
    protected function versionIncluded(): bool
    {
        return $this->snapshotIncluded();
    }

    /**
     * 只有“默认连接 + 本资源启用了 update”才需要并发版本/快照：
     * 非默认连接资源不开放 update，list/get 保持只读，且绝不因其他资源开启写能力而访问版本表。
     */
    protected function snapshotIncluded(): bool
    {
        return (bool) config('cmf-agent.resource_tools.write_tools.enabled', false)
            && in_array('update', $this->options()->tools, true)
            && $this->resourceIsOnDefaultConnection();
    }

    protected function resourceIsOnDefaultConnection(): bool
    {
        try {
            $connection = static::$resource::getEloquentQuery()->getConnection()->getName();
        } catch (Throwable) {
            return false;
        }

        return $connection === DB::getDefaultConnection();
    }

    /** 当前记录的并发快照（规范化哈希）；调用方必须传入完整真实记录。 */
    protected function recordSnapshot(Model $record): ?string
    {
        return \Quansitech\Cmf\Agent\ResourceTools\Support\RecordSnapshot::for($record);
    }

    /**
     * 按已通过资源查询/权限校验的记录，在同一连接上重载“完整真实记录”用于并发快照。
     *
     * 资源查询可能带脱敏投影、计算列或显式 select：输出必须保留投影，但快照必须覆盖当前
     * 记录的全部原始字段。这里用无全局作用域、无投影的模型查询按主键重载；调用方已确认
     * 该主键在资源查询/权限范围内，因此这里只取同一记录，不扩大可见范围。
     * 缺主键、读不到或任何异常都返回 null，由调用方 fail-closed。
     */
    protected function fullRecordForSnapshot(Model $projected, mixed $key = null, bool $lock = false): ?Model
    {
        try {
            $key = $key ?? $projected->getKey();

            if (! is_int($key) && ! is_string($key)) {
                return null;
            }

            // 用 newModelQuery() 而非 newQueryWithoutScopes()：后者会附带模型默认
            // $with/$withCount，默认关联计数（{rel}_count）会混入 attributes 污染快照哈希，
            // 使“纯主表快照”不再与输出记录 / 写入锁内快照对齐。newModelQuery() 无全局作用域、
            // 无 $with、无 $withCount，得到纯主表完整记录（再加 setEagerLoads([]) 显式清空预加载）。
            $query = $projected->newModelQuery()->setEagerLoads([]);

            if ($lock) {
                $query->lockForUpdate();
            }

            $full = $query->whereKey($key)->first();

            return $full instanceof Model ? $full : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** 完整记录快照的便捷入口；无法可靠取得完整记录时返回 null（调用方必须保守拒绝）。 */
    protected function fullRecordSnapshot(Model $projected, mixed $key = null, bool $lock = false): ?string
    {
        $full = $this->fullRecordForSnapshot($projected, $key, $lock);

        return $full instanceof Model ? $this->recordSnapshot($full) : null;
    }

    /** 按主键从纯主表读取完整记录并生成快照；键非法/读不到/异常返回 null（fail-closed）。 */
    protected function fullSnapshotByKey(string $modelClass, mixed $key): ?string
    {
        if (! is_int($key) && ! is_string($key)) {
            return null;
        }

        return $this->fullRecordSnapshot(new $modelClass, $key);
    }

    /**
     * 批量读取多条完整记录快照，返回 [stringKey => ?string]。缺失/读不到/异常键值为 null（fail-closed）。
     * 用单条 SQL 取回当页完整记录，避免逐行 N+1 重载。$lock 为 true 时在调用方事务内加行锁，
     * 与输出投影读取共享同一受保护状态。
     *
     * @param  array<int|string>  $keys
     * @return array<string, ?string>
     */
    protected function fullSnapshotsByKeys(string $modelClass, array $keys, bool $lock = false): array
    {
        $wanted = [];

        foreach ($keys as $key) {
            if (is_int($key) || is_string($key)) {
                $wanted[(string) $key] = $key;
            }
        }

        $out = array_fill_keys(array_keys($wanted), null);

        if ($out === []) {
            return $out;
        }

        try {
            $probe = new $modelClass;
            $query = $probe->newModelQuery()->setEagerLoads([])->whereKey(array_values($wanted));

            if ($lock) {
                $query->lockForUpdate();
            }

            $rows = $query->get();

            foreach ($rows as $row) {
                $key = (string) $row->getKey();

                if (array_key_exists($key, $out)) {
                    $out[$key] = $this->recordSnapshot($row);
                }
            }
        } catch (Throwable) {
            // 保持全 null：任何异常都按“无法取得快照”处理，由调用方保守拒绝。
        }

        return $out;
    }

    /**
     * 比较两份“主键 => 快照”映射在键集合与取值上是否一致。
     * 两侧同为 null 视为“无变化证据”（该行本就无法取得快照，不会输出 snapshot）。
     *
     * @param  array<string, ?string>  $before
     * @param  array<string, ?string>  $after
     */
    protected function snapshotMapsDiffer(array $before, array $after): bool
    {
        if (count($before) !== count($after)) {
            return true;
        }

        foreach ($before as $key => $snapshot) {
            if (! array_key_exists($key, $after)) {
                return true;
            }

            $other = $after[$key];

            if ($snapshot === null || $other === null) {
                if ($snapshot === null && $other === null) {
                    continue;
                }

                return true;
            }

            if (! hash_equals($snapshot, $other)) {
                return true;
            }
        }

        return false;
    }

    protected function options(): ResourceToolOptions
    {
        return ResourceToolRegistry::optionsFor(static::$resource);
    }
}
