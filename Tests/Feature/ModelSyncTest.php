<?php

namespace App\Apps\CmsproCodexproxy\Tests\Feature;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Models\CodexModel;
use App\Apps\CmsproCodexproxy\Services\AccountService;
use App\Apps\CmsproCodexproxy\Services\CodexApiClient;
use App\Apps\CmsproCodexproxy\Services\CodexApiException;
use App\Apps\CmsproCodexproxy\Services\ModelService;
use App\Apps\CmsproCodexproxy\Tests\CodexproxyTestCase;
use Mockery;

/**
 * 模型清单同步（ModelService::refreshModels）测试
 *
 * 覆盖：多账号清单并集、支持账号记录、能力并集、别名与启用状态保留、
 * 清单外自动禁用、单账号失败跳过、无可用账号、上游清单为空、上游异常等分支。
 */
class ModelSyncTest extends CodexproxyTestCase
{
    /**
     * 构造返回固定清单的客户端 mock
     */
    private function clientReturning(array $models): CodexApiClient
    {
        $client = Mockery::mock(CodexApiClient::class);
        $client->shouldReceive('fetchAvailableModels')->andReturn($models);

        return $client;
    }

    /**
     * 构造按账号返回不同清单的客户端 mock
     *
     * @param callable $resolver 入参 (string $accountId)，返回清单数组或抛出异常
     */
    private function clientResolving(callable $resolver): CodexApiClient
    {
        $client = Mockery::mock(CodexApiClient::class);
        $client->shouldReceive('fetchAvailableModels')->andReturnUsing(
            fn (string $token, ?string $accountId) => $resolver($accountId)
        );

        return $client;
    }

    /**
     * 构造返回有效令牌的账号服务 mock（令牌随账号变化，便于校验按账号拉取）
     */
    private function accountService(): AccountService
    {
        $service = Mockery::mock(AccountService::class);
        $service->shouldReceive('getValidAccessToken')->andReturnUsing(
            fn (Account $account) => 'token-' . $account->id
        );

        return $service;
    }

    /**
     * 构造一条上游清单模型
     */
    private function upstreamModel(string $slug, string $name = '', string $capabilities = 'text,vision,tool'): array
    {
        return [
            'model_id'     => $slug,
            'display_name' => $name !== '' ? $name : $slug,
            'capabilities' => $capabilities,
        ];
    }

    public function test_refresh_adds_new_models_and_excludes_internal_ones(): void
    {
        $account = $this->createActiveAccount();
        $service = new ModelService(
            $this->clientReturning([
                $this->upstreamModel('gpt-6-luna', 'GPT-6-Luna'),
                $this->upstreamModel('gpt-reserve', 'GPT-Reserve'),
                $this->upstreamModel('gpt-5.6-luna', 'GPT-5.6-Luna'),
                $this->upstreamModel('codex-auto-review', 'Codex Auto Review'),
            ]),
            $this->accountService()
        );

        $result = $service->refreshModels();

        $this->assertTrue($result['success']);
        $this->assertSame(2, $result['count']);
        $this->assertSame(2, CodexModel::count());
        $this->assertSame(0, CodexModel::whereIn('model_id', ['gpt-reserve', 'codex-auto-review'])->count());
        // 排序按清单顺序 ×10
        $this->assertSame(10, (int) CodexModel::where('model_id', 'gpt-6-luna')->value('sort'));
        $this->assertSame(20, (int) CodexModel::where('model_id', 'gpt-5.6-luna')->value('sort'));
        $this->assertSame(1, (int) CodexModel::where('model_id', 'gpt-5.6-luna')->value('status'));
        // 记录该模型由哪个账号支持（供选号过滤与后台展示）
        $this->assertSame(
            [$account->id],
            CodexModel::where('model_id', 'gpt-6-luna')->first()->supported_account_ids
        );
    }

    public function test_refresh_merges_model_lists_and_capabilities_from_multiple_accounts(): void
    {
        $freeAccount = $this->createActiveAccount(['name' => '免费号', 'account_id' => 'acc_free', 'plan_type' => 'free']);
        $proAccount = $this->createActiveAccount(['name' => '付费号', 'account_id' => 'acc_pro', 'plan_type' => 'pro']);
        $freeId = (int) $freeAccount->id;

        $service = new ModelService(
            $this->clientResolving(function (?string $accountId) use ($freeAccount) {
                // 免费账号清单被上游裁剪，只暴露基础模型
                if ($accountId === $freeAccount->account_id) {
                    return [$this->upstreamModel('gpt-6-luna', 'GPT-6-Luna', 'text')];
                }
                return [
                    $this->upstreamModel('gpt-6-luna', 'GPT-6-Luna', 'text,vision'),
                    $this->upstreamModel('gpt-5.6-luna', 'GPT-5.6-Luna', 'text,tool'),
                ];
            }),
            $this->accountService()
        );

        $result = $service->refreshModels();

        $this->assertTrue($result['success']);
        $this->assertSame(2, CodexModel::count());

        // 两个账号都支持：支持账号按账号 ID 升序记录
        $gpt6 = CodexModel::where('model_id', 'gpt-6-luna')->first();
        $this->assertSame([$freeId, (int) $proAccount->id], $gpt6->supported_account_ids);
        // 同一模型在不同账号下能力声明不同，取并集
        $this->assertSame('text,vision', $gpt6->capabilities);

        // 仅付费账号支持：不会因为免费账号清单里没有而丢失
        $luna = CodexModel::where('model_id', 'gpt-5.6-luna')->first();
        $this->assertSame([(int) $proAccount->id], $luna->supported_account_ids);
    }

    public function test_refresh_preserves_alias_and_disables_offlist_rows(): void
    {
        $this->createActiveAccount();
        CodexModel::create([
            'model_id' => 'gpt-5.6-luna', 'alias' => 'codex-luna', 'display_name' => '旧名称',
            'capabilities' => 'text', 'status' => 0, 'sort' => 5,
        ]);
        CodexModel::create([
            'model_id' => 'gpt-5-codex', 'alias' => 'legacy', 'display_name' => '历史模型',
            'capabilities' => 'text', 'status' => 1, 'sort' => 6,
        ]);

        $service = new ModelService(
            $this->clientReturning([$this->upstreamModel('gpt-5.6-luna', 'GPT-5.6-Luna')]),
            $this->accountService()
        );

        $result = $service->refreshModels();

        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['count']);

        $row = CodexModel::where('model_id', 'gpt-5.6-luna')->first();
        $this->assertSame('codex-luna', $row->alias);
        $this->assertSame(0, (int) $row->status);          // 用户设置的禁用状态保留
        $this->assertSame('GPT-5.6-Luna', $row->display_name);
        $this->assertSame('text,vision,tool', $row->capabilities);

        // 清单外的本地行自动禁用
        $this->assertSame(0, (int) CodexModel::where('model_id', 'gpt-5-codex')->value('status'));
    }

    public function test_refresh_skips_failed_account_and_keeps_offlist_models(): void
    {
        $okAccount = $this->createActiveAccount(['name' => '正常号', 'account_id' => 'acc_ok']);
        $this->createActiveAccount(['name' => '异常号', 'account_id' => 'acc_bad']);

        CodexModel::create([
            'model_id' => 'gpt-5-codex', 'alias' => 'legacy', 'display_name' => '历史模型',
            'capabilities' => 'text', 'status' => 1, 'sort' => 6,
        ]);

        $service = new ModelService(
            $this->clientResolving(function (?string $accountId) use ($okAccount) {
                if ($accountId === $okAccount->account_id) {
                    return [$this->upstreamModel('gpt-6-luna', 'GPT-6-Luna')];
                }
                throw new CodexApiException('上游不可用', 500);
            }),
            $this->accountService()
        );

        $result = $service->refreshModels();

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['count']);
        $this->assertStringContainsString('异常号', $result['message']);
        // 有账号同步失败时不做清单外禁用，避免误伤失败账号的独有模型
        $this->assertSame(1, (int) CodexModel::where('model_id', 'gpt-5-codex')->value('status'));
    }

    public function test_refresh_fails_when_no_available_account(): void
    {
        $service = new ModelService($this->clientReturning([]), $this->accountService());

        $result = $service->refreshModels();

        $this->assertFalse($result['success']);
        $this->assertSame(0, $result['count']);
        $this->assertStringContainsString('没有可用账号', $result['message']);
    }

    public function test_refresh_fails_when_upstream_list_is_empty_after_exclusion(): void
    {
        $this->createActiveAccount();
        $service = new ModelService(
            $this->clientReturning([$this->upstreamModel('gpt-reserve', 'GPT-Reserve')]),
            $this->accountService()
        );

        $result = $service->refreshModels();

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('未返回可用模型', $result['message']);
        $this->assertSame(0, CodexModel::count());
    }

    public function test_refresh_returns_failure_message_when_all_accounts_fail(): void
    {
        $this->createActiveAccount(['name' => '异常号']);
        $client = Mockery::mock(CodexApiClient::class);
        $client->shouldReceive('fetchAvailableModels')->andThrow(new CodexApiException('上游不可用', 500));

        $service = new ModelService($client, $this->accountService());

        $result = $service->refreshModels();

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('上游不可用', $result['message']);
    }
}