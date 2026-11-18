<?php

namespace App\Apps\CmsproCodexproxy\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Http\Message\StreamInterface;

/**
 * Codex（ChatGPT 登录通道）API 客户端
 *
 * 两个上游职责：
 * 1. OAuth 令牌续期：POST {auth_base}/oauth/token（标准 OAuth2 refresh_token 流程）
 * 2. Responses 请求：POST {api_base}/responses（模拟 Codex CLI 请求头）
 *
 * 说明：Codex 仅提供 Responses API，本客户端只负责"发请求 + 解 SSE 事件"，
 * 协议转换（Responses ↔ Chat Completions）由 ProtocolConverter 负责。
 */
class CodexApiClient
{
    /**
     * 非流式 Guzzle 客户端实例缓存（按代理端点隔离，复用连接池）
     *
     * 仅用于 OAuth 续期等短请求；Responses 请求走 CurlSseStream（真正的流式读取，
     * 且支持 socks 代理）。
     */
    protected static array $nonStreamClients = [];

    /**
     * 创建非流式 Guzzle 客户端实例
     *
     * @param string|null $proxyUrl 代理地址（如 socks5://user:pass@host:port），null 表示直连
     */
    protected function createClient(?string $proxyUrl = null): Client
    {
        $options = [
            'timeout'         => (int) config('apps.cmspro.codexproxy.request_timeout', 180),
            'connect_timeout' => (int) config('apps.cmspro.codexproxy.connect_timeout', 10),
            'allow_redirects' => ['strict' => true],
            'http_errors'     => true,
            'curl'            => [
                CURLOPT_TCP_KEEPALIVE => 1,
                CURLOPT_TCP_KEEPIDLE  => 60,
                CURLOPT_TCP_KEEPINTVL => 60,
            ],
        ];

        $cacheKey = 'direct';
        if ($proxyUrl) {
            $normalized = $this->normalizeProxyUrl($proxyUrl);
            $options['proxy'] = $normalized;
            $cacheKey = $normalized;
        }

        return self::$nonStreamClients[$cacheKey] ??= new Client($options);
    }

    /**
     * 规范化代理地址：socks5 → socks5h（域名在代理端解析，避免 DNS 泄露）
     *
     * @param string $proxyUrl 原始代理地址
     * @return string 规范化后的代理地址
     */
    protected function normalizeProxyUrl(string $proxyUrl): string
    {
        $proxyUrl = trim($proxyUrl);
        if (stripos($proxyUrl, 'socks5://') === 0) {
            return 'socks5h://' . substr($proxyUrl, strlen('socks5://'));
        }
        return $proxyUrl;
    }

    /**
     * 构建认证 + Codex CLI 产品标识请求头
     *
     * @param string $accessToken 有效访问令牌
     * @param string|null $accountId ChatGPT 账号 ID（chatgpt-account-id 请求头）
     * @param bool $stream 是否为流式请求（决定 Accept 头）
     */
    public function buildHeaders(string $accessToken, ?string $accountId = null, bool $stream = true): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $accessToken,
            'Content-Type'  => 'application/json',
            'Accept'        => $stream ? 'text/event-stream' : 'application/json',
            'OpenAI-Beta'   => 'responses=v1',
            'originator'    => (string) config('apps.cmspro.codexproxy.originator', 'codex_cli_rs'),
            'User-Agent'    => (string) config('apps.cmspro.codexproxy.user_agent', 'codex_cli_rs/0.44.0'),
        ];
        if ($accountId !== null && $accountId !== '') {
            $headers['chatgpt-account-id'] = $accountId;
        }
        return $headers;
    }

    /**
     * Responses 接口地址
     */
    protected function responsesUrl(): string
    {
        return rtrim((string) config('apps.cmspro.codexproxy.api_base', 'https://chatgpt.com/backend-api/codex'), '/') . '/responses';
    }

    /**
     * 上游可用模型清单接口地址
     *
     * 注意 client_version 参数：上游按该参数过滤清单，
     * 仅 1.0.0 返回完整可用模型，旧版本（如 0.44.0，与当前 UA 一致）返回空列表，
     * 故此处必须硬编码 1.0.0，不能从 User-Agent 推导。
     */
    protected function modelsUrl(): string
    {
        $base = rtrim((string) config('apps.cmspro.codexproxy.api_base', 'https://chatgpt.com/backend-api/codex'), '/');
        return $base . '/models?client_version=1.0.0';
    }

    /**
     * OAuth 令牌续期地址
     */
    protected function tokenUrl(): string
    {
        return rtrim((string) config('apps.cmspro.codexproxy.auth_base', 'https://auth.openai.com'), '/') . '/oauth/token';
    }

    /**
     * 账号用量查询地址（ChatGPT 账号用量面板数据源）
     */
    protected function usageUrl(): string
    {
        $base = rtrim((string) config('apps.cmspro.codexproxy.usage_base', 'https://chatgpt.com/backend-api/wham'), '/');
        return $base . '/usage';
    }

    /**
     * 刷新 access_token（OAuth2 refresh_token 流程）
     *
     * OpenAI 采用 refresh_token 轮换：每次刷新返回新的 refresh_token，旧值立即失效，
     * 必须持久化新值，否则下次刷新会报 invalid_grant。
     *
     * @param string $refreshToken 账号 refresh_token
     * @return array{access_token:string, expires_at:int, refresh_token?:string, id_token?:string}
     * @throws CodexApiException
     */
    public function refreshAccessToken(string $refreshToken): array
    {
        $url = $this->tokenUrl();
        // 标准 OAuth2：application/x-www-form-urlencoded
        $form = [
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id'     => (string) config('apps.cmspro.codexproxy.client_id', 'app_EMoamEEZ73f0CkXaXp7hrann'),
        ];

        try {
            $client = $this->createClient();
            $response = $client->post($url, ['form_params' => $form]);
            $body = (string) $response->getBody();
            $data = json_decode($body, true);

            $accessToken = is_array($data) ? ($data['access_token'] ?? null) : null;
            if (!$accessToken) {
                throw new CodexApiException('刷新 token 响应缺少 access_token', $response->getStatusCode(), $body);
            }

            // 解析 JWT exp 得过期时间；无 exp 时按 expires_in 兜底（默认 1 小时）
            $expiresAt = $this->parseJwtExp($accessToken);
            if ($expiresAt === null) {
                $expiresIn = is_array($data) && isset($data['expires_in']) ? (int) $data['expires_in'] : 3600;
                $expiresAt = time() + max(60, $expiresIn);
            }

            $result = ['access_token' => $accessToken, 'expires_at' => $expiresAt];

            if (!empty($data['refresh_token']) && $data['refresh_token'] !== $refreshToken) {
                $result['refresh_token'] = $data['refresh_token'];
            }
            if (!empty($data['id_token'])) {
                $result['id_token'] = $data['id_token'];
            }

            return $result;
        } catch (RequestException | ConnectException $e) {
            throw $this->wrapException($e, '刷新 Codex token 失败');
        }
    }

    /**
     * 解析 JWT 的 exp 声明
     *
     * @param string $jwt JWT 字符串
     * @return int|null Unix 时间戳；无 exp 返回 null
     */
    protected function parseJwtExp(string $jwt): ?int
    {
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return null;
        }
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')) ?: '', true);
        if (!is_array($payload) || !isset($payload['exp'])) {
            return null;
        }
        return (int) $payload['exp'];
    }

    /**
     * 从 id_token 解析账号信息（email / ChatGPT account_id / plan_type）
     *
     * Codex 的 id_token 中携带 `https://api.openai.com/auth` 自定义声明，
     * 含 chatgpt_account_id 与 chatgpt_plan_type。
     *
     * @param string $idToken JWT
     * @return array{email?:string, account_id?:string, plan_type?:string}
     */
    public function parseIdToken(string $idToken): array
    {
        $parts = explode('.', $idToken);
        if (count($parts) < 2) {
            return [];
        }
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')) ?: '', true);
        if (!is_array($payload)) {
            return [];
        }

        $auth = $payload['https://api.openai.com/auth'] ?? [];
        $result = [];
        if (!empty($payload['email'])) {
            $result['email'] = (string) $payload['email'];
        }
        if (!empty($auth['chatgpt_account_id'])) {
            $result['account_id'] = (string) $auth['chatgpt_account_id'];
        }
        if (!empty($auth['chatgpt_plan_type'])) {
            $result['plan_type'] = (string) $auth['chatgpt_plan_type'];
        }
        return $result;
    }

    /**
     * 建立 Responses 流式连接（发送请求，返回可流式读取的响应流）
     *
     * 强制 stream=true：ChatGPT backend 的 Responses 接口以 SSE 返回，
     * 非流式需求由上层聚合事件后再组装。
     *
     * 强制 store=false：ChatGPT 账号通道禁止服务端存储响应，
     * 缺失该字段上游直接返回 400 {"detail":"Store must be set to false"}。
     *
     * @param string $accessToken 有效访问令牌
     * @param string|null $accountId ChatGPT 账号 ID
     * @param array $payload Responses 请求体（由 ProtocolConverter 生成）
     * @param string|null $proxyUrl 代理地址，null 表示直连
     * @return StreamInterface 响应体流（CurlSseStream）
     * @throws CodexApiException
     */
    public function startResponsesStream(
        string $accessToken,
        ?string $accountId,
        array $payload,
        ?string $proxyUrl = null
    ): StreamInterface {
        $payload['stream'] = true;
        $payload['store'] = false;

        try {
            return $this->openCurlStream($this->responsesUrl(), $accessToken, $accountId, $payload, $proxyUrl);
        } catch (RequestException | ConnectException $e) {
            throw $this->wrapException($e, '调用 Codex responses 失败');
        }
    }

    /**
     * 使用 cURL 建立流式连接并返回可流式读取的响应流
     *
     * Guzzle 默认 handler 在 stream=true 时切到 StreamHandler，不支持 socks 代理，
     * 且同步 post() 会缓冲整个 SSE 流破坏实时转发，故直接用 cURL + curl_multi 事件循环。
     *
     * @throws CodexApiException
     */
    protected function openCurlStream(
        string $url,
        string $accessToken,
        ?string $accountId,
        array $payload,
        ?string $proxyUrl = null
    ): CurlSseStream {
        $ch = curl_init($url);

        $headers = [];
        foreach ($this->buildHeaders($accessToken, $accountId, true) as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }

        $options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER         => false,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_CONNECTTIMEOUT => (int) config('apps.cmspro.codexproxy.connect_timeout', 10),
            CURLOPT_TIMEOUT        => (int) config('apps.cmspro.codexproxy.request_timeout', 180),
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_TCP_KEEPALIVE  => 1,
            CURLOPT_TCP_KEEPIDLE   => 60,
            CURLOPT_TCP_KEEPINTVL  => 60,
        ];
        $this->applyCurlProxy($options, $proxyUrl);

        $stream = new CurlSseStream($ch, curl_multi_init());
        $options[CURLOPT_WRITEFUNCTION] = [$stream, 'onWrite'];
        $options[CURLOPT_HEADERFUNCTION] = [$stream, 'onHeader'];

        curl_setopt_array($ch, $options);
        curl_multi_add_handle($stream->getMultiHandle(), $ch);

        // 等待响应头（连接建立成功）或失败
        $headerTimeout = (float) config('apps.cmspro.codexproxy.header_timeout', 60);
        try {
            $stream->waitForHeaders($headerTimeout);
        } catch (\RuntimeException $e) {
            $exception = (new CodexApiException('建立流式连接失败：' . $e->getMessage(), 0, null, $e))
                ->markAsConnectionError();
            if ($stream->isTimeout()) {
                $exception->markAsTimeout();
            }
            throw $exception;
        }

        $streamError = $stream->getError();
        if ($streamError !== null && $streamError !== '') {
            $exception = (new CodexApiException('调用 Codex responses 失败：网络连接失败（' . $streamError . '）', 0, null))
                ->markAsConnectionError();
            if ($stream->isTimeout()) {
                $exception->markAsTimeout();
            }
            throw $exception;
        }

        $statusCode = $stream->getStatusCode();
        if ($statusCode === 0) {
            // 未收到任何响应头：连接实际未建立（隧道中断/TLS 握手失败），
            // 标记连接错误让上层切号重试，而不是把零输出当成功
            throw (new CodexApiException('建立流式连接失败：未收到上游响应头（代理链路可能已中断）', 0, null))
                ->markAsConnectionError();
        }
        if ($statusCode >= 400) {
            $errorBody = $stream->getContents();
            throw new CodexApiException($this->describeHttpError($statusCode, $errorBody), $statusCode, $errorBody);
        }

        return $stream;
    }

    /**
     * 将代理地址写入 cURL 选项
     *
     * @param array $options cURL 选项（引用）
     * @param string|null $proxyUrl 代理地址
     */
    protected function applyCurlProxy(array &$options, ?string $proxyUrl): void
    {
        if (!$proxyUrl) {
            return;
        }
        $parsed = $this->parseProxyUrl($proxyUrl);
        if ($parsed === null) {
            Log::warning('[Codexproxy] 代理地址无法解析，本次直连', ['proxy_url' => $proxyUrl]);
            return;
        }

        $options[CURLOPT_PROXY] = $parsed['host'] . ':' . $parsed['port'];
        if (in_array($parsed['protocol'], ['socks4', 'socks5', 'socks5h'], true)) {
            $options[CURLOPT_PROXYTYPE] = $parsed['protocol'] === 'socks4'
                ? CURLPROXY_SOCKS4
                : CURLPROXY_SOCKS5_HOSTNAME;
        }
        if (!empty($parsed['username'])) {
            $options[CURLOPT_PROXYUSERPWD] = $parsed['username'] . ':' . ($parsed['password'] ?? '');
        }
    }

    /**
     * 解析代理地址为结构化配置
     *
     * 支持 socks5://user:pass@host:port、http://host:port、host:port 等形式。
     *
     * @param string $proxyUrl 代理地址
     * @return array{protocol:string,host:string,port:int,username:?string,password:?string}|null
     */
    public function parseProxyUrl(string $proxyUrl): ?array
    {
        $proxyUrl = trim($proxyUrl);
        if ($proxyUrl === '') {
            return null;
        }

        $protocol = 'http';
        $rest = $proxyUrl;
        if (preg_match('#^([a-zA-Z][a-zA-Z0-9+.-]*)://#', $proxyUrl, $m)) {
            $protocol = strtolower($m[1]);
            $rest = substr($proxyUrl, strlen($m[0]));
        }
        if (!in_array($protocol, ['http', 'https', 'socks4', 'socks5', 'socks5h'], true)) {
            return null;
        }

        $username = null;
        $password = null;
        if (str_contains($rest, '@')) {
            [$auth, $rest] = explode('@', $rest, 2);
            if (str_contains($auth, ':')) {
                [$username, $password] = explode(':', $auth, 2);
            } else {
                $username = $auth;
            }
        }

        if (!preg_match('/^(.+):(\d+)$/', trim($rest), $m)) {
            return null;
        }
        $host = trim($m[1], '[]');
        $port = (int) $m[2];
        if ($host === '' || $port < 1 || $port > 65535) {
            return null;
        }

        return [
            'protocol' => $protocol,
            'host'     => $host,
            'port'     => $port,
            'username' => $username ?: null,
            'password' => $password ?: null,
        ];
    }

    /**
     * 解析 Responses SSE 流，逐事件回调
     *
     * Responses SSE 每事件形如：
     *   event: response.output_text.delta
     *   data: {"type":"response.output_text.delta","delta":"你好"}
     * 部分实现省略 event 行，此时以 data 内的 type 为准。
     *
     * @param StreamInterface $body 响应流
     * @param callable|null $onEvent 回调，接收事件数组（含 type）
     * @param callable|null $onHeartbeat 空读时回调（用于向客户端发心跳），参数为已耗时秒数
     * @return array{events:int, usage:?array, model:?string, status:?string}
     * @throws CodexApiException
     */
    public function parseSseStream(
        StreamInterface $body,
        ?callable $onEvent,
        ?callable $onHeartbeat = null
    ): array {
        $summary = ['events' => 0, 'usage' => null, 'model' => null, 'status' => null];
        $streamStartTime = microtime(true);

        $readTimeout = (int) config('apps.cmspro.codexproxy.read_timeout', 60);
        $firstByteTimeout = (int) config('apps.cmspro.codexproxy.first_byte_timeout', 30);
        $effectiveFirstByteTimeout = $firstByteTimeout > 0 ? min($firstByteTimeout, $readTimeout) : $readTimeout;
        $lastDataAt = microtime(true) - $readTimeout + $effectiveFirstByteTimeout;
        $buffer = '';
        $lastKeepAliveAt = microtime(true);
        $receivedAnyData = false;

        $heartbeatInterval = (int) config('apps.cmspro.codexproxy.heartbeat_interval', 10);
        $firstByteHeartbeatInterval = (int) config('apps.cmspro.codexproxy.first_byte_heartbeat_interval', 3);

        while (true) {
            if (connection_aborted()) {
                break;
            }

            try {
                $eof = $body->eof();
                $chunk = $eof ? '' : $body->read(8192);

                // 传输已失败且缓冲区已空 → 立即抛出，不能把故障当正常结束
                if ($body instanceof CurlSseStream) {
                    $body->throwIfFailed();
                }
            } catch (\Throwable $e) {
                Log::warning('[Codexproxy] SSE 流读取异常，上游连接中断', ['error' => $e->getMessage()]);
                $exception = (new CodexApiException('SSE 流读取中断：' . $e->getMessage(), 0, null, $e))
                    ->markAsConnectionError();
                if ($body instanceof CurlSseStream && $body->isTimeout()) {
                    $exception->markAsTimeout();
                }
                throw $exception;
            }

            if ($eof) {
                break;
            }

            if ($chunk === '' || $chunk === false) {
                if (microtime(true) - $lastDataAt > $readTimeout) {
                    Log::warning('[Codexproxy] SSE 流读超时，连接可能半开，提前结束', ['read_timeout' => $readTimeout]);
                    break;
                }

                $elapsed = (int) (microtime(true) - $streamStartTime);
                $interval = $heartbeatInterval;
                if (!$receivedAnyData && $firstByteHeartbeatInterval > 0) {
                    $interval = min($heartbeatInterval, $firstByteHeartbeatInterval);
                }
                if ($interval > 0 && microtime(true) - $lastKeepAliveAt >= $interval) {
                    if ($onHeartbeat) {
                        ($onHeartbeat)($elapsed);
                    }
                    $lastKeepAliveAt = microtime(true);
                }
                usleep(10000);
                continue;
            }

            $receivedAnyData = true;
            $lastDataAt = microtime(true);
            $lastKeepAliveAt = microtime(true);
            $buffer .= $chunk;

            // 按行缓冲重组，处理完整行；同时跟踪最近一次 event 名
            $currentEvent = null;
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);

                if ($line === '' || strpos($line, ':') === 0) {
                    continue; // 空行或注释行（如 : keep-alive）
                }

                if (strpos($line, 'event:') === 0) {
                    $currentEvent = trim(substr($line, 6));
                    continue;
                }

                if (strpos($line, 'data:') !== 0) {
                    continue;
                }

                $json = trim(substr($line, 5));
                if ($json === '[DONE]') {
                    $this->dispatchEvent($onEvent, ['type' => 'done']);
                    continue;
                }

                $decoded = json_decode($json, true);
                if (!is_array($decoded)) {
                    Log::warning('[Codexproxy] SSE 数据行 JSON 解码失败', ['line' => Str::limit($json, 200)]);
                    continue;
                }
                // 事件名兜底：data 内无 type 时用 event 行补齐
                if (!isset($decoded['type']) && $currentEvent) {
                    $decoded['type'] = $currentEvent;
                }

                $summary['events']++;
                if (isset($decoded['response'])) {
                    if (isset($decoded['response']['usage'])) {
                        $summary['usage'] = $decoded['response']['usage'];
                    }
                    if (isset($decoded['response']['model'])) {
                        $summary['model'] = $decoded['response']['model'];
                    }
                    if (isset($decoded['response']['status'])) {
                        $summary['status'] = $decoded['response']['status'];
                    }
                }

                if (config('apps.cmspro.codexproxy.debug_enabled')) {
                    Log::debug('[Codexproxy] 上游 SSE 事件', ['type' => $decoded['type'] ?? null]);
                }

                $this->dispatchEvent($onEvent, $decoded);
            }
        }

        // 兜底：循环走完但传输其实失败
        if ($body instanceof CurlSseStream && $body->hasFailed()) {
            $exception = new CodexApiException('SSE 流传输失败：' . ($body->getError() ?: '未知传输错误'), 0, null);
            $exception->markAsConnectionError();
            if ($body->isTimeout()) {
                $exception->markAsTimeout();
            }
            throw $exception;
        }

        return $summary;
    }

    /**
     * 触发事件回调（集中异常处理，避免单个回调异常吞掉整条流）
     */
    protected function dispatchEvent(?callable $onEvent, array $event): void
    {
        if ($onEvent) {
            $onEvent($event);
        }
    }

    /**
     * 轻量连通性探测（用于账号测试 / 保活）
     *
     * 发起一次最小 Responses 请求（极短输出），收到任何正常事件即视为连通。
     *
     * @param string $accessToken 访问令牌
     * @param string|null $accountId ChatGPT 账号 ID
     * @param string $model 探测用模型
     * @param string|null $proxyUrl 代理地址
     * @return array{success:bool, message:string, status:?string}
     * @throws CodexApiException
     */
    public function probeAccount(
        string $accessToken,
        ?string $accountId,
        string $model,
        ?string $proxyUrl = null
    ): array {
        $stream = $this->startResponsesStream($accessToken, $accountId, [
            'model'             => $model,
            'instructions'      => 'You are a connectivity probe. Reply with a single word.',
            'input'             => [[
                'type'    => 'message',
                'role'    => 'user',
                'content' => [['type' => 'input_text', 'text' => 'ping']],
            ]],
            'max_output_tokens' => 16,
        ], $proxyUrl);

        $received = false;
        $summary = $this->parseSseStream($stream, function (array $event) use (&$received) {
            if (in_array($event['type'] ?? '', ['response.completed', 'response.output_text.delta', 'response.created'], true)) {
                $received = true;
            }
        });

        return [
            'success' => $received,
            'message' => $received ? '账号连通性测试成功' : '未收到有效响应事件',
            'status'  => $summary['status'],
        ];
    }

    /**
     * 获取上游当前可用模型清单
     *
     * ChatGPT 账号通道仅支持部分模型，清单以该接口返回为准；
     * 返回项已归一化为本地模型表所需的字段。
     *
     * @param string $accessToken 有效访问令牌
     * @param string|null $accountId ChatGPT 账号 ID
     * @param string|null $proxyUrl 代理地址，null 表示直连
     * @return array<int, array{model_id:string, display_name:string, capabilities:string}>
     * @throws CodexApiException
     */
    public function fetchAvailableModels(string $accessToken, ?string $accountId, ?string $proxyUrl = null): array
    {
        try {
            $client = $this->createClient($proxyUrl);
            $response = $client->get($this->modelsUrl(), [
                'headers' => $this->buildHeaders($accessToken, $accountId, false),
            ]);
            $body = (string) $response->getBody();
        } catch (RequestException | ConnectException $e) {
            throw $this->wrapException($e, '获取 Codex 模型清单失败');
        }

        $decoded = json_decode($body, true);
        $models = is_array($decoded) ? ($decoded['models'] ?? null) : null;
        if (!is_array($models)) {
            throw new CodexApiException('获取 Codex 模型清单失败：响应格式异常', 0, $body);
        }

        $result = [];
        foreach ($models as $model) {
            if (!is_array($model) || empty($model['slug'])) {
                continue;
            }
            $result[] = [
                'model_id'     => (string) $model['slug'],
                'display_name' => (string) ($model['display_name'] ?? $model['slug']),
                'capabilities' => $this->mapCapabilities($model),
            ];
        }

        return $result;
    }

    /**
     * 获取账号当前用量与限额（ChatGPT 账号用量面板数据源）
     *
     * 上游按账号套餐下发不同结构：
     * - rate_limit.primary_window / secondary_window：主/次级滚动窗口（已用百分比、窗口秒数、重置时刻）
     * - credits：Credit 余额（Enterprise 等按点数计费套餐）
     * - additional_rate_limits / model_usage：Pro 专属模型等附加限额
     * - rate_limit_reset_credits：可用的手动重置次数（banked reset）
     *
     * 本方法返回上游原始结构，由上层归一化后展示。
     *
     * @param string $accessToken 有效访问令牌
     * @param string|null $accountId ChatGPT 账号 ID
     * @param string|null $proxyUrl 代理地址，null 表示直连
     * @return array 上游用量原始数据
     * @throws CodexApiException
     */
    public function fetchUsage(string $accessToken, ?string $accountId, ?string $proxyUrl = null): array
    {
        try {
            $client = $this->createClient($proxyUrl);
            $response = $client->get($this->usageUrl(), [
                'headers' => $this->buildHeaders($accessToken, $accountId, false),
            ]);
            $body = (string) $response->getBody();
        } catch (RequestException | ConnectException $e) {
            throw $this->wrapException($e, '获取 Codex 账号用量失败');
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new CodexApiException('获取 Codex 账号用量失败：响应格式异常', 0, $body);
        }

        return $decoded;
    }

    /**
     * 将上游模型字段映射为本地能力声明
     *
     * 规则：text 恒定；input_modalities 含 image 追加 vision；
     * 支持并行工具调用或声明了 apply_patch 工具类型则追加 tool。
     */
    protected function mapCapabilities(array $model): string
    {
        $capabilities = ['text'];

        $modalities = $model['input_modalities'] ?? [];
        if (is_array($modalities) && in_array('image', $modalities, true)) {
            $capabilities[] = 'vision';
        }

        $supportsTool = ($model['supports_parallel_tool_calls'] ?? false) === true
            || !empty($model['apply_patch_tool_type']);
        if ($supportsTool) {
            $capabilities[] = 'tool';
        }

        return implode(',', $capabilities);
    }

    /**
     * 组装 HTTP 错误状态的可读文案（拼入上游描述，便于直接定位原因）
     */
    protected function describeHttpError(int $statusCode, string $body): string
    {
        $detail = $this->describeErrorBody($body);

        return '调用 Codex responses 失败：HTTP ' . $statusCode
            . ($detail !== '' ? '（' . $detail . '）' : '');
    }

    /**
     * 从上游错误响应体提取可读描述
     *
     * 支持 Codex 的 {"detail":"..."}、OpenAI 的 {"error":{"message":"..."}}
     * 以及 {"message":"..."} 三种常见结构，无法解析时截取原文。
     */
    protected function describeErrorBody(string $body): string
    {
        if ($body === '') {
            return '';
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return Str::limit($body, 300);
        }

        if (isset($decoded['detail']) && is_string($decoded['detail'])) {
            return $decoded['detail'];
        }
        if (isset($decoded['error']) && is_string($decoded['error'])) {
            return (string) ($decoded['error_description'] ?? $decoded['error']);
        }
        if (isset($decoded['error']['message'])) {
            return (string) $decoded['error']['message'];
        }
        if (isset($decoded['message'])) {
            return (string) $decoded['message'];
        }

        return Str::limit($body, 300);
    }

    /**
     * 将 Guzzle 异常统一包装为 CodexApiException
     */
    protected function wrapException(RequestException | ConnectException $e, string $prefix): CodexApiException
    {
        if ($e instanceof ConnectException) {
            $message = $prefix . '：网络连接失败（' . $e->getMessage() . '）';
            return (new CodexApiException($message, 0, null, $e))->markAsConnectionError();
        }

        $response = $e->getResponse();
        $statusCode = $response ? $response->getStatusCode() : 0;
        $body = $response ? (string) $response->getBody() : '';

        $errorMessage = $prefix;
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            if (isset($decoded['error']) && is_string($decoded['error'])) {
                // OAuth2 标准错误：{"error":"invalid_grant","error_description":"..."}
                $errorCode = $decoded['error'];
                $errorMessage .= '：' . ($decoded['error_description'] ?? $errorCode);
                if ($errorCode === 'invalid_grant') {
                    $errorMessage .= '（refresh_token 可能已失效或被吊销，请重新授权）';
                }
            } elseif (isset($decoded['error']['message'])) {
                $errorMessage .= '：' . $decoded['error']['message'];
            } elseif (isset($decoded['message'])) {
                $errorMessage .= '：' . $decoded['message'];
            } else {
                $errorMessage .= '：' . Str::limit($body, 300);
            }
        } elseif ($body !== '') {
            $errorMessage .= '：' . Str::limit($body, 300);
        }

        if (config('apps.cmspro.codexproxy.debug_enabled')) {
            Log::debug('[Codexproxy] Codex API 异常', [
                'status'  => $statusCode,
                'body'    => $body,
                'message' => $errorMessage,
            ]);
        }

        return new CodexApiException($errorMessage, $statusCode, $body, $e);
    }
}