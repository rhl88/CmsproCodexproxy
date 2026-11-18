<?php

namespace App\Apps\CmsproCodexproxy\Services;

/**
 * Responses ↔ Chat Completions 协议转换器
 *
 * Codex（ChatGPT 登录通道）仅提供 Responses API，而本应用对外暴露的是
 * OpenAI Chat Completions 接口，故需双向转换：
 *
 * 1. 请求转换：Chat Completions 请求体 → Responses 请求体（convertRequest）
 * 2. 响应转换：Responses SSE 事件 → Chat Completions chunk（convertStreamEvent）
 * 3. 非流式聚合：把上游 SSE 事件全量聚合为完整 chat.completion（aggregateStreamEvents）
 *
 * 说明：本类持有单次请求的状态（responseId/model/toolIndex 等），
 * 必须「一次请求一个实例」，禁止注册为 singleton，否则会产生状态串扰。
 */
class ProtocolConverter
{
    /** 对外输出的 chunk id 前缀（保证客户端可聚合） */
    protected const CHUNK_ID_PREFIX = 'chatcmpl-';

    // ---- 流式与聚合共享状态 ----

    /** 上游响应 id（用于构造稳定的 chatcmpl id） */
    private string $responseId = '';

    /** 对外显示的模型名（优先用客户端请求名，保持客户端认知一致） */
    private string $model = '';

    /** 由调用方显式指定的对外模型名 */
    private string $displayModel = '';

    /** 响应创建时间戳 */
    private int $created = 0;

    /** 是否已发出首包（delta.role = assistant） */
    private bool $sentFirst = false;

    /** 当前 tool_calls 下标（-1 表示尚未出现工具调用） */
    private int $toolIndex = -1;

    /** 是否出现工具调用 */
    private bool $hasToolCall = false;

    /** 归一化后的 usage（Chat 格式） */
    private array $usage = [];

    /** 文本累积缓冲 */
    private string $contentBuffer = '';

    /** 推理内容累积缓冲 */
    private string $reasoningBuffer = '';

    /** 工具调用累积缓冲：index => ['id','name','arguments'] */
    private array $toolCallBuffer = [];

    /** 推导出的结束原因 */
    private string $finishReason = 'stop';

    /** 上游失败信息 */
    private ?string $errorMessage = null;

    /**
     * 指定对外显示的模型名（建议传客户端请求的公开模型名）
     */
    public function setDisplayModel(string $model): void
    {
        $this->displayModel = $model;
    }

    /**
     * 重置单次请求的全部转换状态
     */
    public function resetStreamState(): void
    {
        $this->responseId = '';
        $this->model = '';
        $this->created = 0;
        $this->sentFirst = false;
        $this->toolIndex = -1;
        $this->hasToolCall = false;
        $this->usage = [];
        $this->contentBuffer = '';
        $this->reasoningBuffer = '';
        $this->toolCallBuffer = [];
        $this->finishReason = 'stop';
        $this->errorMessage = null;
    }

    // ------------------------------------------------------------------
    // 一、请求转换：Chat Completions → Responses
    // ------------------------------------------------------------------

    /**
     * 将 Chat Completions 请求体转换为 Responses 请求体
     *
     * 采用无状态模式：忽略 previous_response_id，始终全量转换 messages → input，
     * 以保证多账号场景下可自由切换账号（响应 id 归属上游会话，切号即失效）。
     *
     * @param array $chatRequest 客户端请求体
     * @param string $resolvedModel 经模型服务解析后的真实模型 ID
     */
    public function convertRequest(array $chatRequest, string $resolvedModel): array
    {
        $converted = $this->convertMessages($chatRequest['messages'] ?? []);
        $input = $converted['input'];

        // Responses 要求 input 非空，兜底补一条空用户消息，避免上游 400
        if ($input === []) {
            $input[] = [
                'type'    => 'message',
                'role'    => 'user',
                'content' => [['type' => 'input_text', 'text' => '']],
            ];
        }

        $payload = [
            'model'  => $resolvedModel,
            'input'  => $input,
            'stream' => (bool) ($chatRequest['stream'] ?? false),
        ];

        if ($converted['instructions'] !== []) {
            $payload['instructions'] = implode("\n\n", $converted['instructions']);
        }

        $this->applyOptionalParams($chatRequest, $payload);

        return $payload;
    }

    /**
     * 按 role 将 Chat messages 拆分为 instructions 与 input
     *
     * @param array $messages 客户端请求的 messages 列表
     * @return array{instructions: string[], input: array}
     */
    protected function convertMessages(array $messages): array
    {
        $instructions = [];
        $input = [];

        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }
            $role = (string) ($message['role'] ?? 'user');

            switch ($role) {
                case 'system':
                case 'developer':
                    $this->collectInstructions($message, $instructions);
                    break;

                case 'user':
                    $input[] = $this->buildUserItem($message);
                    break;

                case 'assistant':
                    $this->collectAssistantItems($message, $input);
                    break;

                case 'tool':
                    $input[] = $this->buildToolOutputItem($message);
                    break;
            }
        }

        return ['instructions' => $instructions, 'input' => $input];
    }

    /**
     * 收集 system/developer 消息为指令文本（空文本忽略）
     */
    protected function collectInstructions(array $message, array &$instructions): void
    {
        $text = $this->flattenContent($message['content'] ?? '');
        if ($text !== '') {
            $instructions[] = $text;
        }
    }

    /**
     * 构造 user 消息项（多模态 content 展平为 input_text）
     */
    protected function buildUserItem(array $message): array
    {
        return [
            'type'    => 'message',
            'role'    => 'user',
            'content' => [['type' => 'input_text', 'text' => $this->flattenContent($message['content'] ?? '')]],
        ];
    }

    /**
     * 收集 assistant 消息项：文本（output_text）与其携带的工具调用（function_call）
     */
    protected function collectAssistantItems(array $message, array &$input): void
    {
        $text = $this->flattenContent($message['content'] ?? '');
        if ($text !== '') {
            $input[] = [
                'type'    => 'message',
                'role'    => 'assistant',
                'content' => [['type' => 'output_text', 'text' => $text]],
            ];
        }

        foreach ($message['tool_calls'] ?? [] as $toolCall) {
            $input[] = [
                'type'      => 'function_call',
                'call_id'   => (string) ($toolCall['id'] ?? ''),
                'name'      => (string) ($toolCall['function']['name'] ?? ''),
                'arguments' => $this->stringifyArguments($toolCall['function']['arguments'] ?? '{}'),
            ];
        }
    }

    /**
     * 构造 tool 输出项（function_call_output）
     */
    protected function buildToolOutputItem(array $message): array
    {
        return [
            'type'    => 'function_call_output',
            'call_id' => (string) ($message['tool_call_id'] ?? ''),
            'output'  => $this->flattenContent($message['content'] ?? ''),
        ];
    }

    /**
     * 合并可选参数：tools / tool_choice / 输出长度上限 / 采样参数
     *
     * stop 序列 Responses 不支持，直接丢弃。
     */
    protected function applyOptionalParams(array $chatRequest, array &$payload): void
    {
        if (!empty($chatRequest['tools']) && is_array($chatRequest['tools'])) {
            $tools = $this->convertTools($chatRequest['tools']);
            if ($tools !== []) {
                $payload['tools'] = $tools;
            }
        }

        if (isset($chatRequest['tool_choice'])) {
            $payload['tool_choice'] = $this->convertToolChoice($chatRequest['tool_choice']);
        }

        // 输出长度上限：兼容新旧两种字段名
        if (isset($chatRequest['max_tokens'])) {
            $payload['max_output_tokens'] = (int) $chatRequest['max_tokens'];
        } elseif (isset($chatRequest['max_completion_tokens'])) {
            $payload['max_output_tokens'] = (int) $chatRequest['max_completion_tokens'];
        }

        // 采样参数直传（Responses 同名支持）
        foreach (['temperature', 'top_p'] as $key) {
            if (isset($chatRequest[$key])) {
                $payload[$key] = $chatRequest[$key];
            }
        }

        // 推理强度：Chat 的 reasoning_effort 映射为 Responses 的 reasoning.effort
        // （白名单校验，非法值忽略以免上游 400）；minimal 无摘要可下发仅透传 effort，
        // 其余强度请求摘要（summary=auto）使思考过程经 reasoning_content 下发
        $effort = (string) ($chatRequest['reasoning_effort'] ?? '');
        if (in_array($effort, ['minimal', 'low', 'medium', 'high', 'xhigh'], true)) {
            $payload['reasoning'] = ['effort' => $effort];
            if ($effort !== 'minimal') {
                $payload['reasoning']['summary'] = 'auto';
            }
        }
    }

    /**
     * 转换工具定义：Chat 的 {type:function, function:{...}} → Responses 扁平结构
     *
     * Responses 对结构化输出校验更严格，parameters 补 additionalProperties=false。
     */
    protected function convertTools(array $tools): array
    {
        $converted = [];

        foreach ($tools as $tool) {
            if (!is_array($tool)) {
                continue;
            }
            // 仅透传 function 类型工具（Responses 内置工具如 web_search 由客户端自行决定，不在此转换）
            if (($tool['type'] ?? 'function') !== 'function') {
                continue;
            }

            // 兼容两种入参：嵌套 function 层 / 已扁平结构
            $source = isset($tool['function']) && is_array($tool['function']) ? $tool['function'] : $tool;

            $parameters = $this->normalizeJsonObject($source['parameters'] ?? null);
            if (($parameters['type'] ?? '') === 'object' && !array_key_exists('additionalProperties', $parameters)) {
                $parameters['additionalProperties'] = false;
            }

            $converted[] = [
                'type'        => 'function',
                'name'        => (string) ($source['name'] ?? ''),
                'description' => (string) ($source['description'] ?? ''),
                'parameters'  => $parameters,
                'strict'      => (bool) ($source['strict'] ?? false),
            ];
        }

        return $converted;
    }

    /**
     * 转换 tool_choice：指定函数时由嵌套结构转为 Responses 扁平结构
     */
    protected function convertToolChoice($choice)
    {
        if (!is_array($choice)) {
            // 'auto' / 'none' / 'required' 直传
            return $choice;
        }

        if (($choice['type'] ?? '') === 'function' && isset($choice['function']['name'])) {
            return [
                'type' => 'function',
                'name' => (string) $choice['function']['name'],
            ];
        }

        return $choice;
    }

    /**
     * 将多模态 content 展平为纯文本（图像等非文本 part 忽略）
     */
    protected function flattenContent($content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if (!is_array($content)) {
            return '';
        }

        $texts = [];
        foreach ($content as $part) {
            if (is_string($part)) {
                $texts[] = $part;
                continue;
            }
            if (!is_array($part)) {
                continue;
            }
            $type = (string) ($part['type'] ?? '');
            if (in_array($type, ['text', 'input_text', 'output_text'], true)) {
                $texts[] = (string) ($part['text'] ?? '');
            }
        }

        return implode('', $texts);
    }

    /**
     * 工具调用参数统一为 JSON 字符串
     */
    protected function stringifyArguments($arguments): string
    {
        if (is_string($arguments)) {
            return $arguments !== '' ? $arguments : '{}';
        }
        if (is_array($arguments)) {
            $encoded = json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return $encoded !== false ? $encoded : '{}';
        }

        return '{}';
    }

    /**
     * 兼容参数以 JSON 字符串形式传入的情况，统一为数组
     *
     * 关键：JSON 的 `{}` 与 `[]` 经 json_decode(assoc) 后同为空数组，
     * 原样回传会被 json_encode 成 `[]`，上游据此报
     * "Invalid schema for function 'xxx': [] is not of type object" 并拒绝整个请求。
     * 因此空值/非法值必须归一为合法对象 schema，且 properties 的空数组也要转对象。
     */
    protected function normalizeJsonObject($value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        if (!is_array($value) || $value === []) {
            return ['type' => 'object', 'properties' => new \stdClass()];
        }

        if (!isset($value['type'])) {
            $value['type'] = 'object';
        }
        if (isset($value['properties']) && $value['properties'] === []) {
            $value['properties'] = new \stdClass();
        }

        return $value;
    }

    // ------------------------------------------------------------------
    // 二、响应转换：Responses SSE → Chat Completions chunk
    // ------------------------------------------------------------------

    /**
     * 将单个 Responses SSE 事件转换为 0~n 个 Chat Completions chunk
     *
     * @param array $event 已解析的 Responses 事件（含 type 字段）
     * @return array 待输出的 chunk 列表（每项将被 json_encode 为 data 行）
     */
    public function convertStreamEvent(array $event): array
    {
        $type = (string) ($event['type'] ?? '');
        $this->accumulate($event);

        $chunks = [];

        switch ($type) {
            case 'response.created':
                // 首包必须带 role，否则部分客户端不渲染
                $chunks[] = $this->buildChunk(['role' => 'assistant', 'content' => '']);
                $this->sentFirst = true;
                break;

            case 'response.output_item.added':
                // function_call item 首个包必须带 id 与 name，后续只发 arguments 增量
                if (($event['item']['type'] ?? '') === 'function_call') {
                    $chunks[] = $this->buildChunk([
                        'tool_calls' => [[
                            'index'    => max(0, $this->toolIndex),
                            'id'       => (string) ($event['item']['call_id'] ?? $event['item']['id'] ?? ''),
                            'type'     => 'function',
                            'function' => [
                                'name'      => (string) ($event['item']['name'] ?? ''),
                                'arguments' => '',
                            ],
                        ]],
                    ]);
                }
                break;

            case 'response.output_text.delta':
                if ((string) ($event['delta'] ?? '') !== '') {
                    $chunks[] = $this->buildChunk(['content' => (string) $event['delta']]);
                }
                break;

            case 'response.reasoning_summary_text.delta':
            case 'response.reasoning_text.delta':
                // 推理内容统一映射到 reasoning_content（DeepSeek 系客户端约定）
                if ((string) ($event['delta'] ?? '') !== '') {
                    $chunks[] = $this->buildChunk(['reasoning_content' => (string) $event['delta']]);
                }
                break;

            case 'response.function_call_arguments.delta':
                if ((string) ($event['delta'] ?? '') !== '') {
                    $chunks[] = $this->buildChunk([
                        'tool_calls' => [[
                            'index'    => max(0, $this->toolIndex),
                            'function' => ['arguments' => (string) $event['delta']],
                        ]],
                    ]);
                }
                break;

            case 'response.failed':
                if ($this->errorMessage !== null) {
                    $chunks[] = $this->buildChunk(['content' => "\n[上游错误] " . $this->errorMessage]);
                }
                $chunks[] = $this->buildFinishChunk();
                break;

            case 'error':
                // 上游 OpenAI 风格 error 事件：错误详情已在 accumulate 中记录，
                // 此处不产生增量 chunk，由编排层依据 getErrorMessage() 收敛为错误响应
                break;

            case 'response.completed':
            case 'response.incomplete':
                $chunks[] = $this->buildFinishChunk();
                break;
        }

        // 兜底：若上游缺少 response.created，则在首个有效 chunk 前补发角色包
        if (!$this->sentFirst && $chunks !== []) {
            array_unshift($chunks, $this->buildChunk(['role' => 'assistant', 'content' => '']));
            $this->sentFirst = true;
        }

        return $chunks;
    }

    /**
     * 把上游 SSE 事件全量聚合为完整 chat.completion 对象（非流式响应）
     *
     * @param array $events 解析后的 Responses 事件列表
     */
    public function aggregateStreamEvents(array $events): array
    {
        $this->resetStreamState();

        foreach ($events as $event) {
            if (is_array($event)) {
                $this->accumulate($event);
            }
        }

        $message = [
            'role'    => 'assistant',
            'content' => $this->contentBuffer,
        ];

        if ($this->reasoningBuffer !== '') {
            $message['reasoning_content'] = $this->reasoningBuffer;
        }

        if ($this->toolCallBuffer !== []) {
            ksort($this->toolCallBuffer);
            $message['tool_calls'] = [];
            foreach ($this->toolCallBuffer as $call) {
                $message['tool_calls'][] = [
                    'id'       => $call['id'],
                    'type'     => 'function',
                    'function' => [
                        'name'      => $call['name'],
                        'arguments' => $call['arguments'] !== '' ? $call['arguments'] : '{}',
                    ],
                ];
            }
        }

        $result = [
            'id'      => $this->chunkId(),
            'object'  => 'chat.completion',
            'created' => $this->created,
            'model'   => $this->model,
            'choices' => [[
                'index'         => 0,
                'message'       => $message,
                'finish_reason' => $this->finishReason,
            ]],
        ];

        if ($this->usage !== []) {
            $result['usage'] = $this->usage;
        }

        return $result;
    }

    /**
     * 累积上游事件到内部状态（流式与非流式共用）
     */
    protected function accumulate(array $event): void
    {
        $type = (string) ($event['type'] ?? '');

        if ($type === 'response.created') {
            $response = $event['response'] ?? [];
            $this->responseId = (string) ($response['id'] ?? '');
            $this->created = (int) ($response['created_at'] ?? time());
            // 优先展示客户端请求的模型名，保持客户端认知一致
            $this->model = $this->displayModel !== '' ? $this->displayModel : (string) ($response['model'] ?? '');
            return;
        }

        if ($type === 'response.output_item.added') {
            if (($event['item']['type'] ?? '') === 'function_call') {
                $this->hasToolCall = true;
                $this->toolIndex++;
                $this->toolCallBuffer[$this->toolIndex] = [
                    'id'        => (string) ($event['item']['call_id'] ?? $event['item']['id'] ?? ''),
                    'name'      => (string) ($event['item']['name'] ?? ''),
                    'arguments' => (string) ($event['item']['arguments'] ?? ''),
                ];
            }
            return;
        }

        if ($type === 'response.function_call_arguments.delta') {
            $index = max(0, $this->toolIndex);
            if (!isset($this->toolCallBuffer[$index])) {
                $this->toolCallBuffer[$index] = ['id' => '', 'name' => '', 'arguments' => ''];
            }
            $this->toolCallBuffer[$index]['arguments'] .= (string) ($event['delta'] ?? '');
            return;
        }

        if ($type === 'response.function_call_arguments.done') {
            $index = max(0, $this->toolIndex);
            if (isset($event['arguments']) && isset($this->toolCallBuffer[$index])) {
                $this->toolCallBuffer[$index]['arguments'] = (string) $event['arguments'];
            }
            return;
        }

        if ($type === 'response.output_text.delta') {
            $this->contentBuffer .= (string) ($event['delta'] ?? '');
            return;
        }

        if ($type === 'response.reasoning_summary_text.delta' || $type === 'response.reasoning_text.delta') {
            $this->reasoningBuffer .= (string) ($event['delta'] ?? '');
            return;
        }

        if ($type === 'response.completed' || $type === 'response.incomplete') {
            $response = $event['response'] ?? [];
            $this->usage = $this->mapUsage((array) ($response['usage'] ?? []));
            $output = (array) ($response['output'] ?? []);

            // 结束原因推导
            if ($type === 'response.incomplete') {
                $this->finishReason = 'length';
            } else {
                $hasCall = $this->hasToolCall || $this->outputHasFunctionCall($output);
                $this->finishReason = $hasCall ? 'tool_calls' : 'stop';
            }

            // 兜底：若增量事件缺失，从最终 output 补齐文本与推理内容
            if ($this->contentBuffer === '' && $output !== []) {
                $this->contentBuffer = $this->extractOutputText($output);
            }
            if ($this->reasoningBuffer === '' && $output !== []) {
                $this->reasoningBuffer = $this->extractReasoningText($output);
            }
            return;
        }

        if ($type === 'response.failed') {
            $response = $event['response'] ?? [];
            $this->errorMessage = (string) ($response['error']['message'] ?? '上游响应失败');
            $this->finishReason = 'stop';
            return;
        }

        if ($type === 'error') {
            // 上游 OpenAI 风格 SSE error 事件（如 tools schema 校验失败）：
            // 不携带任何增量内容，须显式记录错误详情，否则会被误判为「空流」
            $message = (string) ($event['error']['message'] ?? ($event['message'] ?? ''));
            $this->errorMessage = $message !== '' ? $message : '上游返回错误事件';
            $this->finishReason = 'stop';
        }
    }

    /**
     * 构造普通增量 chunk
     */
    protected function buildChunk(array $delta): array
    {
        return [
            'id'      => $this->chunkId(),
            'object'  => 'chat.completion.chunk',
            'created' => $this->created,
            'model'   => $this->model,
            'choices' => [[
                'index'         => 0,
                'delta'         => $delta,
                'finish_reason' => null,
            ]],
        ];
    }

    /**
     * 构造结束 chunk（含 finish_reason 与 usage）
     */
    protected function buildFinishChunk(): array
    {
        $chunk = [
            'id'      => $this->chunkId(),
            'object'  => 'chat.completion.chunk',
            'created' => $this->created,
            'model'   => $this->model,
            'choices' => [[
                'index'         => 0,
                // delta 必须输出为 {}，部分客户端据此判定流结束
                'delta'         => new \stdClass(),
                'finish_reason' => $this->finishReason,
            ]],
        ];

        if ($this->usage !== []) {
            $chunk['usage'] = $this->usage;
        }

        return $chunk;
    }

    /**
     * 构造稳定的 chunk id（基于上游响应 id，保证客户端可聚合）
     */
    protected function chunkId(): string
    {
        if ($this->responseId === '') {
            $this->responseId = 'resp_' . bin2hex(random_bytes(8));
        }

        return self::CHUNK_ID_PREFIX . $this->responseId;
    }

    /**
     * 归一化 usage：Responses 的 input/output_tokens → Chat 的 prompt/completion_tokens
     */
    protected function mapUsage(array $usage): array
    {
        if ($usage === []) {
            return [];
        }

        $promptTokens = (int) ($usage['input_tokens'] ?? 0);
        $completionTokens = (int) ($usage['output_tokens'] ?? 0);
        $totalTokens = (int) ($usage['total_tokens'] ?? 0);
        if ($totalTokens === 0) {
            $totalTokens = $promptTokens + $completionTokens;
        }

        $mapped = [
            'prompt_tokens'     => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens'      => $totalTokens,
        ];

        $cached = $usage['input_tokens_details']['cached_tokens'] ?? null;
        if ($cached !== null) {
            $mapped['prompt_tokens_details'] = ['cached_tokens' => (int) $cached];
        }

        $reasoning = $usage['output_tokens_details']['reasoning_tokens'] ?? null;
        if ($reasoning !== null) {
            $mapped['completion_tokens_details'] = ['reasoning_tokens' => (int) $reasoning];
        }

        return $mapped;
    }

    /**
     * 最终 output 中是否包含工具调用
     */
    protected function outputHasFunctionCall(array $output): bool
    {
        foreach ($output as $item) {
            if (($item['type'] ?? '') === 'function_call') {
                return true;
            }
        }

        return false;
    }

    /**
     * 从最终 output 提取助手文本
     */
    protected function extractOutputText(array $output): string
    {
        $text = '';
        foreach ($output as $item) {
            if (($item['type'] ?? '') !== 'message') {
                continue;
            }
            foreach ($item['content'] ?? [] as $part) {
                if (($part['type'] ?? '') === 'output_text') {
                    $text .= (string) ($part['text'] ?? '');
                }
            }
        }

        return $text;
    }

    /**
     * 从最终 output 提取推理摘要文本
     */
    protected function extractReasoningText(array $output): string
    {
        $text = '';
        foreach ($output as $item) {
            if (($item['type'] ?? '') !== 'reasoning') {
                continue;
            }
            foreach ($item['summary'] ?? [] as $summary) {
                $text .= (string) ($summary['text'] ?? '');
            }
        }

        return $text;
    }

    // ------------------------------------------------------------------
    // 三、转换结果查询（供编排层写日志与判断）
    // ------------------------------------------------------------------

    /**
     * 获取本次转换累积的 usage（Chat 格式，可能为空）
     */
    public function getUsageSummary(): array
    {
        return $this->usage;
    }

    /**
     * 获取推导出的结束原因
     */
    public function getFinishReason(): string
    {
        return $this->finishReason;
    }

    /**
     * 获取上游失败信息（无失败返回 null）
     */
    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    /**
     * 获取累积的助手文本（供日志记录）
     */
    public function getContentText(): string
    {
        return $this->contentBuffer;
    }
}