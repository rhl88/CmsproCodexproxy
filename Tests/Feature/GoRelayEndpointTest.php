<?php

namespace App\Apps\CmsproCodexproxy\Tests\Feature;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Models\CodexModel;
use App\Apps\CmsproCodexproxy\Tests\CodexproxyTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Go 透传内部接口端到端测试（本地服务 AI 透传扩展 CmsPro 侧契约）
 *
 * 覆盖：
 * - 决策接口：鉴权、模型别名解析与 body 改写、租约写入、无账号 503、models 短路
 * - 日志回调：成功落日志与账号维护、失败配额归类标记、租约 pull 防重放、参数校验
 * - HTTP 状态码对齐业务码（401/400/404/503）
 *
 * 说明：Go 服务侧（cmspro.localservice）不在本测试范围，仅验证 PHP 侧两接口契约；
 * 默认 proxy_enabled=false，出口为空（Go 侧直连），代理池分支由 ProxyIpPool 逻辑测试覆盖。
 */
class GoRelayEndpointTest extends CodexproxyTestCase
{
    private const DISPATCH_URL = '/api/codex/internal/dispatch';

    private const CALLBACK_URL = '/api/codex/internal/log-callback';

    protected function setUp(): void
    {
        parent::setUp();

        // 本地模型：别名 codex-luna → 真实 gpt-5.6-luna（覆盖别名解析与 body 改写断言）
        CodexModel::create([
            'model_id'     => 'gpt-5.6-luna',
            'alias'        => 'codex-luna',
            'display_name' => 'GPT-5.6 Luna',
            'capabilities' => 'text,vision,tool',
            'status'       => 1,
            'sort'         => 10,
        ]);
    }

    /**
     * 构造 Go 决策请求体（顶层调度字段 + 客户端原始 body）
     */
    private function dispatchPayload(array $overrides = []): array
    {
        return array_merge([
            'model'     => 'codex-luna',
            'stream'    => true,
            'client_ip' => '127.0.0.1',
            'body'      => [
                'model' => 'codex-luna',
                'input' => '你好',
                'store' => true,
            ],
        ], $overrides);
    }

    /**
     * 发起决策请求（默认 v1/responses 转发路径）
     */
    private function dispatch(array $payload = [], array $headers = [])
    {
        return $this->postJson(
            self::DISPATCH_URL,
            $payload ?: $this->dispatchPayload(),
            array_merge(['X-Cmspro-Dispatch-Path' => 'v1/responses'], $headers)
        );
    }

    // ------------------------------------------------------------------
    // 一、决策接口
    // ------------------------------------------------------------------

    public function test_dispatch_returns_decision_with_lease(): void
    {
        $account = $this->createActiveAccount();

        $response = $this->dispatch();

        $response->assertStatus(200)->assertJsonPath('code', 0);
        $data = $response->json('data');
        $this->assertNotEmpty($data['dispatch_id']);
        $this->assertSame('https://chatgpt.com/backend-api/codex/responses', $data['upstream_url']);
        $this->assertSame('Bearer test-access-token', $data['auth_header']);
        $this->assertSame($account->id, $data['account_id']);
        // 未启用代理池：出口为空，Go 侧直连
        $this->assertNull($data['proxy']);
        // 上游产品标识头同源下发（Go 固定设置 Authorization/Content-Type，故剔除）
        $this->assertSame('responses=v1', $data['auth_extra']['OpenAI-Beta']);
        $this->assertSame('text/event-stream', $data['auth_extra']['Accept']);
        $this->assertSame('acc_test_0001', $data['auth_extra']['chatgpt-account-id']);
        $this->assertArrayNotHasKey('Authorization', $data['auth_extra']);
        $this->assertArrayNotHasKey('Content-Type', $data['auth_extra']);
        $this->assertSame(3, $data['retry_policy']['max_retries']);
        // body 改写：别名回写为真实 model_id，store 强制关闭
        $this->assertSame('gpt-5.6-luna', $data['body_override']['model']);
        $this->assertFalse($data['body_override']['store']);

        // 决策租约已写入缓存（回调消费的凭据）
        $this->assertTrue(Cache::has('codexproxy:dispatch:' . $data['dispatch_id']));
    }

    public function test_dispatch_models_path_returns_local_response(): void
    {
        $response = $this->postJson(self::DISPATCH_URL, ['model' => 'codex-luna'], [
            'X-Cmspro-Dispatch-Path' => 'v1/models',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.local_response.status', 200)
            ->assertJsonPath('data.local_response.body.object', 'list')
            ->assertJsonPath('data.local_response.body.data.0.id', 'codex-luna');
    }

    public function test_dispatch_returns_503_when_no_account_available(): void
    {
        $this->dispatch()->assertStatus(503)->assertJsonPath('code', 503);
    }

    public function test_dispatch_rejects_wrong_api_key(): void
    {
        config(['apps.cmspro.codexproxy.proxy_api_key' => 'secret-key']);
        $this->createActiveAccount();

        $this->dispatch([], ['Authorization' => 'Bearer wrong-key'])
            ->assertStatus(401)
            ->assertJsonPath('code', 401);
    }

    public function test_dispatch_rejects_unsupported_path(): void
    {
        $account = $this->createActiveAccount();

        // 上游对不存在的路径返回 403 风控拦截页（HTML），若放行会被误转发并
        // 误判为认证失败禁用账号：端点白名单（responses / chat/completions）
        // 之外的路径直接拒绝
        $response = $this->postJson(self::DISPATCH_URL, $this->dispatchPayload(), [
            'X-Cmspro-Dispatch-Path' => 'v1/embeddings',
        ]);

        $response->assertStatus(404)->assertJsonPath('code', 404);
        $this->assertStringContainsString('/chat/completions', (string) $response->json('message'));
        // 未进入决策：不产生 dispatch 租约
        $this->assertNull($response->json('data.dispatch_id'));
        $this->assertNull($account->refresh()->last_used_at);
    }

    public function test_dispatch_chat_completions_converts_to_responses(): void
    {
        $account = $this->createActiveAccount();

        // Chat Completions 客户端同享 Go 通道：请求方向由决策层转换为
        // Responses 载荷（body_override 下发），响应方向下发转换指令由
        // Go 侧回转为 Chat SSE
        $response = $this->postJson(self::DISPATCH_URL, $this->dispatchPayload([
            'stream' => false,
            'body'   => [
                'model'    => 'codex-luna',
                'stream'   => false,
                'messages' => [
                    ['role' => 'system', 'content' => '你是助手'],
                    ['role' => 'user', 'content' => '你好'],
                ],
            ],
        ]), ['X-Cmspro-Dispatch-Path' => 'v1/chat/completions']);

        $response->assertStatus(200)->assertJsonPath('code', 0);
        $data = $response->json('data');
        // chat 端点经转换后上游请求实际指向 responses 端点
        $this->assertSame('https://chatgpt.com/backend-api/codex/responses', $data['upstream_url']);
        // 请求方向转换：Chat messages → Responses 载荷
        $override = $data['body_override'];
        $this->assertSame('gpt-5.6-luna', $override['model']);
        $this->assertSame('你是助手', $override['instructions']);
        $this->assertSame('message', $override['input'][0]['type']);
        $this->assertSame('user', $override['input'][0]['role']);
        $this->assertSame('input_text', $override['input'][0]['content'][0]['type']);
        $this->assertSame('你好', $override['input'][0]['content'][0]['text']);
        // 决策层强制上游流式（转换器按事件流产出，客户端非流式时由 Go 聚合）
        $this->assertTrue($override['stream']);
        $this->assertFalse($override['store']);
        // 响应方向转换指令：Go 把 Responses SSE 回转为 Chat SSE
        $this->assertSame('responses_to_chat', $data['response_transform']);
        $this->assertSame('gpt-5.6-luna', $data['response_transform_model']);
        // chat 分支上游恒为流式：Accept 头对齐 SSE
        $this->assertSame('text/event-stream', $data['auth_extra']['Accept']);
        // 决策租约已写入缓存（回调消费的凭据）
        $this->assertTrue(Cache::has('codexproxy:dispatch:' . $data['dispatch_id']));
        $this->assertSame($account->id, $data['account_id']);
    }

    public function test_dispatch_chat_completions_rejects_empty_messages(): void
    {
        $this->createActiveAccount();

        $this->postJson(self::DISPATCH_URL, $this->dispatchPayload([
            'body' => ['model' => 'codex-luna', 'messages' => []],
        ]), ['X-Cmspro-Dispatch-Path' => 'v1/chat/completions'])
            ->assertStatus(400)
            ->assertJsonPath('code', 400);
    }

    // ------------------------------------------------------------------
    // 二、日志回调接口
    // ------------------------------------------------------------------

    public function test_log_callback_success_writes_log_and_updates_account(): void
    {
        $account = $this->createActiveAccount();
        $dispatchId = $this->dispatch()->json('data.dispatch_id');

        $response = $this->postJson(self::CALLBACK_URL, [
            'dispatch_id'       => $dispatchId,
            'status'            => 'success',
            'stream'            => true,
            'model'             => 'codex-luna',
            'account_id'        => $account->id,
            'prompt_tokens'     => 3,
            'completion_tokens' => 4,
        ]);

        $response->assertStatus(200)->assertJsonPath('code', 0);

        // 落一条成功日志，模型为解析后的真实 ID
        $this->assertSame(1, DB::table('app_cmspro_codexproxy_logs')->count());
        $log = DB::table('app_cmspro_codexproxy_logs')->first();
        $this->assertSame(1, (int) $log->status);
        $this->assertSame('gpt-5.6-luna', $log->model_id);
        $this->assertSame(3, (int) $log->prompt_tokens);
        $this->assertSame(4, (int) $log->completion_tokens);
        $this->assertSame('', $log->error_msg);

        // 账号使用时间已更新
        $account->refresh();
        $this->assertNotNull($account->last_used_at);
    }

    public function test_log_callback_quota_failure_marks_account_exhausted(): void
    {
        $account = $this->createActiveAccount();
        $dispatchId = $this->dispatch()->json('data.dispatch_id');

        $this->postJson(self::CALLBACK_URL, [
            'dispatch_id'   => $dispatchId,
            'status'        => 'failed',
            'error_kind'    => 'rate_limit',
            'error_message' => 'You have hit your usage limit',
        ])->assertStatus(200);

        // 配额类失败：按「账号+模型」维度标记额度耗尽（账号 status 不变，仅单模型锁定）
        $quota = DB::table('app_cmspro_codexproxy_account_quota')->where(
            'account_id',
            $account->id
        )->first();
        $this->assertNotNull($quota);
        $this->assertSame('gpt-5.6-luna', $quota->model_id);
        $this->assertNotEmpty($quota->exhausted_at);
        $account->refresh();
        $this->assertSame(Account::STATUS_ACTIVE, (int) $account->status);

        // 失败日志：error_kind 归类为 quota
        $log = DB::table('app_cmspro_codexproxy_logs')->first();
        $this->assertSame(0, (int) $log->status);
        $this->assertSame('quota', $log->error_kind);
        $this->assertSame('You have hit your usage limit', $log->error_msg);
    }

    public function test_log_callback_rejects_replay_and_unknown_dispatch(): void
    {
        $this->createActiveAccount();
        $dispatchId = $this->dispatch()->json('data.dispatch_id');
        $payload = ['dispatch_id' => $dispatchId, 'status' => 'success'];

        // 首次回调成功
        $this->postJson(self::CALLBACK_URL, $payload)->assertStatus(200);
        // 重放同一 dispatch_id：租约已被 pull 原子消费，拒绝（防重复落日志）
        $this->postJson(self::CALLBACK_URL, $payload)->assertStatus(404);
        $this->assertSame(1, DB::table('app_cmspro_codexproxy_logs')->count());

        // 伪造 dispatch_id 同样拒绝
        $this->postJson(self::CALLBACK_URL, ['dispatch_id' => 'dp-fake', 'status' => 'failed'])
            ->assertStatus(404);
    }

    public function test_log_callback_auth_html_block_page_keeps_account_active(): void
    {
        $account = $this->createActiveAccount();
        $dispatchId = $this->dispatch()->json('data.dispatch_id');

        // 上游 403 风控拦截页（HTML）非凭证失效信号：不得禁用账号（防误杀）
        $this->postJson(self::CALLBACK_URL, [
            'dispatch_id'   => $dispatchId,
            'status'        => 'failed',
            'error_kind'    => 'auth',
            'error_message' => '上游返回 403: <html><head><title>Just a moment...</title></head></html>',
        ])->assertStatus(200);

        // 账号保持可用：状态不变、令牌不清空、不写认证失败痕迹
        $account->refresh();
        $this->assertSame(Account::STATUS_ACTIVE, (int) $account->status);
        $this->assertSame('test-access-token', $account->access_token);
        $this->assertNull($account->auth_failed_at);

        // 失败日志照常落库（error_kind 归类 auth）
        $log = DB::table('app_cmspro_codexproxy_logs')->first();
        $this->assertSame(0, (int) $log->status);
        $this->assertSame('auth', $log->error_kind);
        $this->assertStringContainsString('403', $log->error_msg);
    }

    public function test_log_callback_auth_json_failure_disables_account(): void
    {
        $account = $this->createActiveAccount();
        $dispatchId = $this->dispatch()->json('data.dispatch_id');

        // 真实凭证错误（上游 JSON 响应）：禁用账号等待重新授权（对照组）
        $this->postJson(self::CALLBACK_URL, [
            'dispatch_id'   => $dispatchId,
            'status'        => 'failed',
            'error_kind'    => 'auth',
            'error_message' => '{"detail":"Could not parse your authentication token. Please try signing in again."}',
        ])->assertStatus(200);

        $account->refresh();
        $this->assertSame(Account::STATUS_AUTH_FAILED, (int) $account->status);
        $this->assertNull($account->access_token);
        $this->assertNotNull($account->auth_failed_at);
    }

    public function test_log_callback_rejects_missing_dispatch_id(): void
    {
        $this->postJson(self::CALLBACK_URL, ['status' => 'success'])
            ->assertStatus(400)
            ->assertJsonPath('code', 400);
    }
}
