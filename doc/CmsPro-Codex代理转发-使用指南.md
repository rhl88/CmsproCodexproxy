# CmsPro-Codex代理转发-使用指南

> 版本：1.0.5 | 更新日期：2026-10-18
> 应用版本：1.0.5 | 应用 ID：cmspro.codexproxy

---

## 一、环境要求

| 项目 | 要求 |
|------|------|
| 系统 | CmsPro v5.0.0+ |
| PHP | >= 8.3 |
| 数据库 | MySQL（`app_cmspro_codexproxy_*` 业务表） |
| 扩展 | cURL（流式转发依赖 curl_multi；代理链路需支持 socks 协议） |
| 依赖应用 | 无（Go 透传通道为可选增强，需「本地服务」`cmspro.localservice` 应用） |
| 上游账号 | OpenAI Codex CLI（ChatGPT 订阅额度登录）账号，需能取得 `auth.json` |

---

## 二、安装

### 2.1 安装步骤

1. 将应用目录放置于 `app/Apps/CmsproCodexproxy/`。
2. 在 CmsPro 后台「应用管理」中安装本应用。
3. 安装过程自动完成：
   - 执行全部数据库迁移（6 张业务表）
   - 写入 27 项默认配置（通过 SettingService 写入，敏感字段自动加密）

### 2.2 安装后检查

- 后台出现「Codex 代理」菜单（含控制面板/账号管理/代理IP池/模型管理/配置管理/调用日志 6 个子菜单）。
- 对外 API `/api/codex/v1/*` 可访问。

---

## 三、账号准备（获取 auth.json）

本应用使用 Codex CLI 的 ChatGPT 登录凭证（OAuth），凭证取自本地 Codex 的 `auth.json`：

| 系统 | auth.json 路径 |
|------|----------------|
| Windows | `%USERPROFILE%\.codex\auth.json` |
| macOS / Linux | `~/.codex/auth.json` |

1. 在本地安装 Codex CLI 并执行登录（`codex login`），选择「使用 ChatGPT 账号登录」。
2. 登录成功后打开 `auth.json`，内容形如：

```json
{
  "OPENAI_API_KEY": null,
  "tokens": {
    "id_token": "eyJ...",
    "access_token": "eyJ...",
    "refresh_token": "v1.M...",
    "account_id": "xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx"
  },
  "last_refresh": "2026-10-18T02:11:33.000Z"
}
```

3. 复制该文件**全文**，在后台「账号管理 → 添加账号」或「批量导入」中粘贴即可（也可只粘贴 `tokens` 节点内容）。

> **说明**：应用只需 `refresh_token` 即可长期维持账号可用（access_token 会按需自动续期）。`id_token` 用于解析邮箱、账号 ID 与订阅类型；缺失时可在表单中手工填写。

---

## 四、功能验证

### 4.1 后台验证

| 验证项 | 操作 | 预期结果 |
|--------|------|----------|
| 控制面板 | Codex 代理 → 控制面板 | 展示今日调用数/成功率/总 tokens、累计调用、账号状态统计、模型统计、最近日志、对外 Base URL |
| 账号管理 | Codex 代理 → 账号管理 | 账号增删改查、单条 auth.json 粘贴新增、批量导入、连通性测试（单个/全部）、优先级设置、占用出口与额度耗尽详情展示；「用量」列按账号订阅套餐展示当前用量（主/次级窗口、credits 与重置说明），支持单账号与批量「刷新用量」（点刷新时实时拉取上游最新用量） |
| 代理 IP 池 | Codex 代理 → 代理 IP 池 | 代理服务器增删改查（http/https/socks4/socks5/socks5h、用户名/密码认证）、订阅链接批量导入、连通性测试（单测/批量，返回出口 IP）、链路巡检与批量检测、启用/禁用、占用状态展示 |
| 代理开关 | Codex 代理 → 配置管理 | 「启用代理 IP 池调度」开关：关闭（默认）直连本地 IP；开启后多账号经独立代理出口并行 |
| 模型管理 | Codex 代理 → 模型管理 | 模型列表（多账号清单并集，标注「支持账号」列）、从上游同步模型清单、别名编辑、启用/禁用、图像能力开关；模型名称右侧对话图标可弹出对话测试窗（走真实生产链路非流式验证模型可用性） |
| 配置管理 | Codex 代理 → 配置管理 | 27 项运行时配置管理（含说明、建议值）；「转发通道」开关（PHP/Go）：Go 通道需安装「本地服务」应用，未安装时开关禁用并提示；设置页展示 Go 通道接入地址与一键复制 |
| 调用日志 | Codex 代理 → 调用日志 | 调用记录查询（按状态/模型/账号/日期筛选）、详情、清空 |

### 4.2 代理 API 验证

对外 OpenAI 兼容 API（完整路径 `/api/codex/v1/*`）：

| 验证项 | 接口 | 预期结果 |
|--------|------|----------|
| 对话补全 | `POST /api/codex/v1/chat/completions` | 返回 OpenAI 兼容响应（支持流式/非流式） |
| 模型列表 | `GET /api/codex/v1/models` | 返回模型列表 |
| 根路径 | `GET /api/codex/v1/` | 兼容根路径访问，返回模型列表 |

### 4.3 客户端对接验证

第三方客户端（Cline、Roo Code、Continue、Cursor 等）配置：

- **Base URL**：`http://your-site.com/api/codex/v1`
- **API Key**：配置的代理 API 密钥（留空则不鉴权）

```bash
curl -X POST http://your-site.com/api/codex/v1/chat/completions \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -d '{
    "model": "gpt-5.6-luna",
    "messages": [{"role": "user", "content": "Hello"}]
  }'
```

流式调用在请求体中加入 `"stream": true`，响应为 `text/event-stream`：

```bash
curl -N -X POST http://your-site.com/api/codex/v1/chat/completions \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -d '{
    "model": "gpt-5.6-luna",
    "messages": [{"role": "user", "content": "Hello"}],
    "stream": true
  }'
```

> **协议提示**：Codex 上游仅提供 Responses API，本应用在服务端完成与 Chat Completions 的双向协议转换，客户端无需感知差异。

### 4.4 Go 通道（本地服务 AI 透传扩展）

长流式对话会长期占用 php-cgi 进程，并发大时可能耗尽 PHP 进程池。安装「本地服务」应用（`cmspro.localservice`）后，可把 SSE 流转发交给其内置 Go 服务承接（goroutine 流式转发，不占 PHP 进程），鉴权、选号、令牌刷新、日志等业务仍由本应用完成。

**通道定位**（重要）：

- Codex 上游只有 **Responses API**，Go 通道暴露 **`/responses` 与 `/chat/completions` 双端点**：`/responses`（地址形如 `http://127.0.0.1:9501/open/llm/codex/v1/responses`）供 Codex CLI 等原生 Responses 客户端直连，原样转发；
- **Chat Completions 第三方客户端同样可走 Go 通道**（地址形如 `http://127.0.0.1:9501/open/llm/codex/v1/chat/completions`）：请求方向由 PHP 决策层经 `ProtocolConverter::convertRequest` 转换为 Responses 载荷（`body_override` 下发，恒为流式），响应方向由 Go 侧按 `response_transform=responses_to_chat` 指令将上游 Responses 事件流实时回转为 Chat chunk 流——流式与非流式（`stream=false` 聚合为 `chat.completion`）均支持，与 PHP 通道协议细节一致。

**开启步骤**：

1. 在「应用」中安装并启用「本地服务」应用（`cmspro.localservice`），启动其 Go 服务（需 **1.0.7 及以上**版本，含响应转换指令支持）。
2. 进入「配置管理」，将「转发通道」开关切为 Go 并保存（未安装本地服务时开关禁用）。
3. 复制设置页展示的 **Go 接入地址**（`/responses` 形如 `http://127.0.0.1:9501/open/llm/codex/v1/responses`，Chat Completions 客户端使用 `.../open/llm/codex/v1/chat/completions`），将客户端的请求地址替换为对应 Go 端点即可；鉴权密钥与 PHP 通道相同。

**切换说明**：`forward_channel` 配置仅用于后台标注当前通道与提示，PHP 通道接口不受其影响；两类通道可并存，按客户端使用的地址自动分流。

---

## 五、卸载验证

1. 在 CmsPro 后台「应用管理」卸载本应用。
2. 卸载过程自动回滚全部 `app_cmspro_codexproxy_*` 业务表并清空缓存。
3. 卸载后检查：
   - 后台「Codex 代理」菜单消失。
   - 对外 API `/api/codex/v1/*` 不可访问。

> **注意**：卸载会删除全部账号、模型、日志等数据，请提前备份。

---

## 六、目录结构

```
app/Apps/CmsproCodexproxy/
├── Config/codexproxy.php         # 应用配置（27 项）
├── Console/Commands/             # CodexproxyKeepalive 保活 / CodexproxyProxyCheck 巡检
├── Controllers/
│   ├── Admin/                    # 后台管理控制器
│   └── Proxy/                    # 代理 API 控制器（ProxyController / InternalController）
├── Migrations/                   # 数据库迁移文件（6 张表）
├── Models/                       # Account/AccountQuota/CallLog/CodexModel/ProxyIp/Setting
├── Routes/                       # admin.php / home-api.php
├── Services/                     # 业务服务层（11 个类，含 Go 透传决策 DispatchService）
├── Tests/                        # 应用级测试（9 个测试类）
├── Views/                        # Admin/ 模板
├── Install.php                   # 安装/卸载/升级
├── ServiceProvider.php           # 服务提供者
└── manifest.json                 # 应用清单
```

---

## 七、常见问题

### 7.1 客户端调用返回 401？

确认已配置代理 API 密钥，并在请求头携带正确的 `Authorization: Bearer {key}`。若配置留空则不鉴权。

### 7.2 提示「无可用 Codex 账号，请先在后台添加账号」？

1. 确认已在「账号管理」中添加账号且状态为「启用」。
2. 检查账号是否处于「额度耗尽」或「认证失败」状态：可在列表中点「测试」验证连通性。
3. 若为额度耗尽：等待 `auto_recover_hours`（默认 24 小时）自动恢复，或按上游提示的恢复时间等待后重试。
4. 若为认证失败（refresh_token 失效）：重新在本地 Codex 登录并导入新的 `auth.json`。

### 7.3 提示「所有 Codex 账号对此模型均不可用」？

额度耗尽记录按「账号 + 模型」维度保存。当前模型在全部账号上均已耗尽时返回该提示，可改用其他模型或等待自动恢复。

### 7.4 提示「请求并发已满（代理 IP 池耗尽且本地 IP 会话占用中）」？

代理 IP 池无空闲 IP 且本地 IP 会话已被占用时返回 429。可在「代理 IP 池」中增加代理数量，或等待本地会话释放后重试；不需要代理池时，可在「配置管理」中关闭「启用代理 IP 池调度」开关（请求直接直连本地 IP）。

### 7.5 模型列表为空？

进入「模型管理」，点击「同步上游模型」从上游 Codex 接口获取当前可用模型清单并写入本地（清单外的本地模型会自动禁用），并确认目标模型处于「启用」状态。

### 7.6 流式响应卡住或中途断开？

- **首字节等待过久**：跨境链路握手较慢时，可调大「响应头超时」（`header_timeout`，默认 60 秒）；首字节超时（`first_byte_timeout`，默认 30 秒）应大于首字节心跳间隔（`first_byte_heartbeat_interval`，默认 3 秒），否则心跳发不出去即触发超时。
- **长任务被中间层断开**：确认「活跃心跳间隔」（`heartbeat_interval`，默认 10 秒）未设为 0，心跳注释行会被标准 SDK 丢弃、不影响内容解析。
- **排查上游细节**：临时开启「启用调试日志」（`debug_enabled`），记录上游 SSE 原始事件、usage 与错误响应；排障结束后建议关闭。

### 7.7 保活任务未运行？

保活任务（`codexproxy:keepalive`）每 6 小时刷新所有启用账号的 accessToken，防止 refreshToken 因长期闲置失效；代理巡检任务（`codexproxy:proxy-check`）每 5 分钟复检代理出口链路。需确保 Laravel 调度器正常运行（`schedule:run` 已配置为每分钟执行）。

### 7.8 代理出口被自动禁用？

「启用代理可用性自动检测」开启时，代理连续「链路类」失败（连接重置/隧道中断/零输出）达 `proxy_fail_threshold`（默认 3 次）会被自动禁用；巡检任务每 5 分钟复检，链路恢复后自动重新启用。上游慢导致的超时不计入失败计数。可在「代理 IP 池」中手工重新启用。

### 7.9 账号显示「占用出口」但当前无请求？

占用槽在账号请求成功后会续期（60 分钟 TTL）。账号被标记额度耗尽/认证失败、被禁用或删除时，其占用的出口会自动释放；也可在「代理 IP 池」中禁用/删除对应代理强制释放。

---

## 八、版本历史

| 版本 | 日期 | 变更内容 |
|------|------|----------|
| 1.1.1 | 2026-10-19 | 修复 Trae 等客户端携带无参工具时请求失败（上游报 `[] is not of type object`）：无参工具的空参数 schema 归一为合法对象；转换器新增识别上游 `error` 错误事件，不再把明确的上游错误误判为「上游无内容」 |
| 1.1.0 | 2026-10-19 | 请求侧推理强度支持：客户端请求体可携带 `reasoning_effort`（minimal/low/medium/high/xhigh），代理无条件透传并映射为上游 Responses `reasoning.{effort, summary}`（`minimal` 仅下发强度不请求摘要，其余附 `summary=auto` 请求思考摘要），客户端据此可获得 `reasoning_content` 思考流（上游默认不下发思考摘要）；无该参数时行为完全不变，非法值自动忽略；提示：gpt-5 系列为自适应推理，简单问题即使设置高强度也可能不产生思考内容 |
| 1.0.6 | 2026-10-18 | Go 通道支持 Chat Completions 端点：`http://127.0.0.1:9501/open/llm/codex/v1/chat/completions` 由决策层完成请求转换（`ProtocolConverter::convertRequest` → `body_override`，恒为流式）+ Go 侧响应回转（`response_transform=responses_to_chat`），Chat 第三方客户端同享 Go 通道稳定性（流式/非流式均支持，不再只能走 PHP 通道）；决策接口端点白名单同步支持 `/responses` 与 `/chat/completions`；Go 服务需 1.0.7 及以上；测试增至 9 个测试类（123 用例、376 断言） |
| 1.0.5 | 2026-10-18 | 接入本地服务 Go 透传通道（AI 透传扩展）：新增内部决策/日志回调接口（`/api/codex/internal/dispatch`、`/api/codex/internal/log-callback`），SSE 流可由 Go 服务承接不占 PHP 进程；Go 通道暴露 `/responses` 端点供原生 Responses 客户端直连，新增「转发通道」开关（默认 PHP，需本地服务应用）与 Go 接入地址一键复制；修复账号/代理 IP 列表页 `reloadTable` 误刷父窗口导致操作后列表不刷新的问题；测试增至 9 个测试类（118 用例） |
| 1.0.4 | 2026-10-18 | 模型清单改为多账号并集同步（模型管理新增「支持账号」列，选号时按模型过滤支持账号，实现多账号无感切换）；账号管理新增「用量」列与「刷新用量」按钮，按账号订阅套餐差异化展示当前用量与重置说明 |
| 1.0.3 | 2026-10-18 | 修复账号测试/转发链路 HTTP 400：请求体补齐 `store=false`（上游强制要求）；默认模型与模型清单改为从上游 `/models` 接口动态同步（清单外模型自动禁用）；HTTP 错误文案拼入上游 `detail` 便于排查 |
| 1.0.2 | 2026-10-18 | 修复账号保存报错：新增/编辑账号及认证状态恢复/失败时向 `last_error` 列写入 null，触发 MySQL 1048「Column 'last_error' cannot be null」，改为写入空串 |
| 1.0.1 | 2026-10-18 | 验收修复：后台接口统一 JSON 响应（未登录 401 / 无权限 403 / 校验失败 422，不再 302 跳转）；路由文件按端拆分重命名 |
| 1.0.0 | 2026-10-18 | 首个版本（Codex 代理转发） |