# CmsPro-Codex代理转发-特性清单

> 版本：1.0.5 | 更新日期：2026-10-18
> 应用版本：1.0.5 | 应用 ID：cmspro.codexproxy

本清单逐项列出自研应用「Codex 代理转发」已实现的功能特性、对应实现位置与关键行为，供功能核对、二次开发与验收使用。

---

## 一、对外 API（OpenAI 兼容）

| 序号 | 特性 | 实现位置 | 说明 |
|------|------|----------|------|
| 1.1 | 对话补全端点 | `Controllers/Proxy/ProxyController::chatCompletions` | `POST /api/codex/v1/chat/completions`，支持流式与非流式 |
| 1.2 | 模型列表端点 | `ProxyController::listModels` | `GET /api/codex/v1/models`，返回 OpenAI 格式 `{object:list,data:[...]}` |
| 1.3 | 兼容根路径 | `Routes/home-api.php` | `GET /api/codex/v1/` 等价于模型列表，兼容只填 Base URL 的客户端 |
| 1.4 | 版本前缀可配 | 配置项 `proxy_prefix` | 固定前缀 `api/codex` + 版本号（默认 `v1`），改动后客户端地址需同步修改 |
| 1.5 | Bearer 鉴权 | `ProxyController::authenticate` | 配置 `proxy_api_key` 后校验 `Authorization: Bearer {key}`（`hash_equals` 时序安全比较）；留空则不鉴权 |
| 1.6 | 参数校验 | `ProxyController::chatCompletions` | `messages` 为空返回 400 `invalid_request_error`；`model` 缺省填 `default_model` |
| 1.7 | 图像能力校验 | `ProxyController::hasImageContent` | 请求含 `image_url` 且目标模型未标记图像能力时返回 400，避免上游报错 |
| 1.8 | 统一错误结构 | `ProxyController::errorResponse` | 错误响应遵循 OpenAI 格式：`{error:{message,type,param,code},choices:[]}` |
| 1.9 | 无可用账号响应 | `ProxyService::resolveNoAccountError` | 无可用账号返回 503 `server_error`；代理池耗尽且本地槽占用时返回 429 `rate_limit_error` |

---

## 二、协议转换（Responses ↔ Chat Completions）

| 序号 | 特性 | 实现位置 | 说明 |
|------|------|----------|------|
| 2.1 | 请求转换 | `ProtocolConverter::convertRequest` | Chat Completions 请求 → Codex Responses 请求（instructions/input/工具/工具选择/采样参数） |
| 2.2 | 多模态内容 | `ProtocolConverter::flattenContent` | 文本、图像（`image_url` → `input_image`）内容块转换 |
| 2.3 | 工具（函数调用） | `ProtocolConverter::convertTools` / `convertToolChoice` | tools 定义与 tool_choice 语义映射；无参工具的空参数 schema 归一为合法对象（防上游 `[] is not of type object` 拒绝整个请求） |
| 2.4 | 流式事件转换 | `ProtocolConverter::convertStreamEvent` | Responses SSE 事件实时转为 Chat Completions chunk（含首包 role、内容增量、思考过程增量、工具调用分片、结束 chunk） |
| 2.5 | 非流式聚合 | `ProtocolConverter::aggregateStreamEvents` | 汇聚全部事件为单个 `chat.completion` 响应体 |
| 2.6 | 用量映射 | `ProtocolConverter::mapUsage` | `input_tokens/output_tokens` → `prompt_tokens/completion_tokens/total_tokens` |
| 2.7 | 结束原因推断 | `ProtocolConverter::getFinishReason` | 依据输出内容（函数调用 / 正常结束）推断 `tool_calls` 或 `stop` |
| 2.8 | 显示模型名回写 | `ProtocolConverter::setDisplayModel` | 响应中 model 字段回写客户端请求的模型名（别名），不暴露上游真实模型 ID |
| 2.9 | 思考过程透传 | `ProtocolConverter::extractReasoningText` | 上游推理内容映射为 `reasoning_content` 增量 |
| 2.10 | 转换器不共享状态 | `ProxyService::prepareStreamAttempt` | 每次尝试通过 `app()` 新建转换器实例，避免长驻单例串流 |
| 2.11 | 推理强度参数映射（请求侧） | `ProtocolConverter::applyOptionalParams` | 客户端 `reasoning_effort`（白名单 minimal/low/medium/high/xhigh）映射为 Responses `reasoning.effort`；无值不下发、非法值忽略（防上游 400）；`minimal` 仅下发 effort，其余附 `summary=auto` 请求思考摘要，使思考过程经 `reasoning_content` 下发 |

---

## 三、账号管理与 OAuth 续期

| 序号 | 特性 | 实现位置 | 说明 |
|------|------|----------|------|
| 3.1 | 账号增删改查 | `Controllers/Admin/AccountController` | 后台账号管理页，支持关键字检索（名称/邮箱/账号 ID/备注） |
| 3.2 | auth.json 单条新增 | `AccountController::credentialFromInput` | 粘贴 Codex `auth.json` 全文自动解析 `tokens` 节点，或分字段填写令牌 |
| 3.3 | 批量导入 | `AccountController::import` / `extractAuthObjects` | 支持单份 / 多份拼接 / JSON 数组 / 裸 tokens 对象；大括号平衡扫描拆分；单条失败不中断整体并返回逐条明细 |
| 3.4 | 令牌加密存储 | `Models/Account.php` | `access_token/refresh_token/id_token` 使用 `encrypted` cast 加密存储，`$hidden` 隐藏不外泄 |
| 3.5 | id_token 解析补全 | `CodexApiClient::parseIdToken` | 从 id_token 解析 email / chatgpt_account_id / plan_type，自动补齐入库字段 |
| 3.6 | 令牌自动续期 | `AccountService::getValidAccessToken` / `CodexApiClient::refreshAccessToken` | 剩余有效期低于 `token_refresh_ahead`（默认 300 秒）时提前刷新，refresh_token 轮换结果持久化 |
| 3.7 | 账号调度排序 | `AccountService::getAvailableAccount` | 先按「账号 + 模型」额度耗尽与「该模型支持的账号」（`supported_account_ids`）过滤 → 占用出口的账号靠后 → 今日未使用优先 → `priority` 降序 → `call_count` 升序 → `id` 升序，取行锁 `lockForUpdate` |
| 3.8 | 模型维度额度隔离 | `AccountService::getAvailableAccount` / `Models/AccountQuota` | 额度耗尽按「账号 + 模型」维度标记，同一账号在模型 A 耗尽不影响模型 B 可用 |
| 3.9 | 额度耗尽标记与恢复 | `AccountService::markExhausted` / `autoRecover` | 按上游 `resets_in_seconds` 或文案（如 `try again in 3h 20m`）计算恢复时间，无法解析时回退 `auto_recover_hours`（默认 24 小时） |
| 3.10 | 认证失败处理 | `AccountService::markAuthFailed` | refresh_token 失效（invalid_grant）时置 `auth_failed` 状态、清空 access_token、记录 `last_error` 与 `auth_failed_at` |
| 3.11 | 连通性测试 | `AccountService::testAccount` | 单账号测试与「测试全部」；测试过程同步更新账号状态（登录失效 / 恢复启用） |
| 3.12 | 优先级切换 | `AccountController::setPriority` | 设为优先（`priority=1`）或取消优先，恢复按调用次数轮询 |
| 3.13 | 占用出口展示 | `AccountController::list` | 列表展示账号当前绑定的代理出口（代理名称 / 直连本地）与额度耗尽详情（含该账号+模型历史 tokens、调用数） |
| 3.14 | refresh_token 脱敏预览 | `AccountController::maskToken` | 列表展示前 6 后 4 打码预览，便于核对授权而不泄露凭证 |
| 3.15 | 状态统计 | `AccountService::getStatusStatistics` | 汇总启用 / 额度耗尽 / 禁用 / 认证失败 / 总数，供控制面板展示 |
| 3.16 | 账号用量拉取 | `AccountService::refreshUsage` / `CodexApiClient::fetchUsage` | 取有效令牌调用上游 `GET /backend-api/wham/usage`，归一化为用量快照并写入 `usage_snapshot` / `usage_updated_at`；上游更权威的 `plan_type` 非空时同步覆盖本地套餐 |
| 3.17 | 用量归一化 | `AccountService::normalizeUsage` | 解析套餐、主/次滚动窗口（百分比、周期中文label、重置时刻）、Credits 余额、手动重置次数（banked reset）、附加限额（Pro 专属模型等） |
| 3.18 | 套餐与重置规则映射 | `AccountService::describePlan` / `PLAN_RESET_RULES` | 依 `plan_type`（含 `chatgpt_plus`、`business_premium` 等前后缀取值）映射套餐中文名与用量重置规则说明，总量按 Free / Go / Plus / Pro / Business / Team / Enterprise / Edu 差异化展示 |
| 3.19 | 用量刷新入口 | `AccountController::refreshUsage` / `refreshUsageAll` | 后台账号列表支持单账号「刷新该账号用量」与批量「刷新用量」，仅点击时实时拉取上游，打开列表不请求上游 |

---

## 四、故障转移与流式体验

| 序号 | 特性 | 实现位置 | 说明 |
|------|------|----------|------|
| 4.1 | 多账号故障转移 | `ProxyService::bufferedChatCompletions` / `doStreamChat` | 失败自动切换下一账号，重试上限受启用账号数与 `max_account_retries` 约束 |
| 4.2 | 已输出不再切号 | `ProxyService` 上下文 `has_output` | 一旦向客户端输出内容即锁定账号，避免响应内容混流 |
| 4.3 | 零输出判定 | `ProxyService::responseHasContent` | 上游无任何内容（正文/思考/工具调用）视为失败，可切号重试；上游显式错误事件（`response.failed` / `error`）优先判为上游错误，不被「空流」覆盖 |
| 4.4 | 活跃心跳 | 配置 `heartbeat_interval` | 空读超时前向客户端发送保活 chunk（注释行 + 空 delta），防中间层断连 |
| 4.5 | 首字节心跳 | 配置 `first_byte_heartbeat_interval` | 首字节到达前使用独立心跳间隔（默认 3 秒），必须小于首字节超时 |
| 4.6 | 首字节超时 | 配置 `first_byte_timeout` | 建立连接后长时间无数据判定超时，走切号重连 |
| 4.7 | 长流预警 | 配置 `long_task_threshold` | 流时长超阈值输出一次 `event: notice`，提示客户端任务较长 |
| 4.8 | 错误分类与 HTTP 映射 | `ProxyService::httpCodeOf` / `CodexApiException` | 认证类 → 401、额度类 → 429、其他 → 502；连接错误/服务端错误/额度/认证均视为可重试 |
| 4.9 | 响应头超时可重试 | 配置 `header_timeout` | 等待响应头超时包装为连接错误语义（可切号），而非硬失败 |

---

## 五、代理 IP 池

| 序号 | 特性 | 实现位置 | 说明 |
|------|------|----------|------|
| 5.1 | 代理池开关 | 配置 `proxy_enabled` | 关闭（默认）直连本地 IP，不分配代理；开启后多账号经独立代理出口并行 |
| 5.2 | 多协议支持 | `Models/ProxyIp::buildProxyUrl` | http / https / socks4 / socks4a / socks5 / socks5h，支持用户名密码认证 |
| 5.3 | 出口分配与复用 | `ProxyIpPoolService::allocateOrReuse` | 未绑定出口的账号优先分配空闲代理，已绑定账号复用原出口 |
| 5.4 | 本地直连槽 | `ProxyIpPoolService::LOCAL_SLOT` | 代理不足时降级直连本地 IP（本地限 1 会话），冲突返回 429 |
| 5.5 | 占用续期与释放 | `ProxyIpPoolService::touch` / `release` | 请求成功后刷新占用槽 TTL；账号耗尽/认证失败/禁用/删除自动释放出口 |
| 5.6 | 订阅链接批量导入 | `ProxyIpPoolService::importFromSubscription` | 拉取订阅内容、base64 自动解码、多格式解析、加密协议跳过、同地址去重 |
| 5.7 | 连通性测试 | `ProxyIpPoolService::testProxy` | 单测 / 批量测试，经代理请求出口 IP 回显服务（国内优先、境外兜底）返回出口 IP |
| 5.8 | 意外中断兜底 | `ProxyService::releaseInFlight` | 请求异常中断时回收在途标记，防止出口槽泄漏 |

---

## 六、Go 透传通道（本地服务 AI 透传扩展）

| 序号 | 特性 | 实现位置 | 说明 |
|------|------|----------|------|
| 6.1 | Go 透传端点 | 本地服务通用路由 `/open/llm/{app}/{path...}`（app 段 `codex`） | Go 服务（`127.0.0.1:9501`）暴露双端点：`http://127.0.0.1:9501/open/llm/codex/{prefix}/responses`（Responses 原生客户端直连，原样转发）与 `.../{prefix}/chat/completions`（Chat 客户端直连，请求经决策层 `body_override` 转换为 Responses 载荷、响应经 Go `response_transform=responses_to_chat` 回转为 Chat SSE，非流式聚合为 `chat.completion`） |
| 6.2 | 决策与回调接口 | `Controllers/Proxy/InternalController::dispatch` / `logCallback` | `POST /api/codex/internal/dispatch`（决策）与 `POST /api/codex/internal/log-callback`（日志回调），无版本前缀，仅供本机 Go 服务调用，HTTP 状态码对齐业务码 |
| 6.3 | 透传决策服务 | `Services/DispatchService::dispatch`（继承 ProxyService） | 鉴权 → models 类端点本地短路 → 端点路由（`/responses` 原样转发、`/chat/completions` 经 `ProtocolConverter::convertRequest` 转换，其余路径 404 拒绝防上游 HTML 风控页误判）→ 别名解析 → `body_override`（responses：回写真实模型 ID + 强制 `store=false`，保留 stdClass 键序；chat：整体转换为 Responses 载荷恒为流式）→ 选号分配出口 → 刷令牌 → 组装决策数据（upstream_url/auth_header/auth_extra/proxy/retry_policy/条件 body_override，chat 时另发 `response_transform=responses_to_chat` 与回写模型名），`auth_extra` 剔除 Authorization/Content-Type 由 Go 固定设置 |
| 6.4 | 租约与防重放 | `DispatchService::CACHE_PREFIX` / `CACHE_TTL` | 决策成功写入 15 分钟租约（`Cache::put`），回调经 `Cache::pull` 原子取出，防重放与重复落日志；Go 崩溃未回调时租约自动过期，不产生脏日志 |
| 6.5 | 日志回调维护 | `DispatchService::logCallback` / `handleRelayFailure` | 按回调 status 三分派：成功（`maintainSuccess`）/ 中断（`maintainInterrupted`）/ 失败（额度耗尽按「账号 + 模型」标记、认证失败锁定账号、连接类故障释放出口），错误分类对齐 PHP 通道 |
| 6.6 | 通道开关与接入地址 | 配置 `forward_channel` + `SettingController::index` / `save` | 转发通道开关（默认 `php`）：未安装/未启用 `cmspro.localservice` 时开关禁用并提示；设置页「Go 通道接入」卡片展示 Go 服务在线状态与接入地址一键复制（Models 端点同源替换） |

---

## 七、模型管理

| 序号 | 特性 | 实现位置 | 说明 |
|------|------|----------|------|
| 7.1 | 上游模型清单拉取 | `CodexApiClient::fetchAvailableModels` | 取可用账号令牌调用上游 `GET /codex/models?client_version=1.0.0`，归一化 slug / 展示名 / 能力（text→vision→tool），跳过无 slug 项 |
| 7.2 | 多账号清单并集同步 | `ModelService::refreshModels` / `mergeModels` / `syncModels` | 点击「同步上游模型」时遍历全部启用账号拉取各自套餐清单并取并集：新增缺失模型（默认启用，排序按清单顺序 ×10）、刷新已有模型的展示名/能力/排序、能力取并集（保留用户别名与启停）；本地存在但不在清单内的模型，仅在**无账号同步失败**时自动禁用（有失败账号时保留，避免误伤）；内置排除 `gpt-reserve`、`codex-auto-review`（`EXCLUDED_MODEL_IDS`） |
| 7.3 | 支持账号记录 | `ModelService::writeModel` / 模型字段 `supported_account_ids` | 每个模型记录支持它的账号 ID 列表，供选号过滤（`getModelSupportedAccountIds`）与后台展示联动；付费账号清单更完整，其独有模型不会因免费账号清单缺失而丢失 |
| 7.4 | 别名解析 | `ModelService::resolveModelWithCapability` | 先按别名命中、再按模型 ID 命中；未命中按原样透传且视为无图像能力 |
| 7.5 | 启停控制 | `ModelController::toggle` | 启用/禁用模型，禁用后不出现在 `/v1/models` |
| 7.6 | 图像能力标记 | 模型字段 `supports_image` | 与接入层图像校验联动，避免向纯文本模型发送图像 |
| 7.7 | 支持账号展示 | `ModelController::attachSupportedAccounts` | 模型管理列表新增「支持账号」列，展示该模型由哪些账号（名称）支持 |
| 7.8 | 模型对话测试 | `ModelController::testChat` | 走真实生产链路 `ProxyService::bufferedChatCompletions`（选号、刷令牌、分配出口、故障转移、记日志），别名解析为真实模型 ID 发起非流式对话 |

---

## 八、配置与日志

| 序号 | 特性 | 实现位置 | 说明 |
|------|------|----------|------|
| 8.1 | 27 项可调配置 | `Config/codexproxy.php` + `Install::seedDefaultConfigs` | 覆盖超时、心跳、重试、恢复、代理、通道、调试等，安装时写入 settings 表 |
| 8.2 | 敏感项加密 | `SettingService::ENCRYPTED_CODES` | `proxy_api_key` 加解密存储，读取失败降级返回默认值并记录日志 |
| 8.3 | 配置元信息 | `SettingService::getAllWithMeta` | 后台展示配置键、说明、建议值、补充备注（含代理失败阈值仅统计链路类失败的说明） |
| 8.4 | 运行时覆盖 | `ServiceProvider::overrideConfigFromDatabase` | 启用后以数据库配置覆盖文件默认值（值非空时生效），异常静默降级 |
| 8.5 | 调用日志 | `LogService::log` | 记录请求模型、账号、出口、耗时、首字节耗时、token 用量、状态、错误类型与信息 |
| 8.6 | 日志筛选与详情 | `Controllers/Admin/LogController` | 按状态、模型、账号、日期筛选，支持详情查看与清空 |
| 8.7 | 控制面板统计 | `Controllers/Admin/IndexController::statistics` | 今日调用数/成功率/总 tokens、累计调用、账号状态统计、模型统计、最近日志、对外 Base URL |
| 8.8 | 调试日志开关 | 配置 `debug_enabled` | 记录上游 SSE 原始事件、usage、错误响应，仅排障时开启 |

---

## 九、定时任务

| 序号 | 特性 | 实现位置 | 说明 |
|------|------|----------|------|
| 9.1 | 账号保活 | `codexproxy:keepalive`（每 6 小时） | 刷新所有启用账号 access_token 并探测上游，防止 refresh_token 闲置失效 |
| 9.2 | 代理出口巡检 | `codexproxy:proxy-check`（每 5 分钟） | 探测代理出口到上游的链路可用性，自动禁用故障出口、自动恢复已恢复出口 |

---

## 十、工程质量

| 序号 | 特性 | 说明 |
|------|------|------|
| 10.1 | 应用级测试 | 9 个测试类共 123 个用例（376 断言），覆盖协议转换、账号服务、代理端点端到端、令牌刷新、上游客户端（store=false 与错误文案）、模型清单多账号并集同步、用量拉取与套餐映射、Go 透传决策与日志回调（租约/防重放/额度标记/chat→responses 转换与响应转换指令下发）；命令：`php artisan test app/Apps/CmsproCodexproxy/Tests` |
| 10.2 | 测试基类等价 schema | `Tests/CodexproxyTestCase.php` 手写等价表结构（保留全部唯一约束、普通索引加表名前缀），规避 SQLite 索引名库级唯一限制，零生产代码影响 |
| 10.3 | 隔离规范 | 目录 `app/Apps/CmsproCodexproxy/`、命名空间 `App\Apps\CmsproCodexproxy\`、表前缀 `app_cmspro_codexproxy_`、视图命名空间 `cmspro.codexproxy::`、配置键 `apps.cmspro.codexproxy` |
| 10.4 | 时间规范 | 全库 `create_time` / `update_time`，输出统一 `Y-m-d H:i:s` |
| 10.5 | 权限声明 | `cmspro.codexproxy.manage`（管理）、`cmspro.codexproxy.setting`（配置） |

---

## 十、版本历史

| 版本 | 日期 | 变更内容 |
|------|------|----------|
| 1.1.1 | 2026-10-19 | 修复 Trae 等客户端携带无参工具时请求失败：无参工具的空参数 schema 经 PHP 数组往返被编码为 `[]`，触发上游 `Invalid schema for function 'xxx': [] is not of type object` 并拒绝整个请求，现统一归一为合法对象 schema（`convertTools` / `normalizeJsonObject`，空 `properties` 亦转对象）；转换器新增识别上游 `error` 事件（原仅认 `response.failed`，会把该错误静默为「空流」），编排层将上游显式错误优先判为 `KIND_UPSTREAM` 而非零输出；测试增至 129 用例、388 断言 |
| 1.1.0 | 2026-10-19 | 请求侧推理强度支持：`convertRequest` 无条件透传客户端 `reasoning_effort` 并映射为 Responses `reasoning.{effort, summary}`（白名单 minimal/low/medium/high/xhigh，无值不下发、非法值忽略；minimal 仅 effort，其余附 `summary=auto` 请求思考摘要），使客户端可通过强度参数获得 `reasoning_content` 思考流（上游 `default_reasoning_summary: none`，不显式请求摘要则不下发思考）；实测 gpt-5.6-terra 为自适应推理，简单问题即使 effort=high 也会跳过推理（reasoning_tokens=0），复杂问题下 Go/PHP 双通道均正常输出 reasoning_content；测试增至 127 用例、380 断言 |
| 1.0.6 | 2026-10-18 | Go 通道支持 Chat Completions 端点：新增 `DispatchService::transformChatRequest`（`ProtocolConverter::convertRequest` 请求转换 + 图片能力校验 + 恒为流式），决策数据下发 `response_transform=responses_to_chat` 与回写模型名，Go 侧实时回转上游 Responses 事件流（流式逐事件、非流式聚合 `chat.completion`），Chat 第三方客户端同享 Go 通道稳定性；决策接口端点白名单支持 `/responses` 与 `/chat/completions`；Go 服务需 1.0.7 及以上；测试增至 9 个测试类（123 用例、376 断言） |
| 1.0.5 | 2026-10-18 | 接入本地服务 Go 透传通道（AI 透传扩展）：新增内部决策/日志回调接口（`/api/codex/internal/dispatch`、`/api/codex/internal/log-callback`）与 `DispatchService`（决策下发 + 15 分钟租约，回调原子取出防重放）；Go 通道暴露 `/responses` 端点（Responses 原生协议，SSE 由 Go 承接不占 PHP 进程）；新增 `forward_channel` 转发通道开关与 Go 接入地址一键复制（需安装 cmspro.localservice）；修复账号/代理 IP 列表页 `reloadTable` 误刷父窗口导致操作后列表不刷新的问题；测试增至 9 个测试类（118 用例） |
| 1.0.4 | 2026-10-18 | 模型清单改为多账号并集同步（新增 `supported_account_ids` 记录支持账号，选号时按模型过滤支持账号），模型管理新增「支持账号」列；账号新增用量展示（上游 `wham/usage` 快照，按套餐差异化展示重置规则），支持单账号/批量「刷新用量」；测试增至 8 个测试类（110 用例） |
| 1.0.3 | 2026-10-18 | 修复账号测试/转发链路 HTTP 400：请求体补齐 `store=false`（上游强制要求）；模型清单由预置改为上游 `/models` 接口动态同步（清单外模型自动禁用）；默认模型改为 `gpt-5.6-luna`；HTTP 错误文案拼入上游 `detail`；测试增至 7 个测试类（94 用例） |
| 1.0.2 | 2026-10-18 | 修复账号保存报错：新增/编辑账号及认证状态恢复/失败时向 `last_error` 列写入 null，触发 MySQL 1048「Column 'last_error' cannot be null」，改为写入空串；测试增至 78 用例 |
| 1.0.1 | 2026-10-18 | 验收修复：后台路由新增强制 JSON 中间件与后端权限中间件（未登录 401 JSON / 无权限 403 JSON / 校验失败 422 JSON，禁止 302 重定向）；路由文件按端拆分（`Routes/admin.php` + `Routes/home-api.php`）；视图规范修复（transition 显式属性、弹窗 shade 统一、prefers-reduced-motion）；协议转换器超长函数拆分；测试增至 5 个测试类（74 用例） |
| 1.0.0 | 2026-10-18 | 首个版本（Codex 代理转发）：OpenAI 兼容端点、Responses ↔ Chat Completions 协议双向转换、Codex OAuth 多账号调度与自动续期、多账号故障转移、代理 IP 池与出口健康巡检、流式体验增强、后台账号/模型/配置/日志管理、2 个定时任务、4 个测试类（66 用例） |