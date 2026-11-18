<?php

namespace App\Apps\CmsproCodexproxy\Services;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Models\CodexModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 模型列表管理服务
 *
 * 职责：模型列表查询、别名/能力解析、OpenAI 兼容格式输出、上游模型清单同步。
 *
 * 说明：Codex（ChatGPT 登录通道）提供 /models 清单接口，可获取当前账号真实可用的模型，
 * 故「同步模型」以该接口返回为准：清单内模型写入/更新，清单外的本地行自动禁用，
 * 避免客户端调用到上游不支持的模型。
 */
class ModelService
{
    /**
     * 上游清单中不作为可用模型暴露的模型（保留占位与内部审查用途）
     */
    protected const EXCLUDED_MODEL_IDS = ['gpt-reserve', 'codex-auto-review'];

    protected CodexApiClient $client;
    protected AccountService $accountService;

    public function __construct(CodexApiClient $client, AccountService $accountService)
    {
        $this->client = $client;
        $this->accountService = $accountService;
    }

    /**
     * 获取所有启用的模型（按 sort、id 升序）
     */
    public function getActiveModels()
    {
        return CodexModel::where('status', 1)
            ->orderBy('sort', 'asc')
            ->orderBy('id', 'asc')
            ->get();
    }

    /**
     * 获取 OpenAI 兼容的模型列表
     *
     * 对外 id 取别名（alias，留空回退 model_id），便于客户端使用简短名称。
     */
    public function getModelListForOpenAi(): array
    {
        $created = now()->timestamp;

        return $this->getActiveModels()
            ->map(fn (CodexModel $model) => [
                'id'       => $model->public_name,
                'object'   => 'model',
                'created'  => $created,
                'owned_by' => 'codex',
            ])
            ->values()
            ->toArray();
    }

    /**
     * 从上游同步可用模型清单（多账号并集）
     *
     * 遍历全部启用账号分别拉取上游 /models 清单，取并集写入本地模型表：
     * - 上游按账号套餐裁剪清单（free 账号仅返回少量可见模型，付费账号返回完整清单），
     *   只有聚合多账号结果才能得到「账号池整体可提供的完整模型」；
     * - 记录每个模型由哪些账号支持（supported_account_ids），供后台展示与选号过滤；
     * - 单个账号调用失败不影响其余账号（跳过并记录）；
     * - 仅当全部账号同步成功时才禁用清单外模型，避免误伤失败账号的独有模型。
     *
     * @return array{success: bool, count: int, message: string}
     */
    public function refreshModels(): array
    {
        try {
            $accounts = Account::where('status', Account::STATUS_ACTIVE)->orderBy('id', 'asc')->get();
            if ($accounts->isEmpty()) {
                return ['success' => false, 'count' => 0, 'message' => '同步失败：没有可用账号，无法获取上游模型清单'];
            }

            $merged = [];
            $failedAccounts = [];
            foreach ($accounts as $account) {
                $models = $this->fetchModelsByAccount($account, $failedAccounts);
                $this->mergeModels($merged, $models, (int) $account->id);
            }

            if ($merged === []) {
                $message = $failedAccounts === []
                    ? '同步失败：上游未返回可用模型'
                    : '同步失败：全部账号调用上游失败（' . $this->formatFailedAccounts($failedAccounts) . '）';
                return ['success' => false, 'count' => 0, 'message' => $message];
            }

            return DB::transaction(fn () => $this->syncModels(array_values($merged), $failedAccounts));
        } catch (\Throwable $e) {
            Log::error('[Codexproxy] 模型清单同步失败', ['error' => $e->getMessage()]);
            return ['success' => false, 'count' => 0, 'message' => '同步失败：' . $e->getMessage()];
        }
    }

    /**
     * 拉取单个账号的上游模型清单（失败时记录并返回空数组）
     *
     * @param array<int, array{name: string, error: string}> $failedAccounts 失败账号累加器
     * @return array<int, array{model_id:string, display_name:string, capabilities:string}>
     */
    protected function fetchModelsByAccount(Account $account, array &$failedAccounts): array
    {
        try {
            $token = $this->accountService->getValidAccessToken($account);
            $models = $this->client->fetchAvailableModels($token, $account->account_id, $account->last_proxy_ip);
        } catch (\Throwable $e) {
            $failedAccounts[] = ['name' => $account->name, 'error' => $e->getMessage()];
            Log::warning('[Codexproxy] 模型清单同步：账号调用失败已跳过', [
                'account_id' => $account->id,
                'name'       => $account->name,
                'error'      => $e->getMessage(),
            ]);
            return [];
        }

        return array_values(array_filter(
            $models,
            fn (array $model) => !in_array($model['model_id'], self::EXCLUDED_MODEL_IDS, true)
        ));
    }

    /**
     * 将某账号的清单并入并集（记录该模型由哪些账号支持，能力取并集）
     *
     * @param array<string, array> $merged 并集累加器（key 为 model_id）
     */
    protected function mergeModels(array &$merged, array $models, int $accountId): void
    {
        foreach ($models as $model) {
            $id = $model['model_id'];
            if (!isset($merged[$id])) {
                $merged[$id] = [
                    'model_id'     => $id,
                    'display_name' => $model['display_name'],
                    'capabilities' => $model['capabilities'],
                    'account_ids'  => [],
                ];
            }
            if (!in_array($accountId, $merged[$id]['account_ids'], true)) {
                $merged[$id]['account_ids'][] = $accountId;
            }
            // 同一模型在不同账号下可能声明不同能力，取并集避免丢失
            $merged[$id]['capabilities'] = $this->mergeCapabilities(
                $merged[$id]['capabilities'],
                $model['capabilities']
            );
        }
    }

    /**
     * 合并能力标签串（去重，保留首次出现顺序）
     */
    protected function mergeCapabilities(string $current, string $incoming): string
    {
        $list = array_merge(
            array_filter(array_map('trim', explode(',', $current))),
            array_filter(array_map('trim', explode(',', $incoming)))
        );

        return implode(',', array_values(array_unique($list)));
    }

    /**
     * 格式化失败账号提示（账号名 + 截断后的原因，避免提示过长）
     */
    protected function formatFailedAccounts(array $failedAccounts): string
    {
        $items = array_map(
            fn (array $item) => $item['name'] . '：' . mb_substr((string) $item['error'], 0, 120),
            $failedAccounts
        );

        return implode('；', $items);
    }

    /**
     * 按并集清单写入本地模型表
     *
     * 排序按并集顺序 ×10 生成，保证后台展示顺序与上游一致。
     *
     * @param array<int, array{model_id:string, display_name:string, capabilities:string, account_ids:array}> $models
     * @param array<int, array{name: string, error: string}> $failedAccounts 调用失败的账号（非空时不执行清单外禁用）
     * @return array{success: bool, count: int, message: string}
     */
    protected function syncModels(array $models, array $failedAccounts = []): array
    {
        $added = 0;
        $updated = 0;
        $upstreamIds = [];
        $sort = 0;

        foreach ($models as $model) {
            $sort += 10;
            $upstreamIds[] = $model['model_id'];
            if ($this->writeModel($model, $sort)) {
                $added++;
            } else {
                $updated++;
            }
        }

        // 有账号同步失败时不做清单外禁用：失败账号的独有模型未进入并集，禁用会误伤
        $disabled = $failedAccounts === []
            ? CodexModel::whereNotIn('model_id', $upstreamIds)->where('status', 1)->update(['status' => 0])
            : 0;

        Log::info('[Codexproxy] 模型清单同步完成', [
            'added'           => $added,
            'updated'         => $updated,
            'disabled'        => $disabled,
            'failed_accounts' => count($failedAccounts),
        ]);

        $message = "同步完成：新增 {$added} 个，更新 {$updated} 个，禁用 {$disabled} 个清单外模型";
        if ($failedAccounts !== []) {
            $names = implode('、', array_column($failedAccounts, 'name'));
            $message .= '；' . count($failedAccounts) . " 个账号调用失败已跳过（{$names}），未执行清单外禁用";
        }

        return ['success' => true, 'count' => $added, 'message' => $message];
    }

    /**
     * 写入单个模型行（新增返回 true，更新返回 false）
     *
     * 已有行仅刷新上游事实信息（展示名/能力/排序/支持账号），
     * 保留用户设置的别名与启用状态。
     */
    protected function writeModel(array $model, int $sort): bool
    {
        $accountIds = array_values(array_unique(array_map('intval', $model['account_ids'] ?? [])));

        $local = CodexModel::where('model_id', $model['model_id'])->first();
        if (!$local) {
            CodexModel::create([
                'model_id'              => $model['model_id'],
                'alias'                 => '',
                'display_name'          => $model['display_name'],
                'capabilities'          => $model['capabilities'],
                'supported_account_ids' => $accountIds,
                'status'                => 1,
                'sort'                  => $sort,
            ]);
            return true;
        }

        $local->update([
            'display_name'          => $model['display_name'],
            'capabilities'          => $model['capabilities'],
            'supported_account_ids' => $accountIds,
            'sort'                  => $sort,
        ]);

        return false;
    }

    /**
     * 切换模型启用状态
     */
    public function toggleActive(int $id): bool
    {
        $model = CodexModel::find($id);
        if (!$model) {
            return false;
        }
        $model->update(['status' => $model->status ? 0 : 1]);
        return true;
    }

    /**
     * 解析模型标识（支持别名映射）
     *
     * 客户端可传别名（alias，如 codex-luna），后端映射为真实 model_id 调用上游。
     * 查找顺序：alias → model_id → 原样返回。
     */
    public function resolveModel(string $model): string
    {
        $resolved = $this->resolveModelWithCapability($model);
        return $resolved['model_id'];
    }

    /**
     * 解析模型标识并返回能力声明
     *
     * 返回结构：
     * - model_id: 真实模型 ID（用于调用上游）
     * - supports_image: 是否支持图片输入（0=否 1=是）
     * - found: 是否在本地数据库命中（bool）
     *
     * 未入库模型默认 supports_image=0，避免将图片请求透传给不支持的上游模型。
     *
     * @return array{model_id: string, supports_image: int, found: bool}
     */
    public function resolveModelWithCapability(string $model): array
    {
        // 1. 按别名查找
        $local = CodexModel::where('alias', $model)->first();
        if ($local) {
            return [
                'model_id'       => $local->model_id,
                'supports_image' => $local->hasCapability('vision') ? 1 : 0,
                'found'          => true,
            ];
        }

        // 2. 按真实 model_id 查找
        $local = CodexModel::where('model_id', $model)->first();
        if ($local) {
            return [
                'model_id'       => $local->model_id,
                'supports_image' => $local->hasCapability('vision') ? 1 : 0,
                'found'          => true,
            ];
        }

        // 3. 未命中，原样返回（默认不支持图片）
        return [
            'model_id'       => $model,
            'supports_image' => 0,
            'found'          => false,
        ];
    }

    /**
     * 获取模型统计
     */
    public function getStatistics(): array
    {
        return [
            'total'  => CodexModel::count(),
            'active' => CodexModel::where('status', 1)->count(),
        ];
    }
}