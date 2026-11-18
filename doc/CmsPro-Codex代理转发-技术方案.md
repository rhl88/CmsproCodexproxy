# CMSPRO Codex 代理转发应用 · 技术方案（路线 A：纯 PHP HTTP 透传）

| 项目 | 内容 |
| --- | --- |
| 应用标识 ID | `cmspro.codexproxy` |
| 应用目录 | `app/Apps/CmsproCodexproxy/` |
| 命名空间 | `App\Apps\CmsproCodexproxy\` |
| 数据库表前缀 | `app_cmspro_codexproxy_` |
| 路由前缀 | 后台 `/admin/cmspro/codexproxy`；对外 `/api/codex` |
| 视图命名空间 | `cmspro.codexproxy::` |
| 架构蓝本 | `app/Apps/CmsproClineproxy/`（Cline 透传，同构复用） |
| 文档版本 | v1.0（方案评审稿） |
| 编写日期 | 2026-10-18 |

---

## 1. 概述与目标

### 1.1 背景

OpenAI Codex CLI（本地安装的 ChatGPT 客户端）通过 ChatGPT 订阅账号 OAuth 登录后，使用 **Responses API**（`https://chatgpt.com/backend-api/codex/responses`）完成推理。其凭证保存在 `~/.codex/auth.json`，具备与 Cline 类似的 `refresh_token` 续期机制。

本方案参照 `CmsproClineproxy`（已稳定运行的多账号 Cline 透传应用），将 Codex 的订阅额度**池化**为统一的 OpenAI 兼容接口，供第三方客户端（Cline / Roo Code / Continue / Dify 等）调用。

### 1.2 目标

1. **多账号池化**：支持录入多个 Codex 账号（含 ChatGPT 订阅账号），对外呈现单一端点。
2. **协议适配**：对外提供标准 **OpenAI Chat Completions** 接口（`/v1/chat/completions`），内部转换为 Codex 的 **Responses API**。
3. **凭证自动化**：PHP 侧完成 `access_token` 过期检测、`refresh_token` 续期、轮换后原子持久化。
4. **智能调度**：按「账号 + 模型」维度识别额度耗尽、故障转移、自动恢复。
5. **流式体验**：SSE 流式输出，含 reasoning 内容、tool calls、心跳保活。

### 1.3 可行性结论（回顾）

| 维度 | 结论 |
| --- | --- |
| 凭证续期 | ✅ 可行。`auth.openai.com/oauth/token` 标准 OAuth2 `refresh_token` 流程，PHP 可直接实现 |
| 协议转换 | ✅ 可行。Responses ↔ Chat 转换逻辑确定，字段映射明确（详见第 5 章） |
| 多账号调度 | ✅ 可行。完全复用 `AccountService` 成熟实现 |
| 流式转发 | ✅ 可行。复用 `CurlSseStream`（cURL + curl_multi） |
| 封禁风险 | ⚠️ 存在。2026 年 6 月曾出现 ChatGPT/Codex 大规模封禁；额度共享违反 ToS |
| 上游稳定性 | ⚠️ 存在。Codex 曾全面宕机并大量返回 401，需降级与重试 |

### 1.4 与 CmsproClineproxy 的同构性

| 能力层 | CmsproClineproxy | CmsproCodexproxy | 复用程度 |
| --- | --- | --- | --- |
| 多账号调度 | `Services\AccountService.php` | 同名同构 | 高（约 90% 平移） |
| 流式传输 | `Services\CurlSseStream.php` | 同名同构 | 完全复用 |
| 上游客户端 | `Services\ClineApiClient.php`（WorkOS 刷新） | `Services\CodexApiClient.php`（OAuth 刷新） | 中（刷新逻辑替换） |
| 协议 | 原生 Chat Completions | Responses → Chat 转换 | 低（新增转换层） |
| 后台管理 | 6 控制器 + 视图 | 同构裁剪 | 高 |

---

## 2. 整体架构设计

### 2.1 架构总览

```mermaid
graph TB
    subgraph Client["第三方客户端"]
        C1[Cline / Roo Code]
        C2[Continue / Dify]
    end

    subgraph App["CmsproCodexproxy 应用"]
        direction TB
        R[Routes/home-api.php<br/>/api/codex/v1/*]
        PC[Proxy\ProxyController<br/>鉴权 + 入口]
        PS[Services\ProxyService<br/>核心编排]
        CL[Services\ProtocolConverter<br/>Responses ↔ Chat 转换]
        AS[Services\AccountService<br/>多账号调度]
        AC[Services\CodexApiClient<br/>OAuth 续期 + 上游请求]
        SS[Services\CurlSseStream<br/>cURL 流式]
        MS[Services\ModelService<br/>模型解析]
    end

    subgraph Admin["后台管理"]
        AC1[Admin\AccountController]
        AC2[Admin\SettingController]
        AC3[Admin\LogController]
        AC4[Admin\ModelController]
    end

    subgraph DB["数据层"]
        T1[(accounts 账号)]
        T2[(account_quota 额度)]
        T3[(models 模型)]
        T4[(logs 调用日志)]
        T5[(proxy_ips 代理IP)]
    end

    subgraph Upstream["OpenAI 上游"]
        U1[auth.openai.com/oauth/token]
        U2[chatgpt.com/backend-api/codex/responses]
    end

    C1 -->|Chat Completions| R
    C2 -->|Chat Completions| R
    R --> PC --> PS
    PS --> CL
    PS --> AS
    AS --> T1
    AS --> T2
    PS --> AC --> U1
    AC --> SS --> U2
    PS --> MS --> T3
    PS --> T4
    Admin --> T1
    Admin --> T3
    Admin --> T4
```

### 2.2 分层职责

| 层 | 组件 | 职责 |
| --- | --- | --- |
| 接入层 | `Routes/home-api.php` + `ProxyController` | 路由、`proxy_api_key` 鉴权、图片能力拦截 |
| 编排层 | `ProxyService` | 选号、重试、零输出判定、已输出禁止切号、SSE 输出、非流式聚合 |
| 转换层 | `ProtocolConverter` | Chat 请求 → Responses 请求；Responses SSE → Chat SSE |
| 调度层 | `AccountService` | 账号选取、额度标记、自动恢复、`refresh_token` 续期 |
| 上游层 | `CodexApiClient` + `CurlSseStream` | OAuth 刷新、上游 HTTP/SSE 请求、代理支持 |
| 模型层 | `ModelService` | 模型别名解析、能力判定、上游模型清单同步 |

### 2.3 关键设计原则

1. **单一对外协议**：对外只暴露 OpenAI Chat Completions（兼容性最好），Responses 转换全部在应用内完成。
2. **无状态优先**：不依赖 `previous_response_id` 做会话延续，每次请求携带完整上下文（规避多账号切换导致的响应 ID 失效）。
3. **失败即降级**：任何环节失败不得返回 500 空响应，必须有结构化错误（含 `choices` 字段，兼容客户端解析）。
4. **输出即锁定**：一旦向客户端输出首字节，禁止切换账号，避免内容错乱。

---

## 3. 目录结构

对齐 `CmsproClineproxy` 的目录规范（视图目录端层级 PascalCase、功能模块小写复数）。

```
app/Apps/CmsproCodexproxy/
├── manifest.json                 # 应用清单（菜单/权限/配置/依赖）
├── ServiceProvider.php           # 路由注册 + 配置合并 + Artisan 命令 + 调度
├── Install.php                   # 安装/卸载/升级 + 配置 seed
├── Hooks.php                     # 钩子（空实现）
├── icon.png
├── .gitignore
├── .exportignore
├── README.md
├── Config/
│   └── codexproxy.php            # 应用级默认配置
├── Routes/
│   ├── web.php                   # 后台路由（admin/cmspro/codexproxy）
│   └── proxy.php                 # 对外路由（api/codex）
├── Controllers/
│   ├── Admin/
│   │   ├── IndexController.php       # 控制面板
│   │   ├── AccountController.php     # 账号管理
│   │   ├── ModelController.php       # 模型管理
│   │   ├── ProxyIpController.php     # 代理 IP 池（可选）
│   │   ├── SettingController.php     # 配置管理
│   │   └── LogController.php         # 调用日志
│   └── Proxy/
│       └── ProxyController.php       # 对外入口（鉴权/转发）
├── Services/
│   ├── ProxyService.php              # 核心编排
│   ├── ProtocolConverter.php         # Responses ↔ Chat 协议转换（★新增）
│   ├── AccountService.php            # 多账号调度
│   ├── CodexApiClient.php            # 上游客户端（OAuth + Responses）
│   ├── CurlSseStream.php             # cURL 流式（复用）
│   ├── ModelService.php              # 模型解析
│   ├── SettingService.php            # 配置读写（加密白名单）
│   └── LogService.php                # 日志记录
├── Console/
│   └── Commands/
│       ├── CodexproxyKeepalive.php   # 账号保活
│       └── CodexproxyProxyCheck.php  # 代理健康检查
├── Models/
│   ├── Account.php
│   ├── AccountQuota.php
│   ├── CodexModel.php
│   ├── CallLog.php
│   └── ProxyIp.php
├── Migrations/
│   ├── 2026_10_18_000001_create_app_cmspro_codexproxy_accounts_table.php
│   ├── 2026_10_18_000002_create_app_cmspro_codexproxy_account_quota_table.php
│   ├── 2026_10_18_000003_create_app_cmspro_codexproxy_models_table.php
│   ├── 2026_10_18_000004_create_app_cmspro_codexproxy_logs_table.php
│   └── 2026_10_18_000005_create_app_cmspro_codexproxy_proxy_ips_table.php
├── Views/
│   └── Admin/
│       ├── index.blade.php
│       ├── setting.blade.php
│       ├── accounts/
│       │   ├── index.blade.php
│       │   └── form.blade.php
│       ├── models/
│       │   ├── index.blade.php
│       │   └── form.blade.php
│       ├── proxy-ips/
│       │   ├── index.blade.php
│       │   └── form.blade.php
│       └── logs/
│           └── index.blade.php
├── Tests/                        # 应用级测试（禁止放入框架 tests/）
│   ├── Feature/
│   │   ├── ProtocolConverterTest.php
│   │   ├── AccountServiceTest.php
│   │   └── ProxyEndpointTest.php
│   └── Unit/
│       └── TokenRefreshTest.php
└── doc/
    ├── CmsPro-Codex代理转发-技术方案.md   # 本文档
    ├── 特性清单.md
    ├── 使用指南.md
    └── 扩展指南.md
```

> **注意**：`public/apps/cmspro.codexproxy/` 下的静态资源目录**禁止在 Install.php 中手动创建**，须由框架 `createAssetSymlink()` 处理。

---

## 4. 数据表 DDL 设计

### 4.1 设计约定

- 表前缀 `app_cmspro_codexproxy_`（由 `app_id_to_table_prefix()` 生成）。
- 时间字段统一 `create_time` / `update_time`，模型 `$casts` 配 `datetime:Y-m-d H:i:s`。
- 所有表、字段必须 `->comment()`；表备注使用 `DB::statement("ALTER TABLE ... COMMENT '...'")`，且以 `$driver !== 'sqlite'` 判断。
- 迁移 `up()/down()` 必须幂等（`Schema::hasTable()` / `hasColumn()`）。
- 索引显式命名（`$table->index([...], 'idx_xxx')`）。

### 4.2 账号表 `app_cmspro_codexproxy_accounts`

```sql
CREATE TABLE `app_cmspro_codexproxy_accounts` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `name`              VARCHAR(100)    NOT NULL DEFAULT '' COMMENT '账号备注名',
  `email`             VARCHAR(190)    NOT NULL DEFAULT '' COMMENT 'OpenAI 账号邮箱',
  `account_id`        VARCHAR(100)    NOT NULL DEFAULT '' COMMENT 'ChatGPT 账号ID（chatgpt-account-id 头）',
  `access_token`      TEXT            NULL COMMENT '访问令牌（加密存储）',
  `refresh_token`     TEXT            NULL COMMENT '刷新令牌（加密存储，会轮换）',
  `id_token`          TEXT            NULL COMMENT 'ID Token（加密存储）',
  `token_expires_at`  DATETIME        NULL COMMENT '访问令牌过期时间',
  `plan_type`         VARCHAR(50)     NOT NULL DEFAULT '' COMMENT '订阅类型（plus/pro/team等）',
  `status`            TINYINT         NOT NULL DEFAULT 1 COMMENT '状态：0禁用 1正常 2额度耗尽 3认证失败',
  `priority`          INT             NOT NULL DEFAULT 0 COMMENT '调度优先级（越大越优先）',
  `call_count`        INT UNSIGNED    NOT NULL DEFAULT 0 COMMENT '累计调用次数',
  `usage_snapshot`    TEXT            NULL COMMENT '账号用量快照（归一化 JSON，来自上游 wham/usage）',
  `usage_updated_at`  DATETIME        NULL COMMENT '用量快照最后拉取时间',
  `last_used_at`      DATETIME        NULL COMMENT '最后使用时间',
  `last_error`        VARCHAR(500)    NOT NULL DEFAULT '' COMMENT '最后一次错误信息',
  `auth_failed_at`    DATETIME        NULL COMMENT '认证失败时间',
  `remark`            VARCHAR(500)    NOT NULL DEFAULT '' COMMENT '备注',
  `create_time`       TIMESTAMP       NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `update_time`       TIMESTAMP       NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`),
  KEY `idx_priority` (`priority`),
  KEY `idx_status_priority` (`status`, `priority`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Codex 账号表';
```

### 4.3 额度表 `app_cmspro_codexproxy_account_quota`

按「账号 + 模型」维度记录额度耗尽与恢复时间。

```sql
CREATE TABLE `app_cmspro_codexproxy_account_quota` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `account_id`    BIGINT UNSIGNED NOT NULL COMMENT '账号ID',
  `model_id`      VARCHAR(100)    NOT NULL DEFAULT '' COMMENT '模型标识',
  `status`        TINYINT         NOT NULL DEFAULT 2 COMMENT '状态：2额度耗尽',
  `reason`        VARCHAR(500)    NOT NULL DEFAULT '' COMMENT '耗尽原因',
  `recover_at`    DATETIME        NULL COMMENT '预计恢复时间',
  `create_time`   TIMESTAMP       NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `update_time`   TIMESTAMP       NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_account_model` (`account_id`, `model_id`),
  KEY `idx_recover_at` (`recover_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Codex 账号额度表';
```

### 4.4 模型表 `app_cmspro_codexproxy_models`

```sql
CREATE TABLE `app_cmspro_codexproxy_models` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `model_id`      VARCHAR(100)    NOT NULL COMMENT '真实模型标识（上游 model 字段）',
  `alias`         VARCHAR(100)    NOT NULL DEFAULT '' COMMENT '对外别名（客户端可用的 model 名）',
  `display_name`  VARCHAR(100)    NOT NULL DEFAULT '' COMMENT '展示名称',
  `capabilities`  VARCHAR(255)    NOT NULL DEFAULT '' COMMENT '能力：text,vision,tool 逗号分隔',
  `supported_account_ids` TEXT     NULL COMMENT '支持该模型的账号ID列表（JSON 数组，如 [1,3]）',
  `status`        TINYINT         NOT NULL DEFAULT 1 COMMENT '状态：0禁用 1启用',
  `sort`          INT             NOT NULL DEFAULT 0 COMMENT '排序',
  `create_time`   TIMESTAMP       NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `update_time`   TIMESTAMP       NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_model_id` (`model_id`),
  KEY `idx_status_sort` (`status`, `sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Codex 模型表';
```

### 4.5 调用日志表 `app_cmspro_codexproxy_logs`

```sql
CREATE TABLE `app_cmspro_codexproxy_logs` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `account_id`    BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '使用的账号ID',
  `model_id`      VARCHAR(100)    NOT NULL DEFAULT '' COMMENT '请求模型',
  `request_id`    VARCHAR(100)    NOT NULL DEFAULT '' COMMENT '请求追踪ID',
  `stream`        TINYINT         NOT NULL DEFAULT 1 COMMENT '是否流式：0否 1是',
  `status`        TINYINT         NOT NULL DEFAULT 1 COMMENT '结果：0失败 1成功',
  `http_code`     INT             NOT NULL DEFAULT 0 COMMENT '上游HTTP状态码',
  `prompt_tokens` INT             NOT NULL DEFAULT 0 COMMENT '输入token数',
  `completion_tokens` INT         NOT NULL DEFAULT 0 COMMENT '输出token数',
  `duration_ms`   INT             NOT NULL DEFAULT 0 COMMENT '总耗时（毫秒）',
  `first_byte_ms` INT             NOT NULL DEFAULT 0 COMMENT '首字节耗时（毫秒）',
  `error_msg`     VARCHAR(1000)   NOT NULL DEFAULT '' COMMENT '错误信息',
  `client_ip`     VARCHAR(64)     NOT NULL DEFAULT '' COMMENT '客户端IP',
  `create_time`   TIMESTAMP       NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`id`),
  KEY `idx_account_id` (`account_id`),
  KEY `idx_create_time` (`create_time`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Codex 调用日志表';
```

### 4.6 代理 IP 池表 `app_cmspro_codexproxy_proxy_ips`（可选）

```sql
CREATE TABLE `app_cmspro_codexproxy_proxy_ips` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `name`          VARCHAR(100)    NOT NULL DEFAULT '' COMMENT '代理名称',
  `proxy_url`     VARCHAR(255)    NOT NULL DEFAULT '' COMMENT '代理地址（socks5:// 或 http://）',
  `status`        TINYINT         NOT NULL DEFAULT 1 COMMENT '状态：0禁用 1启用 2异常',
  `health_status` TINYINT         NOT NULL DEFAULT 1 COMMENT '健康状态：1正常 2异常',
  `last_check_at` DATETIME        NULL COMMENT '最后检查时间',
  `remark`        VARCHAR(500)    NOT NULL DEFAULT '' COMMENT '备注',
  `create_time`   TIMESTAMP       NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `update_time`   TIMESTAMP       NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Codex 代理IP池表';
```

> **说明**：全局配置项（`proxy_prefix`、`proxy_api_key`、超时时间等）**不建独立表**，统一走 CMSPRO 的 `config_items` 机制（manifest `config_groups` 声明 + `SettingService` 读写），避免与框架配置体系冲突。

---

## 5. ★ Responses ↔ Chat Completions 协议转换层设计

这是本应用与 CmsproClineproxy 的**最大差异点**，也是核心工作量的所在。

### 5.1 请求转换：Chat Completions → Responses

#### 5.1.1 字段映射总表

| Chat Completions | Responses API | 转换规则 |
| --- | --- | --- |
| `model` | `model` | 经 `ModelService::resolveModelWithCapability()` 别名解析后原样透传 |
| `messages[role=system]` | `instructions` | 多条 system 消息用 `\n\n` 拼接；无 system 时可省略 |
| `messages[role=user]` | `input[].{type:message, role:user, content:[{type:input_text,text}]}` | 逐条转换 |
| `messages[role=assistant]`（纯文本） | `input[].{type:message, role:assistant, content:[{type:output_text,text}]}` | 历史助手消息 |
| `messages[role=assistant].tool_calls` | `input[].{type:function_call, call_id, name, arguments}` | 一条 tool_call 对应一个 item |
| `messages[role=tool]` | `input[].{type:function_call_output, call_id, output}` | 工具执行结果 |
| `tools` | `tools` | **结构扁平化**：`{type:function, name, description, parameters}` |
| `tool_choice` | `tool_choice` | `auto`/`none`/`required` 直传；指定函数转 `{type:function, name}` |
| `stream` | `stream` | 直传 |
| `max_tokens` | `max_output_tokens` | 字段重命名 |
| `temperature` / `top_p` | 同名字段 | 直传（部分模型不支持则剔除） |
| `reasoning_effort` | `reasoning.{effort, summary}` | 白名单（`minimal`/`low`/`medium`/`high`/`xhigh`）映射为 `reasoning.effort`，无值则不下发、非法值忽略（防上游 400）；`minimal` 仅下发 effort（无摘要），其余附 `summary=auto` 请求思考摘要，摘要经 `reasoning_content` 流式下发 |
| `stop` | — | Responses 不支持，**丢弃**（或本地截断） |
| `previous_response_id` | — | **不使用**（无状态模式，见 5.1.3） |

#### 5.1.2 tools 结构差异（重要）

```jsonc
// Chat Completions 格式（输入）
{
  "type": "function",
  "function": {
    "name": "get_weather",
    "description": "获取天气",
    "parameters": { "type": "object", "properties": { "city": {"type": "string"} } }
  }
}

// Responses API 格式（输出，扁平化）
{
  "type": "function",
  "name": "get_weather",
  "description": "获取天气",
  "parameters": { "type": "object", "properties": { "city": {"type": "string"} }, "additionalProperties": false },
  "strict": false
}
```

转换实现要点：
- 若存在 `function` 嵌套层则解包到顶层；
- `parameters` 建议补 `"additionalProperties": false`（Responses 对结构化输出校验更严格）；
- `parameters` 为空（缺省 / `{}` / `[]`）时归一为 `{"type":"object","properties":{}}`：JSON 的 `{}` 与 `[]` 经 `json_decode(assoc)` 后同为空数组，原样回传会被再次 `json_encode` 成 `[]`，触发上游 `Invalid schema for function 'xxx': [] is not of type object` 并拒绝整个请求（Trae 等携带无参工具的客户端会命中）；
- 向后兼容：若客户端已传扁平结构，则原样保留。

#### 5.1.3 无状态模式决策

`previous_response_id` 支持会话延续（服务端保存上文），但**在多账号场景下不可用**：响应 ID 归属特定账号的上游会话，切换账号后 ID 失效。

**方案：强制无状态**——忽略客户端传入的 `previous_response_id`，始终将 `messages` 全量转换为 `input` 数组。代价是 token 消耗略高（每次重发历史），收益是账号可自由切换、无需维护会话映射表。

**强制 `store: false`**：上游 Codex（ChatGPT 登录通道）要求请求体显式声明不落库存储，缺失该字段时返回 `400 {"detail":"Store must be set to false"}`。`CodexApiClient::startResponsesStream()` 统一注入 `stream=true` 与 `store=false`，客户端无需感知。

> 如后续确需支持有状态，可扩展 `codex_response_map` 表记录 `response_id → account_id`，并在选号时按映射锁定账号。本方案一期不做。

#### 5.1.4 转换伪代码

```php
public function convertRequest(array $chatRequest, string $resolvedModel): array
{
    $instructions = [];
    $input = [];

    foreach ($chatRequest['messages'] as $msg) {
        $role = $msg['role'] ?? 'user';
        if ($role === 'system') {
            $instructions[] = (string)($msg['content'] ?? '');
            continue;
        }
        if ($role === 'user') {
            $input[] = [
                'type' => 'message', 'role' => 'user',
                'content' => [['type' => 'input_text', 'text' => $this->flattenContent($msg['content'])]],
            ];
            continue;
        }
        if ($role === 'assistant') {
            if (!empty($msg['content'])) {
                $input[] = [
                    'type' => 'message', 'role' => 'assistant',
                    'content' => [['type' => 'output_text', 'text' => (string)$msg['content']]],
                ];
            }
            foreach ($msg['tool_calls'] ?? [] as $tc) {
                $input[] = [
                    'type' => 'function_call',
                    'call_id' => $tc['id'] ?? '',
                    'name' => $tc['function']['name'] ?? '',
                    'arguments' => $tc['function']['arguments'] ?? '{}',
                ];
            }
            continue;
        }
        if ($role === 'tool') {
            $input[] = [
                'type' => 'function_call_output',
                'call_id' => $msg['tool_call_id'] ?? '',
                'output' => $this->flattenContent($msg['content']),
            ];
        }
    }

    $payload = [
        'model' => $resolvedModel,
        'input' => $input,
        'stream' => (bool)($chatRequest['stream'] ?? false),
    ];
    if ($instructions !== []) {
        $payload['instructions'] = implode("\n\n", $instructions);
    }
    if (!empty($chatRequest['tools'])) {
        $payload['tools'] = $this->convertTools($chatRequest['tools']);
    }
    if (isset($chatRequest['tool_choice'])) {
        $payload['tool_choice'] = $this->convertToolChoice($chatRequest['tool_choice']);
    }
    if (isset($chatRequest['max_tokens'])) {
        $payload['max_output_tokens'] = (int)$chatRequest['max_tokens'];
    }
    foreach (['temperature', 'top_p'] as $k) {
        if (isset($chatRequest[$k])) { $payload[$k] = $chatRequest[$k]; }
    }
    return $payload;
}
```

### 5.2 响应转换：Responses SSE → Chat Completions SSE

#### 5.2.1 Responses 事件清单与处理

| Responses 事件 | 处理动作 | 产出 Chat chunk |
| --- | --- | --- |
| `response.created` | 提取 `id`、`model`、`created` | 发首包（`delta: {role: assistant, content: ""}`） |
| `response.output_item.added` | 判断 item 类型（message/function_call/reasoning） | 记录 item 索引，function_call 时补发 tool_calls 头 |
| `response.content_part.added` | 记录 part 索引 | 无 |
| `response.output_text.delta` | `delta` 为文本增量 | `choices[0].delta.content` |
| `response.output_text.done` | 文本段结束 | 无 |
| `response.reasoning_summary_text.delta` | 推理摘要增量 | `choices[0].delta.reasoning_content` |
| `response.reasoning_text.delta` | 推理全文增量（部分模型） | `choices[0].delta.reasoning_content` |
| `response.function_call_arguments.delta` | 工具参数增量 | `choices[0].delta.tool_calls[0].function.arguments` |
| `response.function_call_arguments.done` | 工具参数结束 | 无 |
| `response.output_item.done` | item 完成 | 无 |
| `response.completed` | 含完整 `response.usage` | 发 `finish_reason` 结束包 + usage |
| `response.failed` | 失败 | `finish_reason: "stop"` + 错误信息 |
| `error` | 上游 OpenAI 风格错误事件（如 tools schema 校验失败） | 不产生增量 chunk，错误详情记录后由编排层收敛为上游错误响应 |
| `response.incomplete` | 因 `max_output_tokens` 截断 | `finish_reason: "length"` |
| `[DONE]` 或流结束 | 关闭 | 发 `data: [DONE]` |

#### 5.2.2 Chat Completions chunk 结构

```jsonc
// 文本增量
{"id":"chatcmpl-xxx","object":"chat.completion.chunk","created":1729200000,"model":"gpt-5.6-luna",
 "choices":[{"index":0,"delta":{"content":"你好"},"finish_reason":null}]}

// 工具调用增量（首次需带 id 与 name，后续仅 arguments）
{"id":"chatcmpl-xxx","object":"chat.completion.chunk","created":1729200000,"model":"gpt-5.6-luna",
 "choices":[{"index":0,"delta":{"tool_calls":[{"index":0,"id":"call_abc","type":"function",
   "function":{"name":"get_weather","arguments":""}}]},"finish_reason":null}]}

// 结束包
{"id":"chatcmpl-xxx","object":"chat.completion.chunk","created":1729200000,"model":"gpt-5.6-luna",
 "choices":[{"index":0,"delta":{},"finish_reason":"stop"}],
 "usage":{"prompt_tokens":100,"completion_tokens":50,"total_tokens":150}}
```

#### 5.2.3 finish_reason 推导规则

| Responses 结束条件 | Chat `finish_reason` |
| --- | --- |
| `response.completed` 且无 function_call | `stop` |
| `response.completed` 且有 function_call | `tool_calls` |
| `response.incomplete`（`reason: max_output_tokens`） | `length` |
| `response.failed` | `stop`（附错误信息于末包） |
| `error` | 无 finish 包，由编排层按上游错误收敛（`KIND_UPSTREAM`） |

#### 5.2.4 转换器内部状态机

转换器需在流式过程中维护以下状态（实例属性）：

```php
class ProtocolConverter
{
    private string $responseId = '';       // 映射显示用的 chatcmpl id
    private string $model = '';
    private int $created = 0;
    private bool $sentFirst = false;       // 是否已发首包（role: assistant）
    private int $toolIndex = -1;           // 当前 tool_calls 下标
    private bool $hasToolCall = false;     // 是否出现工具调用
    private array $usage = [];             // 累积 usage
}
```

**关键点**：
1. 首包必须带 `delta.role = "assistant"`，否则部分客户端不渲染。
2. 工具调用增量第一个包必须带 `id` 与 `name`，后续只发 `arguments` 增量（Chat 客户端靠 `index` 聚合）。
3. reasoning 内容同时兼容 `reasoning_content` 字段（DeepSeek 系客户端约定），提升兼容面。
4. 所有输出 chunk 的 `id` 保持稳定（构造 `chatcmpl-{codex-响应id}`），保证客户端聚合。

#### 5.2.5 非流式转换

非流式时，聚合上游 SSE 全量事件后组装完整 `chat.completion` 对象：

```jsonc
{
  "id": "chatcmpl-xxx",
  "object": "chat.completion",
  "created": 1729200000,
  "model": "gpt-5.6-luna",
  "choices": [{
    "index": 0,
    "message": {
      "role": "assistant",
      "content": "最终文本",
      "reasoning_content": "推理内容",
      "tool_calls": [{"id":"call_abc","type":"function","function":{"name":"get_weather","arguments":"{\"city\":\"北京\"}"}}]
    },
    "finish_reason": "stop"
  }],
  "usage": {"prompt_tokens":100,"completion_tokens":50,"total_tokens":150}
}
```

### 5.3 图像能力处理

若请求 `messages` 含 image 内容且目标模型 `capabilities` 不含 `vision`，直接返回结构化错误（对齐 `CmsproClineproxy` 的 `hasImageContent()` 拦截），避免无效上游请求。

---

## 6. 凭证管理：OAuth refresh_token 续期

### 6.1 凭证来源

从 Codex CLI 本地凭证文件 `~/.codex/auth.json` 读取：

```jsonc
{
  "OPENAI_API_KEY": null,
  "tokens": {
    "id_token": "eyJ...",
    "access_token": "eyJ...",
    "refresh_token": "rt_...",
    "account_id": "xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx"
  },
  "last_refresh": "2026-10-18T08:00:00Z"
}
```

后台「账号管理」新增账号时，支持粘贴 `auth.json` 内容或分字段填写，系统解析后加密入库。

### 6.2 续期流程

```mermaid
sequenceDiagram
    participant AS as AccountService
    participant AA as CodexApiClient
    participant OA as auth.openai.com
    AS->>AS: 读取 access_token 过期时间
    alt 剩余 < 300 秒
        AS->>AS: 获取单飞锁（进程级 + 缓存锁）
        AS->>AA: refreshAccessToken(refresh_token)
        AA->>OA: POST /oauth/token {grant_type=refresh_token,...}
        OA-->>AA: {access_token, refresh_token(轮换), id_token}
        AA->>AA: 解析 JWT exp 得新过期时间
        AA-->>AS: 新凭证集合
        AS->>AS: 原子写回（先 tmp 后 rename / 事务更新）
        AS->>AS: 释放锁
    else 未过期
        AS-->>AS: 直接返回现有 token
    end
```

### 6.3 关键设计点

1. **续期端点**：`POST https://auth.openai.com/oauth/token`
   - `grant_type=refresh_token`
   - `refresh_token=<rt>`、`client_id=<Codex 官方 client_id>`
   - `Content-Type: application/x-www-form-urlencoded`
2. **refresh_token 轮换**：上游每次返回**新的** `refresh_token`，旧值立即失效。必须持久化新值，否则下次刷新报 `invalid_grant` / `refresh_token_reused`。
3. **单飞（single-flight）**：并发请求同时触发刷新会导致令牌竞争。实现方式：
   - 进程内：`AccountService` 静态锁数组防同进程并发；
   - 跨进程：使用框架 Cache 锁（`Cache::lock("codexproxy:refresh:{$accountId}", 30)`），未获取锁的请求轮询等待刷新结果。
4. **原子写回**：更新 `refresh_token` 时使用数据库事务 + `lockForUpdate()`，避免并发覆盖。
5. **提前刷新**：剩余有效期 < 300 秒即触发刷新，规避边界。

### 6.4 与 Cline 实现的差异对照

| 环节 | CmsproClineproxy | CmsproCodexproxy |
| --- | --- | --- |
| 刷新端点 | `{api_base}/auth/refresh` | `https://auth.openai.com/oauth/token` |
| 请求体 | `granttype`/`refreshtoken`/`clientid` | `grant_type`/`refresh_token`/`client_id`（标准 OAuth2） |
| 响应取值 | `data.accessToken` / `data.refreshToken` | `access_token` / `refresh_token` / `id_token` |
| 认证头 | `Authorization: Bearer workos:<at>` | `Authorization: Bearer <at>` + `chatgpt-account-id` + `OpenAI-Beta: responses=v1` |

**复用点**：JWT `exp` 解析、过期判断、轮换持久化、`markAuthFailed()` 错误归类逻辑完全平移。参照 [ClineApiClient.php](file:///e:/wwwroot/cmspro/code/app/Apps/CmsproClineproxy/Services/ClineApiClient.php) 的 `refreshAccessToken()`。

---

## 7. 多账号调度

直接复用 `CmsproClineproxy` 的 [AccountService.php](file:///e:/wwwroot/cmspro/code/app/Apps/CmsproClineproxy/Services/AccountService.php) 实现，策略如下。

### 7.1 选号算法

`getAvailableAccount(array $excludeIds = [], ?string $modelId = null): ?Account`

排序优先级（SQL `ORDER BY`）依次为：

1. **未绑定出口 IP 的账号优先**（避免代理波动影响）
2. **今日未使用的账号优先**（均衡消耗）
3. `priority DESC`（人工指定优先级）
4. `call_count ASC`（调用次数少者优先）
5. `id ASC`（稳定兜底）

约束：
- 排除 `status = 0（禁用）`、`3（认证失败，未到恢复期）`
- 排除 `excludeIds`（本轮已失败账号）
- 排除在 `account_quota` 中该 `model_id` 且 `recover_at > now` 的账号
- 使用 `lockForUpdate()` 防并发抢占

### 7.2 额度耗尽标记

`markExhausted(Account $account, string $modelId, ?string $reason): void`

- 写 `account_quota`（`account_id + model_id` 唯一），`status=2`；
- `parseRecoverAt()` 解析上游错误文案（如 `Try again in 5h 30m`）得 `recover_at`；解析失败则用配置 `auto_recover_hours`（默认 24h）兜底。

### 7.3 故障转移

`ProxyService::doStreamChat()` 自适应重试：

- 重试轮数 `max(1, min($activeCount, $max_account_retries))`（配置 `max_account_retries`，默认 3）；
- **未输出前**可自由切号重试；
- 出现 `$hasOutput === true`（已向客户端输出内容）后**禁止切号**，只能中断并返回错误；
- 每轮通过 `excludeIds` 累积排除失败账号。

### 7.4 自动恢复

- `autoRecover(): int`：定时任务中将 `recover_at` 已到期的 `account_quota` 记录置为可用；
- `markAuthRecovered()`：认证失败账号在保活检测通过后恢复 `status=1`。

### 7.5 账号保活

`CodexproxyKeepalive` 命令（每 6 小时）：对所有启用账号调用一次轻量上游请求（如 `GET /v1/models` 或最小 Responses 请求），验证 token 有效性，更新 `last_error`、`status`。

---

## 8. 路由与接口契约

### 8.1 ServiceProvider 路由注册

```php
protected function registerRoutes(): void
{
    // 注册应用级中间件别名（强制 JSON / 后端权限校验）
    $router = $this->app->make(Router::class);
    $router->aliasMiddleware('codexproxy.force_json', ForceJsonResponse::class);
    $router->aliasMiddleware('codexproxy.permission', CheckManagePermission::class);

    // 后台路由：
    // - codexproxy.force_json 必须先于权限校验执行，保证未登录/校验失败均返回 JSON 而非 302；
    // - 登录校验合并到 codexproxy.permission 内完成（未登录 401 JSON）。
    //   注意不可使用框架 auth:admin：Router 会按内置 middleware priority 把
    //   AuthenticatesRequests 重排到自定义中间件之前，导致未登录时 302 抢先于 force_json。
    Route::prefix('admin/cmspro/codexproxy')
        ->namespace('App\Apps\CmsproCodexproxy\Controllers\Admin')
        ->middleware(['web', 'codexproxy.force_json', 'codexproxy.permission'])
        ->group(base_path('app/Apps/CmsproCodexproxy/Routes/admin.php'));

    // 对外代理路由（无 web 中间件，走自有鉴权）
    Route::prefix('api/codex')
        ->namespace('App\Apps\CmsproCodexproxy\Controllers\Proxy')
        ->group(base_path('app/Apps/CmsproCodexproxy/Routes/home-api.php'));
}
```

> **子域名场景注意**：若对外接口需在子域名生效，必须用 `Route::domain($domain)` 包裹，否则会被 catch-all 拦截返回 404。参照 [ServiceProvider.php](file:///e:/wwwroot/cmspro/code/app/Apps/CmsproClineproxy/ServiceProvider.php)。

### 8.2 对外路由 `Routes/home-api.php`

```php
$prefix = config('apps.cmspro.codexproxy.proxy_prefix', 'v1');

Route::prefix($prefix)->group(function () {
    Route::post('chat/completions', 'ProxyController@chatCompletions');
    Route::get('models', 'ProxyController@listModels');
    Route::get('/', 'ProxyController@listModels');
});
```

### 8.3 接口契约

#### 8.3.1 `POST /api/codex/v1/chat/completions`

- **请求头**：`Authorization: Bearer <proxy_api_key>`（配置为空则不校验）、`Content-Type: application/json`
- **请求体**：标准 OpenAI Chat Completions（支持 `stream`）
- **响应**：`text/event-stream`（流式，含 `X-Accel-Buffering: no`）或 `application/json`（非流式）

#### 8.3.2 `GET /api/codex/v1/models`

返回 OpenAI 格式模型列表：

```jsonc
{"object":"list","data":[{"id":"gpt-5.6-luna","object":"model","owned_by":"cmspro"}]}
```

本地清单由「模型管理」的「同步上游模型」从上游动态获取（`CodexApiClient::fetchAvailableModels` 调用 `GET {api_base}/models?client_version=1.0.0`）：上游清单内模型写入/更新本地（新增默认启用，排序按清单顺序 ×10），本地已存在但不再出现在清单中的模型自动禁用（保留数据）；上游占位/内部模型（`gpt-reserve`、`codex-auto-review`）不写入本地（`ModelService::EXCLUDED_MODEL_IDS`）。注意 `client_version` 会影响上游返回结果，须与客户端同版本（当前 `1.0.0`），低版本参数会返回空清单。

#### 8.3.3 错误响应（统一结构，必须含 `choices`）

```jsonc
{
  "error": {"message": "所有账号额度已耗尽", "type": "insufficient_quota", "code": "quota_exhausted"},
  "choices": [{"index":0,"message":{"role":"assistant","content":"服务暂时不可用，请稍后重试"},"finish_reason":"stop"}]
}
```

> `choices` 兜底字段用于兼容对错误体解析不健壮的客户端（对齐 CmsproClineproxy 的 `formatSseError()`）。

### 8.4 后台路由 `Routes/admin.php`

| 方法 | 路径 | 控制器@方法 | 权限 |
| --- | --- | --- | --- |
| GET | `/` | `IndexController@index` | `cmspro.codexproxy.manage` |
| GET | `/accounts` | `AccountController@index` | `cmspro.codexproxy.manage` |
| POST | `/accounts/list` | `AccountController@list` | `cmspro.codexproxy.manage` |
| GET | `/accounts/create` | `AccountController@create` | `cmspro.codexproxy.manage` |
| POST | `/accounts/store` | `AccountController@store` | `cmspro.codexproxy.manage` |
| GET | `/accounts/{id}/edit` | `AccountController@edit` | `cmspro.codexproxy.manage` |
| POST | `/accounts/{id}/update` | `AccountController@update` | `cmspro.codexproxy.manage` |
| POST | `/accounts/{id}/delete` | `AccountController@delete` | `cmspro.codexproxy.manage` |
| POST | `/accounts/{id}/test` | `AccountController@test` | `cmspro.codexproxy.manage` |
| POST | `/accounts/refresh-usage-all` | `AccountController@refreshUsageAll` | `cmspro.codexproxy.manage` |
| POST | `/accounts/{id}/refresh-usage` | `AccountController@refreshUsage` | `cmspro.codexproxy.manage` |
| GET/POST | `/models*` | `ModelController@*` | `cmspro.codexproxy.manage` |
| GET/POST | `/proxy-ips*` | `ProxyIpController@*` | `cmspro.codexproxy.manage` |
| GET | `/logs` + `/logs/list` | `LogController@*` | `cmspro.codexproxy.manage` |
| GET/POST | `/setting` | `SettingController@index/save` | `cmspro.codexproxy.setting` |

---

## 9. manifest.json 声明

```jsonc
{
  "id": "cmspro.codexproxy",
  "name": "Codex 代理转发",
  "description": "将本地 Codex(ChatGPT) 订阅账号池化为 OpenAI 兼容接口，支持多账号调度、OAuth 自动续期与流式转发",
  "version": "1.0.5",
  "author": "CMSPRO",
  "icon": "icon.png",
  "require": { "cmspro": ">=5.0" },
  "dependencies": [],
  "providers": ["App\\Apps\\CmsproCodexproxy\\ServiceProvider"],
  "hooks": [],
  "install": "App\\Apps\\CmsproCodexproxy\\Install",
  "runtime_files": [],
  "menus": [
    {
      "code": "admin_cmspro_codexproxies",
      "title": "Codex 代理",
      "icon": "fa-solid fa-robot",
      "order": 100,
      "children": [
        { "code": "admin_cmspro_codexproxy_index",    "title": "控制面板", "path": "cmspro/codexproxy",              "order": 1 },
        { "code": "admin_cmspro_codexproxy_accounts", "title": "账号管理", "path": "cmspro/codexproxy/accounts",     "order": 2 },
        { "code": "admin_cmspro_codexproxy_models",   "title": "模型管理", "path": "cmspro/codexproxy/models",       "order": 3 },
        { "code": "admin_cmspro_codexproxy_proxyips", "title": "代理IP池", "path": "cmspro/codexproxy/proxy-ips",    "order": 4 },
        { "code": "admin_cmspro_codexproxy_logs",     "title": "调用日志", "path": "cmspro/codexproxy/logs",         "order": 5 },
        { "code": "admin_cmspro_codexproxy_setting",  "title": "配置管理", "path": "cmspro/codexproxy/setting",      "order": 6 }
      ]
    }
  ],
  "config_groups": [
    {
      "name": "basic",
      "title": "基础配置",
      "items": [
        { "name": "proxy_prefix",       "title": "接口前缀",       "type": "text",     "value": "v1" },
        { "name": "proxy_api_key",      "title": "访问密钥",       "type": "password", "value": "" },
        { "name": "default_model",      "title": "默认模型",       "type": "text",     "value": "gpt-5.6-luna" },
        { "name": "proxy_enabled",      "title": "启用代理",       "type": "switch",   "value": "1" },
        { "name": "log_enabled",        "title": "启用日志",       "type": "switch",   "value": "1" },
        { "name": "debug_enabled",      "title": "调试模式",       "type": "switch",   "value": "0" }
      ]
    },
    {
      "name": "timeout",
      "title": "超时与重试",
      "items": [
        { "name": "request_timeout",    "title": "总超时(秒)",     "type": "number", "value": "180" },
        { "name": "read_timeout",       "title": "读取超时(秒)",   "type": "number", "value": "60" },
        { "name": "connect_timeout",    "title": "连接超时(秒)",   "type": "number", "value": "10" },
        { "name": "first_byte_timeout", "title": "首字节超时(秒)", "type": "number", "value": "10" },
        { "name": "max_account_retries","title": "最大重试账号数", "type": "number", "value": "3" },
        { "name": "auto_recover_hours", "title": "额度自动恢复(小时)", "type": "number", "value": "24" }
      ]
    },
    {
      "name": "heartbeat",
      "title": "心跳保活",
      "items": [
        { "name": "heartbeat_interval",           "title": "心跳间隔(秒)",       "type": "number", "value": "10" },
        { "name": "first_byte_heartbeat_interval","title": "首字节心跳间隔(秒)", "type": "number", "value": "3" },
        { "name": "long_task_threshold",          "title": "长任务预警(秒)",     "type": "number", "value": "60" }
      ]
    }
  ],
  "permissions": [
    { "code": "cmspro.codexproxy.manage",  "name": "Codex 代理管理" },
    { "code": "cmspro.codexproxy.setting", "name": "Codex 代理配置" }
  ],
  "home_routes": []
}
```

**硬性规范自检**：
- 含 `children` 的目录节点 `admin_cmspro_codexproxies` **未声明 path**（合规）；
- 父 code 与所有子 code 均不同，且同一结构内全局唯一（合规）；
- 所有 code 匹配 `^[a-z][a-z0-9_]*$`、长度 ≤80（合规）；
- `config_groups.items[].name` 只写原始 name，不手动加 `app_` 前缀（合规）；
- `permissions[].name` 均为中文（合规）。

---

## 10. 后台菜单与视图清单

| 菜单 | 视图文件 | 核心内容 |
| --- | --- | --- |
| 控制面板 | `Views/Admin/index.blade.php` | 账号总数/可用数、今日调用量、成功率、最近错误、上游连通状态 |
| 账号管理 | `Views/Admin/accounts/index.blade.php` + `form.blade.php` | 列表（状态/邮箱/订阅类型/调用数/用量/最后使用）、新增（粘贴 auth.json）、测试连通、启用禁用、单账号/批量「刷新用量」 |
| 模型管理 | `Views/Admin/models/index.blade.php` + `form.blade.php` | 模型列表（含「支持账号」列）、别名映射、能力开关、排序 |
| 代理IP池 | `Views/Admin/proxy-ips/index.blade.php` + `form.blade.php` | 代理列表、健康状态、手动检测 |
| 调用日志 | `Views/Admin/logs/index.blade.php` | 分页日志、按账号/模型/状态筛选、耗时统计 |
| 配置管理 | `Views/Admin/setting.blade.php` | 按 `config_groups` 分组渲染，密码项加密回填 |

**视图规范要点**（详见 `docs/规则技能包/rules/应用视图规范.md`）：
1. 后台列表页必须完整 HTML 结构，引入公共 CSS（pear.css / font-awesome / admin.css / variables.css / reset.css）与公共 JS（layui.js / pear.js）。
2. CSRF 通过 `$.ajaxSetup` 统一注入；401 跳登录页。
3. Layui `{{# }}` 模板必须用 `@verbatim ... @endverbatim` 包裹（仅包 `<script type="text/html">` 内容）。
4. 表单页采用「固定底部按钮栏 52px + 内容区 `calc(100vh - 52px)` 自适应滚动」布局。
5. 权限脚本注入位置：`</style>` 之后、`</head>` 之前；使用 `@include('admin.partials.permission-script')`，按钮加 `data-permission="cmspro.codexproxy.manage"`。
6. 视图目录端层级用 PascalCase（`Admin`），功能模块用小写复数（`accounts`、`logs`）。
7. 视图名大小写须与 `view()` 调用**逐字符一致**（Windows 不敏感、Linux 敏感）。

---

## 11. 配置项与定时任务

### 11.1 配置项清单

见第 9 章 `config_groups`。补充说明：

- 配置键命名：`apps.cmspro.codexproxy.{name}`；
- 敏感项 `proxy_api_key` 必须走 `Crypt::encryptString()` / `decryptString()`，并在 `SettingService` 维护白名单：

```php
protected const ENCRYPTED_CODES = ['app_cmspro_codexproxy_proxy_api_key'];
```

- `seedDefaultConfigs()` 必须三向同步（新增写默认值 / 保留仅更新结构且**保留用户 value** / 删除清理 DB 残留），且 `install()` 与 `upgrade()` **均需调用**。

### 11.2 定时任务

在 `ServiceProvider::registerSchedule()` 注册（沿用 CmsproClineproxy 已验证的应用级调度方式）：

```php
protected function registerSchedule(): void
{
    $schedule = app(Schedule::class);
    $schedule->command('codexproxy:keepalive')->everySixHours();
    $schedule->command('codexproxy:proxy-check')->everyFiveMinutes()->withoutOverlapping();
}
```

| 命令 | 频率 | 作用 |
| --- | --- | --- |
| `codexproxy:keepalive` | 每 6 小时 | 账号 token 有效性检测 + 额度自动恢复 |
| `codexproxy:proxy-check` | 每 5 分钟 | 代理 IP 健康检查（可选） |

Artisan 命令通过 `ServiceProvider::register()` 中的 `$this->commands([...])` 注册。

---

## 12. 测试计划

测试文件放置在 `app/Apps/CmsproCodexproxy/Tests/`（**禁止放入框架 `tests/`**），使用 Laravel 内置测试能力（参照 `laravel-testing` 技能），**禁止用 curl + 域名端口手工验证**。

| 测试类 | 类型 | 覆盖点 |
| --- | --- | --- |
| `ProtocolConverterTest` | Feature | 请求转换（system→instructions、tools 扁平化、tool_calls↔function_call、`reasoning_effort`→`reasoning.{effort,summary}` 映射与白名单/非法值忽略）；响应转换（文本 delta、tool_calls delta、reasoning、finish_reason 推导） |
| `AccountServiceTest` | Feature | 选号排序、排除已耗尽账号、`markExhausted` 写 quota、`recover_at` 解析、自动恢复 |
| `TokenRefreshTest` | Unit | JWT `exp` 解析、过期判断（提前 300s）、轮换值持久化、单飞锁串行化 |
| `ProxyEndpointTest` | Feature | 鉴权（key 正确/错误/为空）、模型列表格式、SSE 首包 role、错误体含 `choices` |
| `AdminResponseFormatTest` | Feature | 后台接口统一 JSON（未登录 401 / 无权限 403 / 校验失败 422，禁止 302 重定向） |
| `CodexApiClientTest` | Unit | 请求体强制 `stream=true` + `store=false`、HTTP 错误文案拼入上游 `detail`、`fetchAvailableModels` 归一化与格式异常 |
| `ModelSyncTest` | Feature | 同步新增模型并排除内部模型、保留别名与用户禁用、清单外自动禁用、无可用账号 / 空清单 / 上游异常失败分支 |

**验证命令**（应用级单独执行）：

```powershell
php artisan test app/Apps/CmsproCodexproxy/Tests
```

---

## 13. 风险与降级

| 风险 | 影响 | 缓解/降级方案 |
| --- | --- | --- |
| 上游封禁（ToS 违规） | 账号集体失效 | ①账号池隔离，单账号封禁不影响全局；②代理 IP 分散出口；③明确提示为高风险用途 |
| 上游 401 大面积爆发 | 请求全部失败 | ①`markAuthFailed()` 快速熔断；②保活任务定期恢复；③错误体结构化降级 |
| `refresh_token` 并发争抢 | `invalid_grant` | 单飞锁 + 数据库事务原子写回（见 6.3） |
| `previous_response_id` 跨账号失效 | 会话中断 | 强制无状态模式（见 5.1.3） |
| 上游响应格式变更 | 转换层解析失败 | ①转换层对未知事件类型静默忽略；②raw 事件落日志便于排查 |
| 零输出（上游空响应） | 客户端收到空内容 | 复用 `$contentChunks` 零输出判定 → 未输出则可切号重试 |
| 已输出后上游中断 | 内容截断 | `$hasOutput` 锁定，禁止切号，发结束包告知 |
| 长任务心跳缺失被判定超时 | 连接被中断 | `formatHeartbeat()` 定期发 `: thinking Ns\n\n` 注释行 + 空 chunk |

---

## 14. 实施步骤与验收标准

### 14.1 实施步骤

| 阶段 | 内容 | 验证 |
| --- | --- | --- |
| 1. 骨架搭建 | 创建应用目录、`manifest.json`、`ServiceProvider`、`Hooks`、`icon.png` | 后台能看到菜单，安装无报错 |
| 2. 数据层 | 5 个迁移 + 5 个模型 | `php artisan migrate` 成功；表结构、备注、索引正确；`down()` 可回滚 |
| 3. 配置层 | `Config/codexproxy.php` + `config_groups` + `SettingService` | 后台配置页可读写；敏感项加密落库 |
| 4. 账号层 | `AccountService` + `CodexApiClient`（OAuth 刷新 + Responses 请求） | 单账号可成功刷新 token 并调用上游 |
| 5. 转换层 | `ProtocolConverter` | 单测全绿（请求/响应双向转换） |
| 6. 编排层 | `ProxyService`（选号/重试/SSE/非流式聚合） | 流式输出正常、断号自动转移 |
| 7. 接入层 | `ProxyController` + `Routes/home-api.php` | 第三方客户端接入成功 |
| 8. 后台 | 6 控制器 + 全部视图 | 菜单、权限、列表、表单、日志正常 |
| 9. 调度 | 2 个命令 + `registerSchedule` | 命令可手动执行；调度注册成功 |
| 10. 测试与文档 | 4 个测试类 + doc 三件套 | `php artisan test` 全绿；文档同步 |

### 14.2 验收标准

1. **功能闭环**：第三方客户端（Cline）配置 `http://<站点>/api/codex/v1` + key 后，可完成流式对话、工具调用、推理内容展示。
2. **多账号**：至少 2 个账号时，单账号额度耗尽后自动切换至另一账号，客户端无感知。
3. **续期自动化**：`access_token` 过期后无需人工干预，自动刷新并轮换 `refresh_token`。
4. **协议正确**：`/v1/models` 返回 OpenAI 格式；错误响应含 `choices` 兜底。
5. **规范合规**：
   - `git status` 确认 `app/Apps/CmsproCodexproxy/` 之外**零改动**；
   - 迁移幂等且兼容 MySQL + SQLite；表/字段均有 comment；
   - manifest 菜单/权限/配置 code 符合硬性规范；
   - 日期字段统一 `Y-m-d H:i:s`。
6. **测试通过**：`php artisan test app/Apps/CmsproCodexproxy/Tests` 全绿。

---

## 附录 A：请求头对照

| 用途 | Codex 上游要求 |
| --- | --- |
| 认证 | `Authorization: Bearer <access_token>` |
| 账号标识 | `chatgpt-account-id: <account_id>` |
| Beta 标记 | `OpenAI-Beta: responses=v1` |
| 内容类型 | `Content-Type: application/json` |
| 客户端标识 | `User-Agent`（建议伪装 Codex CLI 官方 UA，降低风控概率） |

## 附录 B：参照文件索引

| 参照内容 | 文件 |
| --- | --- |
| 多账号调度 | [AccountService.php](file:///e:/wwwroot/cmspro/code/app/Apps/CmsproClineproxy/Services/AccountService.php) |
| 上游客户端 + OAuth 刷新 | [ClineApiClient.php](file:///e:/wwwroot/cmspro/code/app/Apps/CmsproClineproxy/Services/ClineApiClient.php) |
| 核心编排 + SSE | [ProxyService.php](file:///e:/wwwroot/cmspro/code/app/Apps/CmsproClineproxy/Services/ProxyService.php) |
| cURL 流式 | [CurlSseStream.php](file:///e:/wwwroot/cmspro/code/app/Apps/CmsproClineproxy/Services/CurlSseStream.php) |
| 对外控制器 | [ProxyController.php](file:///e:/wwwroot/cmspro/code/app/Apps/CmsproClineproxy/Controllers/Proxy/ProxyController.php) |
| 路由注册 | [ServiceProvider.php](file:///e:/wwwroot/cmspro/code/app/Apps/CmsproClineproxy/ServiceProvider.php) |
| manifest 模板 | [manifest.json](file:///e:/wwwroot/cmspro/code/app/Apps/CmsproClineproxy/manifest.json) |
| 安装/配置 seed | [Install.php](file:///e:/wwwroot/cmspro/code/app/Apps/CmsproClineproxy/Install.php) |
| 建表模板 | [迁移文件](file:///e:/wwwroot/cmspro/code/app/Apps/CmsproClineproxy/Migrations/2026_08_07_000001_create_app_cmspro_clineproxy_accounts_table.php) |