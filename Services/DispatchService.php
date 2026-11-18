<?php

namespace App\Apps\CmsproCodexproxy\Services;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Models\CallLog;
use App\Http\Responses\ApiResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Go 透传决策服务（本地服务 AI 透传扩展 CmsPro 侧对接层）
 *
 * 职责：
 * - dispatch：本机 Go 透传处理器收到客户端请求后调用本接口完成决策——
 *   鉴权、选号、出口分配，返回上游地址/凭证/出口代理/流控策略
 * - logCallback：Go 流转发结束后回调本接口，落调用日志并按结果维护账号/出口状态
 *
 * 继承 ProxyService 以复用 PHP 通道的既有编排逻辑：
 * selectAccountAndExit（选号+出口一体化分配）、releaseInFlight（撤在途占位）、
 * handleExitFailure（出口故障处理）、formatProxyIpForLog（出口端点格式化）
 *
 * 与 PHP 通道的关系：决策/日志逻辑同源，仅 SSE 转发由 Go 承接
 * （goroutine 流式转发，不占用 php-cgi worker，解决长流填满进程池问题）
 *
 * 端点定位：Codex 上游只有 Responses API。Go 通道承接两类端点——
 * /responses 原样透传，供原生 Responses 客户端（Codex CLI 等）直连；
 * /chat/completions 由决策层完成 Chat→Responses 请求转换（body_override 下发
 * Responses 载荷），响应方向由 Go 按 response_transform 指令回转为 Chat 格式，
 * Chat Completions 客户端同享 Go 通道的稳定性（goroutine 流式转发，
 * 不占用 php-cgi worker，解决长流填满进程池问题）。
 */
class DispatchService extends ProxyService
{
    /**
     * dispatch 租约缓存 key 前缀与 TTL
     *
     * 租约在 log-callback 时被 pull 消费（原子，天然防重放/防重复回调）；
     * Go 崩溃未回调时租约自动过期，防止出口槽被永久占用
     */
    protected const CACHE_PREFIX = 'codexproxy:dispatch:';
    protected const CACHE_TTL = 900; // 15 分钟

    /** 日志 error_msg 列长度上限（VARCHAR(1000)），超长需截断 */
    protected const ERROR_MSG_MAX_LENGTH = 1000;

    /**
     * 决策：为 Go 透传请求分配账号与出口
     *
     * @param string $rawBody Go 决策请求原始 body（JSON）：含调度字段与客户端原始请求体
     * @param string $authHeader 客户端原样透传的 Authorization 头（PHP 侧统一鉴权）
     * @param string $path Go 解析出的转发路径（如 v1/responses）
     * @return array ApiResponse 结构（code=0 时 data 含决策结果）
     */
    public function dispatch(string $rawBody, string $authHeader, string $path): array
    {
        // 调度字段（关联模式解码；body 的改写另行对象模式保真处理）
        $payload = json_decode($rawBody, true) ?: [];

        // 1. API 密钥鉴权（客户端凭证原样透传，与 PHP 通道同一密钥、同一开关语义）
        $authError = $this->authenticate($authHeader);
        if ($authError !== null) {
            return $authError;
        }

        // 管理类端点本地短路：models 由 CmsPro 侧直接返回本地启用的模型列表
        // （与 PHP 通道 GET /v1/models 行为一致），不选号、不建租约、不发日志回调
        if ($this->isModelsPath($path)) {
            return ApiResponse::success([
                'local_response' => [
                    'status' => 200,
                    'body'   => [
                        'object' => 'list',
                        'data'   => $this->modelService->getModelListForOpenAi(),
                    ],
                ],
            ]);
        }

        // 端点路由：Go 通道承接 responses（原样透传）与 chat/completions
        // （决策层完成 Chat→Responses 请求转换，Go 侧完成响应回转）两类端点。
        // 其余路径直接拒绝：上游对不存在的路径返回 403 风控拦截页（HTML），
        // 若放行会被误转发并误判为认证失败禁用账号（Go 对 4xx 决策结果不重试）
        $normalizedPath = $this->stripVersionPrefix($path);
        $isChat = $normalizedPath === 'chat/completions';
        if (!$isChat && $normalizedPath !== '' && $normalizedPath !== 'responses') {
            Log::warning('[Codexproxy][Go通道] 拒绝不支持的端点路径', ['path' => $path]);
            return ApiResponse::error(404, 'Go 透传通道仅支持 /responses 与 /chat/completions 端点');
        }

        // 2. 解析决策参数
        $clientModel = (string) ($payload['model'] ?? '');
        $model = $clientModel !== ''
            ? $clientModel
            : (string) config('apps.cmspro.codexproxy.default_model', 'gpt-5.6-luna');
        $triedAccountIds = array_map('intval', (array) ($payload['tried_account_ids'] ?? []));
        $clientIp = (string) ($payload['client_ip'] ?? '');
        $stream = (bool) ($payload['stream'] ?? true);

        // 模型别名解析（与 PHP 通道 ProxyController 行为对齐）：
        // 客户端可传本地别名，须映射为上游真实 model_id，否则上游 400
        $resolved = $this->modelService->resolveModelWithCapability($model);
        $model = $resolved['model_id'];

        // 请求体改写：responses 端点原样透传（仅回写真实 model 并强制 store=false）；
        // chat/completions 端点经 ProtocolConverter 整体转换为 Responses 载荷
        if ($isChat) {
            $transform = $this->transformChatRequest($payload, $resolved);
            if ($transform['error'] !== null) {
                return $transform['error'];
            }
            $bodyOverride = $transform['override'];
        } else {
            $bodyOverride = $this->buildBodyOverride($rawBody, $model);
        }

        // 3. 选号 + 出口一体化分配（复用 PHP 通道逻辑，含故障转移排除）
        $selection = $this->selectAccountAndExit($triedAccountIds, $model);
        $account = $selection['account'];
        $exit = $selection['exit'];
        if (!$account) {
            if ($selection['conflict']) {
                Log::warning('[Codexproxy][Go通道] 所有出口（代理+本地）均已占用，返回 429');
                return ApiResponse::error(429, '请求并发已满（所有出口：代理 IP + 本地直连 均已占用），请稍后重试');
            }
            $msg = empty($triedAccountIds)
                ? '无可用 Codex 账号，请先在后台添加账号'
                : '所有 Codex 账号对此模型均不可用（额度耗尽或认证失败），请检查账号状态或更换模型';
            return ApiResponse::error(503, $msg);
        }

        // 4. 获取有效凭证（惰性刷新，失败抛 CodexApiException）
        try {
            $token = $this->accountService->getValidAccessToken($account);
        } catch (CodexApiException $e) {
            // 凭证不可用：撤在途占位后返回错误（Go 以错误 chunk 透出客户端）
            $this->releaseInFlight($account);
            return ApiResponse::error(502, $e->getMessage());
        }

        // 5. 生成 dispatch 租约（缓存出口原始形态，回调时用于账号/出口维护）
        $dispatchId = 'dp-' . bin2hex(random_bytes(16));
        Cache::put(self::CACHE_PREFIX . $dispatchId, [
            'account_id' => $account->id,
            'model'      => $model,
            'stream'     => $stream ? 1 : 0,
            'client_ip'  => $clientIp,
            'exit'       => $exit, // 出口原始形态（数组/LOCAL_SLOT/null）
            'start_time' => microtime(true),
        ], self::CACHE_TTL);

        Log::info('[Codexproxy][Go通道] 决策完成', [
            'dispatch_id' => $dispatchId,
            'account_id'  => $account->id,
            'model'       => $model,
            'proxy_ip'    => $this->formatProxyIpForLog($exit),
        ]);

        // chat 端点经决策转换后上游请求实际指向 responses 端点
        // （buildUpstreamUrl 剥离版本前缀后拼接，非 chat 分支按原路径拼接）
        $data = [
            'dispatch_id'  => $dispatchId,
            'upstream_url' => $this->buildUpstreamUrl($isChat ? 'responses' : $path),
            'auth_header'  => 'Bearer ' . $token,
            // 上游产品标识头（与 PHP 通道 buildHeaders 同源）：缺任一项 Codex 上游均可能拒绝。
            // chat 分支上游恒为流式（body_override 强制 stream=true），Accept 头须对齐 SSE
            'auth_extra'   => (object) $this->buildAuthExtra($token, $account, $isChat || $stream),
            'proxy'        => $this->toRelayProxy($exit),
            'account_id'   => $account->id,
            'proxy_ip'     => $this->formatProxyIpForLog($exit),
            'retry_policy' => $this->buildRetryPolicy(),
        ];
        // 改写后的请求体仅在实际改写时下发（不下发 null——Go 侧 RawMessage
        // 收到 "null" 字面量会误判非空并转发坏 body）
        if ($bodyOverride !== null) {
            $data['body_override'] = $bodyOverride;
        }
        if ($isChat) {
            // Go 侧响应转换指令：Responses SSE 回转为 Chat SSE；
            // 回写模型为解析后的真实 model_id（与 PHP 通道响应 model 字段一致）
            $data['response_transform'] = 'responses_to_chat';
            $data['response_transform_model'] = $model;
        }

        return ApiResponse::success($data);
    }

    /**
     * 日志回调：Go 流结束后落日志并维护账号/出口状态
     *
     * @param array $payload 请求体：dispatch_id/status/error_kind/attempt/proxy_ip/
     *                       prompt_tokens/completion_tokens/error_message
     * @return array ApiResponse 结构
     */
    public function logCallback(array $payload): array
    {
        $dispatchId = (string) ($payload['dispatch_id'] ?? '');
        if ($dispatchId === '') {
            return ApiResponse::error(400, '缺少 dispatch_id');
        }

        // pull 原子消费租约：重复回调/伪造 dispatch_id 均无法命中
        $record = Cache::pull(self::CACHE_PREFIX . $dispatchId);
        if ($record === null) {
            return ApiResponse::error(404, 'dispatch 记录不存在或已过期');
        }

        // Go 侧三值语义：success / interrupted（客户端断开）/ failed
        $status = (string) ($payload['status'] ?? 'failed');
        $account = Account::find($record['account_id']);
        $exit = $record['exit'] ?? null;

        $this->logService->log($this->buildLogData($record, $payload, $status));

        // 按结果维护账号/出口状态（语义对齐 PHP 通道 doStreamChat）
        if ($status === 'success') {
            $this->maintainSuccess($account, $exit);
        } elseif ($status === 'interrupted') {
            $this->maintainInterrupted($account);
        } else {
            $this->handleRelayFailure($account, $exit, $payload, (string) $record['model']);
        }

        return ApiResponse::success();
    }

    /**
     * 组装调用日志字段（与 PHP 通道日志字段一致）
     *
     * Go 回调未提供 total_tokens 与 request_id（本地日志表亦无 total_tokens 列），
     * 此处 request_id 本地生成，保持日志可追溯。
     */
    protected function buildLogData(array $record, array $payload, string $status): array
    {
        $errorMsg = (string) ($payload['error_message'] ?? '');
        $success = $status === 'success';

        return [
            'account_id'        => (int) $record['account_id'],
            'model_id'          => (string) $record['model'],
            'request_id'        => $this->generateRequestId(),
            'stream'            => (int) $record['stream'],
            'status'            => $success ? CallLog::STATUS_SUCCESS : CallLog::STATUS_FAILED,
            'error_kind'        => $this->mapErrorKind((string) ($payload['error_kind'] ?? '')),
            'attempt'           => max(1, (int) ($payload['attempt'] ?? 1)),
            'prompt_tokens'     => (int) ($payload['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($payload['completion_tokens'] ?? 0),
            'duration_ms'       => (int) ((microtime(true) - $record['start_time']) * 1000),
            'error_msg'         => $success
                ? ''
                : mb_substr($errorMsg !== '' ? $errorMsg : '流式调用失败', 0, self::ERROR_MSG_MAX_LENGTH),
            'proxy_ip'          => (string) ($payload['proxy_ip'] ?? $this->formatProxyIpForLog($record['exit'] ?? null)),
            'client_ip'         => (string) $record['client_ip'],
        ];
    }

    /**
     * Go 错误归类映射为本地日志 error_kind（日志页仅识别 auth/quota/network/upstream）
     */
    protected function mapErrorKind(string $errorKind): string
    {
        return match ($errorKind) {
            'auth'               => CallLog::KIND_AUTH,
            'rate_limit'         => CallLog::KIND_QUOTA,
            'connect', 'timeout' => CallLog::KIND_NETWORK,
            'upstream'           => CallLog::KIND_UPSTREAM,
            default              => '',
        };
    }

    /**
     * 成功结果维护：更新账号使用时间 + 续期出口绑定 + 清零出口失败计数
     */
    protected function maintainSuccess(?Account $account, array|string|null $exit): void
    {
        if ($account) {
            $this->accountService->updateLastUsed($account);
            // 账号级长期绑定：成功续期绑定（保持同一出口 IP）
            $this->proxyPool->touch($account);
        }
        $this->proxyPool->recordProxySuccess($exit);
    }

    /**
     * 客户端中断维护：账号仍有效，保持出口绑定续期（与 PHP 通道流中断语义一致）
     */
    protected function maintainInterrupted(?Account $account): void
    {
        if ($account) {
            $this->proxyPool->touch($account);
        }
    }

    /**
     * Go 通道失败结果维护：按错误归类映射到账号/出口状态操作
     *
     * 归类（Go 侧错误类别）：
     * - auth：上游 401/403 → 额度关键词命中则标记额度耗尽，否则标记登录失效
     * - rate_limit：上游 429 → 额度关键词命中则标记额度耗尽，否则仅记录（暂时性限流不锁账号）
     * - connect：上游连接失败 → 链路故障，释放出口绑定并累计出口失败计数
     * - timeout / upstream / client：仅记录日志，不维护账号状态
     *   （timeout 为上游生成慢/半开，与 PHP 通道语义一致不计出口失败）
     *
     * @param array $failure Go 回调原始体（取 error_kind 与 error_message）
     */
    protected function handleRelayFailure(?Account $account, array|string|null $exit,
        array $failure, string $model): void
    {
        if (!$account) {
            return;
        }

        $errorKind = (string) ($failure['error_kind'] ?? '');
        $errorMsg = (string) ($failure['error_message'] ?? '');

        if (($errorKind === 'auth' || $errorKind === 'rate_limit') && $this->isQuotaMessage($errorMsg)) {
            // 额度耗尽：按"账号+模型"维度标记（内部已释放其占用的出口回池）
            $this->accountService->markExhausted($account, $model, $errorMsg);
            Log::info('[Codexproxy][Go通道] 账号+模型额度耗尽，已标记', [
                'account_id' => $account->id,
                'model'      => $model,
                'error_kind' => $errorKind,
            ]);
            return;
        }
        if ($errorKind === 'auth') {
            // 403 风控拦截页（HTML）非凭证失效信号：真实凭证错误上游返回 JSON，
            // HTML 拦截页多为风控/路径问题，禁用账号会误杀有效账号，仅记录不改动账号状态
            if ($this->isHtmlBlockPage($errorMsg)) {
                Log::warning('[Codexproxy][Go通道] 上游认证类错误但响应为 HTML 拦截页，不判定为认证失败', [
                    'account_id' => $account->id,
                    'error'      => $errorMsg,
                ]);
                return;
            }
            // 明确认证失败：禁用账号（内部已释放其占用的出口回池）
            $this->accountService->markAuthFailed($account, $errorMsg);
            Log::warning('[Codexproxy][Go通道] 账号认证失败，已禁用', [
                'account_id' => $account->id,
                'error'      => $errorMsg,
            ]);
            return;
        }
        if ($errorKind === 'connect') {
            // 链路故障：释放出口绑定并累计出口失败计数（达阈值自动禁用出口）
            Log::warning('[Codexproxy][Go通道] 上游连接失败，释放出口绑定', [
                'account_id' => $account->id,
                'error'      => $errorMsg,
            ]);
            $this->handleExitFailure($account, $exit, $errorMsg);
        }
    }

    /**
     * 额度耗尽消息判定（与 CodexApiException::isQuotaExhausted 关键词一致）
     */
    protected function isQuotaMessage(string $message): bool
    {
        $body = strtolower($message);
        foreach (['quota', 'exhausted', 'limit', 'insufficient', 'usage limit', 'rate limit', 'credit'] as $keyword) {
            if (str_contains($body, $keyword)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 判定上游错误消息是否为 HTML 拦截页（风控/网关拦截，而非 JSON 凭证错误）
     *
     * 真实凭证失效时上游返回 JSON（如 {"detail":"..."}）；请求不存在的端点等
     * 被 Cloudflare 风控拦截时返回 HTML 页面，若按认证失败禁用账号会误杀有效账号
     */
    protected function isHtmlBlockPage(string $message): bool
    {
        $body = strtolower($message);

        return str_contains($body, '<html') || str_contains($body, '<!doctype html');
    }

    /**
     * 原始请求体改写：回写真实 model_id 并强制 store=false
     *
     * 对象模式（stdClass）解码保真嵌套空对象——关联数组模式会把
     * tools[].function.parameters:{} 等空对象变形为空数组，严格上游（JSON Schema
     * 校验）直接 400；body 缺失或非 JSON 对象时返回 null（Go 侧按原样转发）。
     * Codex 订阅账号通道只支持 store=false，缺失或为 true 时强制关闭。
     */
    protected function buildBodyOverride(string $rawBody, string $model): ?\stdClass
    {
        $decoded = json_decode($rawBody);
        $bodyObj = is_object($decoded) ? ($decoded->body ?? null) : null;
        if (!$bodyObj instanceof \stdClass) {
            return null;
        }

        $bodyObj->model = $model;
        $bodyObj->store = false;

        return $bodyObj;
    }

    /**
     * chat/completions 端点请求转换（Chat 请求体 → Responses 载荷）
     *
     * 与 PHP 通道 ProxyController 同构：messages 空校验与图片输入能力校验
     * 提前拦截，避免无效占用账号；经 ProtocolConverter 转换后强制上游流式
     * （对齐 CodexApiClient::startResponsesStream 的 stream/store 处理），
     * 非流式 chat 客户端由 Go 侧聚合 SSE 为 chat.completion 响应。
     *
     * @param array $payload Go 决策请求体（关联数组，body 为客户端 chat 请求体）
     * @param array $resolved resolveModelWithCapability 结果（含 model_id/supports_image）
     * @return array{override:?array, error:?array} override=Responses 载荷；error=ApiResponse 错误
     */
    protected function transformChatRequest(array $payload, array $resolved): array
    {
        $chatBody = is_array($payload['body'] ?? null) ? $payload['body'] : [];
        $model = (string) $resolved['model_id'];

        if (empty($chatBody['messages'])) {
            return ['override' => null, 'error' => ApiResponse::error(400, 'messages 参数不能为空')];
        }
        if ($this->hasImageContent($chatBody['messages']) && (int) $resolved['supports_image'] !== 1) {
            $modelLabel = !empty($resolved['found']) ? $model : ($model . '（未入库）');
            return [
                'override' => null,
                'error'    => ApiResponse::error(
                    400,
                    "模型 {$modelLabel} 不支持图片输入，请选择支持图片的模型或在该模型后台设置中开启图片能力"
                ),
            ];
        }

        // 协议转换器：一次请求一个实例（内部持有转换状态，禁止单例复用）
        $converter = app(ProtocolConverter::class);
        $responsesPayload = $converter->convertRequest($chatBody, $model);
        $responsesPayload['stream'] = true;
        $responsesPayload['store'] = false;

        return ['override' => $responsesPayload, 'error' => null];
    }

    /**
     * 检测 messages 数组中是否包含图片输入
     *
     * OpenAI 多模态格式：content 为数组且包含 type=image_url 的项（与 PHP 通道
     * ProxyController::hasImageContent 同源）
     */
    protected function hasImageContent(array $messages): bool
    {
        foreach ($messages as $message) {
            $content = is_array($message) ? ($message['content'] ?? null) : null;
            if (!is_array($content)) {
                continue;
            }
            foreach ($content as $item) {
                if (is_array($item) && ($item['type'] ?? null) === 'image_url') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 构造上游产品标识头（Go 侧固定设置 Content-Type 与 Authorization，故此处剔除）
     *
     * 来源与 PHP 通道 CodexApiClient::buildHeaders 同源，保证 Go 通道与 PHP 通道
     * 对上游呈现完全一致的客户端身份（Accept/OpenAI-Beta/originator/User-Agent/
     * chatgpt-account-id），避免上游风控差异。
     */
    protected function buildAuthExtra(string $token, Account $account, bool $stream): array
    {
        $headers = $this->client->buildHeaders($token, (string) ($account->account_id ?? ''), $stream);
        unset($headers['Authorization'], $headers['Content-Type']);

        return $headers;
    }

    /**
     * API 密钥鉴权（Go 透传客户端 Authorization 原样透传至此校验）
     *
     * 未配置 proxy_api_key 时跳过（与 PHP 通道 ProxyController::authenticate 语义一致）
     *
     * @return array|null null=鉴权通过；非 null 为 ApiResponse 错误结构
     */
    protected function authenticate(string $authHeader): ?array
    {
        $proxyApiKey = (string) config('apps.cmspro.codexproxy.proxy_api_key', '');
        if ($proxyApiKey === '') {
            return null;
        }
        $token = str_starts_with($authHeader, 'Bearer ') ? substr($authHeader, 7) : $authHeader;
        if ($token === '' || !hash_equals($proxyApiKey, $token)) {
            return ApiResponse::error(401, '无效的 API 密钥');
        }
        return null;
    }

    /**
     * 判定是否 models 管理类端点（剥离对外版本前缀后比较）
     */
    protected function isModelsPath(string $path): bool
    {
        return $this->stripVersionPrefix($path) === 'models';
    }

    /**
     * 构造上游地址：剥离对外版本前缀后拼接 api_base
     *
     * Go 透传路径 = /open/llm/codex/{proxy_prefix}/{path}，解析出的 path 携带
     * 版本前缀（如 v1/responses），而 api_base 已含 /backend-api/codex，
     * 需剥离前缀避免重复拼接
     */
    protected function buildUpstreamUrl(string $path): string
    {
        $base = rtrim((string) config('apps.cmspro.codexproxy.api_base', 'https://chatgpt.com/backend-api/codex'), '/');
        $path = $this->stripVersionPrefix($path);

        return $base . '/' . ($path !== '' ? $path : 'responses');
    }

    /**
     * 剥离对外版本前缀（如 v1/），返回剩余路径
     */
    protected function stripVersionPrefix(string $path): string
    {
        $path = ltrim($path, '/');
        $prefix = (string) config('apps.cmspro.codexproxy.proxy_prefix', 'v1');
        if ($prefix !== '' && str_starts_with($path, $prefix . '/')) {
            $path = substr($path, strlen($prefix) + 1);
        }

        return $path;
    }

    /**
     * 将出口原始形态转换为 Go 透传处理器的 ProxyConfig 结构
     *
     * 出口代理配置（{id,proxy_url,name}）经 CodexApiClient::parseProxyUrl 解析为
     * {type,host,port,username,password}；本地直连（LOCAL_SLOT）、未启用（null）、
     * 无法解析的地址 → null（Go 直连）
     */
    protected function toRelayProxy(array|string|null $exit): ?array
    {
        if (!is_array($exit)) {
            return null;
        }
        $parsed = $this->client->parseProxyUrl((string) ($exit['proxy_url'] ?? ''));
        if ($parsed === null) {
            return null;
        }

        return [
            'type'     => (string) $parsed['protocol'],
            'host'     => (string) $parsed['host'],
            'port'     => (int) $parsed['port'],
            'username' => (string) ($parsed['username'] ?? ''),
            'password' => (string) ($parsed['password'] ?? ''),
        ];
    }

    /**
     * 从应用配置构造 Go 流控/重试策略（秒 → 毫秒）
     *
     * header_timeout_ms 语义为「等待上游响应头超时」（对齐 PHP 通道 header_timeout，
     * 覆盖大上下文 Prefill 的完整耗时）；first_byte_timeout_ms 语义为「响应头之后
     * 首个数据字节前的空读上限」（对齐 PHP 通道 first_byte_timeout 检测语义）
     */
    protected function buildRetryPolicy(): array
    {
        return [
            'max_retries'             => (int) config('apps.cmspro.codexproxy.max_account_retries', 3),
            'header_timeout_ms'       => (int) config('apps.cmspro.codexproxy.header_timeout', 60) * 1000,
            'first_byte_timeout_ms'   => (int) config('apps.cmspro.codexproxy.first_byte_timeout', 30) * 1000,
            'read_timeout_ms'         => (int) config('apps.cmspro.codexproxy.read_timeout', 60) * 1000,
            'heartbeat_interval_ms'   => (int) config('apps.cmspro.codexproxy.heartbeat_interval', 10) * 1000,
            'first_byte_heartbeat_ms' => (int) config('apps.cmspro.codexproxy.first_byte_heartbeat_interval', 3) * 1000,
            'long_task_threshold_ms'  => (int) config('apps.cmspro.codexproxy.long_task_threshold', 60) * 1000,
        ];
    }
}