<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\ResourceTools;

use Filament\Panel;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * 扫描 config('cmf-agent.resource_tools') 白名单，为每个启用的 Resource 生成
 * {slug}_list / {slug}_get 两个只读工具（真实类，class-string）。
 *
 * 生成策略（fallback，原因见 ResourceAgentTool 注释）：为每个 (Resource, 工具种类)
 * 生成一个极薄的 final 子类并落盘到缓存目录，由本类注册的自动加载器载入。类名使用受限
 * 标识符 + 较长哈希保证唯一与合法；工具名（$name）为可读的 {slug}_{kind}。
 *
 * 阻断3（面板严格交集）：生成阶段默认与面板无关，避免插件注册早于 discoverResources()
 * 时把尚未发现的白名单资源工具直接丢掉。但如果本 Registry 拿到的是一个“面板资源已就绪”的
 * 面板实例（getResources() 非空），则在生成期就按严格成员集合裁剪（allowUndiscoveredPanel=true
 * 时除外，用于插件注册期的早绑定）。请求期 ResourceAgentTool::shouldRegister() 仍会再做一次
 * resourceIsOnPanel() 成员校验，作为最终兜底。
 */
final class ResourceToolRegistry
{
    /** 已生成类 => 文件路径；自动加载只认这份登记映射，避免历史缓存目录同名文件被优先命中。 */
    /** @var array<class-string, string> */
    private static array $classFiles = [];

    private static bool $loaderRegistered = false;

    /** @var array<class-string, ResourceToolOptions> */
    private static array $optionsCache = [];

    /** @internal 仅供测试注入可预测的工具名前缀（构造哈希碰撞场景）；生产环境保持 null。 */
    public static ?\Closure $prefixResolver = null;

    public function __construct(
        private ?string $cacheDir = null,
        private mixed $panel = null,
        private ?string $bindingPath = null,
        /**
         * @internal 目录持久化接缝：仅用于测试注入目录 fsync 行为（成功/失败/记录调用）。
         * 生产保持 null，走 fsyncDirectory() 的真实 fopen($dir,'rb') + fsync() 实现。
         */
        private ?\Closure $directoryFsync = null,
    ) {}

    public static function make(mixed $panel = null): self
    {
        return new self(panel: $panel);
    }

    /**
     * 清空已解析配置的缓存（测试或多面板切换时使用）。
     */
    public static function flush(): void
    {
        self::$optionsCache = [];
        self::$prefixResolver = null;
        // 注意：flush() 只清理“可再生成”的进程内缓存，绝不删除持久化的工具名绑定文件。
        // 工具名绑定属于授权历史，必须独立于普通缓存/生成类缓存长期保留（第九轮·加固）。
    }

    /**
     * 显式删除“工具名 → 资源类”的持久绑定文件——仅供测试或运维部署级清理使用。
     * 生产运行期绝不应调用：绑定一旦落盘即应长期保留，否则被移除资源的旧名称可能被重新分配。
     *
     * @param  string|null  $path  绑定文件完整路径，或含该文件的目录；为 null 时使用默认持久路径。
     */
    public static function forgetNameBindings(?string $path = null): void
    {
        $target = self::normalizeBindingsPath($path);

        if (is_file($target)) {
            @unlink($target);
        }

        if (is_file($target.'.lock')) {
            @unlink($target.'.lock');
        }
    }

    /** 归一化绑定文件路径：目录（或不以 .json 结尾）视为目录并追加固定文件名。 */
    private static function normalizeBindingsPath(?string $path = null): string
    {
        if ($path !== null && $path !== '') {
            if (is_dir($path) || ! str_ends_with($path, '.json')) {
                return rtrim($path, '/\\').'/tool-name-bindings.json';
            }

            return $path;
        }

        return self::defaultBindingsPath();
    }

    /**
     * 默认持久绑定文件：独立于生成类缓存目录，默认落在 storage/app 下，避免普通缓存清理丢失授权历史。
     * 可通过 config('cmf-agent.resource_tools.binding_path') 覆盖；同一令牌可访问的多个实例必须指向同一共享路径。
     */
    private static function defaultBindingsPath(): string
    {
        $configured = config('cmf-agent.resource_tools.binding_path');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return storage_path('app/cmf-agent/tool-name-bindings.json');
    }

    private function bindingsPath(): string
    {
        if ($this->bindingPath !== null && $this->bindingPath !== '') {
            return $this->bindingPath;
        }

        return self::defaultBindingsPath();
    }

    /**
     * 生成并返回全部只读工具的类名。
     *
     * @param  bool  $allowUndiscoveredPanel  为 true 时忽略面板裁剪（用于插件注册期早绑定）。
     * @return list<class-string<ResourceAgentTool>>
     */
    public function toolClasses(bool $allowUndiscoveredPanel = false): array
    {
        $config = (array) config('cmf-agent.resource_tools', []);

        if (empty($config['enabled'])) {
            return [];
        }

        $whitelist = (array) ($config['resources'] ?? []);

        if ($whitelist === []) {
            return [];
        }

        // 排除项：发现期即跳过，绝不为被排除资源生成工具名（也不会占用绑定）。
        $exclude = array_map('strval', (array) ($config['exclude'] ?? []));

        // 第七轮（阻断2 收尾，安全）：工具名前缀 = 可读 slug + 由资源类派生的稳定 8 位哈希，
        // 只取决于资源类本身，因此工具名不随白名单顺序/增删而重分配。
        // 一旦两个不同的资源类得到相同前缀（8 位哈希碰撞），绝不按白名单顺序改写/追加编号——
        // 那会让同名工具随时间被分配给不同资源；而是把这些歧义资源整体拒绝注册并记录明确日志，
        // 保证“同名工具永远不会发给不同资源”（第七轮·阻断2）。
        $prefixes = [];

        foreach ($whitelist as $resourceClass => $resourceConfig) {
            // 先应用 exclude，再构建前缀分组：被排除的资源绝不能参与歧义判定，
            // 否则一个已排除资源仍可能让保留资源被判“前缀歧义”而一并拒绝注册。
            if (in_array($resourceClass, $exclude, true)) {
                continue;
            }

            if (! $this->isValidResourceClass($resourceClass)) {
                continue;
            }

            $prefixes[$resourceClass] = self::toolNamePrefix($resourceClass);
        }

        $partition = self::partitionAmbiguousPrefixes($prefixes);
        $assignedPrefixes = $partition['kept'];

        foreach ($partition['ambiguous'] as $prefix => $resources) {
            Log::error('CMF 资源工具名前缀歧义：多个资源类得到相同前缀，已拒绝为其注册工具，绝不将同名工具发给不同资源。', [
                'prefix' => $prefix,
                'resources' => $resources,
            ]);
        }

        // 面板资源已就绪时，按严格交集裁剪；面板资源未知（空 / 无面板）则不做面板裁剪。
        $panelResources = $allowUndiscoveredPanel ? null : $this->panelResourceList();

        $classes = [];

        foreach ($whitelist as $resourceClass => $resourceConfig) {
            if (in_array($resourceClass, $exclude, true)) {
                Log::info('CMF 资源工具：资源被 exclude 排除，已跳过生成。', ['resource' => $resourceClass]);

                continue;
            }

            if (! $this->isValidResourceClass($resourceClass)) {
                Log::warning('已跳过无效的 CMF 资源工具配置。', [
                    'resource' => is_string($resourceClass) ? $resourceClass : get_debug_type($resourceClass),
                ]);

                continue;
            }

            if (! isset($assignedPrefixes[$resourceClass])) {
                // 前缀与其他资源冲突，已在上方作为“歧义”整体拒绝注册，这里不再为其生成任何工具。
                continue;
            }

            if ($panelResources !== null && ! in_array($resourceClass, $panelResources, true)) {
                Log::info('CMF 资源工具：资源未登记到当前面板，已跳过生成。', [
                    'resource' => $resourceClass,
                ]);

                continue;
            }

            try {
                $options = ResourceToolOptions::fromArray((array) $resourceConfig);
            } catch (Throwable $exception) {
                Log::warning('CMF 资源工具：资源配置解析失败，已跳过整个资源。', [
                    'resource' => $resourceClass,
                    'exception_type' => $exception::class,
                ]);

                continue;
            }

            self::$optionsCache[$resourceClass] = $options;

            foreach ($options->tools as $kind) {
                // 逐资源/逐工具种类隔离：一个资源的查询或模型异常只跳过它自己无法安全判定的
                // 工具（如 get/update 主键判定失败），绝不连累其它健康资源或该资源的只读工具。
                try {
                    if (in_array($kind, ['get', 'update'], true) && ! $this->keyTypeIsInteger($resourceClass)) {
                        Log::warning('CMF 资源工具：无法判定整数主键，已跳过该资源的 get/update。', ['resource' => $resourceClass, 'kind' => $kind]);

                        continue;
                    }

                    // 只允许默认连接的资源开放写工具（create/update）：非默认连接资源仅保留 list/get 只读，
                    // 不生成 create/update。连接判定取自资源查询的真实 Builder 连接，查询/模型异常一律
                    // 视为非默认（fail closed）；调用期还会在 ResourceWriteTool::execute() 再拒绝一次。
                    if (in_array($kind, ['create', 'update'], true) && ! self::resourceOnDefaultConnection($resourceClass)) {
                        Log::warning('CMF 资源工具：资源不在默认数据库连接，不生成写工具。', [
                            'resource' => $resourceClass,
                            'kind' => $kind,
                        ]);

                        continue;
                    }

                    if (! $this->supportsResourceKind($kind)) {
                        Log::warning('CMF 资源工具：写工具未启用，已跳过生成。', [
                            'resource' => $resourceClass,
                            'kind' => $kind,
                        ]);

                        continue;
                    }

                    $toolName = $assignedPrefixes[$resourceClass].'_'.$kind;

                    // 第八轮·跨配置持久绑定：工具名一旦绑定到某个资源类，跨任意白名单配置都只属于它。
                    // 若该名称已被绑定到“另一个”资源类，则拒绝分配给当前资源（记录日志），名称保持失效，
                    // 直到原资源重新出现；因此旧 tool:{name} 令牌不会被切换到另一资源而越权。
                    if (! $this->claimToolName($toolName, $resourceClass)) {
                        continue;
                    }

                    $classes[] = $this->generate($resourceClass, $kind, $toolName);
                } catch (Throwable $exception) {
                    Log::warning('CMF 资源工具：单个工具生成失败，已跳过。', [
                        'resource' => $resourceClass,
                        'kind' => $kind,
                        'exception_type' => $exception::class,
                    ]);
                }
            }
        }

        return $classes;
    }

    private function supportsResourceKind(string $kind): bool
    {
        if (in_array($kind, ['create', 'update'], true)) {
            return (bool) config('cmf-agent.resource_tools.write_tools.enabled', false);
        }

        return in_array($kind, ['list', 'get'], true);
    }

    /** 主键类型判定；查询/模型异常一律返回 false，由调用方只跳过该资源的 get/update。 */
    private function keyTypeIsInteger(string $resourceClass): bool
    {
        try {
            return (string) $resourceClass::getEloquentQuery()->getModel()->getKeyType() === 'int';
        } catch (Throwable) {
            return false;
        }
    }

    /** 资源是否在默认数据库连接上（只有默认连接才开放 update 与版本表）。 */
    private static function resourceOnDefaultConnection(string $resourceClass): bool
    {
        try {
            return $resourceClass::getEloquentQuery()->getConnection()->getName() === \Illuminate\Support\Facades\DB::getDefaultConnection();
        } catch (Throwable) {
            return false;
        }
    }

    private function isValidResourceClass(mixed $resourceClass): bool
    {
        return is_string($resourceClass)
            && class_exists($resourceClass)
            && is_subclass_of($resourceClass, \Filament\Resources\Resource::class);
    }

    /**
     * 返回当前面板已登记的 Resource 类名列表；面板不可用或资源未就绪时返回 null（=不做面板裁剪）。
     *
     * @return list<class-string>|null
     */
    private function panelResourceList(): ?array
    {
        if (! $this->panel instanceof Panel) {
            return null;
        }

        try {
            $resources = $this->panel->getResources();
        } catch (Throwable) {
            return null;
        }

        if ($resources === []) {
            return null;
        }

        $list = [];

        foreach ($resources as $resource) {
            if (is_string($resource)) {
                $list[] = $resource;
            } elseif (is_object($resource)) {
                $list[] = $resource::class;
            }
        }

        return $list === [] ? null : array_values(array_unique($list));
    }

    /**
     * 取某资源已解析的配置；本轮未扫描到时从 config 现取。
     */
    public static function optionsFor(string $resourceClass): ResourceToolOptions
    {
        if (isset(self::$optionsCache[$resourceClass])) {
            return self::$optionsCache[$resourceClass];
        }

        $all = (array) config('cmf-agent.resource_tools.resources', []);

        return self::$optionsCache[$resourceClass] = ResourceToolOptions::fromArray((array) ($all[$resourceClass] ?? []));
    }

    public static function slugFor(string $resourceClass): string
    {
        try {
            $slug = (string) $resourceClass::getSlug();
        } catch (Throwable) {
            $slug = '';
        }

        if (trim($slug) === '') {
            $slug = (string) Str::of(class_basename($resourceClass))->beforeLast('Resource')->kebab()->plural();
        }

        $slug = trim($slug);

        return $slug !== '' ? str_replace('/', '-', $slug) : 'resource';
    }

    /**
     * 稳定的工具名前缀：可读 slug + 由资源类派生的 8 位哈希。
     *
     * 拒绝依赖白名单顺序：同一个资源类永远得到同一个前缀，因此工具名（进而令牌里的 tool:<name>
     * 授权范围）不会因为白名单增删/换序而被分配给另一个资源（阻断2·第六轮）。
     */
    public static function toolNamePrefix(string $resourceClass): string
    {
        $resolver = self::$prefixResolver;

        if ($resolver !== null) {
            return (string) $resolver($resourceClass);
        }

        return self::slugFor($resourceClass).'-'.substr(hash('sha256', $resourceClass), 0, 8);
    }

    /**
     * 按前缀分组并把“同一前缀被多个不同资源类占用”的整组判为歧义（第七轮·阻断2）。
     * 歧义资源不会出现在 kept 中，因此绝不会生成任何工具名，也就不存在“同名工具发给不同资源”。
     *
     * @param  array<class-string, string>  $prefixes  资源类 => 工具名前缀
     * @return array{kept: array<class-string, string>, ambiguous: array<string, list<class-string>>}
     */
    public static function partitionAmbiguousPrefixes(array $prefixes): array
    {
        $byPrefix = [];

        foreach ($prefixes as $resourceClass => $prefix) {
            $byPrefix[$prefix][] = $resourceClass;
        }

        $kept = [];
        $ambiguous = [];

        foreach ($byPrefix as $prefix => $classes) {
            $classes = array_values(array_unique($classes));

            if (count($classes) > 1) {
                $ambiguous[(string) $prefix] = $classes;

                continue;
            }

            $kept[$classes[0]] = (string) $prefix;
        }

        return ['kept' => $kept, 'ambiguous' => $ambiguous];
    }

    /**
     * @param  class-string<\Filament\Resources\Resource>  $resourceClass
     * @return class-string<ResourceAgentTool>
     */
    private function generate(string $resourceClass, string $kind, ?string $toolName = null): string
    {
        $slug = self::slugFor($resourceClass);
        $toolName ??= $slug.'_'.$kind;
        self::assertValidToolName($toolName);

        // 建议A：类名用受限标识符 + 更长哈希，避免非法字符与短哈希碰撞。
        $hash = substr(hash('sha256', $resourceClass.'|'.$kind), 0, 16);
        $identifier = (string) preg_replace('/[^A-Za-z0-9_]/', '', Str::studly($slug));

        if ($identifier === '' || ! preg_match('/^[A-Za-z_]/', $identifier)) {
            $identifier = 'R'.$identifier;
        }

        $suffix = match ($kind) {
            'list' => 'ListTool',
            'get' => 'GetTool',
            'create' => 'CreateTool',
            'update' => 'UpdateTool',
            default => 'GetTool',
        };
        $class = $identifier.$suffix.$hash;
        $fqcn = 'Quansitech\\Cmf\\Agent\\Generated\\'.$class;

        $dir = $this->cacheDir();
        $path = $dir.'/'.$class.'.php';
        $body = $this->classBody($class, $kind, $toolName, $resourceClass);

        self::registerAutoloader();

        if (! is_file($path) || @file_get_contents($path) !== $body) {
            // 建议A：写入（含字节校验 + 原子替换）成功后才登记映射；写入失败时不会让映射指向旧文件。
            $this->write($path, $body);
        }

        self::$classFiles[$fqcn] = $path;

        /** @var class-string<ResourceAgentTool> $fqcn */
        return $fqcn;
    }

    /** 建议A：单独校验 MCP 工具名合法性。 */
    private static function assertValidToolName(string $toolName): void
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $toolName)) {
            throw new RuntimeException("非法的 MCP 工具名：{$toolName}");
        }
    }

    private function classBody(string $class, string $kind, string $toolName, string $resourceClass): string
    {
        $base = match ($kind) {
            'list' => 'ResourceListTool',
            'get' => 'ResourceGetTool',
            'create' => 'ResourceCreateTool',
            'update' => 'ResourceUpdateTool',
            default => 'ResourceGetTool',
        };

        $description = match ($kind) {
            'list' => '列出记录（只读，分页）。使用 filters 精确过滤。',
            'get' => '按 ID 查看单条记录（只读）。',
            'create' => '新建一条记录（写入，需审批）。',
            'update' => '修改一条记录（写入，需审批）。',
            default => '按 ID 查看单条记录（只读）。',
        };

        // 只有只读工具带 IsReadOnly；写工具必须不带，否则 Packstub 不会把它包进审批层。
        $annotation = in_array($kind, ['list', 'get'], true)
            ? '#[\Laravel\Mcp\Server\Tools\Annotations\IsReadOnly]'.PHP_EOL
            : '';

        $resourceExport = var_export($resourceClass, true);
        $nameExport = var_export($toolName, true);
        $descriptionExport = var_export($description, true);

        $template = <<<'PHP'
<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Generated;

__ANNOTATION__final class __CLASS__ extends \Quansitech\Cmf\Agent\ResourceTools\__BASE__
{
    protected string $name = __NAME__;

    protected string $description = __DESCRIPTION__;

    protected static string $resource = __RESOURCE__;
}

PHP;

        return str_replace(
            ['__ANNOTATION__', '__CLASS__', '__BASE__', '__NAME__', '__DESCRIPTION__', '__RESOURCE__'],
            [$annotation, $class, $base, $nameExport, $descriptionExport, $resourceExport],
            $template,
        );
    }

    /**
     * 在持久映射中“认领”一个工具名。语义（跨白名单配置成立）：
     *  - 名称未绑定：绑定到 $resourceClass 并落盘，返回 true；
     *  - 已绑定同一资源类：允许复用，返回 true；
     *  - 已绑定不同资源类：拒绝（Log::error），返回 false —— 该名称保持失效，绝不转派。
     * 绑定文件不可读写时按“冲突”处理（返回 false），宁可少给工具也不冒越权风险。
     */
    private function claimToolName(string $toolName, string $resourceClass): bool
    {
        $path = $this->bindingsPath();
        $dir = dirname($path);

        if (! $this->ensureBindingDirectoryPersisted($dir)) {
            Log::error('CMF 资源工具：无法创建或持久化工具名绑定目录，已拒绝分配该名称（fail-closed）。', [
                'name' => $toolName,
                'dir' => $dir,
            ]);

            return false;
        }

        // 独立锁文件：锁 inode 稳定，避免“临时文件 + 原子 rename”替换绑定文件后丢失锁关联。
        $lock = @fopen($path.'.lock', 'c');

        if ($lock === false) {
            Log::error('CMF 资源工具：无法打开工具名绑定锁文件，已拒绝分配该名称（fail-closed）。', [
                'name' => $toolName,
                'path' => $path,
            ]);

            return false;
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                Log::error('CMF 资源工具：工具名绑定锁加锁失败，已拒绝分配该名称（fail-closed）。', ['name' => $toolName, 'path' => $path]);

                return false;
            }

            $map = $this->readBindings($path);

            if ($map === null) {
                // 读取/解析异常一律 fail-closed：绝不当空映射，否则会把已授权名称重新分配给别的资源（越权）。
                Log::error('CMF 资源工具：工具名绑定文件读取或解析失败，已拒绝分配该名称（fail-closed）。', [
                    'name' => $toolName,
                    'path' => $path,
                ]);

                return false;
            }

            if (array_key_exists($toolName, $map)) {
                $owner = (string) $map[$toolName];

                if ($owner === $resourceClass) {
                    // 名称已绑定本资源：发布前再次确认绑定目录项已持久化。
                    // 若上次原子写入的目录项未确认落盘（掉电可能回滚），此处 fsync 失败即拒绝发布（fail-closed）。
                    if (! $this->fsyncDirectory($dir)) {
                        Log::error('CMF 资源工具：绑定目录未能确认持久化，已拒绝发布该名称（fail-closed）。', [
                            'name' => $toolName,
                            'path' => $path,
                        ]);

                        return false;
                    }

                    return true;
                }

                Log::error('CMF 资源工具名已被持久绑定到其它资源，拒绝将该名称分配给当前资源（旧令牌保持失效，绝不转派）。', [
                    'name' => $toolName,
                    'bound_to' => $owner,
                    'requested_by' => $resourceClass,
                ]);

                return false;
            }

            $map[$toolName] = $resourceClass;

            // 原子提交：临时文件写入 + 字节校验 + fsync + 原子 rename；任一步失败都 fail-closed。
            if (! $this->persistBindings($path, $map)) {
                Log::error('CMF 资源工具：工具名绑定原子写入失败，已拒绝分配该名称（fail-closed）。', [
                    'name' => $toolName,
                    'path' => $path,
                ]);

                return false;
            }

            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * 读取绑定映射。任何读取/解析/结构异常返回 null，调用方必须据此 fail-closed 拒绝分配。
     *
     * @return array<string, string>|null
     */
    private function readBindings(string $path): ?array
    {
        if (! is_file($path)) {
            return []; // 尚无绑定文件：首次初始化，空映射合法。
        }

        $raw = @file_get_contents($path);

        if ($raw === false) {
            return null; // 读取失败。
        }

        if (trim($raw) === '') {
            return null; // 文件存在却为空：视为损坏/丢失，绝不当作空映射。
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return null; // 非法 JSON。
        }

        $map = [];

        foreach ($decoded as $name => $owner) {
            if (! is_string($name) || ! is_string($owner)) {
                return null; // 结构不符。
            }

            $map[$name] = $owner;
        }

        if ($map === []) {
            return null; // 文件存在却没有任何绑定：结构异常，fail-closed。
        }

        return $map;
    }

    /**
     * 原子持久化绑定映射：写临时文件 → 校验字节数 → fflush+fsync → 原子 rename 覆盖。
     * 任何一步失败返回 false（调用方 fail-closed）。确认落盘成功后才视为“已注册”。
     *
     * @param  array<string, string>  $map
     */
    private function persistBindings(string $path, array $map): bool
    {
        $encoded = json_encode($map, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        if (! is_string($encoded)) {
            return false;
        }

        $json = $encoded."\n";
        $tmp = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        $handle = @fopen($tmp, 'wb');

        if ($handle === false) {
            return false;
        }

        $ok = false;

        try {
            $length = strlen($json);
            $offset = 0;

            while ($offset < $length) {
                $written = fwrite($handle, substr($json, $offset));

                if ($written === false || $written === 0) {
                    break;
                }

                $offset += $written;
            }

            if ($offset !== $length) {
                return false; // 写入字节数不符。
            }

            if (! fflush($handle)) {
                return false;
            }

            if (function_exists('fsync') && ! @fsync($handle)) {
                return false; // 无法确认刷盘：fail-closed。
            }

            $ok = true;
        } finally {
            fclose($handle);

            if (! $ok) {
                @unlink($tmp);
            }
        }

        if (! @rename($tmp, $path)) {
            @unlink($tmp);

            return false; // 原子替换失败。
        }

        // rename 只改变目录项，文件数据虽已 fsync，但目录项本身仍可能仅存在于页缓存。
        // 必须同步父目录并确认持久化后才视为提交成功；否则掉电后绑定可能回滚/消失，
        // 重启后同名资源切换会让旧 tool:{name} 令牌越权。目录 fsync 失败即 fail-closed。
        if (! $this->fsyncDirectory(dirname($path))) {
            return false;
        }

        return true;
    }

    /**
     * 对目录本身执行 fsync，确认其目录项变更（rename / 新建文件 / 新建子目录）已持久化到磁盘。
     *
     * PHP 无专门的“目录 fsync”入口；在 Linux 上以 fopen($dir,'rb') 打开目录再 fsync 句柄即可。
     * 任一失败（运行环境无 fsync、无法打开目录、调用抛异常）一律返回 false —— 调用方据此 fail-closed。
     * 测试可通过构造参数 $directoryFsync 注入可预测实现，无需真实掉电或真实磁盘。
     */
    private function fsyncDirectory(string $dir): bool
    {
        if ($this->directoryFsync !== null) {
            try {
                return (bool) ($this->directoryFsync)($dir);
            } catch (Throwable) {
                return false;
            }
        }

        if (! function_exists('fsync')) {
            return false; // 运行环境无 fsync：无法确认持久化，fail-closed。
        }

        $handle = @fopen($dir, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            return @fsync($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * 确保绑定目录存在，并确认其目录链上每个目录项都已持久化。
     *
     * 关键：**不做“目录已存在就提前成功返回”的短路**，也**不把 storage_path() 当作已持久化根**。
     * 我们可能正是本次（或上一次失败重试）用递归 mkdir 新建了 storage/app/... 这些目录；只看
     * “现在是否存在”会把它们误判为“早已持久化”，从而漏掉它们在父目录中的目录项同步——掉电后
     * 整个绑定目录可能消失，重启后同名切换会重现旧令牌被转派。
     *
     * 做法：
     *  - 在 mkdir **之前**先采样目录链上每一层是否已存在（existedBefore）；
     *  - 无论目录是否已存在，都对绑定目录 D 的父目录 fsync 一次（确认 D 这个目录项已落盘），
     *    再逐层上溯并重复，直到到达“部署持久化根”（base_path()/sys_get_temp_dir()），或（无明确
     *    根时）到达一个“操作前就已存在”的祖先——它的父目录项早已持久化，可停止；
     *  - 任一 fsync 失败即 return false（fail-closed，不发布）。
     */
    private function ensureBindingDirectoryPersisted(string $dir): bool
    {
        // 必须在 mkdir 之前采样，否则本次递归 mkdir 新建的目录会被误判成“早已存在”。
        $existedBefore = [];
        $cursor = rtrim($dir, '/\\');

        while (true) {
            $existedBefore[$cursor] = is_dir($cursor);
            $parent = dirname($cursor);

            if ($parent === $cursor || $parent === DIRECTORY_SEPARATOR || $parent === '') {
                break;
            }

            $cursor = $parent;
        }

        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }

        $root = $this->stableRootFor($dir);
        $current = rtrim($dir, '/\\');

        while (true) {
            $parent = dirname($current);

            if ($parent === $current || $parent === DIRECTORY_SEPARATOR || $parent === '') {
                return true; // 已到文件系统根，无可继续同步。
            }

            // 到达部署持久化根（且操作前已存在）：其自身目录项无需再确认，子目录项已在上一步 fsync 过。
            if ($root !== null && $current === $root && ($existedBefore[$current] ?? false)) {
                return true;
            }

            // 无论目录是否已存在，都 fsync 父目录，确认当前目录这一项已落盘（幂等）。
            if (! $this->fsyncDirectory($parent)) {
                return false;
            }

            $current = $parent;

            // 无明确持久化根时：上溯到“操作前已存在”的祖先即可停（其父目录项早已持久化）。
            if ($root === null && ($existedBefore[$current] ?? false)) {
                return true;
            }
        }
    }

    /**
     * 计算目录链上可停止继续上溯的“部署持久化根”：base_path()/sys_get_temp_dir()。
     *
     * 注意：**刻意不包含 storage_path()**。storage 及其下目录经常由本组件递归 mkdir 新建，
     * 把它当作已持久化根会跳过“新建目录在其父中的目录项”同步，掉电可能整目录丢失。
     * 都不匹配时返回 null，由调用方在上溯到“操作前已存在”的祖先处停止。
     */
    private function stableRootFor(string $dir): ?string
    {
        $dirNorm = rtrim($dir, '/\\');
        $candidates = [];

        foreach (['base_path', 'sys_get_temp_dir'] as $fn) {
            if (function_exists($fn)) {
                $candidates[] = rtrim((string) $fn(), '/\\');
            }
        }

        foreach ($candidates as $cand) {
            if ($cand !== '' && ($dirNorm === $cand || str_starts_with($dirNorm, $cand.'/'))) {
                return $cand;
            }
        }

        return null;
    }
    private function cacheDir(): string
    {
        $configured = $this->cacheDir ?? config('cmf-agent.resource_tools.cache_path');
        $dir = is_string($configured) && $configured !== '' ? $configured : storage_path('framework/cache/cmf-agent-tools');

        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("无法创建 CMF 资源工具缓存目录：{$dir}");
        }

        return rtrim($dir, '/\\');
    }

    private function write(string $path, string $content): void
    {
        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        $written = @file_put_contents($tmp, $content);

        if ($written === false || $written !== strlen($content)) {
            @unlink($tmp);

            throw new RuntimeException("无法完整写入 CMF 资源工具文件：{$path}");
        }

        if (! @rename($tmp, $path)) {
            @unlink($tmp);

            throw new RuntimeException("无法替换 CMF 资源工具文件：{$path}");
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }

    /** 建议A：自动加载器只加载已登记的类 => 文件映射，不再遍历历史缓存目录。 */
    private static function registerAutoloader(): void
    {
        if (self::$loaderRegistered) {
            return;
        }

        self::$loaderRegistered = true;

        spl_autoload_register(static function (string $class): void {
            $file = self::$classFiles[$class] ?? null;

            if ($file !== null && is_file($file)) {
                require $file;
            }
        });
    }
}
