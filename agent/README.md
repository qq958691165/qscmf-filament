# cmf-module-agent

基于 [packstub/filament-agents](https://github.com/packstub/filament-agents) 的 CMF 后台 AI 助手：在 Filament 面板里提供对话页。工具使用当前用户身份运行，写入工具需要在对话里经人工批准。

宿主可以开启 Packstub 的外部 MCP 端点并使用同一套工具（`POST /mcp`），外部客户端通过 OAuth 授权码 + PKCE 接入，不再提供手动令牌签发页面。模块不依赖 `cmf-module-mcp`，也不提供自研的 `/mcp/{panel}` 端点。

## 安装

```bash
composer require quansitech/cmf-module-agent
php artisan vendor:publish --tag=cmf-agent-config   # 可选：发布 config/cmf-agent.php
php artisan migrate
php artisan filament:assets
```

模块通过 `Cmf::registerPlugin()` 自动挂到 `admin` 面板，Packstub 的数据库迁移由模块依赖自动带入。接入 CMF 时使用上面的安装步骤。同一面板如果已手动注册 Packstub 插件，请先移除该注册，让 CMF 挂载助手、工具列表和授权回调。

### 启用外部 MCP

默认关闭外部 MCP 和 OAuth。配置好认证用户模型、Sanctum 令牌表并执行模块迁移后，在 `config/cmf-agent.php` 中开启 `enable_packstub_mcp`、`oauth.enabled` 和 `agent_access`，同时保持 `packstub-agents.mcp.enabled` 开启。授权用户须拥有 `Manage:AgentToken`，且用户模型提供 `createToken()`。`agent_access` 沿用旧键名，现在控制新 OAuth 授权体系，不是手动签发页恢复开关。

公开接入说明为 `/agent-connect`，面板说明为 `/admin/agent-guide`（实际面板前缀以宿主为准）。配置 `CMF_AGENT_PUBLIC_URL` 为可信对外基准地址；未设时使用 `app.url`，不使用访客 Host。生产接入使用 HTTPS。迁移与兼容性见 [升级说明](UPGRADING.md)。

Packstub 用 Sanctum 签发 MCP 令牌，宿主认证用户模型需要 `Laravel\Sanctum\HasApiTokens`。本仓库的 `App\Models\User` 已继承 CMF 用户模型并加上该 trait，同时把 `config/auth.php`、`config/cmf-users.php` 的 model 指向 `App\Models\User`：

```php
namespace App\Models;

use Laravel\Sanctum\HasApiTokens;
use Quansitech\Cmf\Users\Models\User as CmfUser;

class User extends CmfUser
{
    use HasApiTokens;
}
```

如果 `personal_access_tokens` 表不存在：

```bash
php artisan vendor:publish --tag=sanctum-migrations
php artisan migrate
```

### 前端主题

主题需要包含 Packstub 的视图扫描路径（本仓库已加）：

```css
@source '../../../../vendor/packstub/filament-agents/resources/views';
@source '../../../../vendor/packstub/agents/resources/views';
```

然后重新构建：

```bash
npm run build
```

## 汉化

包内已内置 `resources/lang/zh_CN.json`，覆盖 Packstub `filament-agents` 与 `agents` 的界面文案（共 332 个键），由 `CmfAgentServiceProvider` 自动加载；当应用 locale 为 `zh_CN` 时，Agent 页面与相关提示显示中文。需要其他语言或调整文案时，在该目录增加 `<locale>.json`。

## 配置 AI Provider

对话页是否出现由 Packstub 的 `AgentModels::enabled()` 决定：没有可用的 AI Provider Key 时，聊天页会主动隐藏（访问 `/admin/chat` 返回 403），这是正常行为。

Provider 配置由 `laravel/ai` 读取 `config/ai.php`。默认不需要发布配置文件：`laravel/ai` 的默认配置会自动合并，直接设置下表中的环境变量即可。只有需要增删 Provider、修改默认模型或写入固定配置时，才发布后编辑：

```bash
php artisan vendor:publish --tag=ai-config
# 编辑 config/ai.php
```

### 常用变量

| 变量 | 说明 |
| --- | --- |
| `AGENT_PROVIDER` | 平台默认 Provider，默认 `anthropic`。内置模型选择器为 `anthropic`、`openai`、`gemini`、`xai` 提供条目；其他 `laravel/ai` 文本 Provider（如 `ollama`、`openrouter`、`mistral`、`groq`、`deepseek`）也可使用，会自动采用其最聪明/最便宜的模型；`openai-compatible` 还需在 `config/ai.php` 配置默认文本模型。 |
| `AGENT_MODEL` | 固定 `auto` 模型名。不填时：`anthropic`/`gemini`/`xai` 使用各自默认值，`openai` 使用该 Provider 的最聪明模型。 |
| `AGENT_MODEL_FAST` | 固定 `fast` 模型名；不填时使用 Provider 的最便宜模型。 |
| `AGENT_MODEL_DEEP` | 固定 `deep` 模型名；不填时使用 Provider 的最聪明模型。 |
| `OPENAI_API_KEY` | `openai` Provider 的 API Key，`AGENT_PROVIDER=openai` 时必填。 |
| `OPENAI_URL` | OpenAI API 基础地址，默认 `https://api.openai.com/v1`。使用中转/兼容网关时改成对应基础地址（通常以 `/v1` 结尾，不要写到 `/chat/completions`）。 |

### 示例：官方 OpenAI

```dotenv
AGENT_PROVIDER=openai
AGENT_MODEL=gpt-5
OPENAI_API_KEY=sk-...
OPENAI_URL=https://api.openai.com/v1
```

`AGENT_MODEL` 可以省略，省略时使用 OpenAI 的最聪明模型；也可以同时设置 `AGENT_MODEL_FAST`、`AGENT_MODEL_DEEP` 给模型选择器的快速/深度选项。

### 示例：OpenAI 中转或兼容网关

```dotenv
AGENT_PROVIDER=openai
AGENT_MODEL=gpt-4o-mini
OPENAI_API_KEY=你的网关密钥
OPENAI_URL=https://your-relay.example.com/v1
```

这里仍使用 `openai` Provider（因此读取 `OPENAI_API_KEY` 和 `OPENAI_URL`），只是把基础地址指向网关。网关必须兼容 OpenAI 的 `/v1/chat/completions` 协议。

如果网关使用 `laravel/ai` 的独立 `openai-compatible` Provider，还需要在 `config/ai.php` 中为它指定默认文本模型（Packstub 没有为这个 Provider 内置模型选择器，`AGENT_MODEL` 不会作用于它）：

```dotenv
AGENT_PROVIDER=openai-compatible
OPENAI_COMPATIBLE_API_KEY=你的密钥
OPENAI_COMPATIBLE_URL=https://your-endpoint.example.com/v1
```

```php
// config/ai.php
'openai-compatible' => [
    'driver' => 'openai-compatible',
    'url' => env('OPENAI_COMPATIBLE_URL'),
    'key' => env('OPENAI_COMPATIBLE_API_KEY'),
    'models' => ['text' => ['default' => env('OPENAI_COMPATIBLE_MODEL', '你的模型名')]],
],
```

### 其他 Provider

按 `config/ai.php` 的变量名配置对应 Key，例如：

```dotenv
AGENT_PROVIDER=anthropic
ANTHROPIC_API_KEY=sk-ant-...
# AGENT_MODEL=claude-opus-5

# 或
# AGENT_PROVIDER=gemini
# GEMINI_API_KEY=...

# 或
# AGENT_PROVIDER=xai
# XAI_API_KEY=...
```

`AGENT_ENABLED=false` 会强制隐藏聊天页；不设置时按 Provider Key 自动判断。修改 `.env` 后如果使用了配置缓存，执行：

```bash
php artisan config:clear
```

仅想先看页面结构、暂时没有 Key 时，可以临时设置 `AGENT_ENABLED=true` 让页面可见；但发送消息仍需真实 Provider Key。

### 后台「助手设置」页

管理员也可以在面板里修改助手的 LLM 配置，不必改 `.env` 或 `config/ai.php`：页面地址为 `/admin/agent-assistant-settings`（实际面板前缀以宿主为准），位于导航分组「Agent管理」，与「Agent 接入」页并列。

- **权限**：页面与全部动作受独立 ability `Manage:AgentAssistant` 保护，宿主需像 `Manage:AgentToken` 一样在 Gate 中定义它。没有该 ability 的用户看不到菜单项，直接访问页面或调用动作返回 403。该 ability 与 `Manage:AgentToken` 分开：能管理 OAuth 令牌不等于能改助手配置。
- **可配置项**：提供商（取自 `cmf-agent.assistant.providers`，内置 DeepSeek、通义千问（百炼 DashScope 兼容模式）、智谱 GLM、Kimi、硅基流动、火山方舟，以及 OpenAI 兼容的自定义 Base URL）、Base URL、模型名、API Key。模型名可手填，也可用「获取模型」按当前 Base URL 与密钥请求 `GET {base_url}/models` 拉取候选；「测试连接」会按当前表单值发起一次最小文本请求。
- **保存与生效**：保存写入 `cmf_agent_assistant_settings`（见迁移 `2026_12_23_000001_create_cmf_agent_assistant_settings_table.php`）的单行当前设置，立即改写运行时配置：`ai.providers.<provider>` 的 `driver` / `url` / `key` / `models.text.default`、`packstub-agents.provider`、`packstub-agents.failover`（清空）与 `packstub-agents.models.<provider>`（auto / fast / deep 都指向所选模型），并清除该 provider 已缓存的 AI 实例。同样的应用会在应用启动时和每个队列任务执行前各做一次，因此长驻 worker 也会跟随后台保存的配置。没有任何保存记录时助手保持原来的 `config/ai.php` 与环境变量行为不变。
- **密钥存储与回显**：保存的 API Key 用宿主 `APP_KEY` 加密后写入数据库（Eloquent `encrypted` 转换），页面与表单读取接口从不回显密钥，只提示当前是否已配置。APP_KEY 轮换后旧密文无法解密，会视为未配置，需要重新填写。
- **留空与清除语义**：
  - 首次保存且 API Key 留空：不保存密钥，继续使用环境或 `config/ai.php` 中的 Key。
  - 同一提供商再次保存且留空：保留已保存的密钥不变。
  - 切换到另一提供商并填写新密钥：以新密钥覆盖保存。
  - 切换到另一提供商但留空：清除已保存的旧密钥（不会带到新提供商），新提供商回退到环境或 `config/ai.php` 中的配置；之后切回原提供商时旧密钥不会恢复，需要重新填写。
  - 「清除密钥」动作：删除已保存的密钥，回退到环境或 `config/ai.php` 中的 Key；若环境中也没有 Key，助手将无法对话，页面会提示。
- **Base URL 校验**：只接受 http/https，且 http 仅允许 `localhost`、`127.0.0.1`、`::1`；不允许携带用户名密码、查询串或锚点，末尾 `/` 会被去掉。任意 https 地址都会被接受；测试连接与拉取模型列表会把密钥（本次输入、已保存或环境中的 Key）发往该地址，保存后的对话请求也会使用该地址。因此拥有 `Manage:AgentAssistant` 等价于可以更改助手的出口地址并把密钥发往该地址，只应授予可信管理员。

`cmf-agent.assistant` 配置项：

| 键 | 默认值 | 说明 |
| --- | --- | --- |
| `providers` | 内置 7 项 | 提供商目录：键名 => `label`、`driver`、`url`、`model`。每个条目都会成为运行时 `ai.providers.<key>`；非原生驱动的厂商使用 `openai-compatible` 驱动。 |
| `timeout` | `15` | 「测试连接」最小文本请求的超时秒数。 |
| `models_timeout` | `10` | `GET {base_url}/models` 请求的超时秒数（连接超时最多 5 秒）。 |
| `models_cache_ttl` | `300` | 拉取到的模型列表缓存秒数；缓存键是 provider、Base URL 与密钥的 SHA-256 哈希，不保存密钥本身。 |
| `models_max_bytes` | `1048576` | `/models` 响应体大小上限（字节）。 |

未验证边界：MySQL / PostgreSQL 实库迁移、真实厂商 `/models` 接口联调，以及宿主自行预置 `packstub-agents.platform_keys` 时的覆盖行为尚未验证（动态 provider 不登记进 `platform_keys`，但宿主预置同名条目时的行为未验证）；现有回归只在 SQLite 与模拟 HTTP 响应下执行。

## 配置

`config/cmf-agent.php`：

```php
return [
    // 挂载到哪个面板（仅在非租户面板生效）
    'panel' => 'admin',

    // 助手显示名称
    'name' => 'CMF 助手',

    // sync（请求内执行，默认）或 queue（队列 worker）
    'driver' => env('CMF_AGENT_DRIVER', 'sync'),

    // 使用 Packstub 的 /mcp 端点；外部客户端仅通过 OAuth 授权
    'enable_packstub_mcp' => false,
    'agent_access' => true, // 新 OAuth 授权体系总开关，不恢复手动签发页
    'oauth' => ['enabled' => false],
    'public_url' => env('CMF_AGENT_PUBLIC_URL'),

    // 宿主定义的 CmfAgentTool 子类
    'tools' => [
        App\Filament\AgentTools\UpdateArticleDraft::class,
    ],
];
```

`tools` 配置宿主自己的工具，自动发现到的工具仍会合并进来。

## 工具发现机制

其它模块在 `composer.json` 的 `extra.cmf-agent.tools` 声明工具，无需在 ServiceProvider 注册。工具类继承 `Quansitech\Cmf\Agent\CmfAgentTool`。如果模块可在未安装 Agent 的项目运行，可以在 Composer `suggest` 中声明此包，并让工具类只由发现机制加载。

```json
{
    "name": "vendor/cmf-module-example",
    "suggest": {
        "quansitech/cmf-module-agent": "启用本模块的 Agent 工具"
    },
    "extra": {
        "cmf-agent": {
            "tools": [
                "Vendor\\CmfModuleExample\\AgentTools\\ListOrders",
                "Vendor\\CmfModuleExample\\AgentTools\\ShowOrderStatus"
            ]
        }
    }
}
```

模块安装后，`AgentPlugin` 在构建后台助手时读取 Composer 安装目录中的 `composer/installed.json`（默认是 `vendor/composer/installed.json`），自动合并这些工具。安装声明工具的模块后 Composer 会写入该文件。修改已安装模块的声明后，运行 `composer update vendor/cmf-module-example` 重新导入该包的元数据；项目没有安装 `cmf-module-agent` 时，这些 `composer.json` 元数据不会被执行，也不会加载任何 Agent 类。

`AgentPlugin::toolClasses()` 会合并以下两类并校验它们都是 `Quansitech\Cmf\Agent\CmfAgentTool` 的子类：

1. 其它 Composer 包通过 `extra.cmf-agent.tools` 声明的工具；
2. 宿主在 `config('cmf-agent.tools')` 里显式配置的工具。

合并顺序是自动发现、宿主配置。两个类暴露同一个 MCP 工具名时，保留首次出现的声明，后续重复项只记录日志。自动发现里无效、损坏或无法实例化的声明也只记录日志并跳过，不会中断后台面板启动。宿主显式配置的工具若类名无效、无法实例化或无法读取工具名，会抛出 `InvalidArgumentException`，便于定位配置错误。

已有的自定义工具请在部署前改为继承 `CmfAgentTool`，将原来的 `run()` 改名为 `execute()`。如果旧类覆写了 `handle()`，先把业务逻辑移到 `execute()`，再移除该覆写。新基类的 `handle()` 和 `run()` 都是 `final`。未迁移的显式配置会抛出配置错误，自动发现会跳过仍继承旧基类的工具。上游 `packstub-agents:tool` 生成的工具也需要按上述步骤调整后再注册。

工具执行阶段的 `Quansitech\Cmf\Agent\ToolRejection` 和 Laravel `ValidationException` 会将业务拒绝或验证提示返回给调用者，请只使用可以公开的文案。`RuntimeException`、`InvalidArgumentException` 等其他异常只返回通用提示“工具执行失败。”。写工具执行业务完成后，如果结果转换或编码失败，响应会带 `executed: true` 和 `result_available: false`。此时先查询业务状态再决定是否重试，写工具仍应按业务需要实现幂等保护。

Packstub 工具日志默认记录参数和结果。按业务数据设置 `AGENT_TOOL_LOG`、`AGENT_TOOL_LOG_RESULTS` 和 `AGENT_REDACT`。

CMF 助手和 Packstub MCP 的内置 `tools/call` 使用同一套工具响应处理。采用 Packstub 标准 `AgentTool::handle()` 的工具会自动接入，包括默认注册的 `draw-chart`、有 `AgentResource` 时注册的 `show-table`，以及启用知识库查询后注册的 `search-knowledge-base`。工具保留原有名称、参数、返回结构和授权检查。直接继承 Laravel MCP `Tool` 或覆盖了 Packstub `handle()` 的工具，须迁移到 `CmfAgentTool`，才能通过内置处理器提供给助手和外部 MCP。标准处理器不再检查令牌的 `read`/`write` 能力或逐工具范围：权限实时跟随当前账号角色、租户、工具可用性与业务 Policy/数据范围。

通过 Laravel MCP 的 `Mcp::web()` 启动 Packstub `AgentServer` 或其子类时，内置 `tools/list` 和 `tools/call` 会在 `boot()` 结束且请求已绑定后按原类型解析工具类。在 `boot()` 中重新登记同一个内置处理器也适用。普通调用的工具构造器可注入 `Laravel\Mcp\Request`。若使用 Laravel MCP 的 `ToolSearch` 延迟工具组，构造器按上游行为看到外层请求，请在工具执行方法中读取子调用的参数。

宿主自行提供的 JSON-RPC 处理器或工具集合（例如覆盖 `ServerContext::tools()`）由宿主负责工具解析、授权和响应。STDIO 和非 HTTP transport 也由宿主负责。

嵌入表格与完整表格页使用对应 Filament Resource 的 `canViewAny()`、查询范围和列配置。资源应在查询中限制可见记录，并只配置可以展示的列。

## 工具读写类型

工具是否算写入工具，不由它写在 `tools` 还是 `extra.cmf-agent.tools` 决定，而是看工具类上有没有 `#[IsReadOnly]`：

- 有 `#[IsReadOnly]`：只读工具，后台对话中可直接执行。
- 没有该注解：默认按写入工具处理，后台对话会先要求人工批准；外部 MCP 不再区分 read/write 令牌能力，也没有工具快照，工具列表与调用资格实时跟随当前账号角色、租户、工具可用性与业务 Policy/数据范围。

```php
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Mcp\Request;
use Quansitech\Cmf\Agent\CmfAgentTool;

#[IsReadOnly]
final class ListOrders extends CmfAgentTool
{
    protected function execute(Request $request): array
    {
        // 查询前按当前用户检查业务权限。
        return [];
    }
}
```

新增只读查询工具时请显式加 `#[IsReadOnly]`；忘记加会走写入审批流程，虽然更安全，但会降低对话体验。

宿主示例 `App\Filament\AgentTools\UpdateArticleDraft`：修改草稿文章标题；没有 `#[IsReadOnly]`，Packstub 会在对话里要求人工批准，批准后才执行。

写入工具应自己开启事务、加锁并按当前用户鉴权。

```php
DB::transaction(function () use ($actor, $id, $newTitle, $oldTitle) {
    $article = Article::query()->lockForUpdate()->findOrFail($id);

    if (Gate::forUser($actor)->denies('update', $article)) {
        throw new \Quansitech\Cmf\Agent\ToolRejection('无权修改这篇文章。');
    }

    if ($article->status !== 'draft' || $article->title !== $oldTitle) {
        throw new \Quansitech\Cmf\Agent\ToolRejection('文章状态或标题已变化，请刷新后重试。');
    }

    $article->title = $newTitle;
    $article->save();
});
```

示例通过 Eloquent 保存。启用了模型审计时，审计事件会记录当前操作人。

## 外部 MCP 与 OAuth 授权

配置开启后，外部客户端使用 OAuth 授权码 + PKCE（S256）或设备授权（device authorization，见 `/agent-connect` 的脚本）流程：从 `/agent-connect` 或面板 Agent setup 复制 MCP 地址/命令，让客户端发现 OAuth 元数据并发起授权。登录后的同意页显著显示当前账号的姓名和邮箱（字段缺失时安全回退），只做一次“允许该客户端以当前登录身份访问 CMF”的确认；页面不逐工具勾选，也不展示读写范围或逐工具授权。

令牌不携带读写范围，也不携带工具名快照：授权只记录“哪个客户端、哪个人（以及哪个工作区）”。能调用哪些工具完全由每次请求现算——当前账号角色、当前租户、工具可用性与业务 Policy/数据范围——因此新注册的工具、角色放宽或收紧都会立即生效，既不需要重新授权，也不会因为旧快照而被永久挡在门外。`read`、`write` 仍作为协议兼容的 scope 名接受并按原样回显，但它们不再写入令牌能力、也不再放行或限制任何工具；写工具的资格与只读工具一样只看角色与业务 Gate。服务端仍会把同意页对应的 scope 绑定到本次授权请求，提交时不能借修改 POST 扩大客户端请求的范围。

Access token 默认 60 分钟。只有请求 `offline_access`、`oauth.refresh_token=true`，且客户端注册了 `refresh_token` grant 时才签发 refresh token；同意页也只在这种实际可签发的情况下展示离线访问；每次渲染会生成一次性 consent nonce，重复打开同一授权 URL 会让旧页面失效，`POST /oauth/authorize` 只接受该 nonce 对应的服务端快照。POST 还会核对展示时的 refresh 决策和 TTL，任一变化都会作废旧页面并要求重新授权。授权码保存确认时的 refresh 决策与 TTL；兑换时当前 TTL 不一致则拒绝兑换并终止该链，避免 POST 后配置或 grant 变化补发页面未承诺的 refresh token。refresh token 默认有效期 1 天；旧授权在轮换前保持原有 `refresh_expires_at`，每次实际签发新 refresh token 时才按当时的 `refresh_token_ttl_days` 计算。已完成旧版本授权、能够出示有效 refresh token 的链仍可继续轮换并升级到新记录。历史 `refresh_expires_at=null` 按旧 30 天策略从该行 `created_at` 推算，迁移会回填；null 不表示永不过期。支持 refresh token 的客户端必须保存每次轮换后的新值，不得复用旧 refresh token。

默认 MCP 端点是 `POST /mcp`，OAuth 路由前缀是 `/oauth`，可用配置修改。`/admin/agent-access` 手动令牌页已移除，旧路由/快照有恒拒保护，没有配置可恢复。`Manage:AgentToken` 仍用于 OAuth 授权与 MCP 调用，不是恢复旧页面的权限。

授权令牌使用 Sanctum，只证明持有人身份，能力里不含 `read` / `write`，也不含 `tool:{name}`（工作区部署下只含 `tenant:{slug}` 绑定）。将 Bearer token 交由 OAuth 客户端管理，不要把真实令牌粘贴进共享文档。`/mcp` 每次调用仍检查令牌持有人、面板支持、`Manage:AgentToken` 当前权限，拒绝通配 `*` 令牌和仅网页登录会话；业务工具再按当前角色、租户、资源 `create`/`update`/`viewAny`/`view` Gate 与业务 Policy、数据范围逐次判定。外部 MCP 写工具没有聊天中的逐次人工批准弹窗，应按最小角色授权，并在超时或结果不明时先读回再决定是否重试。

登录后的 `/admin/agent-guide` 在共享说明正文下展示“已授权客户端”。列表只包含当前 user_type + user_id 严格匹配、未撤销且仍有有效 access token 或 refresh token 的链；一条 OAuthChain 一行，按授权时间倒序，显示客户端名称、实际回调域名和 OAuthChain.created_at。列表中不展示 token、secret 或完整 chain_id。MySQL 的 `user_type` 使用 `utf8mb4_bin`，运行时 owner 查询也使用二进制比较，避免同一数字 ID 的大小写 morph type 互相命中。确认撤销后按本地链行 ID 和 owner 锁定目标链，令全部轮换 token 和底层 PAT 失效；只有赢得 active→revoked 状态迁移的请求记录一次可定位的 `revoke_ui` 事件，重复点击幂等，跨用户或伪造记录不会影响其他授权。

公开 `/agent-connect` 不显示账号、授权列表或其他授权数据。`oauth.enabled=false` 只关闭新授权，已有授权仍可在 Agent setup 查看和撤销；OAuth 表尚未安装时，说明页主体仍正常渲染，并在授权区显示安全降级提示。

当前模块的 `AgentPlugin::supportsPanel()` 仅挂载配置指定的非租户面板；不要把租户路径占位符或公开说明页当作租户支持承诺。

### 旧客户端迁移

旧手动令牌客户端应改用支持 OAuth 的 MCP 客户端，在上述接入说明入口发起新授权；不支持 OAuth 的客户端不能继续按旧签发页操作。删除手动签发页面**不会自动撤销所有已有 Sanctum PAT**：仍满足当前 MCP 认证、`Manage:AgentToken` 当前权限和有效期检查的已有令牌可能继续调用（旧令牌里的 `read`/`write`/`tool:{name}` 能力已被忽略，不再放行或限制任何工具）。要停用旧手动令牌，管理员需识别并撤销相应 PAT，避免误删其他用途令牌；此操作与升级分开审批。

早期 OAuth 无授权链记录的迁移处理、旧 `/mcp/admin` 接入及回滚限制见 [升级说明](UPGRADING.md)。不要假定所有旧令牌都被自动转换或自动失效。

部署或修改 MCP 开关后，重新生成配置和路由缓存，再用 `php artisan route:list --path=mcp -v` 确认端点包含 `AuthorizeMcpAccess`。旧路由缓存缺少授权中间件时返回 503；关闭 MCP 后，缓存残留端点返回 404。

## 权限与安全

- 工具作者可以通过 `$ability` 声明工具级 Gate。省略时，Packstub 不做这项工具级检查。
- 工具作者负责在 `execute()` 中对业务记录执行 Policy 检查，并在查询中应用数据范围。CMF 不会从工具类自动推断模型或记录权限。
- 写入工具在聊天中需要人工批准。外部 MCP 不再区分 read/write 令牌能力，也没有工具快照：只读与写工具的资格都实时跟随当前账号角色、租户、工具可用性与业务 Policy/数据范围，两个入口都依赖工具自身的业务授权。
- 不需要外部 MCP 时，把 `enable_packstub_mcp` 设为 `false`；MCP 与 OAuth 路由受开关保护，说明页显示维护态。
- `agent_access=false` 阻止新 OAuth 授权同意并使说明页显示维护态（不关闭 token/refresh/revoke 端点）；不是撤销操作，MCP 中间件不检查此键。`oauth.enabled=false` 同样不能当作撤销已有 PAT 的方式；已有授权仍可在登录后的 Agent setup 中查看和撤销。需用开关整体停止调用时关闭 MCP。
- `driver=queue` 时任务在 console 环境执行；若要让模型审计写入，需在宿主的 `config/audit.php` 设置 `'console' => true`，否则建议保持默认 `sync`。
- 已使用队列的项目升级时，先让旧任务执行完，再部署并重启 worker。此版本只替换新派发的任务，已入队的旧任务仍保存原来的任务类。

## 测试

在 monorepo 开发时使用测试 manifest 和对应的锁文件，从兄弟目录安装本地 `cmf-core`：

```bash
cd packages/qscmf-filament/agent
COMPOSER=composer.test.json composer install
php vendor/bin/phpunit -c phpunit.xml --do-not-cache-result
```

在独立拆分的 Agent 仓库中，请使用 `composer install` 和 `composer test`，通过包仓库安装已发布的 `quansitech/cmf-core`。

宿主示例测试：

```bash
php vendor/bin/phpunit --filter AgentChatTest --do-not-cache-result
```

包内测试覆盖工具发现、声明错误处理、MCP 授权和异常脱敏。宿主测试还覆盖草稿标题修改的审批与审计。

核对 MCP 路由：

```bash
php artisan route:list --path=mcp -v
```

默认配置下列表里没有 `POST mcp`。启用 `enable_packstub_mcp` 且 Packstub 的 `AGENT_MCP_ENABLED` 开关也开启时，应看到 `POST mcp` 和 `AuthorizeMcpAccess` 中间件。

租户路径说明：当 MCP 路径含 `{tenant}` 时，两处说明页均不提供 URL、命令或提示词，也不引导用户去面板取地址。请联系管理员核实该部署的工作区 MCP 支持并获取已验证的配置；不得自行猜测标识。本轮仅修正提示，不扩展租户授权或 MCP 能力。


## update 客户端并发契约（snapshot v2）

1. 先调用同一资源的 get/list，取得目标记录 ID 和 `snapshot`；缺快照时不得更新。
2. update 必须提交非 null 字符串 `expected_snapshot`，值为本次读取的完整 snapshot，连同 ID 和本次要修改的字段。`version` / 时间校验为可选附加条件，不能代替 snapshot。
3. 若返回冲突或格式失效，应重新 get/list，展示最新内容、重新确认修改后再提交；不得仅循环重放旧请求。

v2 使用现有 APP_KEY 域分离派生 HMAC-SHA256，完整主表原始字段（含 hidden/bypass）继续参与变化检测，但不输出这些字段。缺失或非法 APP_KEY 时不签发快照且更新失败关闭。v1 快照拒收；APP_KEY 轮换使已有 v2 快照失效，客户端必须重读。不新增生产密钥配置，也不要求本次部署轮换 APP_KEY。

仅默认数据库连接上的资源开放写工具（create/update）；非默认连接资源只保留 list/get 只读，不生成也不执行 create/update，其 list/get 也不访问 `cmf_agent_write_versions`（版本表由迁移只在默认连接创建）。快照不保护关联关系变化。主键被查询投影别名替换且不能与真实主表键一致时，get/list/update 保守拒绝，不提供可误用的并发令牌。标准工具、实际注册的 MCP resources 与 prompts 的读取不再检查令牌 read scope（读写授权已取消），改由当前角色、租户与业务 Policy 决定；resources/prompts 仍整体不对 MCP 开放，只开放四个固定入口工具。
