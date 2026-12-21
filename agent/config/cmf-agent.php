<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | The panel the assistant is mounted on
    |--------------------------------------------------------------------------
    |
    | One panel per deployment: the assistant reads and acts as that panel's
    | current person. Set it to the panel id from your PanelProvider.
    |
    */
    'panel' => env('CMF_AGENT_PANEL', 'admin'),

    /*
    |--------------------------------------------------------------------------
    | Public connection guide address
    |--------------------------------------------------------------------------
    |
    | The public /agent-connect page shows an MCP address built from this base
    | URL (no trailing slash). Leave it empty to use app.url. Set it explicitly
    | when the app runs behind a proxy or answers on several hostnames: the page
    | then never echoes a Host header that a visitor supplied.
    |
    */
    'public_url' => env('CMF_AGENT_PUBLIC_URL'),

    /*
    |--------------------------------------------------------------------------
    | MCP server
    |--------------------------------------------------------------------------
    |
    | The MCP endpoint is what an outside agent connects to. It is served by
    | the packstub-agents package; here we decide whether this app exposes it
    | and register the middleware that keeps it to this panel and only signed
    | in people carrying an agent access token.
    |
    */
    'enable_packstub_mcp' => env('CMF_AGENT_ENABLE_MCP', false),

    /*
    |--------------------------------------------------------------------------
    | Agent token system master switch
    |--------------------------------------------------------------------------
    |
    | This is the MASTER switch for the whole agent token system. Both the OAuth
    | authorization endpoints and the consent screen abort when it is off, so
    | turning it off disables OAuth and the Agent 接入 guide page shows its
    | maintenance state. Tokens that were already issued keep working unchanged:
    | the /mcp middleware never consults this switch, so no live client is cut
    | off by turning it off.
    |
    | The manual token page (hand-minted personal tokens) is no longer part of
    | this package at all: it is never registered on the panel and there is no
    | switch that brings it back. Every outside client signs in through OAuth.
    |
    */
    'agent_access' => env('CMF_AGENT_ACCESS_PAGE', true),

    /*
    |--------------------------------------------------------------------------
    | Tools
    |--------------------------------------------------------------------------
    |
    | Extra tools (AgentTool subclasses) this app exposes to the assistant, on
    | top of the resource tools below. Each is authorized by the same Gate
    | ability the rest of the panel uses.
    |
    */
    'tools' => [],

    /*
    |--------------------------------------------------------------------------
    | Resource tools
    |--------------------------------------------------------------------------
    |
    | When enabled, every resource in the whitelisted resources list below gets
    | read-only "list" and "get" tools generated for it, gated by the panel's
    | own viewAny / view abilities. Off by default: a resource tool is a
    | capability, so a deployment opts in.
    |
    |  resources      explicit whitelist of resource classes to generate tools
    |                 for. [] = an explicit empty whitelist (generate nothing);
    |                 opt in by listing classes. There is no "all" fallback.
    |  exclude        resource classes to leave out. Checked at generation AND
    |                 at call time, so an older token cannot reach an excluded
    |                 resource either.
    |  (tool names are stable: a readable slug of the resource class plus an
    |   8-char hash of the resource class; not configurable)
    |  per_page_max   global clamp for the list tool page size; the effective
    |                 limit is min(50, per_page_max, resources.<R>.per_page_max)
    |  columns_bypass field paths (dot-layered) that are NEVER returned or
    |                 writable, enforced at every data outlet
    |  persist_resources always on: the resource<->tool name binding is persisted
    |                 permanently so tool names stay valid "forever". Kept as an
    |                 explicit true flag; bindings are authorization history and
    |                 outlive ordinary caches.
    |
    |  Per-resource write policy, declared inside resources.<ResourceClass>:
    |  locked_fields          fields never writable by an Agent write tool
    |  locked_fields_on_create / locked_fields_on_update
    |                         operation-specific locks (locked_fields wins always)
    |  field_descriptions     field => description injected into MCP inputSchema
    |                         (falls back to the form helperText when absent)
    |
    */
    'resource_tools' => [
        'enabled' => env('CMF_AGENT_RESOURCE_TOOLS', false),

        'resources' => [],

        'exclude' => [],

        'per_page_max' => 50,

        'columns_bypass' => [],

        'persist_resources' => true,

        /*
        |--------------------------------------------------------------------------
        | Write tools (create / update)
        |--------------------------------------------------------------------------
        |
        | A write tool is a much larger capability than a read tool, so a
        | deployment opts in twice: once here, and once per resource by listing
        | 'create' / 'update' in that resource's tools. delete is deliberately
        | never generated. Who may actually write is decided on every call from
        | the current role (write ability), the resource create/update Gate and
        | the business Policy - never from the shape of the access token.
        |
        */
        // 写工具（create/update）只对默认数据库连接上的资源生成与执行：非默认连接资源仅保留
        // list/get 只读，不生成也不执行写工具，其 list/get 也不会访问版本表。
        'write_tools' => [
            'enabled' => env('CMF_AGENT_WRITE_TOOLS', false),

            // 已废弃，保留只为兼容旧配置：读写分开授权与逐工具授权已按已确认方案取消。
            // 无论 true 还是 false，OAuth/CMF 访问令牌都不再要求点名 tool:{name}，
            // 写工具是否可用只看当前角色、资源 Gate 与业务 Policy。
            'require_explicit_scope' => true,

            // 版本表名由 WriteVersionStore::TABLE 单一常量提供（运行时与迁移共用），不再支持自定义表名配置。
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | OAuth 2.1 (authorization code + PKCE + DCR)
    |--------------------------------------------------------------------------
    |
    | Lets outside MCP clients sign in through the panel itself and receive an
    | agent access token scoped to the tools the person's role allowed at
    | confirmation. Off by default: the whole authorization server only exists
    | when enabled. The residual risk (MCP side has no per-call approval popup)
    | is contained by the tool-name snapshot, the separate write scope, and a
    | fresh role check on every call.
    |
    |  path                          route prefix for the OAuth endpoints
    |  access_token_ttl_minutes      lifetime of the issued Sanctum token
    |  refresh_token               allow issuing a rotating refresh token for offline_access
    |  refresh_token_ttl_days      lifetime of each newly issued refresh token; existing rows keep their expiry
    |  code_ttl_seconds            lifetime of an authorization code
    |  dynamic_client_registration RFC 7591 self-service client sign-up
    |  allowed_loopback_redirects  allow http://127.0.0.1 / localhost redirects
    |  clients                     statically configured clients (bypass DCR)
    |  rate_limits                 "maxAttempts,decayMinutes" per endpoint
    |
    */
    'oauth' => [
        'enabled' => env('CMF_AGENT_OAUTH_ENABLED', false),

        'path' => 'oauth',

        'access_token_ttl_minutes' => 60,

        'refresh_token' => true,

        'refresh_token_ttl_days' => 1,

        'code_ttl_seconds' => 300,
        // RFC 8628-style device flow shown in the official integration script.
        'device_code_ttl_seconds' => (int) env('CMF_AGENT_DEVICE_CODE_TTL_SECONDS', 600),
        'device_poll_interval_seconds' => (int) env('CMF_AGENT_DEVICE_POLL_INTERVAL_SECONDS', 5),

        'dynamic_client_registration' => true,

        'allowed_loopback_redirects' => true,

        'clients' => [
            // 'client_id' => [
            //     'name' => 'My OAuth App',
            //     'secret' => 'plain-secret-shown-by-your-app',
            //     'redirect_uris' => ['https://app.example/callback'],
            //     'grant_types' => ['authorization_code', 'refresh_token'],
            //     'token_endpoint_auth_method' => 'client_secret_basic',
            //     'is_first_party' => false,
            // ],
        ],

        'rate_limits' => [
            'token' => '60,1',
            'authorize' => '30,1',
            'register' => '10,60',
            'revoke' => '60,1',
            // Each endpoint has its own named limiter, so these never share a bucket.
            'mcp' => '60,1',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 默认花费限制
    |--------------------------------------------------------------------------
    |
    | packstub/agents 的默认 limits 在 vendor 配置里（每用户 6 次/分、每工作区
    | 150 次/天、60 万 token/天等）。本模块只覆盖 6 个花费项为不限制（null），
    | 不改 vendor；需恢复限制时在 .env 里设置对应 AGENT_* 变量即可。
    | prompt_max_chars 不是花费项，仍沿用 packstub 的 2000 上限。
    |
    */
    'spend_limits' => [
        'turns_per_minute' => env('AGENT_TURNS_PER_MINUTE'),
        'turns_per_day' => env('AGENT_TURNS_PER_DAY'),
        'tokens_per_day' => env('AGENT_TOKENS_PER_DAY'),
        'tokens_per_month' => env('AGENT_TOKENS_PER_MONTH'),
        'user_tokens_per_day' => env('AGENT_USER_TOKENS_PER_DAY'),
        'user_tokens_per_month' => env('AGENT_USER_TOKENS_PER_MONTH'),
    ],

];
