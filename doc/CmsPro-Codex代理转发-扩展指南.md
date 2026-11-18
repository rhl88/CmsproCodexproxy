# CmsPro-Codex代理转发-扩展指南

> 版本：1.0.5 | 更新日期：2026-10-18
> 应用版本：1.0.5 | 应用 ID：cmspro.codexproxy

---

## 一、概述

Codex 代理转发（CmsproCodexproxy）将本地 Codex（ChatGPT 订阅额度登录）账号凭证包装为标准 OpenAI 兼容 API，供 Cline、Roo Code、Continue、Cursor 等第三方客户端直接对接。本指南面向需要将 Codex 代理能力集成到其他应用/客户端的开发者，说明如何通过代理 API、Service 层等扩展接口进行集成。

本应用提供两类扩展入口：

1. **代理 API**：客户端通过 `/api/codex/v1/*` OpenAI 兼容接口调用。
2. **Service 层**：`App\Apps\CmsproCodexproxy\Services\*` 服务类（11 个）。

---

## 二、前置检查

在调用 Codex 代理扩展接口前，请确认：

1. 应用已安装并启用。
2. 数据库中存在 `app_cmspro_codexproxy_*` 业务表。
3. 已在后台「账号管理」添加 Codex 账号（粘贴 auth.json）。
4. 调用代理 API 时需携带正确的认证密钥（若已配置 `proxy_api_key`）。

---

## 三、代理 API 调用

### 3.1 接口格式

完整路径：`/api/codex/{proxy_prefix}/*`（默认 `proxy_prefix=v1`）。

| 方法 | 路径 | 说明 |
|------|------|------|
| POST | `/api/codex/v1/chat/completions` | 对话补全（支持流式/非流式） |
| GET | `/api/codex/v1/models` | 模型列表 |
| GET | `/api/codex/v1/` | 兼容根路径，返回模型列表 |

认证：`Authorization: Bearer {api_key}`（配置留空则不鉴权）。

```bash
curl -X POST http://your-site.com/api/codex/v1/chat/completions \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -d '{
    "model": "gpt-5.6-luna",
    "messages": [{"role": "user", "content": "Hello"}],
    "stream": true
  }'
```

### 3.2 请求与响应约定

- 请求体为标准 Chat Completions 格式：`model` / `messages` / `stream` / `tools` / `tool_choice` / 采样参数；`messages.content` 支持字符串或内容块数组（含 `image_url`）。
- 响应体为标准 Chat Completions 格式（流式为 SSE `data:` 分片，以 `data: [DONE]` 结束）；推理模型的思考过程以 `reasoning_content` 字段返回。
- 错误响应遵循 OpenAI 结构：`{"error":{"message":...,"type":...,"param":null,"code":...},"choices":[]}`。
- HTTP 状态映射：认证类错误 401、额度类错误 429、无可用账号 503、并发占满 429、其他上游错误 502。

> **协议说明**：上游 Codex 仅提供 Responses API，本应用在服务端完成 Chat Completions ↔ Responses 的双向转换，客户端无需感知。

---

## 四、Service 层调用

### 4.1 服务类清单

| 服务类 | 命名空间 | 职责 |
|--------|----------|------|
| `ProxyService` | `App\Apps\CmsproCodexproxy\Services\ProxyService` | 代理核心编排（流式/非流式对话、故障转移、心跳、日志收尾、出口分配） |
| `DispatchService` | `App\Apps\CmsproCodexproxy\Services\DispatchService` | Go 透传决策与日志回调（继承 ProxyService：租约管理、防重放、决策数据组装） |
| `AccountService` | `App\Apps\CmsproCodexproxy\Services\AccountService` | 账号选择/OAuth 令牌续期/额度标记/自动恢复/连通性测试 |
| `ModelService` | `App\Apps\CmsproCodexproxy\Services\ModelService` | 模型列表/上游清单同步/别名与能力解析/统计 |
| `ProtocolConverter` | `App\Apps\CmsproCodexproxy\Services\ProtocolConverter` | Responses ↔ Chat Completions 协议双向转换 |
| `CodexApiClient` | `App\Apps\CmsproCodexproxy\Services\CodexApiClient` | Codex 上游客户端（OAuth 刷新、Responses 流式请求、SSE 解析、代理支持） |
| `CurlSseStream` | `App\Apps\CmsproCodexproxy\Services\CurlSseStream` | 基于 cURL + curl_multi 的流式响应流（支持 http/https/socks 各类代理，保持真正流式读取） |
| `ProxyIpPoolService` | `App\Apps\CmsproCodexproxy\Services\ProxyIpPoolService` | 代理 IP 池调度（分配/释放/占用、订阅导入、连通性测试、健康巡检） |
| `SettingService` | `App\Apps\CmsproCodexproxy\Services\SettingService` | 配置读写（敏感字段加密） |
| `LogService` | `App\Apps\CmsproCodexproxy\Services\LogService` | 调用日志与统计 |
| `CodexApiException` | `App\Apps\CmsproCodexproxy\Services\CodexApiException` | 上游异常类型判断（额度/认证/连接/超时/可重试语义） |

### 4.2 关键公开方法

| 服务类 | 方法 | 说明 |
|--------|------|------|
| `ProxyService` | `streamChatCompletions(array $payload, string $clientIp)` | 流式对话补全（返回 StreamedResponse） |
| `ProxyService` | `bufferedChatCompletions(array $payload, string $clientIp)` | 非流式对话补全 |
| `DispatchService` | `dispatch(string $rawBody, string $authHeader, string $path): array` | Go 透传决策：鉴权/别名解析/`body_override`（回写真实模型 ID + `store=false`）/选号分配出口/刷令牌，组装决策数据并写入 15 分钟租约（`Cache::put`） |
| `DispatchService` | `logCallback(array $payload): array` | Go 透传日志回调：`Cache::pull` 原子取出租约（防重放），按成功/中断/失败三分派落日志并维护账号状态（额度标记/认证失败/释放出口） |
| `AccountService` | `getAvailableAccount(array $excludeIds = [], ?string $modelId = null): ?Account` | 获取可用账号（含占用出口/今日使用/优先级/调用次数排序） |
| `AccountService` | `getAvailableAccountIds(array $excludeIds = [], ?string $modelId = null): array` | 获取全部可用账号 ID（按优选顺序） |
| `AccountService` | `getValidAccessToken(Account $account): string` | 获取有效 accessToken（到期自动刷新并持久化轮换结果） |
| `AccountService` | `markExhausted(Account $account, string $modelId, ?string $reason = null, ?int $resetsInSeconds = null)` | 标记账号额度耗尽 |
| `AccountService` | `parseRecoverAt(?string $reason = null, ?int $resetsInSeconds = null): \DateTimeImmutable` | 解析额度恢复时间 |
| `AccountService` | `markAuthFailed(Account $account, ?string $reason = null)` | 标记账号认证失败（清空令牌缓存） |
| `AccountService` | `markAuthRecovered(Account $account)` | 清除认证失败标记并恢复启用 |
| `AccountService` | `autoRecover(): int` | 自动恢复额度耗尽账号（返回恢复数量） |
| `AccountService` | `testAccount(Account $account): array` | 账号连通性测试（同步更新账号状态） |
| `AccountService` | `getStatusStatistics(): array` | 账号状态统计 |
| `ModelService` | `getModelListForOpenAi(): array` | 获取 OpenAI 格式模型列表 |
| `ModelService` | `refreshModels(): array` | 从上游 `/models` 接口同步模型清单（新增/更新，清单外本地模型自动禁用） |
| `ModelService` | `resolveModel(string $model): string` | 解析模型别名（返回真实模型 ID） |
| `ModelService` | `resolveModelWithCapability(string $model): array` | 解析模型别名与图像能力（`model_id/supports_image/found`） |
| `ProtocolConverter` | `convertRequest(array $chatRequest, string $resolvedModel): array` | Chat Completions 请求 → Responses 请求 |
| `ProtocolConverter` | `convertStreamEvent(array $event): array` | Responses 事件 → Chat Completions chunk（无输出时返回空数组） |
| `ProtocolConverter` | `aggregateStreamEvents(array $events): array` | 事件集合 → 完整 `chat.completion` 响应体 |
| `ProtocolConverter` | `setDisplayModel(string $model)` / `resetStreamState()` | 设置回写模型名 / 重置流式状态（转换器须每次新建） |
| `CodexApiClient` | `refreshAccessToken(string $refreshToken): array` | 刷新 OAuth 令牌 |
| `CodexApiClient` | `startResponsesStream(string $accessToken, ?string $accountId, array $payload, ?string $proxyUrl = null): StreamInterface` | 发起 Responses 流式请求（强制 `stream=true` + `store=false`） |
| `CodexApiClient` | `fetchAvailableModels(string $accessToken, ?string $accountId, ?string $proxyUrl = null): array` | 获取上游可用模型清单（`GET /models`，归一化 slug/display_name/capabilities） |
| `CodexApiClient` | `parseSseStream(StreamInterface $body, ?callable $onEvent, ?callable $onHeartbeat = null): array` | 解析 SSE 流（逐事件回调 + 心跳回调） |
| `CodexApiClient` | `parseIdToken(string $idToken): array` | 解析 id_token（email / chatgpt_account_id / plan_type） |
| `CodexApiClient` | `probeAccount(...)` | 探测账号上游可用性（供连通性测试/保活） |
| `ProxyIpPoolService` | `allocateOrReuse(array $candidateAccountIds): ?array` | 按候选账号分配或复用代理出口（无可用返回 null） |
| `ProxyIpPoolService` | `allocate(Account $account): array\|string\|null` | 为账号分配空闲代理出口 |
| `ProxyIpPoolService` | `acquireLocal(Account $account): bool` | 占用直连本地槽（代理不足时降级） |
| `ProxyIpPoolService` | `release(Account $account): void` | 释放账号占用的出口 |
| `ProxyIpPoolService` | `touch(Account $account): void` | 刷新占用槽最后活动时间（续期 TTL） |
| `ProxyIpPoolService` | `getBoundProxyKey(int $accountId): ?string` | 获取账号当前绑定的出口 key（`ProxyIp.id` 或本地直连槽） |
| `ProxyIpPoolService` | `getOccupiedAccountIds(): array` | 获取占用出口的启用账号 ID |
| `ProxyIpPoolService` | `getPoolStatus(): array` | 获取池状态（总数/空闲/占用等） |
| `ProxyIpPoolService` | `recordProxySuccess(array\|string\|null $exit)` / `recordProxyFailure(array\|string\|null $exit, string $reason)` | 记录出口成功/失败（失败累计达阈值自动禁用） |
| `ProxyIpPoolService` | `checkProxyHealth(ProxyIp $ip): array` / `checkAllProxies(): array` | 单出口 / 全量出口链路巡检 |
| `ProxyIpPoolService` | `testProxy(ProxyIp $ip): array` | 经代理请求出口 IP 回显服务，返回出口 IP |
| `ProxyIpPoolService` | `importFromSubscription(string $url): array` | 从订阅链接批量导入代理节点（base64 自动解码、加密协议跳过、同地址去重） |
| `SettingService` | `get(string $code, mixed $default = null): mixed` | 读取配置（敏感项自动解密） |
| `SettingService` | `set(string $code, mixed $value, ?string $description = null): void` | 写入配置（敏感项自动加密） |
| `SettingService` | `getAll(): array` / `getAllWithMeta(): array` | 读取全部配置 / 含元信息（说明、建议值、备注） |
| `LogService` | `log(array $data): ?CallLog` | 记录调用日志 |
| `LogService` | `getStatistics(): array` | 调用统计（今日/累计） |
| `LogService` | `getRecentLogs(int $limit = 10)` | 最近调用日志 |
| `LogService` | `getModelStats(int $days = 7): array` | 模型维度统计 |

### 4.3 调用示例

```php
use App\Apps\CmsproCodexproxy\Services\ProxyService;
use App\Apps\CmsproCodexproxy\Services\SettingService;

// 通过容器解析服务
$proxyService = app(ProxyService::class);
$settingService = app(SettingService::class);

// 读取配置
$apiKey = $settingService->get('proxy_api_key', '');

// 非流式对话补全（内部完成选号、刷令牌、协议转换、故障转移、日志落库）
$result = $proxyService->bufferedChatCompletions($payload, $clientIp);
```

```php
use App\Apps\CmsproCodexproxy\Services\AccountService;

// 选号与令牌（编排层内部亦使用这套接口）
$accountService = app(AccountService::class);
$account = $accountService->getAvailableAccount([], 'gpt-5.6-luna');
if ($account === null) {
    // 无可用账号：返回 503 或自定义处理
}
$accessToken = $accountService->getValidAccessToken($account);
```

---

## 五、钩子扩展点

本应用 `Hooks.php` 当前为**空实现**（`register()` 方法体为空），未注册任何自定义钩子。`manifest.json` 声明了 `hooks: "Hooks"`，预留了钩子扩展能力。

---

## 六、辅助函数

本应用未提供全局辅助函数（无 `helpers.php`）。相关配置通过 `config()` 读取：

```php
// 应用配置（Config/codexproxy.php，启用后由 settings 表覆盖）
config('apps.cmspro.codexproxy');
config('apps.cmspro.codexproxy.default_model', 'gpt-5.6-luna');
```

---

## 七、模型引用

其他应用（同库）可直接引用本应用的 Eloquent 模型：

| 模型 | 命名空间 | 对应表 |
|------|----------|--------|
| `Account` | `App\Apps\CmsproCodexproxy\Models\Account` | `app_cmspro_codexproxy_accounts` |
| `AccountQuota` | `App\Apps\CmsproCodexproxy\Models\AccountQuota` | `app_cmspro_codexproxy_account_quota` |
| `CodexModel` | `App\Apps\CmsproCodexproxy\Models\CodexModel` | `app_cmspro_codexproxy_models` |
| `Setting` | `App\Apps\CmsproCodexproxy\Models\Setting` | `app_cmspro_codexproxy_settings` |
| `CallLog` | `App\Apps\CmsproCodexproxy\Models\CallLog` | `app_cmspro_codexproxy_logs` |
| `ProxyIp` | `App\Apps\CmsproCodexproxy\Models\ProxyIp` | `app_cmspro_codexproxy_proxy_ips` |

> **注意**：`Account` 模型的 `access_token` / `refresh_token` / `id_token` 为 `encrypted` cast 字段且在 `$hidden` 中，跨应用读取时通过模型属性取值会自动解密，序列化为 JSON 时不会暴露。

---

## 八、注意事项

1. **认证**：代理 API 需携带正确的 `Authorization: Bearer {key}`（配置留空则不鉴权，不建议留空暴露公网）。
2. **协议差异**：上游 Codex 仅支持 Responses API，请始终通过本应用的 OpenAI 兼容端点（而非直连上游）对接。
3. **多账号故障转移**：账号额度耗尽、认证失败或连接错误时自动切换下一个账号（受 `max_account_retries` 与启用账号数约束）；已向客户端输出内容后不再切号。
4. **Token 续期**：`getValidAccessToken()` 自动刷新 accessToken（提前 `token_refresh_ahead` 秒）；保活任务每 6 小时刷新全部启用账号，防止 refresh_token 闲置失效。`refresh_token` 轮换结果会持久化，请勿手工回写旧值。
5. **敏感字段加密**：`proxy_api_key` 与账号令牌均加密存储，读取时自动解密；写入令牌请走模型赋值或 `SettingService::set()`，勿直接写库。
6. **模型别名**：`resolveModel()` / `resolveModelWithCapability()` 支持别名解析，客户端可调用别名；未命中的模型按原样透传上游。
7. **流式响应**：`streamChatCompletions()` 返回 StreamedResponse，客户端需正确处理 SSE 流式数据；心跳为 `:` 注释行与空 delta，标准 SDK 会自动丢弃。
8. **协议转换器无状态复用**：`ProtocolConverter` 持有流式累积状态，编排层每次尝试均通过 `app(ProtocolConverter::class)` 新建实例，自定义集成时请同样避免跨请求复用。
9. **代理 IP 池**：启用后每次请求前分配/复用出口（代理不足降级直连本地 IP，本地限 1 会话，冲突返回 429）；账号额度耗尽/认证失败/禁用/删除时自动释放出口。
10. **时间格式**：本应用所有对外时间均为 `Y-m-d H:i:s`（Asia/Shanghai），非 ISO 8601。
11. **Go 透传通道**：`DispatchService` 面向本机「本地服务」应用（`cmspro.localservice`）Go 服务的 AI 透传扩展，`/api/codex/internal/dispatch` 与 `/api/codex/internal/log-callback` 仅供本机 Go 服务调用；Go 通道暴露 **`/responses` 与 `/chat/completions` 双端点**——`/responses`（地址形如 `http://127.0.0.1:9501/open/llm/codex/v1/responses`）供原生 Responses 客户端直连（原样转发），`/chat/completions`（地址形如 `http://127.0.0.1:9501/open/llm/codex/v1/chat/completions`）供 Chat 客户端直连：请求方向经决策层 `ProtocolConverter::convertRequest` 转换为 Responses 载荷（`body_override` 下发，恒为流式），响应方向经 Go 侧 `response_transform=responses_to_chat` 指令实时回转为 Chat chunk 流（非流式聚合为 `chat.completion`），与 PHP 通道协议细节一致；Go 服务需 1.0.7 及以上。

---

## 九、版本与更新日志

| 版本 | 日期 | 变更内容 |
|------|------|----------|
| 1.1.1 | 2026-10-19 | 修复无参工具 schema 归一与上游 `error` 事件识别：空参数 schema 归一为合法对象（防上游 `[] is not of type object` 拒绝整个请求）；`ProtocolConverter` 新增识别 `error` 事件，编排层将上游显式错误优先判为 `KIND_UPSTREAM` 而非「空流」 |
| 1.1.0 | 2026-10-19 | 请求侧推理强度支持：`ProtocolConverter::applyOptionalParams` 无条件透传客户端 `reasoning_effort` 并映射为 Responses `reasoning.{effort, summary}`（白名单 minimal/low/medium/high/xhigh，无值不下发、非法值忽略以免上游 400；minimal 仅 effort，其余附 `summary=auto` 请求思考摘要），使客户端可通过强度参数获得 `reasoning_content` 思考流（上游 `default_reasoning_summary: none`，不显式请求摘要则不下发思考）；PHP 与 Go 双通道共用同一转换器，行为一致 |
| 1.0.6 | 2026-10-18 | Go 通道支持 Chat Completions 端点：决策层 `transformChatRequest` 经 `ProtocolConverter::convertRequest` 把 Chat 请求转换为 Responses 载荷（`body_override` 下发，恒为流式），决策数据另下发 `response_transform=responses_to_chat` 与回写模型名，Go 侧把上游 Responses 事件流实时回转为 Chat chunk 流（非流式聚合为 `chat.completion`）——Chat 第三方客户端不再只能走 PHP 通道；端点白名单同步支持 `/responses` 与 `/chat/completions`；Go 服务需 1.0.7 及以上 |
| 1.0.5 | 2026-10-18 | 接入本地服务 Go 透传通道（AI 透传扩展）：新增内部决策/日志回调接口与 `DispatchService`（决策租约 15 分钟、回调原子取出防重放），Go 通道暴露 `/responses` 端点（SSE 由 Go 承接不占 PHP 进程）；新增 `forward_channel` 转发通道开关与 Go 接入地址一键复制（需安装 cmspro.localservice）；修复账号/代理 IP 列表页刷新不生效问题 |
| 1.0.4 | 2026-10-18 | 模型清单改为多账号并集同步（新增 `supported_account_ids` 记录支持账号）；账号新增用量展示（上游 `wham/usage` 快照）与单账号/批量「刷新用量」 |
| 1.0.3 | 2026-10-18 | 修复账号测试/转发链路 HTTP 400：请求体补齐 `store=false`（上游强制要求）；默认模型与模型清单改为从上游 `/models` 接口动态同步（清单外模型自动禁用）；HTTP 错误文案拼入上游 `detail` 便于排查 |
| 1.0.2 | 2026-10-18 | 修复账号保存报错：新增/编辑账号及认证状态恢复/失败时向 `last_error` 列写入 null，触发 MySQL 1048「Column 'last_error' cannot be null」，改为写入空串 |
| 1.0.1 | 2026-10-18 | 验收修复：后台路由新增强制 JSON 中间件（`codexproxy.force_json`）与后端权限中间件（`codexproxy.permission`，登录+权限双检，未登录 401 JSON）；路由文件按端拆分（`Routes/admin.php` + `Routes/home-api.php`） |
| 1.0.0 | 2026-10-18 | 首个版本（Codex 代理转发）：代理 API、10 个服务类、6 张业务表、6 个后台控制器、2 个定时任务 |