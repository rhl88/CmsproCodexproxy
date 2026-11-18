<?php

namespace App\Apps\CmsproCodexproxy\Console\Commands;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Services\AccountService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Codex 代理账号定时保活命令
 *
 * 目的：防止 refreshToken 因长期闲置失效。Codex 客户端采用"惰性刷新"
 * （调用前判断过期才刷新），若某账号长期无人调用则永远不会触发刷新，
 * refreshToken 闲置后会被 OpenAI 侧作废（表现为之后所有调用都返回
 * invalid_grant）。本命令每 6 小时主动对所有启用账号执行一次轻量
 * 上游探测，既完成 accessToken 续期，又验证 refreshToken 仍然有效。
 *
 * 行为：
 * - 先恢复已到期的「账号 + 模型」额度记录（autoRecover）
 * - 再对每个启用账号调用 testAccount()：内部会按需刷新令牌并发送
 *   最小 Responses 请求探测上游；探测失败且为 invalid_grant 时，
 *   账号自动置为「登录失效」，避免继续占用调度
 *
 * 该命令可由调度器自动执行（每 6 小时），也可手动执行。
 */
class CodexproxyKeepalive extends Command
{
    /**
     * 命令签名
     *
     * @var string
     */
    protected $signature = 'codexproxy:keepalive';

    /**
     * 命令描述
     *
     * @var string
     */
    protected $description = '刷新 Codex 代理所有启用账号的 accessToken 并探测上游，防止 refreshToken 闲置失效';

    /**
     * 执行命令
     */
    public function handle(): int
    {
        try {
            $service = app(AccountService::class);

            // 1. 恢复已到期的额度记录（账号 + 模型维度）
            $recovered = $service->autoRecover();
            if ($recovered > 0) {
                $this->info("已恢复 {$recovered} 条到期额度记录");
            }

            // 2. 保活所有启用账号
            $accounts = Account::where('status', Account::STATUS_ACTIVE)->get();

            if ($accounts->isEmpty()) {
                $this->info('没有启用状态的账号，无需保活');
                return self::SUCCESS;
            }

            $success = 0;
            $failed = 0;

            foreach ($accounts as $account) {
                $result = $service->testAccount($account);

                if ($result['success']) {
                    $success++;
                    continue;
                }

                $failed++;
                Log::warning('[Codexproxy] 定时保活探测失败', [
                    'account_id' => $account->id,
                    'name'       => $account->name,
                    'error'      => $result['message'],
                ]);
                $this->warn("账号 {$account->name} 保活失败：{$result['message']}");
            }

            $this->info("保活完成：共 {$accounts->count()} 个账号，成功 {$success} 个，失败 {$failed} 个");

            Log::info('[Codexproxy] 定时保活完成', [
                'total'     => $accounts->count(),
                'success'   => $success,
                'failed'    => $failed,
                'recovered' => $recovered,
            ]);

            return $failed > 0 ? self::FAILURE : self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('[Codexproxy] 定时保活异常', [
                'error' => $e->getMessage(),
            ]);
            $this->error('保活异常：' . $e->getMessage());
            return self::FAILURE;
        }
    }
}