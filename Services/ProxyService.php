<?php

namespace App\Apps\CmsproCodexproxy\Services;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Models\CallLog;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 代理转发服务（核心编排层）
 *
 * 职责：
 * - 流式 / 非流式 chat/completions 转发（Responses ↔ Chat 协议由 ProtocolConverter 转换）
 * - 多账号故障转移（额度耗尽 / 认证失败自动切换）
 * - 出口分配（代理 IP 池调度或直连本地）
 * - OpenAI 兼容响应格式化与调用日志记录
 *
 * 说明：为避免单方法过长（工作区规范：单函数 ≤50 行、参数 ≤4 个），
 * 本次调用上下文统一收敛到 $ctx 引用数组中传递。
 */
class ProxyService
{
    /**
     * 本地 IP 会话冲突标记（所有出口均被占用，429 语义）
     */
    public const LOCAL_SLOT_CONFLICT = '__local_conflict__';

    /**
     * 本地直连出口标记
     */
    public const LOCAL_SLOT = ProxyIpPoolService::LOCAL_SLOT;

    /** 日志列 proxy_ip 长度上限（VARCHAR(100)），超长需截断 */
    protected const PROXY_LOG_MAX_LENGTH = 100;

    protected CodexApiClient $client;
    protected AccountService $accountService;
    protected ModelService $modelService;
    protected LogService $logService;
    protected ProxyIpPoolService $proxyPool;

    public function __construct(
        CodexApiClient $client,
        AccountService $accountService,
        ModelService $modelService,
        LogService $logService,
        ProxyIpPoolService $proxyPool
    ) {
        $this->client = $client;
        $this->accountService = $accountService;
        $this->modelService = $modelService;
        $this->logService = $logService;
        $this->proxyPool = $proxyPool;
    }

    /**
     * 流式聊天补全（SSE 透传）
     */
    public function streamChatCompletions(array $payload, string $clientIp): StreamedResponse
    {
        return response()->stream(function () use ($payload, $clientIp) {
            // 关闭所有输出缓冲，确保 SSE 数据即时发送
            ignore_user_abort(true);
            set_time_limit(0);
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            ob_implicit_flush(true);

            $this->doStreamChat($payload, $clientIp);
        }, 200, [
            'Content-Type'      => 'text/event-stream',
            'Cache-Control'     => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'Connection'        => 'keep-alive',
        ]);
    }

    /**
     * 流式聊天补全核心逻辑（在 stream 回调内执行）
     */
    protected function doStreamChat(array $payload, string $clientIp): void
    {
        $ctx = $this->buildContext($payload, $clientIp, 1);
        $triedAccountIds = [];
        $success = false;

        for ($attempt = 0; $attempt < $ctx['max_retries']; $attempt++) {
            $ctx['attempt'] = $attempt;
            $selection = $this->selectAccountAndExit($triedAccountIds, (string) $ctx['model_id']);
            $account = $selection['account'];
            $exit = $selection['exit'];

            if (!$account) {
                $this->resolveNoAccountError($selection['conflict'], $ctx);
                break;
            }

            $ctx['account_id'] = $account->id;
            try {
                $result = $this->executeStreamAttempt($account, $exit, $payload, $ctx);
                if ($result === 'success') {
                    $success = true;
                    break;
                }
                if ($result === 'break') {
                    break;
                }
            } catch (CodexApiException $e) {
                if ($this->handleStreamException($e, $account, $exit, $ctx) === 'break') {
                    break;
                }
            } finally {
                $this->releaseInFlight($account);
            }
        }

        $this->finalizeStreamError($ctx);
        $this->writeFinalLog($ctx, $success);
    }

    /**
     * 非流式聊天补全（内部缓冲上游流式事件，聚合为完整 JSON）
     *
     * @return array OpenAI 兼容的 chat.completion 或错误响应
     */
    public function bufferedChatCompletions(array $payload, string $clientIp): array
    {
        $ctx = $this->buildContext($payload, $clientIp, 0);
        $triedAccountIds = [];
        $success = false;

        for ($attempt = 0; $attempt < $ctx['max_retries']; $attempt++) {
            $ctx['attempt'] = $attempt;
            $selection = $this->selectAccountAndExit($triedAccountIds, (string) $ctx['model_id']);
            $account = $selection['account'];
            $exit = $selection['exit'];

            if (!$account) {
                $this->resolveNoAccountError($selection['conflict'], $ctx);
                break;
            }

            $ctx['account_id'] = $account->id;
            try {
                $result = $this->executeBufferedAttempt($account, $exit, $payload, $ctx);
                if ($result === 'success') {
                    $success = true;
                    break;
                }
                if ($result === 'break') {
                    break;
                }
            } catch (CodexApiException $e) {
                if ($this->handleBufferedException($e, $account, $exit, $ctx) === 'break') {
                    break;
                }
            } finally {
                $this->releaseInFlight($account);
            }
        }

        $this->writeFinalLog($ctx, $success);

        return $success ? $ctx['response'] : $this->errorResponseFor($ctx);
    }

    /**
     * 单轮流式尝试
     *
     * @return string 'success'=成功 'break'=终止重试 'continue'=切换账号重试
     */
    protected function executeStreamAttempt(Account $account, array|string|null $exit, array $payload, array &$ctx): string
    {
        ['converter' => $converter, 'stream' => $stream] = $this->prepareStreamAttempt($account, $exit, $payload, $ctx);

        // 连接建立成功立即发送角色首包，防止上游首字节延迟时客户端超时重试
        echo $this->formatSseChunk($this->buildRoleChunk($ctx));
        flush();
        $ctx['has_output'] = true;

        $onEvent = function (array $event) use ($converter, &$ctx) {
            foreach ($converter->convertStreamEvent($event) as $chunk) {
                $this->emitConvertedChunk($chunk, $ctx);
            }
        };

        $this->client->parseSseStream($stream, $onEvent, $this->buildHeartbeatCallback($ctx));

        // 上游显式错误（response.failed / error 事件）：原因已明确，不再切换账号
        if ($converter->getErrorMessage() !== null) {
            $ctx['error_msg'] = (string) $converter->getErrorMessage();
            $ctx['error_kind'] = CallLog::KIND_UPSTREAM;
            $ctx['http_code'] = 0;
            return 'break';
        }

        // 零输出判定：整条流没有任何有效内容，等同于链路中断（假成功）
        if ($ctx['content_chunks'] === 0) {
            $ctx['error_msg'] = '上游未返回任何有效内容（Codex 链路可能在响应头之后被断开）';
            $ctx['error_kind'] = CallLog::KIND_EMPTY;
            $ctx['http_code'] = 0;
            $this->handleExitFailure($account, $exit, $ctx['error_msg']);
            return 'break';
        }

        $ctx['usage'] = $converter->getUsageSummary();
        $this->completeStreamOutput($ctx);
        $this->markAccountUsed($account, $exit);

        return 'success';
    }

    /**
     * 单轮非流式尝试
     *
     * @return string 'success'=成功 'break'=终止重试 'continue'=切换账号重试
     */
    protected function executeBufferedAttempt(Account $account, array|string|null $exit, array $payload, array &$ctx): string
    {
        ['converter' => $converter, 'stream' => $stream] = $this->prepareStreamAttempt($account, $exit, $payload, $ctx);

        $events = [];
        $this->client->parseSseStream($stream, function (array $event) use (&$events) {
            $events[] = $event;
        }, null);

        $response = $converter->aggregateStreamEvents($events);
        $ctx['usage'] = $converter->getUsageSummary();

        // 上游显式错误（response.failed / error 事件）：终止重试
        if ($converter->getErrorMessage() !== null) {
            $ctx['error_msg'] = (string) $converter->getErrorMessage();
            $ctx['error_kind'] = CallLog::KIND_UPSTREAM;
            $ctx['http_code'] = 0;
            return 'break';
        }

        // 零输出判定：无任何有效内容视为链路失败，可切换账号重试
        if (!$this->responseHasContent($response)) {
            $ctx['error_msg'] = '上游未返回任何有效内容（Codex 链路可能在响应头之后被断开）';
            $ctx['error_kind'] = CallLog::KIND_EMPTY;
            $ctx['http_code'] = 0;
            $this->handleExitFailure($account, $exit, $ctx['error_msg']);
            return $ctx['attempt'] >= $ctx['max_retries'] - 1 ? 'break' : 'continue';
        }

        // 补齐 usage，保证严格客户端可解析
        if (!isset($response['usage'])) {
            $response['usage'] = [
                'prompt_tokens'     => 0,
                'completion_tokens' => 0,
                'total_tokens'      => 0,
            ];
        }
        $ctx['response'] = $response;

        $this->markAccountUsed($account, $exit);

        return 'success';
    }

    /**
     * 准备单次上游请求：取令牌、记录出口、构建转换器与响应流
     *
     * @return array{converter:ProtocolConverter, stream:\Psr\Http\Message\StreamInterface}
     */
    protected function prepareStreamAttempt(Account $account, array|string|null $exit, array $payload, array &$ctx): array
    {
        $token = $this->accountService->getValidAccessToken($account);
        $ctx['used_proxy'] = $this->formatProxyIpForLog($exit);

        // 协议转换器：一次请求一个实例，禁止单例（内部持有流式状态）
        $converter = app(ProtocolConverter::class);
        $converter->setDisplayModel((string) $ctx['request_model']);
        $converter->resetStreamState();
        $responsesPayload = $converter->convertRequest($payload, (string) $ctx['model_id']);

        $stream = $this->client->startResponsesStream(
            $token,
            (string) ($account->account_id ?? ''),
            $responsesPayload,
            $this->resolveExitProxyUrl($exit)
        );

        return ['converter' => $converter, 'stream' => $stream];
    }

    /**
     * 补齐流结构并发送 [DONE]（正常结束路径）
     */
    protected function completeStreamOutput(array &$ctx): void
    {
        if (empty($ctx['saw_finish'])) {
            echo $this->formatSseChunk($this->buildFinishChunkRaw($ctx));
            flush();
            $ctx['saw_finish'] = true;
        }
        $this->emitSseDone($ctx);
    }

    /**
     * 输出一个转换后的 chunk，并更新上下文统计
     */
    protected function emitConvertedChunk(array $chunk, array &$ctx): void
    {
        echo $this->formatSseChunk($chunk);
        flush();
        $ctx['has_output'] = true;

        if ($this->chunkHasFinish($chunk)) {
            $ctx['saw_finish'] = true;
        }
        if ($this->hasMeaningfulChunk($chunk)) {
            if ($ctx['content_chunks'] === 0) {
                $ctx['first_byte_ms'] = (int) ((microtime(true) - $ctx['start_time']) * 1000);
            }
            $ctx['content_chunks']++;
        }
    }

    /**
     * 记录账号使用情况并续期出口绑定（成功路径）
     */
    protected function markAccountUsed(Account $account, array|string|null $exit): void
    {
        $this->accountService->updateLastUsed($account);
        // 账号级长期绑定：成功才续期，保持同一出口 IP
        $this->proxyPool->touch($account);
        $this->proxyPool->recordProxySuccess($exit);
    }

    /**
     * 构建本次调用的上下文
     */
    protected function buildContext(array $payload, string $clientIp, int $stream): array
    {
        $requestModel = (string) ($payload['model'] ?? config('apps.cmspro.codexproxy.default_model', 'gpt-5.6-luna'));
        $resolved = $this->modelService->resolveModelWithCapability($requestModel);
        $activeCount = (int) ($this->accountService->getStatusStatistics()['active'] ?? 0);
        // 自适应重试轮数：配置值为上限，实际不超过当前启用账号数，保证每个账号都有一次机会
        $maxRetries = max(1, min(max(1, $activeCount), (int) config('apps.cmspro.codexproxy.max_account_retries', 3)));

        return [
            'request_model' => $requestModel,
            'model_id'      => (string) ($resolved['model_id'] ?? $requestModel),
            'stream'        => $stream,
            'client_ip'     => $clientIp,
            'request_id'    => $this->generateRequestId(),
            'chunk_id'      => 'chatcmpl-' . bin2hex(random_bytes(16)),
            'created_at'    => time(),
            'max_retries'   => $maxRetries,
            'attempt'       => 0,
            'account_id'    => 0,
            'used_proxy'    => '',
            'has_output'    => false,
            'content_chunks' => 0,
            'first_byte_ms' => 0,
            'saw_finish'    => false,
            'done_sent'     => false,
            'notice_sent'   => false,
            'usage'         => [],
            'response'      => [],
            'error_msg'     => '',
            'error_kind'    => '',
            'error_type'    => '',
            'http_code'     => 0,
            'start_time'    => microtime(true),
        ];
    }

    /**
     * 为请求选择账号并分配出口（含故障转移排除）
     *
     * - 未启用代理 IP 池调度：直连本地，逐个账号重试
     * - 启用：按出口一体化分配（优先铺满空闲出口，其次按在途负载复用）
     *
     * @param array $triedAccountIds 已试账号 ID（引用更新）
     * @return array{account:?Account, exit:array|string|null, conflict:bool}
     */
    protected function selectAccountAndExit(array &$triedAccountIds, string $modelId): array
    {
        if (!$this->isProxyEnabled()) {
            $account = $this->accountService->getAvailableAccount($triedAccountIds, $modelId);
            if (!$account) {
                return ['account' => null, 'exit' => null, 'conflict' => false];
            }
            $triedAccountIds[] = $account->id;
            return ['account' => $account, 'exit' => null, 'conflict' => false];
        }

        $candidateIds = $this->accountService->getAvailableAccountIds($triedAccountIds, $modelId);
        if (empty($candidateIds)) {
            return ['account' => null, 'exit' => null, 'conflict' => false];
        }

        $allocation = $this->proxyPool->allocateOrReuse($candidateIds);
        if ($allocation === null) {
            // 所有出口（代理 IP + 本地直连）均被占用：并发已满（429 语义）
            return ['account' => null, 'exit' => null, 'conflict' => true];
        }

        $account = Account::find($allocation['account_id']);
        if (!$account) {
            return ['account' => null, 'exit' => null, 'conflict' => false];
        }
        $triedAccountIds[] = $account->id;

        return ['account' => $account, 'exit' => $allocation['exit'], 'conflict' => false];
    }

    /**
     * 撤下账号的在途占位（仅代理池调度模式下有在途计数）
     */
    protected function releaseInFlight(?Account $account): void
    {
        if (!$account) {
            return;
        }
        if ($this->isProxyEnabled()) {
            $this->proxyPool->markInFlight($account->id, -1);
        }
    }

    /**
     * 是否开启代理 IP 池调度（兼容布尔值与字符串 '1'/'0'）
     */
    protected function isProxyEnabled(): bool
    {
        $enabled = config('apps.cmspro.codexproxy.proxy_enabled', false);

        return $enabled === true || $enabled === 1 || $enabled === '1';
    }

    /**
     * 流式异常分派
     *
     * @return string 'break'=终止重试 'continue'=切换账号重试
     */
    protected function handleStreamException(CodexApiException $e, Account $account, array|string|null $exit, array &$ctx): string
    {
        $this->recordException($e, $ctx);

        // 已向客户端输出过内容：禁止切号重试（两段流拼接会导致下游解码失败）
        if ($ctx['has_output']) {
            return $this->handleOutputInterrupted($e, $account, $exit, $ctx);
        }

        return $this->handlePreOutputException($e, $account, $exit, $ctx);
    }

    /**
     * 非流式异常分派（无"已输出"概念，直接按未输出处理）
     *
     * @return string 'break'=终止重试 'continue'=切换账号重试
     */
    protected function handleBufferedException(CodexApiException $e, Account $account, array|string|null $exit, array &$ctx): string
    {
        $this->recordException($e, $ctx);

        return $this->handlePreOutputException($e, $account, $exit, $ctx);
    }

    /**
     * 将异常信息写入上下文
     */
    protected function recordException(CodexApiException $e, array &$ctx): void
    {
        $ctx['error_msg'] = (string) $e->getMessage();
        $ctx['error_kind'] = $this->classifyError($e);
        $ctx['http_code'] = (int) $e->statusCode;
    }

    /**
     * 错误归类（写入日志 error_kind）
     */
    protected function classifyError(CodexApiException $e): string
    {
        if ($e->isQuotaExhausted()) {
            return CallLog::KIND_QUOTA;
        }
        if ($e->isAuthError() || $e->isInvalidGrant()) {
            return CallLog::KIND_AUTH;
        }
        if ($e->isConnectionError()) {
            return CallLog::KIND_NETWORK;
        }

        return CallLog::KIND_UPSTREAM;
    }

    /**
     * 已输出内容后的中断处理：维护账号状态并优雅收尾，不重试
     *
     * @return string 'break'
     */
    protected function handleOutputInterrupted(CodexApiException $e, Account $account, array|string|null $exit, array &$ctx): string
    {
        if ($e->isQuotaExhausted()) {
            $this->accountService->markExhausted($account, (string) $ctx['model_id'], $e->getMessage(), $e->getResetsInSeconds());
        } elseif ($e->isAuthError() || $e->isInvalidGrant()) {
            $this->accountService->markAuthFailed($account, $e->getMessage());
        } elseif ($e->isConnectionError() && !$e->isTimeout()) {
            // 链路故障（非上游生成慢）：释放出口并累计失败计数
            $this->handleExitFailure($account, $exit, $e->getMessage());
        }

        $this->completeStreamOutput($ctx);

        return 'break';
    }

    /**
     * 未输出内容时的异常处理（可安全切换账号重试）
     *
     * @return string 'break'=终止重试 'continue'=切换账号重试
     */
    protected function handlePreOutputException(CodexApiException $e, Account $account, array|string|null $exit, array &$ctx): string
    {
        $isLast = $ctx['attempt'] >= $ctx['max_retries'] - 1;

        if ($e->isQuotaExhausted()) {
            // 额度耗尽：按"账号 + 模型"维度标记并切换账号
            $this->accountService->markExhausted($account, (string) $ctx['model_id'], $e->getMessage(), $e->getResetsInSeconds());
            return 'continue';
        }

        if ($e->isConnectionError() && !$isLast) {
            // 网络连接失败：不释放账号绑定（凭证仍有效），归因到出口
            if (!$e->isTimeout()) {
                $this->proxyPool->recordProxyFailure($exit, $e->getMessage());
            }
            return 'continue';
        }

        if ($e->isAuthError() || $e->isInvalidGrant()) {
            // 认证失败 / refresh_token 失效：禁用账号并切换
            $this->accountService->markAuthFailed($account, $e->getMessage());
            return $isLast ? 'break' : 'continue';
        }

        // 其他错误：可重试，但不禁用账号（可能为临时性错误）
        return $isLast ? 'break' : 'continue';
    }

    /**
     * 出口故障处理：释放账号绑定 + 累计代理失败计数（达阈值自动禁用出口）
     */
    protected function handleExitFailure(?Account $account, array|string|null $exit, string $reason): void
    {
        if ($account !== null) {
            $this->proxyPool->release($account);
        }
        $this->proxyPool->recordProxyFailure($exit, $reason);
    }

    /**
     * 无可用账号 / 并发已满时的错误信息填充
     */
    protected function resolveNoAccountError(bool $conflict, array &$ctx): void
    {
        if ($conflict) {
            $ctx['error_msg'] = '请求并发已满（所有出口：代理 IP + 本地直连 均已占用），请稍后重试';
            $ctx['error_type'] = 'rate_limit_error';
            $ctx['http_code'] = 429;
            return;
        }

        $ctx['error_msg'] = $ctx['attempt'] === 0
            ? '无可用 Codex 账号，请先在后台添加账号'
            : '所有 Codex 账号对此模型均不可用（额度耗尽或认证失败），请检查账号状态或更换模型';
        $ctx['error_type'] = 'server_error';
        $ctx['http_code'] = 503;
    }

    /**
     * 流式最终收尾：保证无论成功失败，客户端都能收到结构完整的 SSE 流
     */
    protected function finalizeStreamError(array &$ctx): void
    {
        if ($ctx['done_sent']) {
            return;
        }

        $type = $ctx['error_type'] !== '' ? (string) $ctx['error_type'] : $this->errorTypeOf((string) $ctx['error_kind']);

        // 未输出任何有效内容：直接给出错误块（自带 choices 与 finish_reason）并收尾
        if ($ctx['content_chunks'] === 0) {
            $message = $ctx['error_msg'] !== '' ? (string) $ctx['error_msg'] : 'Codex 代理调用失败';
            echo $this->formatSseError($message, $type);
            $this->emitSseDone($ctx);
            return;
        }

        // 已输出内容：补齐流结构后收尾，不重复输出错误以免污染已交付内容
        if (empty($ctx['saw_finish'])) {
            echo $this->formatSseChunk($this->buildFinishChunkRaw($ctx));
            flush();
            $ctx['saw_finish'] = true;
        }
        $this->emitSseDone($ctx);
    }

    /**
     * 发送 SSE [DONE] 标记（幂等）
     */
    protected function emitSseDone(array &$ctx): void
    {
        if ($ctx['done_sent']) {
            return;
        }
        echo "data: [DONE]\n\n";
        flush();
        $ctx['done_sent'] = true;
    }

    /**
     * 错误类型（OpenAI error.type）推导
     */
    protected function errorTypeOf(string $kind): string
    {
        return match ($kind) {
            CallLog::KIND_AUTH  => 'authentication_error',
            CallLog::KIND_QUOTA => 'rate_limit_error',
            default             => 'api_error',
        };
    }

    /**
     * 推导非流式错误响应 HTTP 状态码
     */
    protected function httpCodeOf(array $ctx): int
    {
        $code = (int) $ctx['http_code'];
        if ($code >= 400 && $code <= 599) {
            return $code;
        }

        return match ((string) $ctx['error_kind']) {
            CallLog::KIND_AUTH  => 401,
            CallLog::KIND_QUOTA => 429,
            default             => 502,
        };
    }

    /**
     * 构造非流式错误响应（含 choices 兜底）
     */
    protected function errorResponseFor(array $ctx): array
    {
        $message = $ctx['error_msg'] !== '' ? (string) $ctx['error_msg'] : 'Codex 代理调用失败';
        $type = $ctx['error_type'] !== '' ? (string) $ctx['error_type'] : $this->errorTypeOf((string) $ctx['error_kind']);

        return $this->errorResponse($message, $type, $this->httpCodeOf($ctx));
    }

    /**
     * 判断聚合后的响应是否含有效内容（零输出判定）
     */
    protected function responseHasContent(array $response): bool
    {
        $message = $response['choices'][0]['message'] ?? [];
        if (!is_array($message)) {
            return false;
        }
        if (($message['content'] ?? '') !== '' && ($message['content'] ?? null) !== null) {
            return true;
        }
        if (!empty($message['reasoning_content'])) {
            return true;
        }

        return !empty($message['tool_calls']);
    }

    /**
     * 判断转换后的 chunk 是否携带真实内容（不含 role 首包与心跳包）
     */
    protected function hasMeaningfulChunk(array $chunk): bool
    {
        foreach ($chunk['choices'] ?? [] as $choice) {
            if (!is_array($choice)) {
                continue;
            }
            $delta = $choice['delta'] ?? [];
            if (!is_array($delta)) {
                continue;
            }
            foreach (['content', 'reasoning_content', 'tool_calls'] as $field) {
                $value = $delta[$field] ?? null;
                if ($value !== null && $value !== '' && $value !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 判断 chunk 是否携带 finish_reason
     */
    protected function chunkHasFinish(array $chunk): bool
    {
        foreach ($chunk['choices'] ?? [] as $choice) {
            if (is_array($choice) && !empty($choice['finish_reason'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * 构建心跳回调（空读保活 + 长任务预警）
     *
     * CodexApiClient::parseSseStream 仅支持 onHeartbeat（无长任务回调），
     * 故长任务预警在此合并实现，由 notice_sent 保证只发一次。
     */
    protected function buildHeartbeatCallback(array &$ctx): ?callable
    {
        $heartbeatInterval = (int) config('apps.cmspro.codexproxy.heartbeat_interval', 10);
        if ($heartbeatInterval <= 0) {
            return null;
        }
        $longTaskThreshold = (int) config('apps.cmspro.codexproxy.long_task_threshold', 60);

        return function (int $elapsed) use (&$ctx, $longTaskThreshold) {
            if ($longTaskThreshold > 0 && !$ctx['notice_sent'] && $elapsed >= $longTaskThreshold) {
                echo "event: notice\n";
                echo 'data: ' . json_encode([
                    'type'    => 'long_task',
                    'message' => "任务执行时间较长（已 {$elapsed}s），请耐心等待。",
                ], JSON_UNESCAPED_UNICODE) . "\n\n";
                flush();
                $ctx['notice_sent'] = true;
            }
            echo $this->formatHeartbeat($elapsed, $ctx);
            flush();
        };
    }

    /**
     * 构造心跳保活内容（注释行 + 空 delta 标准 chunk，用于刷新客户端计时器）
     */
    protected function formatHeartbeat(int $elapsed, array $ctx): string
    {
        return ": keep-alive {$elapsed}s\n\n" . $this->formatSseChunk($this->buildRawChunk(['content' => ''], $ctx, null));
    }

    /**
     * 角色首包（连接建立后立即发送）
     */
    protected function buildRoleChunk(array $ctx): array
    {
        return $this->buildRawChunk(['role' => 'assistant', 'content' => ''], $ctx, null);
    }

    /**
     * 兜底结束 chunk（delta 必须输出为 {}）
     */
    protected function buildFinishChunkRaw(array $ctx): array
    {
        return $this->buildRawChunk(new \stdClass(), $ctx, 'stop');
    }

    /**
     * 构造标准增量 chunk
     */
    protected function buildRawChunk(array|object $delta, array $ctx, ?string $finishReason): array
    {
        return [
            'id'      => (string) $ctx['chunk_id'],
            'object'  => 'chat.completion.chunk',
            'created' => (int) $ctx['created_at'],
            'model'   => (string) $ctx['request_model'],
            'choices' => [[
                'index'         => 0,
                'delta'         => $delta,
                'finish_reason' => $finishReason,
            ]],
        ];
    }

    /**
     * 解析出口为可传给 HTTP 客户端的代理地址
     */
    protected function resolveExitProxyUrl(array|string|null $exit): ?string
    {
        if (!is_array($exit)) {
            return null;
        }
        $url = (string) ($exit['proxy_url'] ?? '');

        return $url !== '' ? $url : null;
    }

    /**
     * 出口格式化为日志展示字符串（LOCAL_SLOT → local，直连 → 空，代理 → 地址）
     */
    protected function formatProxyIpForLog(array|string|null $exit): string
    {
        if ($exit === self::LOCAL_SLOT) {
            return 'local';
        }
        if (!is_array($exit)) {
            return '';
        }
        $url = (string) ($exit['proxy_url'] ?? '');
        if ($url === '') {
            return '';
        }

        return mb_substr($url, 0, self::PROXY_LOG_MAX_LENGTH);
    }

    /**
     * 格式化 SSE data 行
     */
    protected function formatSseChunk(array $data): string
    {
        return 'data: ' . json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        ) . "\n\n";
    }

    /**
     * 格式化 SSE 错误消息
     *
     * 必须携带 choices（空 delta + finish_reason: stop）：部分严格按 OpenAI
     * 规范反序列化的客户端解析每个 data: 行时要求 choices 存在，仅有 error
     * 会导致解码失败。
     */
    protected function formatSseError(string $message, string $type = 'api_error'): string
    {
        return $this->formatSseChunk([
            'error' => [
                'message' => $message,
                'type'    => $type,
                'param'   => null,
                'code'    => null,
            ],
            'choices' => [[
                'index'         => 0,
                'delta'         => new \stdClass(),
                'finish_reason' => 'stop',
            ]],
        ]);
    }

    /**
     * 构造非流式错误响应数组（含 choices 兜底）
     */
    protected function errorResponse(string $message, string $type, int $code): array
    {
        return [
            'error' => [
                'message' => $message,
                'type'    => $type,
                'param'   => null,
                'code'    => $code,
            ],
            'choices' => [],
        ];
    }

    /**
     * 记录本次调用的最终日志（成功与失败统一在此记录，避免重复写日志）
     */
    protected function writeFinalLog(array &$ctx, bool $success): void
    {
        $usage = is_array($ctx['usage']) ? $ctx['usage'] : [];

        $this->logService->log([
            'account_id'        => (int) $ctx['account_id'],
            'model_id'          => (string) $ctx['model_id'],
            'request_id'        => (string) $ctx['request_id'],
            'stream'            => (int) $ctx['stream'],
            'status'            => $success ? CallLog::STATUS_SUCCESS : CallLog::STATUS_FAILED,
            'error_kind'        => (string) $ctx['error_kind'],
            'attempt'           => (int) $ctx['attempt'] + 1,
            'http_code'         => (int) $ctx['http_code'],
            'prompt_tokens'     => (int) ($usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            'duration_ms'       => (int) ((microtime(true) - $ctx['start_time']) * 1000),
            'first_byte_ms'     => (int) $ctx['first_byte_ms'],
            'error_msg'         => $success ? '' : (string) $ctx['error_msg'],
            'proxy_ip'          => (string) $ctx['used_proxy'],
            'client_ip'         => (string) $ctx['client_ip'],
        ]);

        if (!$success) {
            Log::warning('[Codexproxy] 调用失败', [
                'account_id' => (int) $ctx['account_id'],
                'model_id'   => (string) $ctx['model_id'],
                'attempt'    => (int) $ctx['attempt'] + 1,
                'error_kind' => (string) $ctx['error_kind'],
                'error'      => (string) $ctx['error_msg'],
                'proxy_ip'   => (string) $ctx['used_proxy'],
            ]);
        }
    }

    /**
     * 生成请求追踪 ID
     */
    protected function generateRequestId(): string
    {
        return 'codex-' . bin2hex(random_bytes(8));
    }
}