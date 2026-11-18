<?php

namespace App\Apps\CmsproCodexproxy\Tests\Feature;

use App\Apps\CmsproCodexproxy\Models\CodexModel;
use App\Apps\CmsproCodexproxy\Services\CodexApiClient;
use App\Apps\CmsproCodexproxy\Tests\CodexproxyTestCase;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\DB;
use Mockery;

/**
 * 对外 OpenAI 兼容接口测试：鉴权、参数校验、模型列表、非流式端到端、流式响应头
 *
 * 说明：流式响应体由 StreamedResponse 回调产出，回调仅在 sendContent 时执行，
 * 而回调内会强制清空并 flush 全部输出缓冲，无法在测试中稳定捕获；
 * 故此处仅断言流式响应的 Content-Type，SSE 分片内容由 ProtocolConverterTest 覆盖。
 */
class ProxyEndpointTest extends CodexproxyTestCase
{
    private const CHAT_URL = '/api/codex/v1/chat/completions';

    private const MODELS_URL = '/api/codex/v1/models';

    /**
     * 构造返回固定 SSE 事件的客户端 mock（走非流式聚合路径）
     */
    private function mockClient(array $events): CodexApiClient
    {
        $client = Mockery::mock(CodexApiClient::class);
        $client->shouldReceive('startResponsesStream')->andReturn(Utils::streamFor(''));
        $client->shouldReceive('parseSseStream')->andReturnUsing(
            function ($stream, $onEvent, $onHeartbeat = null) use ($events) {
                foreach ($events as $event) {
                    $onEvent($event);
                }

                return $events;
            }
        );

        return $client;
    }

    /**
     * 上游成功事件的完整序列
     */
    private function successEvents(): array
    {
        return [
            ['type' => 'response.created', 'response' => ['id' => 'resp_e2e', 'created_at' => 1700000000]],
            ['type' => 'response.output_text.delta', 'delta' => '你好'],
            ['type' => 'response.output_text.delta', 'delta' => '世界'],
            ['type' => 'response.completed', 'response' => [
                'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
            ]],
        ];
    }

    private function chatPayload(array $overrides = []): array
    {
        return array_merge([
            'model'    => 'gpt-5-codex',
            'messages' => [['role' => 'user', 'content' => '你好']],
        ], $overrides);
    }

    // ------------------------------------------------------------------
    // 一、模型列表
    // ------------------------------------------------------------------

    public function test_list_models_returns_openai_format(): void
    {
        // 直接写入本地模型数据：模型清单同步依赖上游账号，此处只验证对外输出格式
        CodexModel::create([
            'model_id'     => 'gpt-5.6-luna',
            'alias'        => 'codex-luna',
            'display_name' => 'GPT-5.6-Luna',
            'capabilities' => 'text,vision,tool',
            'status'       => 1,
            'sort'         => 10,
        ]);

        $response = $this->getJson(self::MODELS_URL);

        $response->assertStatus(200)->assertJsonPath('object', 'list');
        $data = $response->json('data');
        $this->assertNotEmpty($data);
        // 对外 id 取别名
        $this->assertSame('codex-luna', $data[0]['id']);
        $this->assertArrayHasKey('id', $data[0]);
        $this->assertArrayHasKey('object', $data[0]);
        $this->assertArrayHasKey('owned_by', $data[0]);
        $this->assertSame('model', $data[0]['object']);
        $this->assertSame('codex', $data[0]['owned_by']);
    }

    public function test_list_models_allows_request_when_api_key_not_configured(): void
    {
        config(['apps.cmspro.codexproxy.proxy_api_key' => '']);

        $this->getJson(self::MODELS_URL)->assertStatus(200);
    }

    public function test_list_models_rejects_wrong_api_key(): void
    {
        config(['apps.cmspro.codexproxy.proxy_api_key' => 'secret-key']);

        $this->getJson(self::MODELS_URL, ['Authorization' => 'Bearer wrong-key'])
            ->assertStatus(401)
            ->assertJsonPath('error.type', 'authentication_error');
    }

    public function test_list_models_accepts_correct_api_key(): void
    {
        config(['apps.cmspro.codexproxy.proxy_api_key' => 'secret-key']);

        $this->getJson(self::MODELS_URL, ['Authorization' => 'Bearer secret-key'])
            ->assertStatus(200);
    }

    // ------------------------------------------------------------------
    // 二、请求参数校验
    // ------------------------------------------------------------------

    public function test_chat_completions_rejects_empty_messages(): void
    {
        $this->postJson(self::CHAT_URL, ['model' => 'gpt-5-codex'])
            ->assertStatus(400)
            ->assertJsonPath('error.type', 'invalid_request_error');
    }

    public function test_chat_completions_rejects_image_for_text_only_model(): void
    {
        CodexModel::create([
            'model_id'     => 'gpt-5.3-codex-spark',
            'display_name' => 'GPT-5.3 Codex Spark',
            'capabilities' => 'text,tool',
            'status'       => 1,
            'sort'         => 40,
        ]);

        $payload = $this->chatPayload([
            'model'    => 'gpt-5.3-codex-spark',
            'messages' => [[
                'role'    => 'user',
                'content' => [
                    ['type' => 'text', 'text' => '看图'],
                    ['type' => 'image_url', 'image_url' => ['url' => 'http://example.com/a.png']],
                ],
            ]],
        ]);

        $this->postJson(self::CHAT_URL, $payload)
            ->assertStatus(400)
            ->assertJsonPath('error.type', 'invalid_request_error');
    }

    public function test_chat_completions_accepts_image_for_vision_model(): void
    {
        $this->createActiveAccount();
        CodexModel::create([
            'model_id'     => 'gpt-5.6-sol',
            'display_name' => 'GPT-5.6 Sol',
            'capabilities' => 'text,vision,tool',
            'status'       => 1,
            'sort'         => 10,
        ]);
        $this->instance(CodexApiClient::class, $this->mockClient($this->successEvents()));

        $payload = $this->chatPayload([
            'model'    => 'gpt-5.6-sol',
            'messages' => [[
                'role'    => 'user',
                'content' => [
                    ['type' => 'text', 'text' => '看图'],
                    ['type' => 'image_url', 'image_url' => ['url' => 'http://example.com/a.png']],
                ],
            ]],
        ]);

        $this->postJson(self::CHAT_URL, $payload)->assertStatus(200);
    }

    // ------------------------------------------------------------------
    // 三、非流式端到端
    // ------------------------------------------------------------------

    public function test_chat_completions_buffered_returns_chat_completion(): void
    {
        $account = $this->createActiveAccount();
        $this->instance(CodexApiClient::class, $this->mockClient($this->successEvents()));

        $response = $this->postJson(self::CHAT_URL, $this->chatPayload());

        $response->assertStatus(200)
            ->assertJsonPath('object', 'chat.completion')
            ->assertJsonPath('model', 'gpt-5-codex')
            ->assertJsonPath('choices.0.message.role', 'assistant')
            ->assertJsonPath('choices.0.message.content', '你好世界')
            ->assertJsonPath('choices.0.finish_reason', 'stop')
            ->assertJsonPath('usage.total_tokens', 7);

        // 成功调用需落日志，并刷新账号使用统计
        $account->refresh();
        $this->assertSame(1, (int) $account->call_count);
        $this->assertSame(1, DB::table('app_cmspro_codexproxy_logs')->count());
    }

    public function test_chat_completions_returns_503_when_no_account_available(): void
    {
        $response = $this->postJson(self::CHAT_URL, $this->chatPayload());

        $response->assertStatus(503)
            ->assertJsonPath('error.type', 'server_error');
    }

    public function test_chat_completions_rejects_wrong_api_key(): void
    {
        config(['apps.cmspro.codexproxy.proxy_api_key' => 'secret-key']);

        $this->postJson(self::CHAT_URL, $this->chatPayload(), ['Authorization' => 'Bearer wrong-key'])
            ->assertStatus(401)
            ->assertJsonPath('error.type', 'authentication_error');
    }

    // ------------------------------------------------------------------
    // 四、流式响应头
    // ------------------------------------------------------------------

    public function test_chat_completions_stream_returns_event_stream_content_type(): void
    {
        $this->createActiveAccount();

        $response = $this->postJson(self::CHAT_URL, $this->chatPayload(['stream' => true]));

        $response->assertStatus(200);
        $this->assertStringContainsString(
            'text/event-stream',
            (string) $response->baseResponse->headers->get('Content-Type')
        );
    }
}