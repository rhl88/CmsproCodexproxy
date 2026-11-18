<?php

namespace App\Apps\CmsproCodexproxy\Services;

use RuntimeException;

/**
 * Codex（ChatGPT 登录通道）API 调用异常
 *
 * 携带 HTTP 状态码与响应体，便于上层分级处理：
 * - 网络连接类错误 → 切换账号重试
 * - 额度耗尽（429/usage_limit_reached）→ 标记账号额度耗尽并切号
 * - 认证失效（401 / invalid_grant）→ 标记账号认证失败，等待重新授权
 */
class CodexApiException extends RuntimeException
{
    /**
     * 是否为网络连接异常（连接失败/DNS 解析失败/隧道中断等）
     *
     * 此类错误说明出口或链路有问题，可归因到代理并触发故障计数，
     * 同时应触发自动重试（切换账号重连），而非直接报错。
     */
    protected bool $connectionError = false;

    /**
     * 是否为本地总超时（CURLOPT_TIMEOUT）到期
     *
     * 与连接错误区分：超时截断是上游生成太慢，不应把出口判为故障代理，
     * 但必须让客户端感知"内容被截断"，而不是当作一次完整回复。
     */
    protected bool $timeout = false;

    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly ?string $responseBody = null,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    /**
     * 标记为网络连接异常
     */
    public function markAsConnectionError(): self
    {
        $this->connectionError = true;
        return $this;
    }

    /**
     * 是否为网络连接异常（可重试切换账号）
     */
    public function isConnectionError(): bool
    {
        return $this->connectionError;
    }

    /**
     * 标记为本地总超时（请求超时截断）
     */
    public function markAsTimeout(): self
    {
        $this->timeout = true;
        return $this;
    }

    /**
     * 是否为本地总超时导致的截断
     */
    public function isTimeout(): bool
    {
        return $this->timeout;
    }

    /**
     * 是否为额度耗尽错误（需要切换账号）
     *
     * Codex（ChatGPT 订阅额度）命中限额时返回 HTTP 429，响应体为
     * `{"error":{"type":"usage_limit_reached","message":"You've hit your usage limit..."}}`，
     * 部分场景返回 402 Payment Required 或 403。
     */
    public function isQuotaExhausted(): bool
    {
        if (!in_array($this->statusCode, [402, 403, 429], true)) {
            return false;
        }
        $body = strtolower($this->responseBody ?? '');
        $keywords = [
            'usage_limit', 'usage limit', 'rate limit', 'rate_limit',
            'quota', 'insufficient_quota', 'exhausted', 'credit',
        ];
        foreach ($keywords as $keyword) {
            if (str_contains($body, $keyword)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 是否为认证错误（HTTP 401）
     *
     * 上游明确返回 401 时判定为认证失败，触发账号下线等待重新授权。
     */
    public function isAuthError(): bool
    {
        return $this->statusCode === 401;
    }

    /**
     * 是否为 refresh_token 失效错误（invalid_grant 等）
     *
     * OpenAI OAuth 续期在 refresh_token 已失效/被轮换/被吊销时返回 HTTP 400，
     * 响应体为 `{"error":"invalid_grant"}` 或 Codex 专有的
     * `refresh_token_expired` / `refresh_token_reused` / `refresh_token_invalidated`。
     * 此类错误表明账号需重新授权，而非简单禁用。
     */
    public function isInvalidGrant(): bool
    {
        if ($this->statusCode !== 400 && $this->statusCode !== 401) {
            return false;
        }
        $body = strtolower($this->responseBody ?? '');
        foreach (['invalid_grant', 'refresh_token_expired', 'refresh_token_reused', 'refresh_token_invalidated', 'invalid_request'] as $keyword) {
            if (str_contains($body, $keyword)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 是否为可重试的服务端错误
     */
    public function isServerError(): bool
    {
        return $this->statusCode >= 500;
    }

    /**
     * 是否为可重试错误（连接异常 / 服务端错误 / 认证失败 / 额度耗尽）
     */
    public function isRetryable(): bool
    {
        return $this->connectionError
            || $this->isServerError()
            || $this->isAuthError()
            || $this->isQuotaExhausted();
    }

    /**
     * 从响应体中解析额度恢复剩余秒数（Codex 返回 resets_in_seconds）
     *
     * @return int|null 剩余秒数；无法解析返回 null
     */
    public function getResetsInSeconds(): ?int
    {
        if (!$this->responseBody) {
            return null;
        }
        $decoded = json_decode($this->responseBody, true);
        if (!is_array($decoded)) {
            return null;
        }
        // 兼容 {"error":{"resets_in_seconds":N}} 与 {"error":{"...":...,"resets_in_seconds":N}}
        $seconds = $decoded['error']['resets_in_seconds']
            ?? $decoded['resets_in_seconds']
            ?? null;
        // 兼容 {"error":{"metadata":{"resets_in_seconds":N}}}
        if ($seconds === null && isset($decoded['error']['metadata']['resets_in_seconds'])) {
            $seconds = $decoded['error']['metadata']['resets_in_seconds'];
        }
        return is_numeric($seconds) && (int) $seconds > 0 ? (int) $seconds : null;
    }
}