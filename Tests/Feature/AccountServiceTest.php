<?php

namespace App\Apps\CmsproCodexproxy\Tests\Feature;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Models\AccountQuota;
use App\Apps\CmsproCodexproxy\Services\AccountService;
use App\Apps\CmsproCodexproxy\Services\CodexApiClient;
use App\Apps\CmsproCodexproxy\Services\CodexApiException;
use App\Apps\CmsproCodexproxy\Tests\CodexproxyTestCase;
use Mockery;

/**
 * 账号服务测试：选号排序、额度耗尽与恢复、令牌续期、状态统计
 */
class AccountServiceTest extends CodexproxyTestCase
{
    /**
     * 构造使用 mock 客户端的账号服务（代理池不启用，保持零依赖）
     */
    private function service(CodexApiClient $client): AccountService
    {
        return new AccountService($client, null);
    }

    /**
     * 构造不期望被调用任何方法的客户端 mock
     */
    private function idleClient(): CodexApiClient
    {
        return Mockery::mock(CodexApiClient::class);
    }

    // ------------------------------------------------------------------
    // 一、选号排序与过滤
    // ------------------------------------------------------------------

    public function test_get_available_account_prefers_higher_priority(): void
    {
        $low = $this->createActiveAccount(['name' => '低优先', 'priority' => 0]);
        $high = $this->createActiveAccount(['name' => '高优先', 'priority' => 5]);

        $account = $this->service($this->idleClient())->getAvailableAccount();

        $this->assertNotNull($account);
        $this->assertSame($high->id, $account->id);
        $this->assertNotSame($low->id, $account->id);
    }

    public function test_get_available_account_prefers_lower_call_count(): void
    {
        // 同为 0 优先级：id 小的 call_count 反而更大，用于验证排序确实按 call_count
        $busy = $this->createActiveAccount(['name' => '繁忙', 'priority' => 0, 'call_count' => 9]);
        $idle = $this->createActiveAccount(['name' => '空闲', 'priority' => 0, 'call_count' => 1]);

        $account = $this->service($this->idleClient())->getAvailableAccount();

        $this->assertNotNull($account);
        $this->assertSame($idle->id, $account->id);
        $this->assertNotSame($busy->id, $account->id);
    }

    public function test_get_available_account_excludes_given_ids(): void
    {
        $first = $this->createActiveAccount(['name' => '账号一']);
        $second = $this->createActiveAccount(['name' => '账号二']);

        $account = $this->service($this->idleClient())->getAvailableAccount([$first->id]);

        $this->assertNotNull($account);
        $this->assertSame($second->id, $account->id);
    }

    public function test_get_available_account_returns_null_when_all_excluded(): void
    {
        $only = $this->createActiveAccount();

        $account = $this->service($this->idleClient())->getAvailableAccount([$only->id]);

        $this->assertNull($account);
    }

    public function test_get_available_account_returns_null_when_no_active_account(): void
    {
        $this->createActiveAccount(['status' => Account::STATUS_DISABLED]);

        $this->assertNull($this->service($this->idleClient())->getAvailableAccount());
    }

    public function test_get_available_account_excludes_account_with_exhausted_model(): void
    {
        $account = $this->createActiveAccount();
        AccountQuota::create([
            'account_id'   => $account->id,
            'model_id'     => 'gpt-5-codex',
            'exhausted_at' => now()->addHour()->format('Y-m-d H:i:s'),
        ]);

        $service = $this->service($this->idleClient());

        // 同一账号在已耗尽模型下被排除，但其他模型仍可用
        $this->assertNull($service->getAvailableAccount([], 'gpt-5-codex'));
        $this->assertNotNull($service->getAvailableAccount([], 'gpt-5.5'));
    }

    public function test_get_available_account_ids_returns_all_candidates_in_order(): void
    {
        $low = $this->createActiveAccount(['priority' => 0, 'call_count' => 0]);
        $high = $this->createActiveAccount(['priority' => 8, 'call_count' => 0]);

        $ids = $this->service($this->idleClient())->getAvailableAccountIds();

        $this->assertSame([$high->id, $low->id], $ids);
    }

    // ------------------------------------------------------------------
    // 二、额度耗尽与自动恢复
    // ------------------------------------------------------------------

    public function test_mark_exhausted_creates_quota_record(): void
    {
        $account = $this->createActiveAccount();

        $this->service($this->idleClient())->markExhausted($account, 'gpt-5-codex', null, 120);

        $this->assertDatabaseHas('app_cmspro_codexproxy_account_quota', [
            'account_id' => $account->id,
            'model_id'   => 'gpt-5-codex',
        ]);
        // 账号本身状态不变，仅该「账号 + 模型」组合受限
        $account->refresh();
        $this->assertSame(Account::STATUS_ACTIVE, $account->status);
    }

    public function test_mark_exhausted_updates_existing_quota_record(): void
    {
        $account = $this->createActiveAccount();

        $service = $this->service($this->idleClient());
        $service->markExhausted($account, 'gpt-5-codex', null, 60);
        $service->markExhausted($account, 'gpt-5-codex', null, 3600);

        $this->assertSame(1, AccountQuota::where('account_id', $account->id)->count());
        $quota = AccountQuota::where('account_id', $account->id)->first();
        $this->assertEqualsWithDelta(
            time() + 3600,
            strtotime((string) $quota->exhausted_at),
            5
        );
    }

    public function test_auto_recover_deletes_expired_quota_and_restores_account(): void
    {
        $account = $this->createActiveAccount();
        AccountQuota::create([
            'account_id'   => $account->id,
            'model_id'     => 'gpt-5-codex',
            'exhausted_at' => now()->subMinute()->format('Y-m-d H:i:s'),
        ]);

        $picked = $this->service($this->idleClient())->getAvailableAccount([], 'gpt-5-codex');

        $this->assertNotNull($picked);
        $this->assertSame($account->id, $picked->id);
        $this->assertSame(0, AccountQuota::count());
    }

    public function test_auto_recover_keeps_unexpired_quota(): void
    {
        $account = $this->createActiveAccount();
        AccountQuota::create([
            'account_id'   => $account->id,
            'model_id'     => 'gpt-5-codex',
            'exhausted_at' => now()->addHour()->format('Y-m-d H:i:s'),
        ]);

        $this->assertSame(0, $this->service($this->idleClient())->autoRecover());
        $this->assertSame(1, AccountQuota::count());
    }

    // ------------------------------------------------------------------
    // 三、恢复时刻解析
    // ------------------------------------------------------------------

    public function test_parse_recover_at_prefers_resets_in_seconds(): void
    {
        $result = $this->service($this->idleClient())->parseRecoverAt('in 3 hours', 120);

        $this->assertEqualsWithDelta(time() + 120, $result->getTimestamp(), 5);
    }

    public function test_parse_recover_at_parses_hour_minute_shorthand(): void
    {
        $result = $this->service($this->idleClient())
            ->parseRecoverAt('Rate limit reached, try again in 3h 20m');

        $this->assertEqualsWithDelta(time() + 3 * 3600 + 20 * 60, $result->getTimestamp(), 5);
    }

    public function test_parse_recover_at_parses_bare_minutes(): void
    {
        $result = $this->service($this->idleClient())->parseRecoverAt('Please retry in 45m');

        $this->assertEqualsWithDelta(time() + 45 * 60, $result->getTimestamp(), 5);
    }

    public function test_parse_recover_at_parses_full_word_units(): void
    {
        $service = $this->service($this->idleClient());

        $minutes = $service->parseRecoverAt('Try again in 200 minutes');
        $hours = $service->parseRecoverAt('Try again in 3 hours');

        $this->assertEqualsWithDelta(time() + 200 * 60, $minutes->getTimestamp(), 5);
        $this->assertEqualsWithDelta(time() + 3 * 3600, $hours->getTimestamp(), 5);
    }

    public function test_parse_recover_at_falls_back_to_config_hours(): void
    {
        $hours = (int) config('apps.cmspro.codexproxy.auto_recover_hours', 24);

        $result = $this->service($this->idleClient())->parseRecoverAt('unknown reason');

        $this->assertEqualsWithDelta(time() + $hours * 3600, $result->getTimestamp(), 5);
    }

    // ------------------------------------------------------------------
    // 四、令牌续期（getValidAccessToken）
    // ------------------------------------------------------------------

    public function test_get_valid_access_token_reuses_fresh_token(): void
    {
        $account = $this->createActiveAccount();
        $client = Mockery::mock(CodexApiClient::class);
        $client->shouldNotReceive('refreshAccessToken');

        $token = $this->service($client)->getValidAccessToken($account);

        $this->assertSame('test-access-token', $token);
    }

    public function test_get_valid_access_token_refreshes_expired_token_and_persists_rotation(): void
    {
        $account = $this->createActiveAccount([
            'access_token'     => 'expired-access-token',
            'refresh_token'    => 'old-refresh-token',
            'token_expires_at' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
        ]);

        $client = Mockery::mock(CodexApiClient::class);
        $client->shouldReceive('refreshAccessToken')
            ->once()
            ->with('old-refresh-token')
            ->andReturn([
                'access_token'  => 'new-access-token',
                'expires_at'    => time() + 3600,
                'refresh_token' => 'rotated-refresh-token',
            ]);

        $token = $this->service($client)->getValidAccessToken($account);

        $this->assertSame('new-access-token', $token);

        $account->refresh();
        $this->assertSame('new-access-token', $account->access_token);
        $this->assertSame('rotated-refresh-token', $account->refresh_token);
        $this->assertEqualsWithDelta(time() + 3600, $account->token_expires_at->getTimestamp(), 5);
    }

    public function test_get_valid_access_token_keeps_old_refresh_token_when_not_rotated(): void
    {
        $account = $this->createActiveAccount([
            'access_token'     => 'expired-access-token',
            'refresh_token'    => 'stable-refresh-token',
            'token_expires_at' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
        ]);

        $client = Mockery::mock(CodexApiClient::class);
        $client->shouldReceive('refreshAccessToken')
            ->once()
            ->andReturn([
                'access_token' => 'new-access-token',
                'expires_at'   => time() + 3600,
            ]);

        $this->service($client)->getValidAccessToken($account);

        $account->refresh();
        $this->assertSame('stable-refresh-token', $account->refresh_token);
    }

    public function test_get_valid_access_token_syncs_account_meta_from_id_token(): void
    {
        $account = $this->createActiveAccount([
            'access_token'     => 'expired-access-token',
            'email'            => '',
            'account_id'       => '',
            'plan_type'        => '',
            'token_expires_at' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
        ]);

        $client = Mockery::mock(CodexApiClient::class);
        $client->shouldReceive('refreshAccessToken')->once()->andReturn([
            'access_token' => 'new-access-token',
            'expires_at'   => time() + 3600,
            'id_token'     => 'header.payload.signature',
        ]);
        $client->shouldReceive('parseIdToken')->once()->with('header.payload.signature')->andReturn([
            'email'      => 'synced@example.com',
            'account_id' => 'acc_synced',
            'plan_type'  => 'pro',
        ]);

        $this->service($client)->getValidAccessToken($account);

        $account->refresh();
        $this->assertSame('synced@example.com', $account->email);
        $this->assertSame('acc_synced', $account->account_id);
        $this->assertSame('pro', $account->plan_type);
    }

    public function test_get_valid_access_token_marks_auth_failed_when_refresh_token_invalid(): void
    {
        $account = $this->createActiveAccount([
            'access_token'     => 'expired-access-token',
            'token_expires_at' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
        ]);

        $client = Mockery::mock(CodexApiClient::class);
        $client->shouldReceive('refreshAccessToken')->once()->andThrow(
            new CodexApiException('refresh_token 已失效', 400, '{"error":"invalid_grant"}')
        );

        $caught = null;
        try {
            $this->service($client)->getValidAccessToken($account);
        } catch (CodexApiException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, '应当向上抛出刷新异常');
        $account->refresh();
        $this->assertSame(Account::STATUS_AUTH_FAILED, $account->status);
        $this->assertNull($account->access_token);
        $this->assertNotNull($account->auth_failed_at);
    }

    public function test_get_valid_access_token_throws_when_refresh_token_missing(): void
    {
        $account = $this->createActiveAccount([
            'refresh_token'    => null,
            'token_expires_at' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
        ]);

        $client = Mockery::mock(CodexApiClient::class);
        $client->shouldNotReceive('refreshAccessToken');

        $caught = null;
        try {
            $this->service($client)->getValidAccessToken($account);
        } catch (CodexApiException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, '缺少 refresh_token 时应当抛出异常');
        $this->assertStringContainsString('refresh_token', $caught->getMessage());
    }

    public function test_mark_auth_failed_clears_token_and_sets_status(): void
    {
        $account = $this->createActiveAccount();

        $this->service($this->idleClient())->markAuthFailed($account, 'invalid_grant');

        $account->refresh();
        $this->assertSame(Account::STATUS_AUTH_FAILED, $account->status);
        $this->assertNull($account->access_token);
        $this->assertNull($account->token_expires_at);
        $this->assertSame('invalid_grant', $account->last_error);
    }

    public function test_mark_auth_failed_without_reason_writes_empty_error(): void
    {
        $account = $this->createActiveAccount();

        // last_error 列为 NOT NULL DEFAULT ''：未携带原因时必须写空串，禁止写 null
        $this->service($this->idleClient())->markAuthFailed($account);

        $account->refresh();
        $this->assertSame(Account::STATUS_AUTH_FAILED, $account->status);
        $this->assertSame('', (string) $account->last_error, '未携带原因时 last_error 应为空串（列 NOT NULL）');
    }

    public function test_mark_auth_recovered_restores_active_and_clears_error(): void
    {
        $account = $this->createActiveAccount();
        $this->service($this->idleClient())->markAuthFailed($account, 'invalid_grant');

        $this->service($this->idleClient())->markAuthRecovered($account);

        $account->refresh();
        $this->assertSame(Account::STATUS_ACTIVE, $account->status);
        // last_error 列为 NOT NULL DEFAULT ''：恢复时必须清为空串，禁止写 null
        $this->assertSame('', (string) $account->last_error, '恢复后 last_error 应清为空串（列 NOT NULL）');
        $this->assertNotNull($account->auth_time);
    }

    // ------------------------------------------------------------------
    // 五、使用统计与状态统计
    // ------------------------------------------------------------------

    public function test_update_last_used_increments_call_count(): void
    {
        $account = $this->createActiveAccount(['call_count' => 3]);

        $this->service($this->idleClient())->updateLastUsed($account);

        $account->refresh();
        $this->assertSame(4, (int) $account->call_count);
        $this->assertNotNull($account->last_used_at);
    }

    public function test_get_status_statistics_counts_each_status(): void
    {
        $exhausted = $this->createActiveAccount(['name' => '额度耗尽']);
        $this->createActiveAccount(['name' => '正常账号']);
        $this->createActiveAccount(['name' => '已禁用', 'status' => Account::STATUS_DISABLED]);
        $this->createActiveAccount(['name' => '登录失效', 'status' => Account::STATUS_AUTH_FAILED]);
        AccountQuota::create([
            'account_id'   => $exhausted->id,
            'model_id'     => 'gpt-5-codex',
            'exhausted_at' => now()->addHour()->format('Y-m-d H:i:s'),
        ]);

        $statistics = $this->service($this->idleClient())->getStatusStatistics();

        $this->assertSame(2, $statistics['active']);
        $this->assertSame(1, $statistics['exhausted']);
        $this->assertSame(1, $statistics['disabled']);
        $this->assertSame(1, $statistics['auth_failed']);
        $this->assertSame(4, $statistics['total']);
    }
}