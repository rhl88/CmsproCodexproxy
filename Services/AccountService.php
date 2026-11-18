<?php

namespace App\Apps\CmsproCodexproxy\Services;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Models\AccountQuota;
use App\Apps\CmsproCodexproxy\Models\CodexModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Codex 账号管理服务
 *
 * 职责：选号（轮询）、OAuth 令牌续期与单飞、额度耗尽切换、自动恢复
 *
 * 额度耗尽按「账号 + 模型」维度管理：
 * - A 账号的 gpt-5.6-luna 耗尽 → A 账号仍可使用其他模型
 * - 耗尽记录存于 account_quota 表，不修改账号本身 status
 * - 账号 status 仅用于：启用(1)/禁用(0)/额度耗尽(2)/认证失败(3)
 *
 * 与 CmsproClineproxy 的差异：Codex 走标准 OAuth2 refresh_token 流程，
 * 且上游响应会明确返回 resets_in_seconds，故恢复时刻可精确到秒。
 */
class AccountService
{
    /**
     * 套餐类型 → 中文套餐名（用于后台按订阅类型展示用量）
     */
    protected const PLAN_NAMES = [
        'default'    => '未知套餐',
        'free'       => 'Free 免费版',
        'go'         => 'Go',
        'plus'       => 'Plus（$20/月）',
        'pro'        => 'Pro（$100 / $200 / $500）',
        'business'   => 'Business 团队版',
        'team'       => 'Team 团队版',
        'enterprise' => 'Enterprise 企业版',
        'edu'        => 'Edu 教育版',
    ];

    /**
     * 套餐类型 → 用量重置规则说明（依据官方各套餐重置策略整理）
     */
    protected const PLAN_RESET_RULES = [
        'default'    => '用量重置规则由账号套餐决定。',
        'free'       => 'Codex/Work 用量按月自动重置（首次调用起算）；不支持付费手动重置；高级消息按月、语音/图像按日重置。',
        'go'         => 'Codex/Work 用量按 7 天周期自动重置；支持付费手动重置（清空周累计并重置周期起点）；普通消息为小时滚动窗口。',
        'plus'       => 'Codex/Work 用量按 7 天周期自动重置 + 5 小时滚动窗口；支持付费手动重置（仅清空周累计，5 小时窗口不清零）。',
        'pro'        => 'Codex/Work 用量按 7 天周期自动重置 + 5 小时滚动窗口，支持付费手动重置（5 小时窗口不清零）；Pro 专属模型额度按周重置。',
        'business'   => 'Codex/Work 用量按 7 天周期自动重置，支持付费手动重置；GPT-6 Pro / GPT5.6 Sol Pro 消息额度按团队共享池重置（Standard 按月、Premium 按周），不可手动重置。',
        'team'       => 'Codex/Work 用量按 7 天周期自动重置，支持付费手动重置；高级模型消息额度按团队共享池重置，不可手动重置。',
        'enterprise' => 'Codex/Work 消耗 Credit 点数，不自动重置；管理员可配置自定义周期（默认 UTC 每月 1 号）；用户端无付费手动重置。',
        'edu'        => '同企业版：消耗 Credit 点数，由管理员配置周期，不自动重置。',
    ];

    protected CodexApiClient $client;

    /**
     * 延迟解析的代理池实例
     *
     * proxy_enabled=false（默认）时保持 null，不触碰 ProxyIpPoolService，
     * 使账号层在未启用代理时零依赖。
     */
    protected ?ProxyIpPoolService $proxyPoolInstance = null;

    public function __construct(CodexApiClient $client, ?ProxyIpPoolService $proxyPool = null)
    {
        $this->client = $client;
        $this->proxyPoolInstance = $proxyPool;
    }

    /**
     * 获取代理池服务（仅代理启用时才实例化）
     */
    protected function proxyPool(): ?ProxyIpPoolService
    {
        if (!config('apps.cmspro.codexproxy.proxy_enabled', false)) {
            return null;
        }

        return $this->proxyPoolInstance ??= app(ProxyIpPoolService::class);
    }

    /**
     * 获取一个可用账号
     *
     * 排序规则：未绑定出口优先 → 今日活跃度优先 → priority DESC → call_count ASC → id ASC
     * - 未绑定出口的账号优先（先把空闲出口铺满，账号均匀分布）
     * - 今天未使用过的账号优先（保持账号轮流活跃，防闲置风控）
     * - priority 高的优先（人工指定优先使用）
     * - 同优先级下按 call_count 升序轮询（负载均衡）
     *
     * 调用前自动触发额度耗尽的恢复检查。
     *
     * @param array $excludeIds 需排除的账号 ID（故障转移时跳过已试账号）
     * @param string|null $modelId 真实模型 ID（用于排除该模型已耗尽的账号）
     */
    public function getAvailableAccount(array $excludeIds = [], ?string $modelId = null): ?Account
    {
        $this->autoRecover();

        $query = Account::where('status', Account::STATUS_ACTIVE);
        if (!empty($excludeIds)) {
            $query->whereNotIn('id', $excludeIds);
        }

        // 排除该 model 已额度耗尽的账号（按「账号 + 模型」维度）
        if ($modelId) {
            $exhaustedAccountIds = AccountQuota::where('model_id', $modelId)
                ->pluck('account_id')
                ->toArray();
            if (!empty($exhaustedAccountIds)) {
                $query->whereNotIn('id', $exhaustedAccountIds);
            }

            // 只挑选支持该模型的账号（上游按套餐裁剪清单，不支持的账号会被拒绝）
            $supportedIds = $this->getModelSupportedAccountIds($modelId);
            if ($supportedIds !== null) {
                $query->whereIn('id', $supportedIds);
            }
        }

        // 今日活跃度优先：当天 0 点起尚未使用过的账号排在前面，
        // 保证请求量少时也能让每个账号轮流活跃，避免长期闲置被风控。
        $todayStart = now()->startOfDay()->format('Y-m-d H:i:s');

        // 未绑定出口的账号优先：被出口（代理 IP 或本地直连）占用的账号排到后面，
        // 让空闲账号优先去占用空闲出口，把并发载量铺满。
        $occupiedIds = $this->proxyPool()?->getOccupiedAccountIds() ?? [];
        // 空集合用 0 占位，避免 IN () 语法错误（0 恒不存在，全部账号排前面）
        $occupiedSql = empty($occupiedIds) ? [0] : array_map('intval', $occupiedIds);

        return $query
            ->orderByRaw('CASE WHEN id IN (' . implode(',', $occupiedSql) . ') THEN 1 ELSE 0 END')
            ->orderByRaw('CASE WHEN last_used_at IS NULL OR last_used_at < ? THEN 0 ELSE 1 END', [$todayStart])
            ->orderBy('priority', 'desc')
            ->orderBy('call_count', 'asc')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->first();
    }

    /**
     * 获取所有可用候选账号 ID（供「按出口调度」的一体化分配使用）
     *
     * 与 getAvailableAccount 共用过滤条件（自动恢复、启用状态、故障转移排除、
     * 模型额度耗尽排除），但返回整个可用集合，让 ProxyIpPoolService 在单个锁内
     * 完成「铺满空闲出口 → 已绑定账号分摊」的分配。
     *
     * @param array $excludeIds 需排除的账号 ID
     * @param string|null $modelId 真实模型 ID
     * @return int[] 候选账号 ID 列表
     */
    public function getAvailableAccountIds(array $excludeIds = [], ?string $modelId = null): array
    {
        $this->autoRecover();

        $query = Account::where('status', Account::STATUS_ACTIVE);
        if (!empty($excludeIds)) {
            $query->whereNotIn('id', $excludeIds);
        }

        if ($modelId) {
            $exhaustedAccountIds = AccountQuota::where('model_id', $modelId)
                ->pluck('account_id')
                ->toArray();
            if (!empty($exhaustedAccountIds)) {
                $query->whereNotIn('id', $exhaustedAccountIds);
            }

            // 只挑选支持该模型的账号（上游按套餐裁剪清单，不支持的账号会被拒绝）
            $supportedIds = $this->getModelSupportedAccountIds($modelId);
            if ($supportedIds !== null) {
                $query->whereIn('id', $supportedIds);
            }
        }

        return $query
            ->orderBy('priority', 'desc')
            ->orderBy('call_count', 'asc')
            ->orderBy('id', 'asc')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * 查询支持指定模型的账号 ID 集合
     *
     * 上游按账号套餐裁剪模型清单，本地 models 表记录每个模型由哪些账号同步而来。
     * 未记录支持关系（字段为空）时返回 null，表示不限制，避免历史数据或
     * 未同步的场景导致模型完全选不到账号。
     *
     * @param string $modelId 真实模型 ID
     * @return int[]|null 支持该模型的账号 ID 列表；null 表示不限制
     */
    protected function getModelSupportedAccountIds(string $modelId): ?array
    {
        $ids = CodexModel::where('model_id', $modelId)->value('supported_account_ids');
        if (!is_array($ids) || $ids === []) {
            return null;
        }

        return array_map('intval', $ids);
    }

    /**
     * 获取账号的有效 access_token（过期自动刷新并持久化到 DB）
     *
     * Codex 使用 refresh_token 轮换：每次刷新返回新的 refresh_token，旧值立即失效，
     * 必须持久化保存，否则下次刷新会报 invalid_grant / refresh_token_reused。
     *
     * 单飞（single-flight）：并发请求同时刷新会造成令牌竞争并使旧 refresh_token
     * 提前失效，故用框架 Cache 锁串行化；未获锁的请求轮询等待持锁者的写回结果。
     *
     * @throws CodexApiException
     */
    public function getValidAccessToken(Account $account): string
    {
        $advance = (int) config('apps.cmspro.codexproxy.token_refresh_ahead', 300);

        if ($this->hasFreshToken($account, $advance)) {
            return (string) $account->access_token;
        }

        $lock = Cache::lock('codexproxy:refresh:' . $account->id, 30);
        $acquired = $lock->get();

        if (!$acquired) {
            // 未获锁：等待持锁请求完成刷新，复用其结果（避免重复刷新导致轮换冲突）
            $token = $this->waitForRefreshedToken($account, $advance, 15);
            if ($token !== null) {
                return $token;
            }
        }

        try {
            // 双重检查：等待期间可能已被其他请求刷新
            $account->refresh();
            if ($this->hasFreshToken($account, $advance)) {
                return (string) $account->access_token;
            }

            return $this->doRefresh($account);
        } finally {
            // 仅在真正持锁时释放，避免释放他人锁抛异常
            if ($acquired) {
                $lock->release();
            }
        }
    }

    /**
     * 判断账号当前 access_token 是否仍在有效期内（含提前量）
     */
    protected function hasFreshToken(Account $account, int $advanceSeconds): bool
    {
        if (empty($account->access_token) || empty($account->token_expires_at)) {
            return false;
        }

        return $account->token_expires_at->getTimestamp() > time() + $advanceSeconds;
    }

    /**
     * 轮询等待持锁者刷新后的新令牌
     *
     * @return string|null 等到有效令牌返回 token，超时返回 null
     */
    protected function waitForRefreshedToken(Account $account, int $advanceSeconds, int $timeoutSeconds): ?string
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (microtime(true) < $deadline) {
            usleep(200000); // 200ms 轮询一次
            $account->refresh();
            if ($this->hasFreshToken($account, $advanceSeconds)) {
                return (string) $account->access_token;
            }
        }

        return null;
    }

    /**
     * 执行令牌刷新并原子写回
     *
     * 写回使用「数据库事务 + lockForUpdate + 模型实例 save」：
     * - 事务与行锁避免并发覆盖轮换后的 refresh_token；
     * - 必须走模型实例（而非 Query Builder），否则 encrypted cast 不会生效。
     *
     * @throws CodexApiException
     */
    protected function doRefresh(Account $account): string
    {
        if (empty($account->refresh_token)) {
            throw new CodexApiException('账号缺少 refresh_token，无法刷新令牌', 401);
        }

        try {
            $result = $this->client->refreshAccessToken($account->refresh_token);
        } catch (CodexApiException $e) {
            // refresh_token 已失效：标记登录失效，等待重新授权
            if ($e->isInvalidGrant()) {
                $this->markAuthFailed($account, $e->getMessage());
            }
            throw $e;
        }

        $updateData = [
            'access_token'     => $result['access_token'],
            'token_expires_at' => date('Y-m-d H:i:s', $result['expires_at']),
        ];

        // 持久化轮换后的新 refresh_token（关键：旧值已失效）
        if (!empty($result['refresh_token'])) {
            $updateData['refresh_token'] = $result['refresh_token'];
        }

        // id_token 携带账号元信息（邮箱/账号ID/套餐），刷新时顺带同步，便于后台展示
        if (!empty($result['id_token'])) {
            $updateData['id_token'] = $result['id_token'];
            $claims = $this->client->parseIdToken($result['id_token']);
            if (!empty($claims['email'])) {
                $updateData['email'] = $claims['email'];
            }
            if (!empty($claims['account_id'])) {
                $updateData['account_id'] = $claims['account_id'];
            }
            if (!empty($claims['plan_type'])) {
                $updateData['plan_type'] = $claims['plan_type'];
            }
        }

        DB::transaction(function () use ($account, $updateData) {
            $fresh = Account::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $fresh->fill($updateData)->save();
        });

        $account->refresh();

        Log::info('[Codexproxy] 账号令牌刷新成功', [
            'account_id' => $account->id,
            'name'       => $account->name,
            'expires_at' => $updateData['token_expires_at'],
        ]);

        return (string) $result['access_token'];
    }

    /**
     * 标记「账号 + 模型」额度耗尽
     *
     * 按「账号 + 模型」维度记录，不影响该账号使用其他模型。
     * exhausted_at 记录「可恢复时刻」。
     *
     * @param Account $account 账号
     * @param string $modelId 真实模型 ID（如 gpt-5.6-luna）
     * @param string|null $reason 上游错误原因
     * @param int|null $resetsInSeconds 上游给出的重置秒数（Codex 常见）
     */
    public function markExhausted(Account $account, string $modelId, ?string $reason = null, ?int $resetsInSeconds = null): void
    {
        $recoverAt = $this->parseRecoverAt($reason, $resetsInSeconds);

        AccountQuota::updateOrCreate(
            ['account_id' => $account->id, 'model_id' => $modelId],
            ['exhausted_at' => $recoverAt->format('Y-m-d H:i:s')]
        );

        // 账号+模型耗尽：同步释放其占用的出口（出口不浪费，可分配给其他账号）
        $this->proxyPool()?->release($account);

        Log::warning('[Codexproxy] 账号+模型额度耗尽', [
            'account_id' => $account->id,
            'name'       => $account->name,
            'model_id'   => $modelId,
            'recover_at' => $recoverAt->format('Y-m-d H:i:s'),
            'reason'     => $reason,
        ]);
    }

    /**
     * 解析额度恢复时刻
     *
     * 优先级：
     * 1. 上游明确给出的 resets_in_seconds（精确到秒）；
     * 2. 错误文案中的「in Xh Ym / in Nm / in N minutes|hours」；
     * 3. 回退配置 auto_recover_hours（默认 24 小时）。
     */
    public function parseRecoverAt(?string $reason = null, ?int $resetsInSeconds = null): \DateTimeImmutable
    {
        if ($resetsInSeconds !== null && $resetsInSeconds > 0) {
            return (new \DateTimeImmutable())->modify("+{$resetsInSeconds} seconds");
        }

        if ($reason) {
            // "in 3h 20m" / "in 2h"（h 为小时缩写）
            if (preg_match('/in\s+(\d+)\s*h(?:\s*(\d+)\s*m)?/i', $reason, $m)) {
                $hours = (int) $m[1];
                $minutes = isset($m[2]) ? (int) $m[2] : 0;
                if ($hours > 0 || $minutes > 0) {
                    return (new \DateTimeImmutable())->modify("+{$hours} hours +{$minutes} minutes");
                }
            }
            // "in 45m"（裸分钟缩写）
            if (preg_match('/in\s+(\d+)\s*m/i', $reason, $m)) {
                $minutes = (int) $m[1];
                if ($minutes > 0) {
                    return (new \DateTimeImmutable())->modify("+{$minutes} minutes");
                }
            }
            // "in 200 minutes" / "in 3 hours"（完整单词）
            if (preg_match('/in\s+(\d+)\s+(minutes?|hours?)/i', $reason, $m)) {
                $amount = (int) $m[1];
                if ($amount > 0) {
                    $unit = str_starts_with(strtolower($m[2]), 'minute') ? 'minutes' : 'hours';
                    return (new \DateTimeImmutable())->modify("+{$amount} {$unit}");
                }
            }
        }

        $hours = (int) config('apps.cmspro.codexproxy.auto_recover_hours', 24);
        return (new \DateTimeImmutable())->modify("+{$hours} hours");
    }

    /**
     * 标记账号登录失效（refresh_token 已失效）
     *
     * 刷新令牌返回 invalid_grant（HTTP 400）时调用，将账号置为
     * STATUS_AUTH_FAILED 状态，等待用户重新授权后恢复。
     *
     * 与手动禁用（STATUS_DISABLED）区分：登录失效的账号在后台展示
     * 「重新授权」入口，便于用户一键恢复。
     */
    public function markAuthFailed(Account $account, ?string $reason = null): void
    {
        $account->update([
            'status'           => Account::STATUS_AUTH_FAILED,
            'access_token'     => null,
            'token_expires_at' => null,
            // last_error 列为 NOT NULL DEFAULT ''，未携带原因时写空串，写 null 会触发 1048
            'last_error'       => $reason ?? '',
            'auth_failed_at'   => now()->format('Y-m-d H:i:s'),
        ]);

        // 账号不可用：同步释放其占用的出口（出口不浪费）
        $this->proxyPool()?->release($account);

        Log::warning('[Codexproxy] 账号登录失效（refresh_token 已失效），需重新授权', [
            'account_id' => $account->id,
            'name'       => $account->name,
            'reason'     => $reason,
        ]);
    }

    /**
     * 恢复账号为启用状态（重新授权或测试验证通过后调用）
     */
    public function markAuthRecovered(Account $account): void
    {
        $account->update([
            'status'      => Account::STATUS_ACTIVE,
            // last_error 列为 NOT NULL DEFAULT ''，清除错误必须写空串，写 null 会触发 1048
            'last_error'  => '',
            'auth_time'   => now()->format('Y-m-d H:i:s'),
        ]);

        Log::info('[Codexproxy] 账号重新授权成功，恢复启用', [
            'account_id' => $account->id,
            'name'       => $account->name,
        ]);
    }

    /**
     * 自动恢复额度耗尽的「账号 + 模型」记录（到达恢复时刻即删除）
     *
     * exhausted_at 记录的是「可恢复时刻」（可能来自上游 resets_in_seconds、
     * 错误文案解析，或回退的 now + auto_recover_hours）。到达该时刻即删除记录，
     * 使该账号 + 模型组合恢复可用。
     */
    public function autoRecover(): int
    {
        $count = AccountQuota::where('exhausted_at', '<=', now()->format('Y-m-d H:i:s'))->delete();

        if ($count > 0) {
            Log::info('[Codexproxy] 自动恢复账号+模型额度', ['count' => $count]);
        }

        return $count;
    }

    /**
     * 更新账号最后使用时间和调用次数
     */
    public function updateLastUsed(Account $account): void
    {
        Account::where('id', $account->id)->update([
            'last_used_at' => now()->format('Y-m-d H:i:s'),
            'call_count'   => DB::raw('call_count + 1'),
        ]);
    }

    /**
     * 测试账号连通性（刷新令牌并发送最小 Responses 请求探测）
     *
     * 测试失败若为 refresh_token 失效（invalid_grant），同步将账号置为
     * 「登录失效」状态——手动测试等价于验证 refresh_token 有效性。
     *
     * @return array{success: bool, message: string}
     */
    public function testAccount(Account $account): array
    {
        try {
            $token = $this->getValidAccessToken($account);
            $model = (string) config('apps.cmspro.codexproxy.default_model', 'gpt-5.6-luna');

            $result = $this->client->probeAccount($token, $account->account_id, $model, $account->last_proxy_ip);

            // 测试成功且账号当前为「登录失效」，恢复为启用（重新授权验证通过）
            if ($result['success'] && (int) $account->status === Account::STATUS_AUTH_FAILED) {
                $this->markAuthRecovered($account);
            }

            return [
                'success' => (bool) $result['success'],
                'message' => (string) $result['message'],
            ];
        } catch (CodexApiException $e) {
            // 刷新令牌返回 invalid_grant：refresh_token 已失效，标记为登录失效
            if ($e->isInvalidGrant()) {
                $this->markAuthFailed($account, $e->getMessage());
            }
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => '测试失败：' . $e->getMessage(),
            ];
        }
    }

    /**
     * 实时拉取账号用量并写入快照（供后台「刷新用量」按钮调用）
     *
     * 流程：取有效令牌 → 调上游 wham/usage → 归一化 → 落库。
     * 上游返回的 plan_type 比本地更权威，若非空则同步覆盖账号套餐。
     *
     * @return array{success: bool, message: string, usage: ?array}
     */
    public function refreshUsage(Account $account): array
    {
        try {
            $token = $this->getValidAccessToken($account);
            $raw = $this->client->fetchUsage($token, $account->account_id, $account->last_proxy_ip);
            $usage = $this->normalizeUsage($raw);

            $updateData = [
                'usage_snapshot'   => $usage,
                'usage_updated_at' => now()->format('Y-m-d H:i:s'),
            ];
            if (!empty($usage['plan_type'])) {
                $updateData['plan_type'] = $usage['plan_type'];
            }
            $account->update($updateData);

            return ['success' => true, 'message' => '用量已刷新', 'usage' => $usage];
        } catch (CodexApiException $e) {
            // 令牌失效顺带标记登录失效，与测试账号保持一致语义
            if ($e->isInvalidGrant()) {
                $this->markAuthFailed($account, $e->getMessage());
            }
            return ['success' => false, 'message' => $e->getMessage(), 'usage' => null];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => '刷新用量失败：' . $e->getMessage(), 'usage' => null];
        }
    }

    /**
     * 归一化上游用量原始结构为后台可展示的快照
     */
    public function normalizeUsage(array $raw): array
    {
        $rateLimit = is_array($raw['rate_limit'] ?? null) ? $raw['rate_limit'] : [];
        $planType = isset($raw['plan_type']) ? (string) $raw['plan_type'] : '';
        $plan = $this->describePlan($planType);

        return [
            'plan_type'              => $planType,
            'plan_key'               => $plan['key'],
            'plan_name'              => $plan['name'],
            'reset_rule'             => $plan['reset_rule'],
            'email'                  => isset($raw['email']) ? (string) $raw['email'] : '',
            'allowed'                => (bool) ($rateLimit['allowed'] ?? false),
            'limit_reached'          => (bool) ($rateLimit['limit_reached'] ?? false),
            'reached_type'           => (string) ($rateLimit['rate_limit_reached_type'] ?? $raw['rate_limit_reached_type'] ?? ''),
            'primary_window'         => $this->normalizeWindow($rateLimit['primary_window'] ?? null),
            'secondary_window'       => $this->normalizeWindow($rateLimit['secondary_window'] ?? null),
            'credits'                => $this->normalizeCredits($raw['credits'] ?? null),
            'reset_credits'          => $this->normalizeResetCredits($raw['rate_limit_reset_credits'] ?? null),
            'additional_rate_limits' => $this->normalizeAdditionalLimits($raw['additional_rate_limits'] ?? []),
            'updated_at'             => now()->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * 归一化单个滚动窗口（含次级窗口），无窗口时返回 null
     */
    protected function normalizeWindow($window): ?array
    {
        if (!is_array($window)) {
            return null;
        }

        $seconds = (int) ($window['limit_window_seconds'] ?? 0);
        $after = isset($window['reset_after_seconds']) ? (int) $window['reset_after_seconds'] : 0;

        return [
            'used_percent'        => (int) round((float) ($window['used_percent'] ?? 0)),
            'window_seconds'      => $seconds,
            'window_label'        => $this->describeWindow($seconds),
            'reset_after_seconds' => $after,
            'reset_at'            => $this->formatResetAt($window['reset_at'] ?? null, $after),
        ];
    }

    /**
     * 窗口秒数 → 中文可读周期（30 天 / 7 天 / 5 小时 等）
     */
    protected function describeWindow(int $seconds): string
    {
        if ($seconds <= 0) {
            return '未提供';
        }
        if ($seconds % 86400 === 0) {
            $days = intdiv($seconds, 86400);
            return $days >= 28 ? $days . ' 天（约 1 个月）' : $days . ' 天';
        }
        if ($seconds % 3600 === 0) {
            return intdiv($seconds, 3600) . ' 小时';
        }
        if ($seconds % 60 === 0) {
            return intdiv($seconds, 60) . ' 分钟';
        }

        return $seconds . ' 秒';
    }

    /**
     * 归一化重置时刻：优先取上游 reset_at（时间戳或时间字符串），否则按剩余秒数推算
     */
    protected function formatResetAt($resetAt, int $afterSeconds): string
    {
        if (is_numeric($resetAt)) {
            return date('Y-m-d H:i:s', (int) $resetAt);
        }
        if (is_string($resetAt) && $resetAt !== '') {
            try {
                return \Illuminate\Support\Carbon::parse($resetAt)->format('Y-m-d H:i:s');
            } catch (\Throwable $e) {
                return $resetAt;
            }
        }
        if ($afterSeconds > 0) {
            return now()->addSeconds($afterSeconds)->format('Y-m-d H:i:s');
        }

        return '';
    }

    /**
     * 归一化 Credit 余额信息（Enterprise 等按点数计费套餐）
     */
    protected function normalizeCredits($credits): ?array
    {
        if (!is_array($credits)) {
            return null;
        }

        return [
            'has_credits'           => (bool) ($credits['has_credits'] ?? false),
            'unlimited'             => (bool) ($credits['unlimited'] ?? false),
            'overage_limit_reached' => (bool) ($credits['overage_limit_reached'] ?? false),
            'balance'               => $credits['balance'] ?? null,
            'approx_local_messages' => $credits['approx_local_messages'] ?? null,
            'approx_cloud_messages' => $credits['approx_cloud_messages'] ?? null,
        ];
    }

    /**
     * 归一化手动重置次数（banked reset）
     */
    protected function normalizeResetCredits($credits): ?array
    {
        if (!is_array($credits)) {
            return null;
        }

        return [
            'available_count'            => (int) ($credits['available_count'] ?? 0),
            'applicable_available_count' => (int) ($credits['applicable_available_count'] ?? 0),
        ];
    }

    /**
     * 归一化附加限额（Pro 专属模型、代码审查等独立额度）
     */
    protected function normalizeAdditionalLimits($limits): array
    {
        if (!is_array($limits)) {
            return [];
        }

        $result = [];
        foreach ($limits as $key => $item) {
            if (!is_array($item)) {
                continue;
            }
            $result[] = [
                'name'             => (string) ($item['name'] ?? $item['model_name'] ?? (is_string($key) ? $key : '附加限额')),
                'allowed'          => (bool) ($item['allowed'] ?? false),
                'limit_reached'    => (bool) ($item['limit_reached'] ?? false),
                'primary_window'   => $this->normalizeWindow($item['primary_window'] ?? null),
                'secondary_window' => $this->normalizeWindow($item['secondary_window'] ?? null),
            ];
        }

        return $result;
    }

    /**
     * 依套餐类型给出中文名称与用量重置规则说明
     *
     * @return array{key: string, name: string, reset_rule: string}
     */
    public function describePlan(?string $planType): array
    {
        $key = $this->resolvePlanKey((string) $planType);

        return [
            'key'        => $key,
            'name'       => self::PLAN_NAMES[$key] ?? self::PLAN_NAMES['default'],
            'reset_rule' => self::PLAN_RESET_RULES[$key] ?? self::PLAN_RESET_RULES['default'],
        ];
    }

    /**
     * 套餐类型 → 规则键（上游值可能带前后缀，如 business_premium、chatgpt_plus）
     */
    protected function resolvePlanKey(string $planType): string
    {
        $plan = strtolower(trim($planType));
        if ($plan === '') {
            return 'default';
        }
        if (isset(self::PLAN_NAMES[$plan])) {
            return $plan;
        }

        foreach (['enterprise', 'business', 'edu', 'team', 'pro', 'plus', 'go', 'free'] as $key) {
            if (str_contains($plan, $key)) {
                return $key;
            }
        }

        return 'default';
    }

    /**
     * 获取账号状态统计（用于控制面板）
     *
     * 注意：额度耗尽按「账号 + 模型」维度记录在 account_quota 表，
     * 此处 exhausted 统计的是「至少有一个模型耗尽」的账号数。
     */
    public function getStatusStatistics(): array
    {
        $exhaustedAccountIds = AccountQuota::distinct()->pluck('account_id')->toArray();

        return [
            'active'    => Account::where('status', Account::STATUS_ACTIVE)->count(),
            'exhausted' => Account::whereIn('id', $exhaustedAccountIds)
                ->where('status', Account::STATUS_ACTIVE)
                ->count(),
            'disabled'  => Account::where('status', Account::STATUS_DISABLED)->count(),
            'auth_failed' => Account::where('status', Account::STATUS_AUTH_FAILED)->count(),
            'total'     => Account::count(),
        ];
    }
}