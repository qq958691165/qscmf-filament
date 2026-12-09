<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\ResourceTools;

use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Tables\Columns\Column;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 一个 Resource 对应的只读工具配置。
 *
 * 阻断1/阻断2 说明：
 *  - 输出列优先取宿主的显式 columns 配置；否则取 Resource 表格的可见列及其标签。
 *  - 默认列推导会**在真实的 HasTable 上下文（资源列表页）里**构建 Table 并读列：
 *    优先用资源列表页实例（这样 visibleOn()/依赖 livewire 的闭包与标签能得到真实求值），
 *    无列表页时退回最小可用 HasTable 替身；整表构建失败与单列求值失败分开处理。
 *  - 只接受“确实出现在 Resource 表格、当前可见、且能在模型上映射到真实列（或已定义关联）”的字段。
 *  - 每一级字段路径都要在对应的模型上通过 $hidden / $appends / 硬禁字段检查（见 pathAllowed()）。
 */
final class ResourceToolOptions
{
    /** per_page 硬上限，配置再大也压到 50。 */
    public const HARD_PER_PAGE_MAX = 50;

    private const DEFAULT_PER_PAGE = 20;

    /**
     * 任何情况下都不通过 MCP 输出的字段（密码等）。
     *
     * @var list<string>
     */
    private const DEFAULT_DENYLIST = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    /**
     * @param  list<string>  $tools
     * @param  array<string, string>  $explicitColumns
     * @param  list<string>  $allowedFilters
     */
    private function __construct(
        public readonly array $tools,
        public readonly array $explicitColumns,
        public readonly array $allowedFilters,
        public readonly array $columnsBypass,
        public readonly int $perPage,
        public readonly int $perPageMax,
        public readonly array $writeFields,
        public readonly array $writeFieldsInclude,
        public readonly array $lockedFields,
        public readonly array $lockedFieldsOnCreate,
        public readonly array $lockedFieldsOnUpdate,
        public readonly array $fieldDescriptions,
        private readonly array $raw,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config): self
    {
        $allowed = ['list', 'get'];

        if ((bool) config('cmf-agent.resource_tools.write_tools.enabled', false)) {
            $allowed[] = 'create';
            $allowed[] = 'update';
        }

        // 仅当 tools 键缺省时默认 list,get；显式 tools=[] 表示该资源不生成任何工具（绝不回落）。
        $rawTools = array_key_exists('tools', $config) ? (array) $config['tools'] : ['list', 'get'];

        $tools = array_values(array_filter(
            array_map('strval', $rawTools),
            static fn (string $tool): bool => in_array($tool, $allowed, true),
        ));

        $explicitColumns = [];

        foreach ((array) ($config['columns'] ?? []) as $name => $label) {
            if (is_string($name) && $name !== '') {
                $explicitColumns[$name] = is_string($label) ? $label : $name;
            }
        }

        // columns_bypass 先解析，供 allowed_filters 与后续所有出口统一排除（被 bypass 的字段不可过滤）。
        // 全局 resource_tools.columns_bypass 与资源级 columns_bypass 合并生效。
        $columnsBypass = array_values(array_unique(array_merge(
            self::stringList(config('cmf-agent.resource_tools.columns_bypass', [])),
            self::stringList($config['columns_bypass'] ?? []),
        )));

        $allowedFilters = [];

        foreach (self::stringList($config['allowed_filters'] ?? []) as $field) {
            if (self::pathHitsColumnsBypass($columnsBypass, $field)) {
                Log::warning("资源工具过滤字段 [{$field}] 命中 columns_bypass，已从 allowed_filters 移除。");

                continue;
            }

            $allowedFilters[] = $field;
        }

        // 分页上限取 min(硬上限 50, 全局 per_page_max, 资源级 per_page_max)。
        $globalMax = self::normalizePageMax(config('cmf-agent.resource_tools.per_page_max', self::HARD_PER_PAGE_MAX));
        $configuredMax = self::normalizePageMax($config['per_page_max'] ?? self::HARD_PER_PAGE_MAX);
        $perPageMax = min($configuredMax, $globalMax);

        $configuredPerPage = (int) ($config['per_page'] ?? self::DEFAULT_PER_PAGE);
        $perPage = min(self::clampPerPage($configuredPerPage), $perPageMax);

        // write_fields：按字段名把可写集合再收窄（空 = 不收窄）。用于把写能力进一步限定到
        // 少数几个字段，避免“整张表单都能写”。
        $writeFields = array_values(array_filter(
            array_map('strval', (array) ($config['write_fields'] ?? [])),
            static fn (string $field): bool => $field !== '',
        ));

        // write_fields_include：显式把若干“表单安全字段”加入可写集合，即使它不在后台表格的可见列里。
        // 只放宽“可见列”这一道门槛，其余 fail-closed 检查（表单安全组件、非敏感、非主键/时间戳、
        // 非 plain *_id、fillable 白名单、规则可解析）全部照旧。空 = 完全不放宽。
        $writeFieldsInclude = array_values(array_filter(
            array_map('strval', (array) ($config['write_fields_include'] ?? [])),
            static fn (string $field): bool => $field !== '',
        ));

        // locked_fields：任何写操作都不得写入的字段（仅约束写工具，list/get 的列与记录照常返回）。
        // locked_fields_on_create / locked_fields_on_update 按操作再叠加一层。
        $lockedFields = self::stringList($config['locked_fields'] ?? []);
        $lockedFieldsOnCreate = self::stringList($config['locked_fields_on_create'] ?? []);
        $lockedFieldsOnUpdate = self::stringList($config['locked_fields_on_update'] ?? []);

        // field_descriptions：注入 MCP inputSchema 的字段说明，优先级高于表单 helperText。
        $fieldDescriptions = [];

        foreach ((array) ($config['field_descriptions'] ?? []) as $field => $description) {
            if (is_string($field) && $field !== '' && is_string($description)) {
                $fieldDescriptions[$field] = $description;
            }
        }

        // 同一字段既被 locked 又被显式 include/白名单点名时 locked 永远优先；只记 warning，不抛错。
        $conflicts = array_unique(array_merge(
            array_intersect($lockedFields, $writeFieldsInclude),
            array_intersect($lockedFields, $writeFields),
        ));

        foreach ($conflicts as $field) {
            Log::warning("资源工具字段策略冲突：字段 [{$field}] 同时被 locked_fields 与 write_fields/include 配置，已按只读处理。");
        }

        return new self(
            $tools,
            $explicitColumns,
            $allowedFilters,
            $columnsBypass,
            $perPage,
            $perPageMax,
            $writeFields,
            $writeFieldsInclude,
            $lockedFields,
            $lockedFieldsOnCreate,
            $lockedFieldsOnUpdate,
            $fieldDescriptions,
            $config,
        );
    }

    /**
     * 配置里的字段名列表归一：只保留非空字符串。
     *
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        return array_values(array_filter(
            array_map('strval', (array) $value),
            static fn (string $field): bool => $field !== '',
        ));
    }

    /**
     * 该字段在当前写操作下是否被配置为只读。locked_fields 对所有写操作生效，
     * locked_fields_on_create / locked_fields_on_update 只对对应操作生效。
     */
    public function isLockedField(string $field, string $operation): bool
    {
        if ($field === '') {
            return false;
        }

        if (in_array($field, $this->lockedFields, true)) {
            return true;
        }

        $specific = $operation === 'update' ? $this->lockedFieldsOnUpdate : $this->lockedFieldsOnCreate;

        return in_array($field, $specific, true);
    }

    /**
     * 配置的字段说明（已清洗）；无配置返回 null，由调用方回退表单 helperText。
     */
    public function fieldDescription(string $field): ?string
    {
        return self::sanitizeDescription($this->fieldDescriptions[$field] ?? null);
    }

    /**
     * 字段说明统一清洗：去 HTML 标签、折叠空白、截断到 160 字；非字符串或空串视为无说明。
     */
    public static function sanitizeDescription(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = trim(strip_tags($value));
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        if ($text === '') {
            return null;
        }

        return function_exists('mb_substr') ? mb_substr($text, 0, 160) : substr($text, 0, 160);
    }

    /** 非法上限收紧到 1；两个上限独立规范化后才取最小值。 */
    private static function normalizePageMax(mixed $value): int
    {
        if (! is_int($value) && (! is_string($value) || ! ctype_digit($value))) {
            return 1;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return $parsed !== false && $parsed > 0 ? min($parsed, self::HARD_PER_PAGE_MAX) : 1;
    }

    private static function clampPerPage(int $value): int
    {
        $value = $value > 0 ? $value : self::DEFAULT_PER_PAGE;

        return max(1, min($value, self::HARD_PER_PAGE_MAX));
    }

    public function resolvePerPage(int $requested): int
    {
        $requested = $requested > 0 ? $requested : $this->perPage;

        return max(1, min($requested, $this->perPageMax));
    }

    /**
     * @return array<string, string> 列名 => 标签
     */
    public function columnsFor(string $resourceClass): array
    {
        if ($this->explicitColumns !== []) {
            return $this->withKeyColumn($this->sanitize($this->explicitColumns, $resourceClass, strict: false), $resourceClass);
        }

        return $this->withKeyColumn($this->tableColumns($resourceClass), $resourceClass);
    }

    /**
     * 从 Resource 的表格定义推导可见列与标签。
     *
     * 整张表无法初始化时返回空集（由 columnsFor() 回退到确定主键列）；某一列无法安全求值
     * （如 visibleOn()/依赖 livewire 的闭包抛错）只跳过该列，不影响其它列。
     *
     * @return array<string, string>
     */
    private function tableColumns(string $resourceClass): array
    {
        /** @var class-string<Resource> $resourceClass */
        $table = $this->buildTable($resourceClass);

        if ($table === null) {
            return [];
        }

        $columns = [];

        foreach ($table->getColumns() as $name => $column) {
            if (! $column instanceof Column) {
                continue;
            }

            if (! $this->columnIsVisible($column)) {
                continue;
            }

            $header = $name;

            try {
                $label = $column->getLabel();
                if (is_string($label) && $label !== '') {
                    $header = $label;
                }
            } catch (Throwable) {
                $header = $name;
            }

            // 只保留能在模型上映射到真实列（或已定义关联）的字段，避免把纯计算/合成列暴露出去。
            if ($this->isMappableColumn($name, $resourceClass)) {
                $columns[$name] = $header;
            }
        }

        return $this->sanitize($columns, $resourceClass, strict: false);
    }

    /**
     * 在真实的 HasTable 上下文里构建 Table 并填入资源列定义。
     *
     * 阻断1（第五轮）：优先复用真实列表页实例上“最终构建”的 Table —— 即 Filament 在
     * InteractsWithTable::bootedInteractsWithTable() 里执行 `$this->table($this->makeTable())`
     * 得到的对象，使列表页 table() 覆写里隐藏/调整的列被如实反映。
     *
     * 阻断1（第六轮，安全）：只要资源**声明了列表页**，就以该最终 Table 为唯一来源；一旦取不到
     * 最终 Table（页面初始化失败 / 无 table 属性），返回 null —— 由 columnsFor() 退化为“空默认列 +
     * 经敏感检查的主键”，绝不再回退资源级 configureTable()。否则页面级隐藏的字段会重新进入响应。
     * 资源级推导只用于**没有列表页**的资源。
     */
    private function buildTable(string $resourceClass): ?Table
    {
        // 第七轮（阻断1 收尾，安全）：区分“确认没有列表页”与“声明了列表页但无法解析”两种情况。
        // 只有前者才允许回退到资源级 configureTable()；后者（getPages() 抛异常 / index 类无法加载）
        // 一律只认页面最终表格，取不到就返回 null（空默认列 + 经敏感检查的主键），
        // 避免资源级定义中被页面隐藏的普通字段重新进入默认列。
        $declaresListPage = $this->declaresListPage($resourceClass);

        if ($declaresListPage === false) {
            return $this->buildResourceLevelTable($resourceClass);
        }

        $pageClass = $this->indexPageClass($resourceClass);

        if ($pageClass !== null) {
            // 资源声明了列表页：最终表格必须来自该页实例；拿不到就返回 null（空默认列 + 主键），
            // 不再退回资源级 configureTable()，否则页面级隐藏的字段会重新进入默认列。
            try {
                $page = app($pageClass);

                if ($page instanceof HasTable && method_exists($page, 'bootedInteractsWithTable')) {
                    try {
                        $page->bootedInteractsWithTable();
                    } catch (Throwable) {
                        // 组件级初始化可能依赖已挂载的 Livewire 上下文；$this->table 可能在抛出前已构建。
                    }

                    try {
                        $table = $page->getTable();

                        if ($table instanceof Table) {
                            return $table;
                        }
                    } catch (Throwable) {
                        // 未能取得页面最终表格。
                    }
                }
            } catch (Throwable) {
                // 列表页无法实例化（缺路由参数/租户等）。
            }
        }

        return null;
    }

    /**
     * 判定资源是否“声明了列表页（index）”。
     *
     * 三态返回：true=确认声明了 index 页（即使页面类无法加载）；false=getPages() 正常返回且明确
     * 不含 index（确认没有列表页，才允许资源级回退）；null=无法判定（如 getPages() 抛异常）。
     * 只有 false 才走资源级 configureTable()；true / null 一律只认页面最终表格（第七轮·阻断1）。
     */
    private function declaresListPage(string $resourceClass): ?bool
    {
        try {
            /** @var array<string, mixed> $pages */
            $pages = $resourceClass::getPages();
        } catch (Throwable) {
            return null;
        }

        if (! is_array($pages)) {
            return null;
        }

        if ($pages === []) {
            return false;
        }

        // 只要声明了 index（值可为 PageRegistration / 类名 / 其它可解析对象）即视为有列表页。
        return array_key_exists('index', $pages);
    }

    /**
     * 资源级推导：仅用于“确认没有列表页”的资源，按资源 table() 在 HasTable 上下文里构建默认列。
     */
    private function buildResourceLevelTable(string $resourceClass): ?Table
    {
        try {
            $livewire = $this->makeStandaloneHasTable();

            try {
                $table = Table::make($livewire);
            } catch (Throwable) {
                // 极少数环境 configure() 依赖更多组件上下文；退回仅走构造器（仍绑定 livewire）。
                $table = new Table($livewire);
            }

            $resourceClass::configureTable($table);

            return $table;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * 解析资源的列表页（index）类名。
     *
     * @return class-string|null
     */
    private function indexPageClass(string $resourceClass): ?string
    {
        try {
            /** @var array<string, mixed> $pages */
            $pages = $resourceClass::getPages();
        } catch (Throwable) {
            return null;
        }

        $page = $pages['index'] ?? null;

        if ($page instanceof PageRegistration) {
            $page = $page->getPage();
        } elseif (is_object($page) && method_exists($page, 'getPage')) {
            $page = $page->getPage();
        }

        return is_string($page) && class_exists($page) ? $page : null;
    }

    /**
     * 最小可用 HasTable 替身：复用 Filament 官方的 InteractsWithTable（与列表页同一实现），
     * 使依赖 livewire 的闭包/标签至少有真实的 HasTable 可用，而不是未初始化的裸 Table。
     */
    private function makeStandaloneHasTable(): HasTable
    {
        return new class extends \Livewire\Component implements HasTable {
            use \Filament\Tables\Concerns\InteractsWithTable;

            public function makeFilamentTranslatableContentDriver(): ?\Filament\Support\Contracts\TranslatableContentDriver
            {
                return null;
            }
        };
    }

    /**
     * 列在当前上下文是否可见：排除 hidden()/visible(false)，以及可切换但默认隐藏的列。
     * 任何求值异常（如依赖 livewire 的 visibleOn()）都按“该列无法安全解析”处理，跳过该列。
     */
    private function columnIsVisible(Column $column): bool
    {
        try {
            if (! $column->isVisible()) {
                return false;
            }

            if ($column->isToggleable() && $column->isToggledHiddenByDefault()) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    private function isMappableColumn(string $attribute, string $resourceClass): bool
    {
        if ($attribute === '') {
            return false;
        }

        $segments = explode('.', $attribute);
        $root = (string) $segments[0];

        try {
            $modelClass = $resourceClass::getModel();
            $model = new $modelClass;

            if ($model->isRelation($root)) {
                return true;
            }

            return $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), $root);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 该字段是否为模型表上的真实列（不含关联/访问器）。
     *
     * write_fields_include 放宽“可见列”门槛时只放行真实列；关联字段仍只能走后台表单。
     */
    public function isRealColumn(string $attribute, Model $model): bool
    {
        if ($attribute === '') {
            return false;
        }

        // 点路径（如关系字段 foo.bar）不是主模型标量列，一律不放行。
        if (str_contains($attribute, '.')) {
            return false;
        }

        $root = $attribute;

        try {
            if ($model->isRelation($root)) {
                return false;
            }

            return $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), $root);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, string>  $columns
     * @return array<string, string>
     */
    private function sanitize(array $columns, string $resourceClass, bool $strict): array
    {
        /** @var Model $root */
        $root = new ($resourceClass::getModel());
        $safe = [];

        foreach ($columns as $attribute => $label) {
            $attribute = (string) $attribute;

            if ($attribute === '') {
                continue;
            }

            $segments = explode('.', $attribute);
            $rootSegment = (string) $segments[0];

            if ($this->columnsBypassHits($attribute)) {
                continue;
            }

            if (! $strict && in_array($rootSegment, self::DEFAULT_DENYLIST, true)) {
                continue;
            }

            if (! $this->pathAllowed($segments, $root)) {
                continue;
            }

            $safe[$attribute] = $label;
        }

        return $safe;
    }

    /**
     * 逐段检查一条字段路径：每一级模型上都不能是 $hidden / $appends 之外的敏感字段，也不能是硬禁字段。
     * 无法解析的中间关联按“允许”处理（运行时 serialize() 会再次逐级拦截，不会泄露）。
     *
     * @param  list<string>  $segments
     */
    public function pathAllowed(array $segments, Model $root): bool
    {
        $current = $root;

        foreach ($segments as $index => $segment) {
            $segment = (string) $segment;

            if ($segment === '' || $this->isSensitiveSegment($segment, $current)) {
                return false;
            }

            if ($index === count($segments) - 1) {
                return true;
            }

            $related = $this->relatedModel($current, $segment);

            if (! $related instanceof Model) {
                // 中间层不是可解析、可检查的模型；交给运行时 serialize() 逐级拦截。
                return true;
            }

            $current = $related;
        }

        return true;
    }

    public function isSensitiveSegment(string $segment, Model $model): bool
    {
        if (in_array($segment, self::DEFAULT_DENYLIST, true)) {
            return true;
        }

        return in_array($segment, $model->getHidden(), true)
            || in_array($segment, $model->getAppends(), true);
    }

    private function relatedModel(Model $model, string $segment): ?Model
    {
        try {
            if (! method_exists($model, 'isRelation') || ! $model->isRelation($segment)) {
                return null;
            }

            $relation = $model->{$segment}();

            if (method_exists($relation, 'getRelated')) {
                $related = $relation->getRelated();

                return $related instanceof Model ? $related : null;
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * columns_bypass 命中判定：配置按点号分层，字段路径中任意连续一段与之相等即命中。
     * 大小写不敏感；用于 list/get 的列输出、serialize 最终响应以及写工具的可写集合/载荷。
     */
    public function columnsBypassHits(string $path): bool
    {
        return self::pathHitsColumnsBypass($this->columnsBypass, $path);
    }

    /**
     * 静态版本：供 allowed_filters 解析等静态上下文复用同一命中规则。
     *
     * @param  list<string>  $bypassList
     */
    public static function pathHitsColumnsBypass(array $bypassList, string $path): bool
    {
        if ($bypassList === []) {
            return false;
        }

        $segments = array_values(array_filter(array_map('strtolower', explode('.', $path)), static fn (string $s): bool => $s !== ''));

        if ($segments === []) {
            return false;
        }

        foreach ($bypassList as $bypass) {
            $needle = array_values(array_filter(array_map('strtolower', explode('.', (string) $bypass)), static fn (string $s): bool => $s !== ''));
            $n = count($needle);

            if ($n === 0) {
                continue;
            }

            $m = count($segments);

            for ($i = 0; $i + $n <= $m; $i++) {
                $match = true;

                for ($j = 0; $j < $n; $j++) {
                    if ($segments[$i + $j] !== $needle[$j]) {
                        $match = false;
                        break;
                    }
                }

                if ($match) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 统一补主键列：保证“无表格/无显式列”的资源也有确定、非空、且与记录一致的 id 列，
     * 不会出现“列清单为空但记录仍带 id”的不一致。
     *
     * @param  array<string, string>  $columns
     * @return array<string, string>
     */
    private function withKeyColumn(array $columns, string $resourceClass): array
    {
        try {
            /** @var Model $model */
            $model = new ($resourceClass::getModel());
        } catch (Throwable) {
            // 无法解析模型时不补主键，交由调用方在无主键列时降级处理。
            return $columns;
        }

        $keyName = $model->getKeyName() ?: 'id';

        // 阻断2（第五轮）：主键同样要过敏感字段检查——声明在 $hidden / $appends / 硬禁名单中的
        // 自定义主键不得被无条件补回列清单，否则会绕过逐段检查直接进入最终响应。
        if ($keyName === '' || $this->columnsBypassHits($keyName) || $this->isSensitiveSegment($keyName, $model)) {
            return $columns;
        }

        if (! array_key_exists($keyName, $columns)) {
            $columns = [$keyName => 'ID'] + $columns;
        }

        return $columns;
    }
}
