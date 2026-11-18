<?php

namespace App\Apps\CmsproCodexproxy\Tests\Unit;

use App\Apps\CmsproCodexproxy\Services\CodexApiClient;
use App\Apps\CmsproCodexproxy\Services\CodexApiException;
use App\Apps\CmsproCodexproxy\Services\CurlSseStream;
use App\Apps\CmsproCodexproxy\Tests\CodexproxyTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use ReflectionMethod;

/**
 * CodexApiClient 请求构造、错误描述与模型清单解析测试
 *
 * 说明：Responses 请求走 cURL，无法在测试中真实建连，
 * 故用匿名子类替换 openCurlStream 捕获请求体；模型清单走 Guzzle，
 * 用匿名子类注入 MockHandler 模拟上游响应。
 */
class CodexApiClientTest extends CodexproxyTestCase
{
    /**
     * 构造捕获请求体的客户端（openCurlStream 被替换为空流）
     */
    private function captureClient(): CodexApiClient
    {
        return new class extends CodexApiClient {
            public ?array $capturedPayload = null;
            public ?string $capturedUrl = null;

            protected function openCurlStream(
                string $url,
                string $accessToken,
                ?string $accountId,
                array $payload,
                ?string $proxyUrl = null
            ): CurlSseStream {
                $this->capturedUrl = $url;
                $this->capturedPayload = $payload;

                return new CurlSseStream(curl_init(), curl_multi_init());
            }
        };
    }

    /**
     * 构造返回固定模型清单的客户端（注入 Guzzle MockHandler）
     */
    private function modelsClient($body, int $status = 200): CodexApiClient
    {
        return new class($body, $status) extends CodexApiClient {
            private $body;
            private int $status;

            public function __construct($body, int $status)
            {
                $this->body = $body;
                $this->status = $status;
            }

            protected function createClient(?string $proxyUrl = null): Client
            {
                $raw = is_string($this->body) ? $this->body : json_encode($this->body);
                $mock = new MockHandler([new Response($this->status, [], $raw)]);

                return new Client(['handler' => HandlerStack::create($mock)]);
            }
        };
    }

    /**
     * 反射调用 protected describeErrorBody
     */
    private function describeErrorBody(string $body): string
    {
        $method = new ReflectionMethod(CodexApiClient::class, 'describeErrorBody');
        $method->setAccessible(true);

        return $method->invoke(new CodexApiClient(), $body);
    }

    /**
     * 反射调用 protected describeHttpError
     */
    private function describeHttpError(int $status, string $body): string
    {
        $method = new ReflectionMethod(CodexApiClient::class, 'describeHttpError');
        $method->setAccessible(true);

        return $method->invoke(new CodexApiClient(), $status, $body);
    }

    /**
     * 反射调用 protected mapCapabilities
     */
    private function mapCapabilities(array $model): string
    {
        $method = new ReflectionMethod(CodexApiClient::class, 'mapCapabilities');
        $method->setAccessible(true);

        return $method->invoke(new CodexApiClient(), $model);
    }

    // ------------------------------------------------------------------
    // 一、Responses 请求体约束
    // ------------------------------------------------------------------

    public function test_responses_request_forces_stream_and_store_false(): void
    {
        $client = $this->captureClient();

        $client->startResponsesStream('tok', 'acc_1', ['model' => 'gpt-5.6-luna']);

        $this->assertNotNull($client->capturedPayload);
        $this->assertFalse($client->capturedPayload['store']);
        $this->assertTrue($client->capturedPayload['stream']);
        $this->assertSame('gpt-5.6-luna', $client->capturedPayload['model']);
        $this->assertStringEndsWith('/responses', (string) $client->capturedUrl);
    }

    // ------------------------------------------------------------------
    // 二、错误文案拼接
    // ------------------------------------------------------------------

    public function test_http_error_message_includes_upstream_detail(): void
    {
        $message = $this->describeHttpError(400, '{"detail":"Store must be set to false"}');

        $this->assertStringContainsString('HTTP 400', $message);
        $this->assertStringContainsString('Store must be set to false', $message);
    }

    public function test_http_error_message_without_parseable_body(): void
    {
        $message = $this->describeHttpError(502, '');

        $this->assertSame('调用 Codex responses 失败：HTTP 502', $message);
    }

    public function test_describe_error_body_supports_known_structures(): void
    {
        $this->assertSame('Store must be set to false', $this->describeErrorBody('{"detail":"Store must be set to false"}'));
        $this->assertSame('令牌已失效', $this->describeErrorBody('{"error":"invalid_grant","error_description":"令牌已失效"}'));
        $this->assertSame('bad request', $this->describeErrorBody('{"error":{"message":"bad request"}}'));
        $this->assertSame('boom', $this->describeErrorBody('{"message":"boom"}'));
        $this->assertSame('plain text', $this->describeErrorBody('plain text'));
        $this->assertSame('', $this->describeErrorBody(''));
    }

    // ------------------------------------------------------------------
    // 三、能力映射
    // ------------------------------------------------------------------

    public function test_map_capabilities_text_vision_tool(): void
    {
        $mapped = $this->mapCapabilities([
            'input_modalities'             => ['text', 'image'],
            'supports_parallel_tool_calls' => true,
        ]);

        $this->assertSame('text,vision,tool', $mapped);
    }

    public function test_map_capabilities_text_only(): void
    {
        $this->assertSame('text', $this->mapCapabilities(['input_modalities' => ['text']]));
        $this->assertSame('text', $this->mapCapabilities([]));
    }

    public function test_map_capabilities_vision_without_tool(): void
    {
        $this->assertSame('text,vision', $this->mapCapabilities([
            'input_modalities'             => ['text', 'image'],
            'supports_parallel_tool_calls' => false,
        ]));
    }

    public function test_map_capabilities_tool_from_apply_patch_type(): void
    {
        $this->assertSame('text,tool', $this->mapCapabilities([
            'input_modalities'      => ['text'],
            'apply_patch_tool_type' => 'freeform',
        ]));
    }

    // ------------------------------------------------------------------
    // 四、上游模型清单解析
    // ------------------------------------------------------------------

    public function test_fetch_available_models_normalizes_upstream_list(): void
    {
        $client = $this->modelsClient([
            'models' => [
                [
                    'slug'                         => 'gpt-5.6-luna',
                    'display_name'                 => 'GPT-5.6-Luna',
                    'input_modalities'             => ['text', 'image'],
                    'supports_parallel_tool_calls' => true,
                ],
                ['slug' => 'gpt-5.6-terra'],
            ],
        ]);

        $models = $client->fetchAvailableModels('tok', 'acc_1');

        $this->assertCount(2, $models);
        $this->assertSame([
            'model_id'     => 'gpt-5.6-luna',
            'display_name' => 'GPT-5.6-Luna',
            'capabilities' => 'text,vision,tool',
        ], $models[0]);
        // 缺 display_name 时回退 slug
        $this->assertSame('gpt-5.6-terra', $models[1]['display_name']);
    }

    public function test_fetch_available_models_skips_entries_without_slug(): void
    {
        $client = $this->modelsClient([
            'models' => [
                ['display_name' => '无标识'],
                ['slug' => 'gpt-5.6-luna', 'display_name' => 'GPT-5.6-Luna'],
            ],
        ]);

        $models = $client->fetchAvailableModels('tok', null);

        $this->assertCount(1, $models);
        $this->assertSame('gpt-5.6-luna', $models[0]['model_id']);
    }

    public function test_fetch_available_models_throws_on_malformed_body(): void
    {
        $client = $this->modelsClient(['foo' => 'bar']);

        $this->expectException(CodexApiException::class);
        $client->fetchAvailableModels('tok', null);
    }
}