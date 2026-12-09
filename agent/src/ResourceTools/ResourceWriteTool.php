<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\ResourceTools;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Quansitech\Cmf\Agent\ResourceTools\Support\FormFieldInspector;
use Quansitech\Cmf\Agent\ToolRejection;
use Throwable;

/**
 * 资源写工具（create / update）的共同父类。
 *
 * 与只读的 ResourceListTool / ResourceGetTool 不同，本类**故意不带** #[IsReadOnly] 注解：
 *  - Packstub 会据此把它自动包进 ApprovableTool，聊天侧每次写入都要人工审批；
 *  - MCP 侧没有“逐次弹窗审批”的概念，护栏由 write 能力 + tool:{name} 逐工具授权 +
 *    资源/记录级 Gate + 事务并发控制共同承担。
 *
 * 权限三层：
 *  - 角色层：$ability = 'write'（令牌/角色没有写能力即整类不注册）；
 *  - 注册层：registrationAllows() 除 viewAny 外再校验 create / update（对模型类）；
 *  - 执行层：execute 内再按模型类/记录校验 create / update，拒绝即抛 ToolRejection。
 *
 * 记录级授权：更新在读取旧值前校验当前面板 + 记录 view + update；预览同样在读旧值前校验，
 * 无权限时返回空（不泄露旧值）。写后回显必须走资源查询约束并按 view 决定是否回显，
 * 顶层 id 与 record 使用同一套主键可见性规则（敏感/隐藏主键不泄露）。
 */
abstract class ResourceWriteTool extends ResourceAgentTool
{
    /** 角色层：没有写能力的人不注册任何写工具。 */
    protected ?string $ability = 'write';

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $writableFieldsCache = [];

    abstract protected function operation(): string;

    public function schema(JsonSchema $schema): array
    {
        $properties = [];

        foreach ($this->writableFields() as $name => $field) {
            $properties[$name] = $this->propertyFor($schema, $field);
        }

        if ($this->operation() === 'update') {
            $idType = $schema->integer()->min(1);
            $properties = ['id' => $idType->required()] + $properties;
            $properties['expected_updated_at'] = $schema->string()
                ->nullable()
                ->title('期望的最后更新时间（ISO8601，可选真实时间强校验）');
            $properties['expected_version'] = $schema->integer()
                ->min(0)
                ->nullable()
                ->title('期望的并发版本（可选，来自上次读取的 version，用于乐观锁）');
            $properties['expected_snapshot'] = $schema->string()
                ->required()
                ->title('调用方读取时的记录快照（必填，来自 get/list 的 snapshot，用于检测任何非 Agent 写入）');
        }

        return $properties;
    }

    /**
     * 注册层：写工具额外要求对模型类拥有 create / update 能力。
     */
    protected function registrationAllows(Authenticatable $actor, string $modelClass): bool
    {
        if (! parent::registrationAllows($actor, $modelClass)) {
            return false;
        }

        try {
            if ($this->operation() === 'create') {
                return Gate::forUser($actor)->allows('create', $modelClass);
            }

            // update 的 Policy 签名通常吃一个（未持久化的）模型实例；个别自定义 Policy 可能依赖
            // 记录字段，new 出来的空实例取不到会抛异常——一律 catch 后判无权，避免注册期 500。
            return Gate::forUser($actor)->allows('update', new $modelClass);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * MCP 侧护栏：宽令牌（未逐工具点名）不得调用写工具。
     *
     * 聊天路径没有令牌（accessToken() 为 null），审批由 ApprovableTool 承担，故放行。
     */
    public function tokenRefusal(): ?string
    {
        $refusal = parent::tokenRefusal();

        if ($refusal !== null) {
            return $refusal;
        }

        if (! (bool) config('cmf-agent.resource_tools.write_tools.require_explicit_scope', true)) {
            return null;
        }

        $token = static::accessToken();

        if ($token === null) {
            return null;
        }

        if (! static::tokenIsScoped($token)) {
            return '该写工具需要逐工具授权的令牌（tool:{name}），未限定工具范围的令牌不得调用写工具。';
        }

        return null;
    }

    protected function execute(Request $request): array
    {
        // 非默认连接资源仅只读：旧缓存描述、旧授权或伪造工具名到达执行入口时，
        // 必须在进入任何业务写入/事务之前拒绝，且不访问版本表（fail closed）。
        $this->assertWritableConnection();

        return $this->operation() === 'create'
            ? $this->executeCreate($request)
            : $this->executeUpdate($request);
    }

    /** 非默认连接资源只读：写工具一律 fail closed（不进入业务写入、不访问版本表）。 */
    private function assertWritableConnection(): void
    {
        if (! $this->resourceIsOnDefaultConnection()) {
            throw new ToolRejection('该资源不在默认数据库连接，Agent 写工具未开放（非默认连接仅支持 list/get）。');
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function executeCreate(Request $request): array
    {
        $actor = $this->requireActor();
        $modelClass = static::$resource::getModel();

        if (Gate::forUser($actor)->denies('create', $modelClass)) {
            throw new ToolRejection('无权创建该资源。');
        }

        // 使用“实际要保存的模型”的连接开事务，保证构建/校验/保存/回显与落库在同一连接/事务。
        $instance = $this->modelInstance();
        $connection = $instance->getConnection()->getName();

        return $this->guardQuery(fn (): array => DB::connection($connection)->transaction(function () use ($request, $actor, $instance): array {
            $data = $this->payload($request, null);

            // 零可写字段的资源不得凭空创建空记录（fail-closed）：即使载荷为空也拒绝。
            // 放在 payload 之后，保证“提交了不可写字段”仍优先给出精确的字段级拒绝信息。
            if (array_keys($this->writableFields(null)) === []) {
                throw new ToolRejection('该资源没有可写字段，无法创建。');
            }

            $this->assertRequiredPresent($data);

            $instance->fill($data);
            $this->assertDirtyWithinWhitelist($instance, array_keys($this->writableFields(null)));

            if ($instance->save() === false) {
                throw new ToolRejection('保存失败。');
            }

            // 新建成功后初始化并发版本（0 → 1），让后续 get/list 与 update 有可对齐的版本令牌。
            $this->versionStore()->verifyAndBump($instance, null);

            // 回显只认“资源查询命中且通过 view”的结果；查不到绝不回退内存模型（否则绕过查询范围）。
            $fresh = static::$resource::getEloquentQuery()->find($instance->getKey());

            return $this->buildWriteResponse($actor, $instance, $fresh instanceof Model ? $fresh : null, null);
        }));
    }

    /**
     * @return array<string, mixed>
     */
    protected function executeUpdate(Request $request): array
    {
        $actor = $this->requireActor();
        $modelClass = static::$resource::getModel();

        if (Gate::forUser($actor)->denies('update', new $modelClass)) {
            throw new ToolRejection('无权修改该资源。');
        }

        $id = $this->resolveKeyValue($request->get('id'));

        if ($id === null) {
            throw new ToolRejection($this->keyIsInteger()
                ? '参数 id 必须是正整数。'
                : '参数 id 格式不合法（字符串主键仅限安全白名单形态）。');
        }

        // 并发条件只接受 null 或合法 ISO 8601 字符串；数组/数字等一律拒绝，绝不退化成“无并发条件”。
        $rawExpected = $request->get('expected_updated_at');

        if ($rawExpected === null) {
            $expected = null;
        } elseif (! is_string($rawExpected)) {
            throw new ToolRejection('并发条件 expected_updated_at 必须是合法的 ISO 8601 时间戳。');
        } else {
            $expected = trim($rawExpected);

            // 只有参数省略或显式 null 才跳过并发检查；空串/纯空白一律拒绝，绝不退化成“无并发条件”。
            if ($expected === '') {
                throw new ToolRejection('并发条件 expected_updated_at 必须是合法的 ISO 8601 时间戳。');
            }
        }

        // 并发主令牌：expected_version（整数，来自上次读取的 version）。省略/null 表示不做版本并发检查，
        // 但仍可用 expected_updated_at 做真实时间的强校验（可选，不再作为唯一并发依据）。
        $rawVersion = $request->get('expected_version');
        $expectedVersion = null;

        if ($rawVersion !== null) {
            if (is_int($rawVersion) && $rawVersion >= 0) {
                $expectedVersion = $rawVersion;
            } elseif (is_string($rawVersion) && $rawVersion !== '' && ctype_digit(trim($rawVersion))) {
                $expectedVersion = (int) trim($rawVersion);
            } else {
                throw new ToolRejection('并发条件 expected_version 必须是 ≥0 的整数。');
            }
        }

        // 调用方读取时的记录快照（并发主令牌）：普通 Filament / Eloquent / 队列写入不会推进版本表，
        // 只有该快照能在记录锁内检测到它们。缺失或格式非法一律拒绝，绝不退化成“无并发条件”。
        $rawSnapshot = $request->get('expected_snapshot');

        if (! is_string($rawSnapshot) || ! \Quansitech\Cmf\Agent\ResourceTools\Support\RecordSnapshot::isValid(trim($rawSnapshot))) {
            throw new ToolRejection('并发条件 expected_snapshot 缺失或格式不合法，请先通过 get/list 读取后再更新。');
        }

        $expectedSnapshot = trim($rawSnapshot);

        // 从同一资源查询取连接，并在该连接上开事务 + 行锁，避免查询/锁与事务跨连接分离。
        $query = static::$resource::getEloquentQuery();
        $connection = $query->getConnection()->getName();

        return DB::connection($connection)->transaction(function () use ($request, $actor, $id, $expected, $expectedVersion, $expectedSnapshot): array {
            // 先在资源查询的作用域/投影内锁定目标，确认记录仍在可见范围内；
            // 再在同一事务/连接上按主键重载无投影的完整记录用于快照与写入。
            //
            // 作用域必须只应用一次并固化后再注入内部真实主键：全局作用域里的 select()/selectRaw()
            // （如 `selectRaw('quantity as id, title')`）在查询执行时才生效，未固化时注入的
            // 真实主键列会被覆盖，身份检查退化成信任投影主键（评审反例）。
            $scoped = $this->finalScopedQuery(static::$resource::getEloquentQuery());
            $scopedRecord = $scoped->lockForUpdate()->find($id);

            if (! $scopedRecord instanceof Model) {
                throw new ToolRejection('记录不存在或无权访问。');
            }

            $this->trustedRecordKey($scopedRecord);
            $record = $this->fullRecordForSnapshot($scopedRecord, $id, true);

            if (! $record instanceof Model) {
                throw new ToolRejection('无法读取完整记录快照，已保守拒绝更新。');
            }

            if (! $this->resourceIsOnPanel()) {
                throw new ToolRejection('无权访问该资源。');
            }

            // 读取旧值之前先做记录级授权：无 view 视为无权访问（不泄露记录存在性）。
            if (Gate::forUser($actor)->denies('view', $record)) {
                throw new ToolRejection('记录不存在或无权访问。');
            }

            if (Gate::forUser($actor)->denies('update', $record)) {
                throw new ToolRejection('无权修改该记录。');
            }

            // 记录锁内比较调用方读取时的快照与当前完整记录状态：任何非 Agent 写入只要改变了业务字段，
            // 旧快照必然冲突；快照无法计算时保守拒绝。
            $currentSnapshot = $this->recordSnapshot($record);

            if ($currentSnapshot === null) {
                throw new ToolRejection('无法计算记录快照，已保守拒绝更新。');
            }

            if (! hash_equals($expectedSnapshot, $currentSnapshot)) {
                throw new ToolRejection('记录已被他人修改，请重新读取后再试。');
            }

            // 并发校验优先级：expected_version（整数令牌，推荐）为主；expected_updated_at 仅作可选真实时间强校验。
            $currentVersion = $this->versionStore()->current($record);

            // 逐一校验调用方提供的每个并发条件：给了版本必校验版本，给了 expected_updated_at 必校验时间；
            // 两者都给则都必须通过，绝不因一个通过而忽略另一个。都不给才跳过。
            if ($expectedVersion !== null && $expectedVersion !== $currentVersion) {
                throw new ToolRejection('记录已被他人修改，请重新读取后再试。');
            }

            if ($expected !== null) {
                $this->assertExpectedVersion($record, $expected);
            }

            // 可写集合按“实际操作 + 当前记录”计算（用于校验与脏字段检查的允许集合）。
            $allowed = array_keys($this->writableFields($record));
            $data = $this->payload($request, $record, ['id', 'expected_updated_at', 'expected_snapshot', 'expected_version']);

            $record->fill($data);
            $this->assertDirtyWithinWhitelist($record, $allowed);

            $dirty = array_keys($record->getDirty());

            // 无任何实际字段变更（例如只传 id）：不保存、不推进版本、不改 updated_at，直接返回 changed=[]。
            if ($dirty === []) {
                $unchangedFresh = $this->finalScopedQuery(static::$resource::getEloquentQuery())->find($id);
                $unchangedFresh = $unchangedFresh instanceof Model ? $unchangedFresh : null;

                if ($unchangedFresh instanceof Model) {
                    // 写后回显的身份必须可证明：投影拿不到内部主键时保守拒绝，不信任投影 getKey()。
                    $this->trustedRecordKey($unchangedFresh, true);
                }

                return $this->buildWriteResponse($actor, $record, $unchangedFresh, []);
            }

            $before = [];

            foreach ($dirty as $attribute) {
                $before[$attribute] = $record->getOriginal($attribute);
            }

            // 事务内 lockForUpdate 读并 +1：每次有效写入版本严格递增（即使同一秒），让第二次拿旧版本必冲突；
            // updated_at 由 Eloquent 设为真实写入时刻，绝不推进到未来、也不随连续写入漂移。
            $this->versionStore()->verifyAndBump($record, $expectedVersion);

            if ($record->save() === false) {
                throw new ToolRejection('保存失败。');
            }

            // 回显只认资源查询命中且通过 view 的结果；查不到时不回退内存模型，也不泄露 changed.after。
            // 与入口同样固化作用域后再取：写后回显的身份必须由内部真实主键证明。
            $fresh = $this->finalScopedQuery(static::$resource::getEloquentQuery())->find($id);
            $fresh = $fresh instanceof Model ? $fresh : null;

            if ($fresh instanceof Model) {
                $this->trustedRecordKey($fresh, true);
            }

            // 先校验写后记录的 view 权限，再决定是否读取/回显 after：
            // 记录仍在资源查询范围内、但更新后的状态使 Policy 拒绝查看时，after 必须一并省略，避免泄露新值。
            $viewable = false;

            if ($fresh instanceof Model) {
                try {
                    $viewable = Gate::forUser($actor)->allows('view', $fresh);
                } catch (Throwable) {
                    $viewable = false;
                }
            }

            $changed = [];

            foreach ($dirty as $attribute) {
                if ($this->options()->columnsBypassHits($attribute)) {
                    continue;
                }

                $pair = ['before' => $this->presentValue($before[$attribute] ?? null)];

                if ($viewable && $fresh instanceof Model) {
                    $pair['after'] = $this->presentValue($fresh->getAttribute($attribute));
                }

                $changed[$attribute] = $pair;
            }

            return $this->buildWriteResponse($actor, $record, $fresh, $changed);
        });
    }

    /**
     * 写后响应：顶层 id 与 record 使用同一套主键可见性规则；record 仅在拥有 view 权限时回显。
     *
     * @param  array<string, array{before: mixed, after: mixed}>|null  $changed
     * @return array<string, mixed>
     */
    private function buildWriteResponse(Authenticatable $actor, Model $written, ?Model $fresh, ?array $changed): array
    {
        $keyName = (string) $written->getKeyName();
        [$keyAllowed, $keyValue] = $this->safeValue($written, $keyName);

        $response = [
            'resource' => $this->slug(),
            'id' => $keyAllowed ? $keyValue : null,
        ];

        if ($keyAllowed && $this->resourceIsOnDefaultConnection()) {
            $response['version'] = $this->versionStore()->current($written);
        }

        if ($this->snapshotIncluded()) {
            // 写后回传的快照必须与 get/list/update 使用同一套“完整真实记录”输入，
            // 不能受资源查询投影影响；$written 携带写入连接与其主键。
            $snapshot = $this->fullRecordSnapshot($written);

            if ($snapshot !== null) {
                $response['snapshot'] = $snapshot;
            }
        }

        // 写后记录不在资源查询范围内（软删/租户/全局 scope 等）：只回写入状态，
        // 绝不回退内存模型、不回显 record、不泄露 changed.after。
        if (! $fresh instanceof Model) {
            $response['saved'] = true;

            if ($changed !== null) {
                $collapsed = [];

                foreach ($changed as $attribute => $pair) {
                    $collapsed[$attribute] = ['before' => $pair['before'] ?? null];
                }

                $response['changed'] = $collapsed;
            }

            return $response;
        }

        $mayView = false;

        try {
            $mayView = Gate::forUser($actor)->allows('view', $fresh);
        } catch (Throwable) {
            $mayView = false;
        }

        if ($changed !== null) {
            $response['changed'] = $changed;
        }

        $response['record'] = $mayView ? $this->serialize($fresh) : null;

        return $response;
    }

    /**
     * 校验并收集写入载荷：先做字段名白名单/敏感/关系拦截，再按组件校验规则（含类型/长度/unique）校验。
     *
     * @param  ?Model  $record  当前记录（update 时提供；用于操作+记录上下文与 unique 忽略当前记录）
     * @param  list<string>  $ignore  额外忽略的顶层参数（如 update 的 id / expected_updated_at）
     * @return array<string, mixed>
     */
    protected function payload(Request $request, ?Model $record = null, array $ignore = []): array
    {
        $fields = $this->writableFields($record);
        $allNames = FormFieldInspector::allFieldNames(static::$resource, $this->formOperation(), $record);
        $instance = $record instanceof Model ? $record : $this->modelInstance();
        $input = $request->all();

        if (! is_array($input)) {
            $input = [];
        }

        foreach (array_keys($input) as $key) {
            $key = (string) $key;

            // 显式 locked 字段优先于一切白名单判断，给出精确拒绝信息。
            if ($this->options()->isLockedField($key, $this->operation())) {
                throw new ToolRejection("字段 [{$key}] 已被配置为只读，不能通过 Agent 修改。");
            }

            if (in_array($key, $ignore, true) || isset($fields[$key])) {
                continue;
            }

            if (in_array($key, $allNames, true) || str_ends_with($key, '_id') || $this->options()->columnsBypassHits($key) || $this->options()->isSensitiveSegment($key, $instance)) {
                throw new ToolRejection("字段 [{$key}] 需在后台表单中修改。");
            }

            throw new ToolRejection("字段 [{$key}] 不在可写白名单内。");
        }

        $rules = [];

        foreach ($fields as $name => $field) {
            // 规则无法可靠解析的字段绝不退化成 required/nullable 放行。
            if (($field['rules_ok'] ?? true) !== true) {
                continue;
            }

            $rule = [$field['required'] ? 'required' : 'nullable'];

            // 服务器端强制类型，不依赖组件规则是否声明。
            $rule[] = match ($field['type']) {
                'integer' => 'integer',
                'number' => 'numeric',
                'boolean' => 'boolean',
                default => 'string',
            };

            if (is_int($field['max_length']) && $field['max_length'] > 0) {
                $rule[] = 'max:'.$field['max_length'];
            }

            foreach ((array) $field['rules'] as $componentRule) {
                $rule[] = $componentRule;
            }

            $rules[$name] = $this->dedupeRules($rule);
        }

        // 空白值契约（必须在校验前归一，否则 Laravel 会跳过空白串上的非隐式规则导致非法值落库）：
        //  - 单选 Select：required 由 required 规则拒绝；可选字段的空白串/纯空白归一为 null
        //    （Rule::in 属非隐式规则，Laravel 会跳过空串/纯空白值）。
        //  - 非文本字段（integer/number/boolean/date 等）：空白串/纯空白一律按可空契约归一为 null
        //    （integer/number/boolean 均非隐式规则，空白串会被原样落库：SQLite 存 TEXT、按 cast 回显成 0/''）。
        //  - 文本字段（string，非 select）：保留原样，空串在文本字段上是合法值。
        $data = $input;

        foreach ($fields as $name => $field) {
            if (! array_key_exists($name, $data)) {
                continue;
            }

            $value = $data[$name];

            if (! is_string($value) || trim($value) !== '') {
                continue;
            }

            if (! $this->isBlankNormalizableField($field)) {
                continue;
            }

            $data[$name] = null;
        }

        if ($this->operation() === 'update') {
            // 部分更新：只校验本次提交的字段。
            $rules = array_intersect_key($rules, $data);
        }

        if ($rules === []) {
            return [];
        }

        // 用归一后的数据构建校验器（与 MCP Request::validate 同一 Validator，仅数据源换成 $data）。
        return Validator::make($data, $rules)->validate();
    }

    /**
     * 去重规则：仅对字符串规则去重，对象规则（如 Rule::unique）原样保留。
     *
     * @param  array<int|string, mixed>  $rules
     * @return array<int|string, mixed>
     */
    private function dedupeRules(array $rules): array
    {
        $seen = [];
        $result = [];

        foreach ($rules as $rule) {
            if (is_string($rule)) {
                if (isset($seen[$rule])) {
                    continue;
                }

                $seen[$rule] = true;
            }

            $result[] = $rule;
        }

        return $result;
    }

    /**
     * 空白字符串是否需要按可空契约归一为 null：单选、非文本类型以及日期类字段。
     *
     * @param  array<string, mixed>  $field
     */
    private function isBlankNormalizableField(array $field): bool
    {
        if (! empty($field['select'])) {
            return true;
        }

        if (($field['type'] ?? 'string') !== 'string') {
            return true;
        }

        foreach ((array) ($field['rules'] ?? []) as $rule) {
            if (! is_string($rule)) {
                continue;
            }

            $normalized = strtolower(trim($rule));

            if ($normalized === 'date' || $normalized === 'datetime'
                || str_starts_with($normalized, 'date_format:') || str_starts_with($normalized, 'date:')) {
                return true;
            }
        }

        return false;
    }

    /**
     * 只允许写入白名单内字段：fill() 后若出现白名单外的脏字段（访问器/修改器带出的），整笔拒绝。
     *
     * @param  list<string>  $allowed
     */
    protected function assertDirtyWithinWhitelist(Model $instance, array $allowed): void
    {
        foreach (array_keys($instance->getDirty()) as $attribute) {
            if (! in_array((string) $attribute, $allowed, true)) {
                throw new ToolRejection("字段 [{$attribute}] 不在可写白名单内。");
            }
        }
    }

    /**
     * 表单解析用的 Filament 操作名：更新页在 Filament 中是 edit（不是 update），
     * 否则 disabledOn('edit') / hiddenOn('edit') 等条件不会按编辑页生效。
     */
    private function formOperation(): string
    {
        return $this->operation() === 'update' ? 'edit' : 'create';
    }

    /**
     * 可写字段 = 安全表单字段 ∩ 阶段1 可见列 ∩ 模型可赋值字段，再按 write_fields 收窄。
     *
     * @return array<string, array<string, mixed>>
     */
    protected function writableFields(?Model $record = null): array
    {
        // 判定依赖“用户 / 租户 / 记录当前状态”，缓存键必须带上这些维度，且只在本工具实例（本次调用）内复用。
        $userKey = auth()->check() ? (string) auth()->id() : 'guest';
        $recordState = null;

        if ($record instanceof Model) {
            $updatedAt = $record->getAttribute('updated_at');
            $recordState = $updatedAt instanceof \DateTimeInterface ? $updatedAt->format('c') : (string) ($updatedAt ?? '');
        }

        $recordKey = $record instanceof Model
            ? $record::class.':'.$record->getKey().':'.$recordState
            : 'null';
        $cacheKey = $this->formOperation().'|'.$userKey.'|'.$recordKey;

        if (isset($this->writableFieldsCache[$cacheKey])) {
            return $this->writableFieldsCache[$cacheKey];
        }

        $instance = $record instanceof Model ? $record : $this->modelInstance();
        $fillable = $instance->getFillable();
        $keyName = (string) $instance->getKeyName();

        $columns = $this->columns();
        $columnNames = array_map('strval', array_keys($columns));

        $writeFields = $this->options()->writeFields;
        $writeFieldsInclude = $this->options()->writeFieldsInclude;

        $fields = [];

        foreach (FormFieldInspector::safeFields(static::$resource, $this->formOperation(), $record) as $name => $descriptor) {
            // 规则无法可靠解析的字段视为不可写。
            if (($descriptor['rules_ok'] ?? true) !== true) {
                continue;
            }

            if ($this->options()->isSensitiveSegment($name, $instance)) {
                continue;
            }

            // columns_bypass 字段永不可写（即便通过 write_fields_include 放宽了可见列门槛）。
            if ($this->options()->columnsBypassHits($name)) {
                continue;
            }

            // locked 字段不进可写集合：schema 不暴露、载荷按只读拒绝，读取侧完全不受影响。
            if ($this->options()->isLockedField($name, $this->operation())) {
                continue;
            }

            if (in_array($name, ['id', $keyName, 'created_at', 'updated_at'], true)) {
                continue;
            }

            // 外键只接受安全单选 Select 显式声明的字段；普通输入声明的 *_id 不进白名单。
            if (str_ends_with($name, '_id') && empty($descriptor['select'])) {
                continue;
            }

            // 可见列门槛：默认必须命中后台表格的可见列（可见列为空或只剩主键时零可写，绝不退回全量）。
            // 唯一放宽路径是 write_fields_include 显式点名的字段，且该字段必须是模型上的真实列
            // （关联/访问器一律不放行），其余 fail-closed 检查继续生效。
            if (! in_array($name, $columnNames, true)
                && (! in_array($name, $writeFieldsInclude, true) || ! $this->options()->isRealColumn($name, $instance))) {
                continue;
            }

            // 字段交集（fail-closed）：
            //  - 必须命中 getFillable()；getFillable() 为空时默认零可写字段，
            //    绝不退回 isFillable()（$guarded=[] 时 isFillable 对任意字段为真，会放大可写面）。
            //  - 唯一例外：模型明确 unguarded、字段可 fill，且显式 write_fields 点名。
            if ($fillable === []) {
                if ($instance->getGuarded() !== [] || ! $instance->isFillable($name)
                    || $writeFields === [] || ! in_array($name, $writeFields, true)) {
                    continue;
                }
            } else {
                if (! in_array($name, $fillable, true)) {
                    continue;
                }

                if ($writeFields !== [] && ! in_array($name, $writeFields, true)) {
                    continue;
                }
            }

            $fields[$name] = $descriptor;
        }

        return $this->writableFieldsCache[$cacheKey] = $fields;
    }

    /**
     * create 前的必填字段预检：把“NOT NULL 且无默认值”的缺失提交变成可诊断拒绝，
     * 而不是让数据库层抛 QueryException（只回一句「工具执行失败。」）。只在规则可解析、
     * 且字段真实可写时提示，绝不据此放大可写面。
     *
     * @param  array<string, mixed>  $data
     */
    private function assertRequiredPresent(array $data): void
    {
        $missing = [];

        foreach ($this->writableFields(null) as $name => $field) {
            if (($field['required'] ?? false) === true
                && ($field['rules_ok'] ?? true) === true
                && ! array_key_exists($name, $data)) {
                $missing[] = $name;
            }
        }

        if ($missing !== []) {
            throw new ToolRejection('缺少必填字段 ['.implode('、', $missing).']。');
        }
    }

    /**
     * 只把“完整性约束冲突”收敛成可诊断拒绝（必填/唯一/外键等）；其余数据库错误
     * （连接失败、SQL 语法错误、表不存在等）必须原样抛出，不能被伪装成约束问题。
     * 原始约束异常仍 report() 留痕，便于排查。
     */
    private function guardQuery(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (QueryException $e) {
            if (! $this->isIntegrityConstraintViolation($e)) {
                throw $e;
            }

            report($e);

            throw new ToolRejection('保存失败：数据库约束拒绝写入，请检查必填字段与唯一性约束。');
        }
    }

    /**
     * SQLSTATE class 23 = integrity constraint violation（跨 SQLite/MySQL/PostgreSQL 通用）。
     */
    private function isIntegrityConstraintViolation(QueryException $e): bool
    {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());

        return str_starts_with($state, '23');
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function propertyFor(JsonSchema $schema, array $field): Type
    {
        $type = match ($field['type']) {
            'integer' => $schema->integer(),
            'number' => $schema->number(),
            'boolean' => $schema->boolean(),
            default => $schema->string(),
        };

        // create：业务必填项在 schema 上标 required；update：部分更新，业务字段一律 optional
        // （提交时仍按 required 规则校验，未提交的必填项不强制）。
        if ($this->operation() === 'create' && $field['required']) {
            $type->required();
        } elseif (! $field['required']) {
            $type->nullable();
        }

        if (is_int($field['max_length']) && $field['max_length'] > 0 && method_exists($type, 'max')) {
            $type->max($field['max_length']);
        }

        try {
            $type->title($field['label']);
        } catch (Throwable) {
            // 标题只是展示用，失败不影响校验。
        }

        // 字段说明：配置 field_descriptions 优先，其次表单 helperText；都没有就不写 description。
        $description = $this->options()->fieldDescription($field['name'])
            ?? ResourceToolOptions::sanitizeDescription($field['form_description'] ?? null);

        if ($description !== null && method_exists($type, 'description')) {
            $type->description($description);
        }

        return $type;
    }

    private function modelInstance(): Model
    {
        // 从资源查询取模型实例，使 create 的构建/保存/版本占位与其查询使用同一连接：
        // 资源可经 getEloquentQuery() 使用命名连接，写入与后续 get/list 读必须同连接（同库），
        // 否则 verifyAndBump 会落到默认连接、与读不一致。
        return static::$resource::getEloquentQuery()->getModel()->newInstance();
    }

    /**
     * 乐观锁校验：非空并发条件时，非法时间戳或记录缺少可比较时间戳一律拒绝。
     */
    private function assertExpectedVersion(Model $record, string $expected): void
    {
        $actual = $record->getAttribute('updated_at');

        if ($actual === null) {
            throw new ToolRejection('记录缺少可比较的更新时间，无法校验并发条件。');
        }

        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(?:(?:([+-])(\d{2}):?(\d{2}))|Z)?$/', $expected, $parts)) {
            throw new ToolRejection('并发条件 expected_updated_at 不是合法时间戳。');
        }

        // 形状之外再做日历/时间严格性校验，拒绝 PHP 会自动归一化的不存在日期（如 2026-02-30）。
        $year = (int) $parts[1];
        $month = (int) $parts[2];
        $day = (int) $parts[3];
        $hour = (int) $parts[4];
        $minute = (int) $parts[5];
        $second = (int) $parts[6];

        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            throw new ToolRejection('并发条件 expected_updated_at 不是合法时间戳。');
        }

        // 时区偏移若存在也必须合法（±HH:MM）。
        if (! empty($parts[7])) {
            if ((int) $parts[8] > 23 || (int) $parts[9] > 59) {
                throw new ToolRejection('并发条件 expected_updated_at 不是合法时间戳。');
            }
        }

        try {
            $expectedAt = CarbonImmutable::parse($expected);
        } catch (Throwable) {
            throw new ToolRejection('并发条件 expected_updated_at 不是合法时间戳。');
        }

        try {
            $actualAt = $actual instanceof \DateTimeInterface
                ? CarbonImmutable::instance($actual)
                : CarbonImmutable::parse((string) $actual);
        } catch (Throwable) {
            throw new ToolRejection('记录缺少可比较的更新时间，无法校验并发条件。');
        }

        if (! $actualAt->equalTo($expectedAt)) {
            throw new ToolRejection('记录已被他人修改，请重新读取后再试。');
        }
    }


    private function presentValue(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return is_bool($value) ? ($value ? '是' : '否') : $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        return null;
    }

    public function describe(array $arguments): ?string
    {
        $fields = $this->writableFields();
        $parts = [];

        foreach ($arguments as $key => $value) {
            $key = (string) $key;

            if (! isset($fields[$key]) || is_array($value) || is_object($value)) {
                continue;
            }

            $parts[] = $fields[$key]['label'].'='.$this->presentValue($value);

            if (count($parts) >= 10) {
                break;
            }
        }

        $label = $this->pluralLabel();

        if ($this->operation() === 'create') {
            return '新建'.$label.'：'.($parts === [] ? '（无字段）' : implode('，', $parts));
        }

        // 主键被 columns_bypass 保护时，摘要不得回显主键值（连调用方传入的 id 也不回显）。
        $keyName = $this->recordKeyName();

        if ($keyName === null || $this->options()->columnsBypassHits($keyName)) {
            return '修改'.$label.'：'.($parts === [] ? '（无字段）' : implode('，', $parts));
        }

        $id = $arguments['id'] ?? '?';

        return '修改'.$label.' #'.$id.'：'.($parts === [] ? '（无字段）' : implode('，', $parts));
    }

    /** 当前资源模型的主键名；无法解析返回 null。 */
    private function recordKeyName(): ?string
    {
        try {
            return static::$resource::getEloquentQuery()->getModel()->getKeyName() ?: 'id';
        } catch (Throwable) {
            return null;
        }
    }

    public function preview(array $arguments): array
    {
        // 非默认连接资源不提供写工具，预览也不得声称可写（与 execute() 同一判定）。
        if (! $this->resourceIsOnDefaultConnection()) {
            return [];
        }

        if ($this->operation() === 'create') {
            return $this->previewCreate($arguments);
        }

        return $this->previewUpdate($arguments);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<array<string, mixed>>
     */
    private function previewCreate(array $arguments): array
    {
        $rows = [];
        $fields = $this->writableFields(null);

        foreach ($fields as $name => $field) {
            if (! array_key_exists($name, $arguments)) {
                continue;
            }

            $rows[] = ['label' => $field['label'], 'after' => $this->presentValue($arguments[$name])];

            if (count($rows) >= 10) {
                break;
            }
        }

        return $rows;
    }

    /**
     * 更新预览：读取旧值之前先校验当前面板 + 记录 view + update 权限，无权限返回空（不泄露旧值）。
     *
     * @param  array<string, mixed>  $arguments
     * @return list<array<string, mixed>>
     */
    private function previewUpdate(array $arguments): array
    {
        $id = $this->resolveKeyValue($arguments['id'] ?? null);

        if ($id === null) {
            return [];
        }

        $actor = auth()->user();

        if (! $actor instanceof Authenticatable) {
            return [];
        }

        if (! $this->resourceIsOnPanel()) {
            return [];
        }

        $record = static::$resource::getEloquentQuery()->find($id);

        if (! $record instanceof Model) {
            return [];
        }

        try {
            if (Gate::forUser($actor)->denies('view', $record) || Gate::forUser($actor)->denies('update', $record)) {
                return [];
            }
        } catch (Throwable) {
            return [];
        }

        $rows = [];
        $fields = $this->writableFields($record);

        foreach ($fields as $name => $field) {
            if (! array_key_exists($name, $arguments)) {
                continue;
            }

            $rows[] = [
                'label' => $field['label'],
                'before' => $this->presentValue($record->getAttribute($name)),
                'after' => $this->presentValue($arguments[$name]),
            ];

            if (count($rows) >= 10) {
                break;
            }
        }

        return $rows;
    }
}
