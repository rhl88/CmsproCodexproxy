<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Codex 代理转发配置
    |--------------------------------------------------------------------------
    */

    // 对外代理 API 前缀（OpenAI 兼容端点路由前缀版本号，默认 v1）
    'proxy_prefix' => env('CODEXPROXY_PROXY_PREFIX', 'v1'),

    // 转发通道：php=PHP 进程直转（默认）；go=本地服务 AI 透传扩展（CmsproLocalservice Go 服务
    // 承接 SSE 双向转发，goroutine 不占 php-cgi worker）。Codex 上游仅有 Responses API，
    // Go 侧仅原样转发，故 Go 通道暴露 /responses 端点；开启 go 需安装 cmspro.localservice，
    // 且客户端接入地址手动切换为 Go 透传端点（设置页展示）
    'forward_channel' => env('CODEXPROXY_FORWARD_CHANNEL', 'php'),

    // 对外代理 API 密钥（用于第三方客户端鉴权，敏感项加密存储，留空则不校验）
    'proxy_api_key' => env('CODEXPROXY_PROXY_API_KEY', ''),

    // Codex Responses 接口基础地址（ChatGPT 订阅账号登录通道）
    'api_base' => env('CODEXPROXY_API_BASE', 'https://chatgpt.com/backend-api/codex'),

    // OAuth 令牌续期地址（auth.openai.com）
    'auth_base' => env('CODEXPROXY_AUTH_BASE', 'https://auth.openai.com'),

    // 用量查询地址（ChatGPT 账号用量面板数据源）
    'usage_base' => env('CODEXPROXY_USAGE_BASE', 'https://chatgpt.com/backend-api/wham'),

    // Codex CLI OAuth Client ID（所有用户通用，从 Codex CLI 提取，变更会导致刷新失败）
    'client_id' => env('CODEXPROXY_CLIENT_ID', 'app_EMoamEEZ73f0CkXaXp7hrann'),

    // 默认模型（客户端未指定时使用）
    'default_model' => env('CODEXPROXY_DEFAULT_MODEL', 'gpt-5.6-luna'),

    // 上游产品标识头：模拟 Codex CLI 官方客户端，降低风控概率
    'originator' => env('CODEXPROXY_ORIGINATOR', 'codex_cli_rs'),
    'user_agent' => env('CODEXPROXY_USER_AGENT', 'codex_cli_rs/0.44.0 (Windows 10.0.19045; x86_64)'),

    // 请求总超时（秒）：覆盖连接 + 传输的整个请求时长，防止慢速流无限期占用 PHP-FPM worker
    'request_timeout' => env('CODEXPROXY_REQUEST_TIMEOUT', 180),
    // 单次读取超时（秒）：同时作为 SSE 流空闲超时（上游长时间无数据判定连接半开）
    'read_timeout' => env('CODEXPROXY_READ_TIMEOUT', 60),
    // 连接超时（秒）
    'connect_timeout' => env('CODEXPROXY_CONNECT_TIMEOUT', 10),
    // 响应头超时（秒）：等待上游返回 HTTP 响应头的最长时间，超时视为网络连接失败，
    // 走切号重连而非硬失败（跨境代理链路握手较慢时可调大）
    'header_timeout' => env('CODEXPROXY_HEADER_TIMEOUT', 60),

    // token 提前刷新阈值（秒）：access_token 剩余有效期低于该值时提前续期
    'token_refresh_ahead' => env('CODEXPROXY_TOKEN_REFRESH_AHEAD', 300),

    // 额度耗尽后自动恢复小时数
    'auto_recover_hours' => env('CODEXPROXY_AUTO_RECOVER_HOURS', 24),

    // 账号切换最大重试次数
    'max_account_retries' => env('CODEXPROXY_MAX_ACCOUNT_RETRIES', 3),

    // 是否启用调用日志
    'log_enabled' => env('CODEXPROXY_LOG_ENABLED', true),

    // 是否启用代理 IP 池调度（关闭则直连本地 IP，不分配代理）
    'proxy_enabled' => env('CODEXPROXY_PROXY_ENABLED', false),

    // 代理可用性自动检测：开启后代理连续失败达阈值自动禁用该出口，
    // 并由 codexproxy:proxy-check 定时复检，链路恢复后自动重新启用
    'proxy_health_check_enabled' => env('CODEXPROXY_PROXY_HEALTH_CHECK', true),
    // 代理连续失败次数阈值：达到该值自动禁用该出口（0=仅记录计数，不自动禁用）
    'proxy_fail_threshold' => env('CODEXPROXY_PROXY_FAIL_THRESHOLD', 3),
    // 代理健康检查超时（秒）：主动探测上游链路的最长等待时间
    'proxy_check_timeout' => env('CODEXPROXY_PROXY_CHECK_TIMEOUT', 8),
    // 代理健康检查目标（留空则回退到 api_base）：必须反映真实转发链路
    'proxy_check_target' => env('CODEXPROXY_PROXY_CHECK_TARGET', ''),

    // 是否启用调试日志（记录上游 SSE 原始事件、usage、错误响应等）
    'debug_enabled' => env('CODEXPROXY_DEBUG_ENABLED', false),
    // 活跃心跳间隔（秒）：空读超过该间隔向客户端发送保活 chunk，0=禁用心跳
    'heartbeat_interval' => env('CODEXPROXY_HEARTBEAT_INTERVAL', 10),
    // 首字节心跳间隔（秒）：尚未收到任何上游数据时的心跳间隔，独立于 heartbeat_interval。
    // 必须明显小于 first_byte_timeout，否则首字节超时先触发，心跳一次都发不出去
    'first_byte_heartbeat_interval' => env('CODEXPROXY_FIRST_BYTE_HEARTBEAT', 3),
    // 首字节超时（秒）：上游建立连接后超过该时长无数据则判定超时，0=禁用
    'first_byte_timeout' => env('CODEXPROXY_FIRST_BYTE_TIMEOUT', 30),
    // 长流预警阈值（秒）：流时长超过该值输出一次 `event: notice`，0=禁用
    'long_task_threshold' => env('CODEXPROXY_LONG_TASK_THRESHOLD', 60),
];