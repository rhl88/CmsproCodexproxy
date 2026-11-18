<?php

namespace App\Apps\CmsproCodexproxy\Tests\Feature;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Services\AccountService;
use App\Apps\CmsproCodexproxy\Services\CodexApiClient;
use App\Apps\CmsproCodexproxy\Services\CodexApiException;
use App\Apps\CmsproCodexproxy\Tests\CodexproxyTestCase;
use Illuminate\Support\Carbon;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 账号用量同步（AccountService::refreshUsage）测试
 *
 * 覆盖：用量快照落库、套餐类型同步、窗口/Credits/附加限额归一化、
 * 上游异常不落库、refresh_token 失效标记认证失败、套餐映射。
 */
class UsageSyncTest extends CodexproxyTestCase
{
    /**
     * 构造返回固定用量结构的客户端 mock
     */
    private function clientReturning(array $usage): CodexApiClient
    {
        $client = Mockery::mock(CodexApiClient::class);
        $client->shouldReceive('fetchUsage')->andReturn($usage);

        return $client;
    }

    /**
     * 构造一个真实的账号服务（令牌未过期，不会触发上游续期）
     */
    private function service(CodexApiClient $client): AccountService
    {
        return new AccountService($client, null);
    }

    /**
     * 构造一份完整的上游用量响应（含主/次窗口、Credits、手动重置次数、附加限额）
     */
    private function upstreamUsage(): array
    {
        $primaryResetAt = 1792310400;
        $secondaryResetAt = '2026-10-20T12:00:00Z';

        return [
            'plan_type' => 'plus',
            'email'     => 'tester@example.com',
            'rate_limit' => [
                'allowed'       => true,
                'limit_reached' => false,
                'primary_window' => [
                    'used_percent'         => 42.6,
                    'limit_window_seconds' => 18000,
                    'reset_after_seconds'  => 3600,
                    'reset_at'             => $primaryResetAt,
                ],
                'secondary_window' => [
                    'used_percent'         => 88,
                    'limit_window_seconds' => 604800,
                    'reset_after_seconds'  => 432000,
                    'reset_at'             => $secondaryResetAt,
                ],
            ],
            'credits' => [
                'has_credits'           => true,
                'unlimited'             => false,
                'overage_limit_reached' => false,
                'balance'               => 12.5,
                'approx_local_messages' => 100,
                'approx_cloud_messages' => 200,
            ],
            'rate_limit_reset_credits' => [
                'available_count'            => 2,
                'applicable_available_count' => 1,
            ],
            'additional_rate_limits' => [
                [
                    'name'         => 'GPT-6 Pro',
                    'allowed'      => true,
                    'limit_reached' => false,
                    'primary_window' => [
                        'used_percent'         => 10,
                        'limit_window_seconds' => 2592000,
                        'reset_after_seconds'  => 1209600,
                    ],
                ],
            ],
        ];
    }

    public function test_refresh_usage_persists_snapshot_and_syncs_plan_type(): void
    {
        // 本地套餐故意写成 free，验证上游更权威的 plan_type 会覆盖本地值
        $account = $this->createActiveAccount(['plan_type' => 'free']);
        $service = $this->service($this->clientReturning($this->upstreamUsage()));

        $result = $service->refreshUsage($account);

        $this->assertTrue($result['success']);
        $this->assertSame('Plus（$20/月）', $result['usage']['plan_name']);
        $this->assertStringContainsString('7 天周期', $result['usage']['reset_rule']);

        $account->refresh();
        $this->assertSame('plus', $account->plan_type);
        $this->assertNotNull($account->usage_updated_at);
        $this->assertSame('plus', $account->usage_snapshot['plan_type']);
        $this->assertSame('tester@example.com', $account->usage_snapshot['email']);
        $this->assertTrue($account->usage_snapshot['allowed']);
        $this->assertFalse($account->usage_snapshot['limit_reached']);
    }

    public function test_refresh_usage_normalizes_windows_credits_and_limits(): void
    {
        $primaryResetAt = 1792310400;
        $secondaryResetAt = '2026-10-20T12:00:00Z';
        $account = $this->createActiveAccount();
        $service = $this->service($this->clientReturning($this->upstreamUsage()));

        $result = $service->refreshUsage($account);
        $usage = $result['usage'];

        // 主窗口：百分比四舍五入、周期转中文、reset_at 按 unix 时间戳解析
        $primary = $usage['primary_window'];
        $this->assertSame(43, $primary['used_percent']);
        $this->assertSame('5 小时', $primary['window_label']);
        $this->assertSame(3600, $primary['reset_after_seconds']);
        $this->assertSame(date('Y-m-d H:i:s', $primaryResetAt), $primary['reset_at']);

        // 次级窗口：ISO 8601 字符串转 Y-m-d H:i:s
        $secondary = $usage['secondary_window'];
        $this->assertSame(88, $secondary['used_percent']);
        $this->assertSame('7 天', $secondary['window_label']);
        $this->assertSame(Carbon::parse($secondaryResetAt)->format('Y-m-d H:i:s'), $secondary['reset_at']);

        // Credits 与手动重置次数
        $this->assertTrue($usage['credits']['has_credits']);
        $this->assertSame(12.5, $usage['credits']['balance']);
        $this->assertSame(2, $usage['reset_credits']['available_count']);
        $this->assertSame(1, $usage['reset_credits']['applicable_available_count']);

        // 附加限额（Pro 专属模型等）：30 天窗口
        $this->assertCount(1, $usage['additional_rate_limits']);
        $this->assertSame('GPT-6 Pro', $usage['additional_rate_limits'][0]['name']);
        $this->assertSame('30 天（约 1 个月）', $usage['additional_rate_limits'][0]['primary_window']['window_label']);
    }

    public function test_refresh_usage_returns_failure_without_persisting_on_upstream_exception(): void
    {
        $account = $this->createActiveAccount();
        $client = Mockery::mock(CodexApiClient::class);
        $client->shouldReceive('fetchUsage')->andThrow(new CodexApiException('上游不可用', 500));

        $result = $this->service($client)->refreshUsage($account);

        $this->assertFalse($result['success']);
        $this->assertNull($result['usage']);

        $account->refresh();
        $this->assertNull($account->usage_snapshot);
        $this->assertNull($account->usage_updated_at);
        $this->assertSame(Account::STATUS_ACTIVE, $account->status);
    }

    public function test_refresh_usage_marks_auth_failed_on_invalid_grant(): void
    {
        $account = $this->createActiveAccount();
        $client = Mockery::mock(CodexApiClient::class);
        $client->shouldReceive('fetchUsage')->andThrow(
            new CodexApiException('refresh_token 已失效', 400, '{"error":"invalid_grant"}')
        );

        $result = $this->service($client)->refreshUsage($account);

        $this->assertFalse($result['success']);

        $account->refresh();
        $this->assertSame(Account::STATUS_AUTH_FAILED, $account->status);
        $this->assertSame('refresh_token 已失效', $account->last_error);
        $this->assertNull($account->usage_snapshot);
    }

    /**
     * 覆盖各套餐类型（含上游带前后缀的取值）到规则键的映射
     */
    #[DataProvider('planProvider')]
    public function test_describe_plan_resolves_plan_key(string $planType, string $expectedKey): void
    {
        $service = $this->service(Mockery::mock(CodexApiClient::class));

        $this->assertSame($expectedKey, $service->describePlan($planType)['key']);
    }

    public static function planProvider(): array
    {
        return [
            '免费版'         => ['free', 'free'],
            '聊天登录Plus'   => ['chatgpt_plus', 'plus'],
            'Pro'            => ['pro', 'pro'],
            '团队高级版'     => ['business_premium', 'business'],
            'Team'           => ['chatgpt_team', 'team'],
            '企业版'         => ['enterprise', 'enterprise'],
            '教育版'         => ['edu', 'edu'],
            'Go'             => ['go', 'go'],
            '未知套餐'       => ['unknown_plan', 'default'],
            '空值'           => ['', 'default'],
        ];
    }
}