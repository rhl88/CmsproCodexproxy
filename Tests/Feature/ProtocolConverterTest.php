<?php

namespace App\Apps\CmsproCodexproxy\Tests\Feature;

use App\Apps\CmsproCodexproxy\Services\ProtocolConverter;
use App\Apps\CmsproCodexproxy\Tests\CodexproxyTestCase;

/**
 * 协议转换器测试：Chat Completions ↔ Responses 双向转换
 */
class ProtocolConverterTest extends CodexproxyTestCase
{
    private function converter(): ProtocolConverter
    {
        return new ProtocolConverter();
    }

    // ------------------------------------------------------------------
    // 一、请求转换
    // ------------------------------------------------------------------

    public function test_request_converts_system_message_to_instructions(): void
    {
        $payload = $this->converter()->convertRequest([
            'model'    => 'gpt-5-codex',
            'messages' => [
                ['role' => 'system', 'content' => '你是助手'],
                ['role' => 'developer', 'content' => '保持简洁'],
                ['role' => 'user', 'content' => '你好'],
            ],
        ], 'gpt-5.6-sol');

        $this->assertSame('gpt-5.6-sol', $payload['model']);
        $this->assertSame("你是助手\n\n保持简洁", $payload['instructions']);
        $this->assertSame([
            ['type' => 'message', 'role' => 'user', 'content' => [['type' => 'input_text', 'text' => '你好']]],
        ], $payload['input']);
    }

    public function test_request_keeps_system_out_of_input(): void
    {
        $payload = $this->converter()->convertRequest([
            'messages' => [['role' => 'system', 'content' => '仅指令']],
        ], 'gpt-5-codex');

        // 只有 system 时 input 为空，需兜底补空用户消息
        $this->assertSame([
            ['type' => 'message', 'role' => 'user', 'content' => [['type' => 'input_text', 'text' => '']]],
        ], $payload['input']);
    }

    public function test_request_converts_assistant_tool_calls_to_function_call(): void
    {
        $payload = $this->converter()->convertRequest([
            'messages' => [
                [
                    'role'       => 'assistant',
                    'content'    => '我来查询',
                    'tool_calls' => [[
                        'id'       => 'call_1',
                        'type'     => 'function',
                        'function' => ['name' => 'get_weather', 'arguments' => ['city' => '北京']],
                    ]],
                ],
                ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => '晴 25 度'],
            ],
        ], 'gpt-5-codex');

        $this->assertSame([
            ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '我来查询']]],
            ['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'get_weather', 'arguments' => '{"city":"北京"}'],
            ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => '晴 25 度'],
        ], $payload['input']);
    }

    public function test_request_flattens_multimodal_content_to_text(): void
    {
        $payload = $this->converter()->convertRequest([
            'messages' => [[
                'role'    => 'user',
                'content' => [
                    ['type' => 'text', 'text' => '看图'],
                    ['type' => 'image_url', 'image_url' => ['url' => 'http://example.com/a.png']],
                ],
            ]],
        ], 'gpt-5-codex');

        $this->assertSame('看图', $payload['input'][0]['content'][0]['text']);
    }

    public function test_request_converts_tools_to_flat_structure(): void
    {
        $payload = $this->converter()->convertRequest([
            'messages' => [['role' => 'user', 'content' => 'hi']],
            'tools'    => [[
                'type'     => 'function',
                'function' => [
                    'name'        => 'get_weather',
                    'description' => '查询天气',
                    'parameters'  => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
                ],
            ]],
        ], 'gpt-5-codex');

        $this->assertCount(1, $payload['tools']);
        $tool = $payload['tools'][0];
        $this->assertSame('function', $tool['type']);
        $this->assertSame('get_weather', $tool['name']);
        $this->assertSame('查询天气', $tool['description']);
        $this->assertFalse($tool['strict']);
        $this->assertFalse($tool['parameters']['additionalProperties']);
    }

    public function test_request_skips_non_function_tools(): void
    {
        $payload = $this->converter()->convertRequest([
            'messages' => [['role' => 'user', 'content' => 'hi']],
            'tools'    => [['type' => 'web_search']],
        ], 'gpt-5-codex');

        $this->assertArrayNotHasKey('tools', $payload);
    }

    public function test_request_normalizes_empty_tool_parameters_to_object_schema(): void
    {
        // 无参工具的 parameters 常缺省或以空对象传入，经 PHP 数组往返后会被编码为 `[]`，
        // 触发上游 "Invalid schema for function 'xxx': [] is not of type object" 拒绝整个请求
        $payload = $this->converter()->convertRequest([
            'messages' => [['role' => 'user', 'content' => 'hi']],
            'tools'    => [
                ['type' => 'function', 'function' => ['name' => 'get_goal']],
                ['type' => 'function', 'function' => ['name' => 'create_goal', 'parameters' => []]],
            ],
        ], 'gpt-5-codex');

        foreach ($payload['tools'] as $tool) {
            $this->assertSame('object', $tool['parameters']['type']);
            $this->assertFalse($tool['parameters']['additionalProperties']);
            // 空 properties 必须序列化为 JSON 对象 `{}`，而非数组 `[]`
            $this->assertStringContainsString('"properties":{}', json_encode($tool['parameters']));
        }
    }

    public function test_request_converts_nested_tool_choice(): void
    {
        $payload = $this->converter()->convertRequest([
            'messages'    => [['role' => 'user', 'content' => 'hi']],
            'tool_choice' => ['type' => 'function', 'function' => ['name' => 'get_weather']],
        ], 'gpt-5-codex');

        $this->assertSame(['type' => 'function', 'name' => 'get_weather'], $payload['tool_choice']);
    }

    public function test_request_passes_plain_tool_choice(): void
    {
        $payload = $this->converter()->convertRequest([
            'messages'    => [['role' => 'user', 'content' => 'hi']],
            'tool_choice' => 'auto',
        ], 'gpt-5-codex');

        $this->assertSame('auto', $payload['tool_choice']);
    }

    public function test_request_maps_max_tokens_and_drops_stop(): void
    {
        $payload = $this->converter()->convertRequest([
            'messages'   => [['role' => 'user', 'content' => 'hi']],
            'max_tokens' => '2048',
            'temperature' => 0.5,
            'top_p'      => 0.9,
            'stop'       => ['END'],
        ], 'gpt-5-codex');

        $this->assertSame(2048, $payload['max_output_tokens']);
        $this->assertSame(0.5, $payload['temperature']);
        $this->assertSame(0.9, $payload['top_p']);
        $this->assertArrayNotHasKey('stop', $payload);
        $this->assertFalse($payload['stream']);
    }

    public function test_request_maps_max_completion_tokens(): void
    {
        $payload = $this->converter()->convertRequest([
            'messages'              => [['role' => 'user', 'content' => 'hi']],
            'max_completion_tokens' => 1024,
        ], 'gpt-5-codex');

        $this->assertSame(1024, $payload['max_output_tokens']);
    }

    public function test_request_maps_reasoning_effort_with_summary(): void
    {
        $payload = $this->converter()->convertRequest([
            'messages'         => [['role' => 'user', 'content' => 'hi']],
            'reasoning_effort' => 'high',
        ], 'gpt-5-codex');

        // 显式开启推理强度时请求摘要（summary=auto），使思考过程经 reasoning_content 下发
        $this->assertSame(['effort' => 'high', 'summary' => 'auto'], $payload['reasoning']);
    }

    public function test_request_maps_minimal_reasoning_effort_without_summary(): void
    {
        $payload = $this->converter()->convertRequest([
            'messages'         => [['role' => 'user', 'content' => 'hi']],
            'reasoning_effort' => 'minimal',
        ], 'gpt-5-codex');

        // minimal 强度无推理摘要可下发，仅透传 effort
        $this->assertSame(['effort' => 'minimal'], $payload['reasoning']);
    }

    public function test_request_without_reasoning_effort_keeps_default(): void
    {
        $payload = $this->converter()->convertRequest([
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ], 'gpt-5-codex');

        // 未传推理强度时不干预上游默认行为（不设置 reasoning 字段）
        $this->assertArrayNotHasKey('reasoning', $payload);
    }

    public function test_request_ignores_invalid_reasoning_effort(): void
    {
        $payload = $this->converter()->convertRequest([
            'messages'         => [['role' => 'user', 'content' => 'hi']],
            'reasoning_effort' => 'ultra',
        ], 'gpt-5-codex');

        // 非法强度值忽略，避免任意值透传上游引发 400
        $this->assertArrayNotHasKey('reasoning', $payload);
    }

    // ------------------------------------------------------------------
    // 二、流式事件转换
    // ------------------------------------------------------------------

    public function test_stream_event_created_emits_role_chunk(): void
    {
        $chunks = $this->converter()->convertStreamEvent([
            'type'     => 'response.created',
            'response' => ['id' => 'resp_1', 'created_at' => 1700000000, 'model' => 'gpt-5.6-sol'],
        ]);

        $this->assertCount(1, $chunks);
        $this->assertSame('chat.completion.chunk', $chunks[0]['object']);
        $this->assertSame('chatcmpl-resp_1', $chunks[0]['id']);
        $this->assertSame(1700000000, $chunks[0]['created']);
        $this->assertSame(['role' => 'assistant', 'content' => ''], $chunks[0]['choices'][0]['delta']);
    }

    public function test_stream_event_uses_display_model(): void
    {
        $converter = $this->converter();
        $converter->setDisplayModel('gpt-5-codex');
        $chunks = $converter->convertStreamEvent([
            'type'     => 'response.created',
            'response' => ['id' => 'resp_1', 'created_at' => 1700000000, 'model' => 'gpt-5.6-sol'],
        ]);

        $this->assertSame('gpt-5-codex', $chunks[0]['model']);
    }

    public function test_stream_event_text_and_reasoning_delta(): void
    {
        $converter = $this->converter();
        $converter->convertStreamEvent(['type' => 'response.created', 'response' => ['id' => 'resp_1']]);

        $textChunks = $converter->convertStreamEvent(['type' => 'response.output_text.delta', 'delta' => '你好']);
        $this->assertSame(['content' => '你好'], $textChunks[0]['choices'][0]['delta']);

        $reasoningChunks = $converter->convertStreamEvent(['type' => 'response.reasoning_summary_text.delta', 'delta' => '思考']);
        $this->assertSame(['reasoning_content' => '思考'], $reasoningChunks[0]['choices'][0]['delta']);
    }

    public function test_stream_event_prepends_role_chunk_when_created_missing(): void
    {
        $chunks = $this->converter()->convertStreamEvent(['type' => 'response.output_text.delta', 'delta' => 'hi']);

        $this->assertCount(2, $chunks);
        $this->assertSame('assistant', $chunks[0]['choices'][0]['delta']['role']);
        $this->assertSame(['content' => 'hi'], $chunks[1]['choices'][0]['delta']);
    }

    public function test_stream_event_tool_call_item_and_arguments(): void
    {
        $converter = $this->converter();
        $converter->convertStreamEvent(['type' => 'response.created', 'response' => ['id' => 'resp_1']]);

        $added = $converter->convertStreamEvent([
            'type' => 'response.output_item.added',
            'item' => ['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'get_weather'],
        ]);
        $toolCall = $added[0]['choices'][0]['delta']['tool_calls'][0];
        $this->assertSame(0, $toolCall['index']);
        $this->assertSame('call_1', $toolCall['id']);
        $this->assertSame('function', $toolCall['type']);
        $this->assertSame('get_weather', $toolCall['function']['name']);
        $this->assertSame('', $toolCall['function']['arguments']);

        $delta = $converter->convertStreamEvent([
            'type'  => 'response.function_call_arguments.delta',
            'delta' => '{"city"',
        ]);
        $this->assertSame('{"city"', $delta[0]['choices'][0]['delta']['tool_calls'][0]['function']['arguments']);
    }

    public function test_stream_event_completed_emits_finish_chunk_with_usage(): void
    {
        $converter = $this->converter();
        $converter->convertStreamEvent(['type' => 'response.created', 'response' => ['id' => 'resp_1']]);
        $converter->convertStreamEvent(['type' => 'response.output_text.delta', 'delta' => 'hi']);

        $chunks = $converter->convertStreamEvent([
            'type'     => 'response.completed',
            'response' => [
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'total_tokens' => 15],
            ],
        ]);

        $this->assertCount(1, $chunks);
        $choice = $chunks[0]['choices'][0];
        $this->assertSame('stop', $choice['finish_reason']);
        $this->assertInstanceOf(\stdClass::class, $choice['delta']);
        $this->assertSame(10, $chunks[0]['usage']['prompt_tokens']);
        $this->assertSame(5, $chunks[0]['usage']['completion_tokens']);
        $this->assertSame(15, $chunks[0]['usage']['total_tokens']);
    }

    public function test_stream_event_failed_emits_error_and_finish(): void
    {
        $converter = $this->converter();
        $converter->convertStreamEvent(['type' => 'response.created', 'response' => ['id' => 'resp_1']]);

        $chunks = $converter->convertStreamEvent([
            'type'     => 'response.failed',
            'response' => ['error' => ['message' => 'quota exceeded']],
        ]);

        $this->assertCount(2, $chunks);
        $this->assertSame("\n[上游错误] quota exceeded", $chunks[0]['choices'][0]['delta']['content']);
        $this->assertSame('stop', $chunks[1]['choices'][0]['finish_reason']);
        $this->assertSame('quota exceeded', $converter->getErrorMessage());
    }

    public function test_stream_event_error_records_message_without_chunks(): void
    {
        // 上游 OpenAI 风格 error 事件（如 tools schema 校验失败）不携带增量内容，
        // 必须记录错误详情，否则会被编排层误判为「空流」
        $converter = $this->converter();
        $chunks = $converter->convertStreamEvent([
            'type'  => 'error',
            'error' => [
                'message' => 'Invalid schema for function \'get_goal\': [] is not of type "object"',
                'type'    => 'invalid_request_error',
            ],
        ]);

        $this->assertSame([], $chunks);
        $this->assertSame(
            'Invalid schema for function \'get_goal\': [] is not of type "object"',
            $converter->getErrorMessage()
        );
    }

    // ------------------------------------------------------------------
    // 三、非流式聚合
    // ------------------------------------------------------------------

    public function test_aggregate_produces_chat_completion(): void
    {
        $converter = $this->converter();
        $converter->setDisplayModel('gpt-5-codex');

        $result = $converter->aggregateStreamEvents([
            ['type' => 'response.created', 'response' => ['id' => 'resp_9', 'created_at' => 1700000000]],
            ['type' => 'response.output_text.delta', 'delta' => '你好'],
            ['type' => 'response.output_text.delta', 'delta' => '世界'],
            ['type' => 'response.completed', 'response' => [
                'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
            ]],
        ]);

        $this->assertSame('chatcmpl-resp_9', $result['id']);
        $this->assertSame('chat.completion', $result['object']);
        $this->assertSame('gpt-5-codex', $result['model']);
        $this->assertSame(7, $result['usage']['total_tokens']);
        $choice = $result['choices'][0];
        $this->assertSame('assistant', $choice['message']['role']);
        $this->assertSame('你好世界', $choice['message']['content']);
        $this->assertSame('stop', $choice['finish_reason']);
    }

    public function test_aggregate_tool_call_sets_finish_reason(): void
    {
        $converter = $this->converter();

        $result = $converter->aggregateStreamEvents([
            ['type' => 'response.created', 'response' => ['id' => 'resp_tool']],
            ['type' => 'response.output_item.added', 'item' => [
                'type' => 'function_call', 'call_id' => 'call_1', 'name' => 'get_weather',
            ]],
            ['type' => 'response.function_call_arguments.delta', 'delta' => '{"city":"北京"}'],
            ['type' => 'response.completed', 'response' => ['output' => [
                ['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'get_weather', 'arguments' => '{"city":"北京"}'],
            ]]],
        ]);

        $toolCalls = $result['choices'][0]['message']['tool_calls'];
        $this->assertCount(1, $toolCalls);
        $this->assertSame('call_1', $toolCalls[0]['id']);
        $this->assertSame('get_weather', $toolCalls[0]['function']['name']);
        $this->assertSame('{"city":"北京"}', $toolCalls[0]['function']['arguments']);
        $this->assertSame('tool_calls', $result['choices'][0]['finish_reason']);
    }

    public function test_aggregate_incomplete_sets_length_finish_reason(): void
    {
        $result = $this->converter()->aggregateStreamEvents([
            ['type' => 'response.created', 'response' => ['id' => 'resp_inc']],
            ['type' => 'response.output_text.delta', 'delta' => '部分内容'],
            ['type' => 'response.incomplete', 'response' => []],
        ]);

        $this->assertSame('length', $result['choices'][0]['finish_reason']);
    }

    public function test_aggregate_falls_back_to_final_output_text(): void
    {
        // 上游缺失增量事件时，从最终 output 补齐文本
        $result = $this->converter()->aggregateStreamEvents([
            ['type' => 'response.created', 'response' => ['id' => 'resp_fb']],
            ['type' => 'response.completed', 'response' => ['output' => [
                ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '兜底文本']]],
            ]]],
        ]);

        $this->assertSame('兜底文本', $result['choices'][0]['message']['content']);
    }

    public function test_reset_stream_state_clears_buffers(): void
    {
        $converter = $this->converter();
        $converter->convertStreamEvent(['type' => 'response.created', 'response' => ['id' => 'resp_1']]);
        $converter->convertStreamEvent(['type' => 'response.output_text.delta', 'delta' => 'hi']);

        $converter->resetStreamState();

        $this->assertSame('', $converter->getContentText());
        $this->assertSame([], $converter->getUsageSummary());
        $this->assertNull($converter->getErrorMessage());
    }
}