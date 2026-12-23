# Agent OAuth-only 升级说明

本说明对应包含 OAuth、ResourceTools、prestart 和默认花费限制变更的版本（PR #12），不是既有已发布版本号承诺。发布者应明确版本与变更范围后再发布；生产配置、迁移和部署须另行批准。本说明同时覆盖 PR #15 的后台「助手设置」页（`Manage:AgentAssistant`、迁移 `2026_12_23_000001`）。

## 行为变化与客户端迁移

- 手动 `/admin/agent-access` 签发页永久移除，不提供恢复开关；残留缓存路由和旧 Livewire 快照也被拒绝。此变更是 OAuth-only 产品选择，旧书签和旧操作说明不再适用。
- 使用公开 `/agent-connect` 或面板 `/admin/agent-guide` 的说明，让支持 OAuth 授权码 + PKCE（S256）的客户端重新发起授权；支持设备授权的客户端可直接按公开页脚本走 device authorization，无需 localhost 回调端口。登录后的同意页显示当前账号并只确认一次“以当前身份访问 CMF”，不再展示 read/write 范围，也不再逐工具勾选。地址前缀以实际部署配置为准；不支持 OAuth 的客户端需要升级或替换，不能通过旧签发页取得新令牌。
- `read` 与 `write` 不再面向用户，也不再是令牌能力：同意页不再展示读写选择，令牌里不写 `read`/`write`。两个名字仍作为协议兼容的 scope 接受并按原样回显，但不再隐含或限制任何工具——此前要求“只读工具需 `read`、写工具需 `write`”的旧授权已经失去这层含义。工具资格改由每次请求现算的当前角色、租户、工具可用性与业务 Policy/数据范围决定。
- 取消逐工具授权与工具名快照：令牌不再携带 `tool:{name}` 能力，也不再有“确认时角色允许的工具清单”。新增工具、角色放宽或收紧都立即生效，不需要重新授权，也不会被旧快照长期拦住；已经签发、带旧快照的令牌同样按新口径现算，旧 `tool:{name}` 能力被忽略而不是继续收紧。确认时无可用工具不再产生“空快照”授权。客户端仍不能在提交阶段把 read 请求改成 read write，也不能新增 `offline_access` 等未展示的 scope。
- 原手动 Sanctum PAT 不因页面移除自动全部失效，也不会自动转成 OAuth 授权链。仍满足当前 MCP 的认证、有效期与 `Manage:AgentToken` 权限检查者可能继续调用；旧令牌里的 `read`/`write`/`tool:{name}` 能力不再收紧也不再放行任何工具，能否调用只看当前角色与业务 Gate。管理员如需退役它们，应单独识别并撤销对应 PAT，不要清空整个 personal_access_tokens 表。
- OAuth access token 仍由 Sanctum 承载。正常轮换时客户端必须保存新的 refresh token；旧值重放会触发对应授权链撤销，不能把失败请求无限重试。
- Access token 默认有效期保持 60 分钟；refresh token 默认有效期由 30 天改为 1 天，且只在请求 `offline_access`、系统允许签发且客户端注册 `refresh_token` grant 时展示承诺并实际签发。该决定仍随授权码记录，换 code 前配置变化不会补发未展示的 refresh token。旧授权在轮换前保持原有效期；已签发的历史 refresh token 仍可继续轮换并升级记录。每次实际签发新 refresh token 才读取当时的 `refresh_token_ttl_days`，不会追溯改写旧到期时间。历史 `refresh_expires_at=null` 的 refresh 行按旧 30 天策略从 `created_at` 推算并回填，null 不代表无限期，也不绕过撤销或过期判断。
- 登录后的 `/admin/agent-guide` 新增当前账号的已授权客户端列表和整链撤销；公开 `/agent-connect` 仍不包含账号或授权数据。`oauth.enabled=false` 不影响已有授权的查看/撤销，OAuth 表缺失时说明页主体安全降级。
- `agent_access`（env 名仍为 `CMF_AGENT_ACCESS_PAGE`）沿用旧键，但只阻止新授权同意并令说明页显示维护态；它不关闭 token/refresh/revoke 端点，也不撤销现有 PAT。`oauth.enabled=false` 关闭 OAuth 路由（含缓存路由的请求检查），不是 PAT 撤销机制。停止 MCP 调用应关闭 `enable_packstub_mcp` 或撤销具体令牌。
- 旧 CMF `/mcp/admin` 不由本模块提供。旧表删除、用户类型合并等历史迁移是否已经执行，必须由宿主检查；本次新增迁移不会自动把旧系统令牌转换为 OAuth。客户端应按当前说明改用实际 MCP 地址并重新授权。

## 配置与发布检查

1. 确认认证模型具备 Sanctum `HasApiTokens`，令牌表存在，授权用户拥有 `Manage:AgentToken`。
2. 开启 `cmf-agent.enable_packstub_mcp`、`cmf-agent.oauth.enabled`、`cmf-agent.agent_access` 和 `packstub-agents.mcp.enabled`；设置可信 `CMF_AGENT_PUBLIC_URL`，生产使用 HTTPS。不要从访客 Host 拼接共享接入地址。
3. 核对迁移执行状态并在批准窗口执行迁移；迁移不只增加测试表，详见下一节。启用缓存时重建配置/路由缓存，核对 MCP 含 `AuthorizeMcpAccess`，OAuth 元数据与真实端点一致。
4. 以最终版本完成 OAuth 授权、角色/租户/业务 Policy 拒绝、令牌刷新/撤销、聊天首轮流式和说明页回归。当前插件只支持指定的非租户面板，租户路径部署需单独确认，不要把占位符地址交给客户端。
5. 自动资源工具默认关闭；写工具还需全局及逐资源显式启用，不生成 delete。外部 MCP 写入没有聊天逐次审批弹窗，需核对字段策略并按最小角色授权；权限实时跟随当前账号角色、租户、工具可用性与业务 Policy/数据范围，没有工具快照，也不再区分 read/write 令牌能力。
6. 六项花费限制的 env 未设置时默认为 null（不限）；显式值仍生效，运营层覆盖仍可适用。通过 `cmf-agent.spend_limits` 或其 AGENT_* env 配置这六项，不要依赖宿主 `packstub-agents.limits` 同名项覆盖模块 boot 合并。`prompt_max_chars` 保留 2000。发布前评估费用风险并配置所需限额。
7. 后台「助手设置」页（PR #15）的升级步骤：执行迁移创建 `cmf_agent_assistant_settings`；为需要修改助手 LLM 配置的管理员授予 `Manage:AgentAssistant`（未授予者看不到菜单项，页面与动作返回 403；该 ability 与 `Manage:AgentToken` 分开）；启用 `config:cache` 的宿主升级后须重建配置缓存（`php artisan config:cache`），并重启常驻进程与队列 worker，让启动时与任务前的配置应用使用新代码。没有保存记录时助手保持原有 `config/ai.php` 与环境变量行为；后台保存后会覆盖运行时 `ai.providers.<provider>`、`packstub-agents.provider`、`packstub-agents.failover` 与 `packstub-agents.models.<provider>`，详见 [README](README.md)。

## 生产迁移的真实影响

| 迁移 | up 行为 | down / 不可逆部分 |
| --- | --- | --- |
| `database/migrations/2026_12_10_000001_create_cmf_agent_oauth_tables.php` | 创建 OAuth clients、codes、tokens、chains、events 五表 | down 删除这些表及其授权/审计数据；不会据此保证关联 Sanctum PAT 全部撤销 |
| `database/migrations/2026_12_11_000001_add_chain_id_and_revoke_legacy_oauth.php` | 兼容已执行早期基础迁移的宿主：补 chains 表与 chain_id 列；从已有 codes/tokens 回填链；对 chain_id 为 NULL 的旧 OAuth token 标记撤销，并删除其 access_token_id 精确关联的 PAT；消费无链且未消费的授权码 | down 有意为空，不恢复被删 PAT、不还原撤销/消费状态、不删除链字段；重新授权是恢复这些客户端访问的方式 |
| `database/migrations/2026_12_12_000001_create_cmf_agent_write_versions_table.php` | 创建 cmf_agent_write_versions，存储资源记录的乐观并发版本 | down 删除版本表与版本历史，不能视为无损操作；运行中的写工具依赖此表 |
| `database/migrations/2026_12_13_000001_add_user_lookup_index_to_cmf_agent_oauth_chains.php` | 为 OAuthChain 的 user_type + user_id 授权列表查询补复合索引；已有等价索引时跳过 | down 仅在存在本迁移命名的索引时删除；不删除授权数据 |
| `database/migrations/2026_12_14_000001_enforce_binary_user_type_collation.php` | 在 MySQL/MariaDB 把 chains/codes/tokens 的 `user_type` 改为 `utf8mb4_bin`，使 morph type 大小写严格隔离；SQLite 无操作，运行时 owner 查询也不依赖该迁移 | down 有意为空，不回退为大小写不敏感比较 |
| `database/migrations/2026_12_14_000002_backfill_legacy_oauth_refresh_expiry.php` | 对 `refresh_token_hash` 非空且 `refresh_expires_at` 为 null 的历史行，按 `created_at + 30 天` 回填；无 refresh token 的行保持 null | down 有意为空，避免重新引入 null=永不过期的歧义 |
| `database/migrations/2026_12_23_000001_create_cmf_agent_assistant_settings_table.php` | 创建 cmf_agent_assistant_settings，保存后台「助手设置」页的单行当前配置（provider、base_url、model、加密的 api_key、updated_by）；表已存在时跳过 | down 删除该表及已保存的设置与密钥密文；删除后助手回退到 `config/ai.php` 与环境变量 |

补偿迁移不是“撤销所有旧令牌”：只按无链 OAuth token 记录中的 access_token_id 删除对应 PAT；无关手动 PAT 不在该筛选范围。全新安装的基础迁移已经创建链结构，通常没有旧授权需要撤销；升级前仍须检查实际数据。

实现依据：上述迁移、`src/Http/AuthorizeMcpAccess.php`、`src/AgentPlugin.php`、`src/CmfAgentServiceProvider.php`、`src/OAuth/OAuthIssuer.php`、`src/Assistant/AssistantSettings.php`、`src/Pages/AssistantSettingsPage.php`、`config/cmf-agent.php`。这不是迁移命令的自动执行指令。

助手设置迁移与页面的回归只在 SQLite 与模拟 HTTP 响应下验证；MySQL / PostgreSQL 实库迁移、真实厂商 `/models` 接口联调，以及宿主自行预置 `packstub-agents.platform_keys` 时的覆盖行为尚未验证。

## 回滚边界

- 未部署时可撤回代码提交或 PR，但先检查后续依赖；不能只回到缺少路由/面板接线的早期说明页提交。
- 已部署时先停止流量/写入并核对新旧应用、队列任务、迁移与授权状态，再制定回滚步骤；不要盲目 migrate:rollback。基础迁移 down 会丢授权数据，补偿迁移 down 不恢复旧凭据，版本表 down 会丢并发历史。
- 删除 OAuth 数据表不会可靠撤销所有已经签发的 Sanctum PAT；回滚应用前需另行评估它们是否仍可被旧认证链使用。
- 如确需恢复升级前数据，须在批准的恢复窗口使用升级前的一致性数据库快照并同步恢复代码；这会影响快照后的新授权和业务写入，不能保证无损。撤销、到期、已删除的令牌不要通过改标记“恢复有效”，应重新授权。

常规安装与接入见 [README](README.md)。

租户路径说明：当 MCP 路径含 `{tenant}` 时，两处说明页均不提供 URL、命令或提示词，也不引导用户去面板取地址。请联系管理员核实该部署的工作区 MCP 支持并获取已验证的配置；不得自行猜测标识。本轮仅修正提示，不扩展租户授权或 MCP 能力。

## 安全返修边界（review 6221147162）

- OAuth PAT 完成批量、静默或单条删除后，其 refresh 不再续发；身份错配也撤销整链。正常轮换保留宿主模型事件，仅按连接和 PAT 主键抑制本模块的递归监听器。事务内逐模型删除在 deleting 仅预锁 chain，deleted 才撤销；无外层事务的 DELETE 语句完成后再执行撤销，不创建跨事件事务。任意 SQL/静默/批量删除不触发事件，refresh 会检查 PAT 是否仍存在。宿主 observer 自行取得其他业务锁的顺序不受本模块控制。
- 物理清理过期 access PAT 会终止关联 refresh，即使 refresh 自身尚未到期。运维清理任务必须按这一撤销语义安排，不能把 access 到期等同于必须立即物理删除。
- columns_bypass 同时限制生成工具的读取与写入；裸字段匹配各层同名段，路径匹配自身及后代，不支持通配。全局与逐资源名单叠加，不能覆盖 hidden 或硬禁名单。
- resources=[] 保持不开放；tools=[] 保持不生成。exclude 在发现与调用两层拒绝。分页上限取硬上限 50、全局及资源限制最小值；名称和持久绑定仍强制稳定。
- update 业务字段均可省略，但已提交必填字段仍不得为空。空 fillable 仅在明确 guarded=[]、候选可 fill 且 write_fields 显式点名时放行。
- 首版仅为整数主键生成 get/update；字符串或 UUID 主键保留 list，不自动提供 get/update。is_first_party 缺省 false，仅严格布尔 true 显示第一方身份，不代表第三方安全认证。
- read/write 已不再面向用户、也不写入令牌能力（仅保留为兼容 scope 名）；update 仍强制业务并发快照。写工具（create/update）只对默认连接资源生成与执行，非默认连接资源仅 list/get 只读；版本表只在默认连接建表，不实施跨连接版本表 DDL。SQLite 功能回归不能证明 MySQL/PostgreSQL 真并发、生产升级或性能预算通过。


## update 客户端并发契约（snapshot v2）

1. 先调用同一资源的 get/list，取得目标记录 ID 和 `snapshot`；缺快照时不得更新。
2. update 必须提交非 null 字符串 `expected_snapshot`，值为本次读取的完整 snapshot，连同 ID 和本次要修改的字段。`version` / 时间校验为可选附加条件，不能代替 snapshot。
3. 若返回冲突或格式失效，应重新 get/list，展示最新内容、重新确认修改后再提交；不得仅循环重放旧请求。

v2 使用现有 APP_KEY 域分离派生 HMAC-SHA256，完整主表原始字段（含 hidden/bypass）继续参与变化检测，但不输出这些字段。缺失或非法 APP_KEY 时不签发快照且更新失败关闭。v1 快照拒收；APP_KEY 轮换使已有 v2 快照失效，客户端必须重读。不新增生产密钥配置，也不要求本次部署轮换 APP_KEY。

仅默认数据库连接上的资源开放写工具（create/update）；非默认连接资源只保留 list/get 只读，不生成也不执行 create/update，其 list/get 也不访问 `cmf_agent_write_versions`（版本表由迁移只在默认连接创建）。快照不保护关联关系变化。主键被查询投影别名替换且不能与真实主表键一致时，get/list/update 保守拒绝，不提供可误用的并发令牌。标准工具、实际注册的 MCP resources 与 prompts 的读取不再检查令牌的 read scope，改由当前角色、租户与业务 Policy 决定；resources/prompts 仍整体拒绝，只开放四个固定入口工具。


## 目标版本 v2.2.0（未发布）

本次破坏性授权边界调整计划在 v2.2.0 生效；这是目标版本说明，不表示已发布、已打 tag、已部署或已迁移。授权令牌不按 read/write 或 tool:{name} 能力分流，四个固定 CMF MCP 入口通过 `cmf_call_tool` 按当前用户角色、租户和业务 Policy 实时判断；应用自行挂载的 AgentServer 仍遵循其工具原有的令牌能力校验。
