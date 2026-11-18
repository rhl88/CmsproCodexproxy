<?php

namespace App\Apps\CmsproCodexproxy\Controllers\Admin;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Models\AccountQuota;
use App\Apps\CmsproCodexproxy\Models\CallLog;
use App\Apps\CmsproCodexproxy\Models\CodexModel;
use App\Apps\CmsproCodexproxy\Models\ProxyIp;
use App\Apps\CmsproCodexproxy\Services\AccountService;
use App\Apps\CmsproCodexproxy\Services\CodexApiClient;
use App\Apps\CmsproCodexproxy\Services\ProxyIpPoolService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Codex 账号管理控制器
 *
 * 与蓝本应用账号模块的差异：
 * - 凭证体系为 Codex OAuth（来自 ~/.codex/auth.json：refresh_token / access_token /
 *   id_token），不走 WorkOS 授权码流程，故无「授权链接 / 解析授权码」接口；
 * - 新增「批量导入」：支持一次粘贴多份 auth.json（单份 / 多份拼接 / JSON 数组），
 *   逐条解析入库，单条失败不中断整体；
 * - 账号需维护 email / account_id / plan_type（由 id_token 解析得到）；
 * - 列表展示订阅类型与「占用出口」（出口 key 为 ProxyIp.id 字符串或本地直连槽）。
 */
class AccountController extends Controller
{
    protected AccountService $accountService;
    protected CodexApiClient $apiClient;
    protected ProxyIpPoolService $proxyPool;

    public function __construct()
    {
        $this->accountService = app(AccountService::class);
        $this->apiClient = app(CodexApiClient::class);
        $this->proxyPool = app(ProxyIpPoolService::class);
    }

    /**
     * 账号列表页
     */
    public function index()
    {
        return view('cmspro.codexproxy::Admin.accounts.index');
    }

    /**
     * 账号列表数据（AJAX）
     *
     * 支持 keyword 模糊匹配：账号名称 / 邮箱 / 账号 ID / 备注。
     */
    public function list(Request $request): JsonResponse
    {
        $page = (int) $request->get('page', 1);
        $perPage = (int) min($request->get('per_page', 20), 100);
        $keyword = trim((string) $request->get('keyword', ''));

        $query = Account::query();
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('email', 'like', "%{$keyword}%")
                    ->orWhere('account_id', 'like', "%{$keyword}%")
                    ->orWhere('remark', 'like', "%{$keyword}%");
            });
        }

        $total = $query->count();
        $items = $query->orderBy('status', 'asc')
            ->orderBy('call_count', 'asc')
            ->orderBy('id', 'asc')
            ->forPage($page, $perPage)
            ->get();

        // 附加「账号 + 模型」维度额度耗尽记录（按账号批量查询，避免 N+1）
        $accountIds = $items->pluck('id')->toArray();
        $quotasGrouped = [];
        if (!empty($accountIds)) {
            $quotas = AccountQuota::whereIn('account_id', $accountIds)
                ->orderBy('exhausted_at', 'desc')
                ->get();
            $modelIds = $quotas->pluck('model_id')->unique()->values()->toArray();

            $modelDisplayMap = [];
            $logStats = [];
            if (!empty($modelIds)) {
                // 模型展示名取 CodexModel.display_name（空则回退真实模型 ID）
                $modelDisplayMap = CodexModel::whereIn('model_id', $modelIds)
                    ->pluck('display_name', 'model_id')
                    ->toArray();

                // 按「账号 + 模型」聚合成功调用：总 tokens、调用数（用于耗尽详情展示）
                $logStats = CallLog::whereIn('account_id', $accountIds)
                    ->whereIn('model_id', $modelIds)
                    ->where('status', CallLog::STATUS_SUCCESS)
                    ->groupBy('account_id', 'model_id')
                    ->selectRaw('account_id, model_id, SUM(prompt_tokens + completion_tokens) as total_tokens, COUNT(*) as call_count')
                    ->get()
                    ->keyBy(fn ($row) => $row->account_id . '|' . $row->model_id)
                    ->toArray();
            }

            foreach ($quotas as $q) {
                $stat = $logStats[$q->account_id . '|' . $q->model_id] ?? null;
                $displayName = (string) ($modelDisplayMap[$q->model_id] ?? '');
                $quotasGrouped[$q->account_id][] = [
                    'model_id'     => $q->model_id,
                    'model_name'   => $displayName !== '' ? $displayName : $q->model_id,
                    // 显式格式化为标准时间，避免 Carbon 对象在 JSON 中序列化为 ISO 8601
                    'exhausted_at' => $q->exhausted_at?->format('Y-m-d H:i:s'),
                    // 该账号+模型的历史调用统计（仅统计成功调用）
                    'total_tokens' => $stat ? (int) $stat['total_tokens'] : 0,
                    'call_count'   => $stat ? (int) $stat['call_count'] : 0,
                ];
            }
        }

        // 记录各账号当前绑定的出口 key（ProxyIp.id 或本地直连槽），待批量映射名称
        $boundKeys = [];
        $items->transform(function (Account $item) use ($quotasGrouped, &$boundKeys) {
            $item->quotas = $quotasGrouped[$item->id] ?? [];
            // 附加 refresh_token 脱敏预览（前6后4，中间打码），便于核对授权
            $item->refresh_token_preview = $this->maskToken($item->refresh_token);
            // status_text 访问器不在 $appends 中，显式追加才会进入 JSON
            $item->append('status_text');
            $boundKeys[$item->id] = $this->proxyPool->getBoundProxyKey((int) $item->id);
            return $item;
        });

        // 批量解析出口名称（出口 key 为 ProxyIp.id），避免 N+1
        $proxyIds = [];
        foreach ($boundKeys as $key) {
            if ($key !== null && $key !== '' && $key !== ProxyIpPoolService::LOCAL_SLOT) {
                $proxyIds[] = (int) $key;
            }
        }
        $proxyNameMap = [];
        if (!empty($proxyIds)) {
            $proxyNameMap = ProxyIp::whereIn('id', array_values(array_unique($proxyIds)))
                ->pluck('name', 'id')
                ->toArray();
        }

        $items->transform(function ($item) use ($boundKeys, $proxyNameMap) {
            $key = $boundKeys[$item->id] ?? null;
            if ($key === null || $key === '') {
                $item->bound_proxy = '';
            } elseif ($key === ProxyIpPoolService::LOCAL_SLOT) {
                $item->bound_proxy = '直连本地';
            } else {
                $item->bound_proxy = (string) ($proxyNameMap[(int) $key] ?? ('代理#' . $key));
            }

            // 按订阅类型附加套餐名与用量重置规则（优先取用量快照里的结果）
            $snapshot = is_array($item->usage_snapshot) ? $item->usage_snapshot : null;
            $plan = $this->accountService->describePlan($item->plan_type);
            $item->plan_name = (string) ($snapshot['plan_name'] ?? $plan['name']);
            $item->reset_rule = (string) ($snapshot['reset_rule'] ?? $plan['reset_rule']);
            return $item;
        });

        return response()->json([
            'items'      => $items,
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $total,
                'total_pages' => (int) ceil($total / $perPage),
            ],
        ]);
    }

    /**
     * 新增账号表单页
     */
    public function create()
    {
        return view('cmspro.codexproxy::Admin.accounts.form', ['account' => null]);
    }

    /**
     * 保存新增账号
     *
     * 支持两种凭证录入方式：
     * 1. 粘贴 auth.json 全文（自动解析 tokens 节点）；
     * 2. 分字段填写 refresh_token / access_token / id_token / account_id。
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->credentialRules());

        try {
            $credential = $this->credentialFromInput($validated);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        Account::create($this->buildAttributes($credential, [
            'name'     => trim((string) $validated['name']),
            'email'    => trim((string) ($validated['email'] ?? '')),
            'remark'   => trim((string) ($validated['remark'] ?? '')),
            'priority' => (int) ($validated['priority'] ?? 0),
            'status'   => (int) ($validated['status'] ?? Account::STATUS_ACTIVE),
        ]));

        return response()->json(['success' => true, 'message' => '账号已添加']);
    }

    /**
     * 批量导入账号（粘贴一份或多份 auth.json 内容）
     *
     * 解析策略：
     * - 整体 json_decode 成功 → 单份对象或 JSON 数组；
     * - 整体解析失败 → 按大括号平衡拆分多份对象再逐块解析；
     * 逐条入库并返回明细，单条失败不中断整体。
     */
    public function import(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'auth_json'   => 'required|string',
            'name_prefix' => 'nullable|string|max:100',
            'remark'      => 'nullable|string|max:500',
            'priority'    => 'nullable|integer|in:0,1',
            'status'      => 'nullable|integer|in:0,1,2,3',
        ]);

        $objects = $this->extractAuthObjects((string) $validated['auth_json']);
        if (empty($objects)) {
            return response()->json([
                'success' => false,
                'message' => '未从粘贴内容中解析出有效的 auth.json 凭证，请检查格式',
            ], 422);
        }

        $metaBase = [
            'prefix'   => trim((string) ($validated['name_prefix'] ?? '')),
            'remark'   => trim((string) ($validated['remark'] ?? '')),
            'priority' => (int) ($validated['priority'] ?? 0),
            'status'   => (int) ($validated['status'] ?? Account::STATUS_ACTIVE),
        ];

        $imported = 0;
        $failed = 0;
        $details = [];
        foreach ($objects as $index => $object) {
            $seq = $index + 1;
            try {
                $credential = $this->extractTokens($object);
                $meta = $metaBase;
                $meta['seq'] = $seq;
                $result = $this->importCredential($credential, $meta);
                $imported++;
                $details[] = [
                    'index'   => $seq,
                    'name'    => $result['name'],
                    'email'   => $result['email'],
                    'success' => true,
                    'message' => '导入成功',
                ];
            } catch (\Throwable $e) {
                $failed++;
                $details[] = [
                    'index'   => $seq,
                    'name'    => '',
                    'email'   => '',
                    'success' => false,
                    'message' => $e->getMessage(),
                ];
            }
        }

        return response()->json([
            'success' => true,
            'message' => sprintf('导入完成：成功 %d 条，失败 %d 条', $imported, $failed),
            'data'    => [
                'total'    => count($objects),
                'imported' => $imported,
                'failed'   => $failed,
                'details'  => $details,
            ],
        ]);
    }

    /**
     * 编辑账号表单页
     */
    public function edit(int $id)
    {
        $account = Account::findOrFail($id);
        return view('cmspro.codexproxy::Admin.accounts.form', compact('account'));
    }

    /**
     * 更新账号
     *
     * 允许修改：name / email / remark / priority / status；
     * 凭证替换：粘贴 auth.json 或填写与现有值不同的 refresh_token 时生效
     * （令牌写入一律走模型赋值，由 encrypted cast 加密）。
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $account = Account::findOrFail($id);

        $validated = $request->validate($this->credentialRules());

        $updateData = [
            'name'   => trim((string) $validated['name']),
            'email'  => trim((string) ($validated['email'] ?? '')),
            'remark' => trim((string) ($validated['remark'] ?? '')),
        ];
        if (isset($validated['priority'])) {
            $updateData['priority'] = (int) $validated['priority'];
        }

        // 凭证替换（未提供新凭证时返回 null，保持原凭证不变）
        try {
            $credential = $this->credentialFromInputForUpdate($validated, $account);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
        if ($credential !== null) {
            $updateData = array_merge($updateData, $this->buildCredentialUpdate($credential));
        }

        if (isset($validated['status'])) {
            $status = (int) $validated['status'];
            $updateData['status'] = $status;
            // 切换为启用时清空额度耗尽标记
            if ($status === Account::STATUS_ACTIVE) {
                $updateData['exhausted_at'] = null;
            }
            // 禁用账号时释放其占用的出口（IP 不浪费）
            if ($status === Account::STATUS_DISABLED && (int) $account->status !== Account::STATUS_DISABLED) {
                $this->proxyPool->release($account);
            }
        }

        $account->update($updateData);

        return response()->json(['success' => true, 'message' => '账号已更新']);
    }

    /**
     * 删除账号
     */
    public function destroy(int $id): JsonResponse
    {
        $account = Account::findOrFail($id);

        // 释放账号占用的出口（代理 IP / 本地槽），避免占用状态残留
        $this->proxyPool->release($account);

        $account->delete();

        return response()->json(['success' => true, 'message' => '账号已删除']);
    }

    /**
     * 测试账号连通性
     */
    public function test(int $id): JsonResponse
    {
        $account = Account::findOrFail($id);
        $result = $this->accountService->testAccount($account);

        return response()->json($result, $result['success'] ? 200 : 400);
    }

    /**
     * 轮询测试全部账号连通性
     *
     * 逐个测试所有非禁用账号（跳过 STATUS_DISABLED），返回每个账号的测试结果，
     * 供前端展示。测试过程中会同步更新账号状态（登录失效 / 恢复启用）。
     */
    public function testAll(): JsonResponse
    {
        $accounts = Account::where('status', '!=', Account::STATUS_DISABLED)
            ->orderBy('id', 'asc')
            ->get();

        $results = [];
        foreach ($accounts as $account) {
            $result = $this->accountService->testAccount($account);
            $results[] = [
                'id'      => $account->id,
                'name'    => $account->name,
                'status'  => (int) $account->status,
                'success' => $result['success'],
                'message' => $result['message'],
            ];
        }

        $successCount = count(array_filter($results, fn ($r) => $r['success']));

        return response()->json([
            'code'    => 0,
            'success' => true,
            'message' => "测试完成：{$successCount}/" . count($results) . " 个账号连通",
            'data'    => $results,
        ]);
    }

    /**
     * 刷新单个账号用量（实时拉取上游 wham/usage 并归一化落库）
     */
    public function refreshUsage(int $id): JsonResponse
    {
        $account = Account::findOrFail($id);
        $result = $this->accountService->refreshUsage($account);

        return response()->json($result, $result['success'] ? 200 : 400);
    }

    /**
     * 批量刷新全部非禁用账号用量
     *
     * 逐个拉取并落库，单条失败不中断整体，返回每个账号的刷新结果。
     */
    public function refreshUsageAll(): JsonResponse
    {
        $accounts = Account::where('status', '!=', Account::STATUS_DISABLED)
            ->orderBy('id', 'asc')
            ->get();

        $results = [];
        foreach ($accounts as $account) {
            $result = $this->accountService->refreshUsage($account);
            $results[] = [
                'id'      => $account->id,
                'name'    => $account->name,
                'success' => $result['success'],
                'message' => $result['message'],
                'usage'   => $result['usage'],
            ];
        }

        $successCount = count(array_filter($results, fn ($r) => $r['success']));

        return response()->json([
            'code'    => 0,
            'success' => true,
            'message' => "刷新完成：{$successCount}/" . count($results) . " 个账号用量已更新",
            'data'    => $results,
        ]);
    }

    /**
     * 设置账号优先级
     *
     * 设为优先：priority=1，下次请求优先使用该账号
     * 取消优先：priority=0，恢复按 call_count 轮询
     *
     * 同一时刻可有多个账号为优先状态，按 priority DESC, call_count ASC 排序。
     */
    public function setPriority(Request $request, int $id): JsonResponse
    {
        $account = Account::findOrFail($id);

        $priority = (int) $request->json('priority', 0);
        $priority = $priority > 0 ? 1 : 0; // 仅 0 或 1

        $account->update(['priority' => $priority]);

        $msg = $priority === 1 ? '已设为优先使用，下次请求将优先选择该账号' : '已取消优先，恢复轮询选择';
        return response()->json([
            'code'    => 0,
            'success' => true,
            'message' => $msg,
        ]);
    }

    /**
     * 表单校验规则（新增 / 更新共用）
     */
    protected function credentialRules(): array
    {
        return [
            'name'          => 'required|string|max:100',
            'email'         => 'nullable|string|max:190',
            'account_id'    => 'nullable|string|max:100',
            'refresh_token' => 'nullable|string|max:5000',
            'access_token'  => 'nullable|string|max:5000',
            'id_token'      => 'nullable|string|max:5000',
            'auth_json'     => 'nullable|string',
            'status'        => 'nullable|integer|in:0,1,2,3',
            'priority'      => 'nullable|integer|in:0,1',
            'remark'        => 'nullable|string|max:500',
        ];
    }

    /**
     * 从表单输入提取凭证（新增场景：必须有 refresh_token）
     *
     * @throws \InvalidArgumentException 凭证缺失或解析失败
     */
    protected function credentialFromInput(array $input): array
    {
        $rawJson = trim((string) ($input['auth_json'] ?? ''));
        if ($rawJson !== '') {
            $objects = $this->extractAuthObjects($rawJson);
            if (empty($objects)) {
                throw new \InvalidArgumentException('未从粘贴内容中解析出有效的 auth.json 凭证，请检查格式');
            }
            $credential = $this->extractTokens($objects[0]);
            if ((string) $credential['refresh_token'] === '') {
                throw new \InvalidArgumentException('解析出的凭证缺少 refresh_token');
            }
            return $credential;
        }

        $credential = [
            'refresh_token' => trim((string) ($input['refresh_token'] ?? '')),
            'access_token'  => trim((string) ($input['access_token'] ?? '')),
            'id_token'      => trim((string) ($input['id_token'] ?? '')),
            'account_id'    => trim((string) ($input['account_id'] ?? '')),
        ];
        if ($credential['refresh_token'] === '') {
            throw new \InvalidArgumentException('请填写 refresh_token，或粘贴 auth.json 内容后重试');
        }
        return $credential;
    }

    /**
     * 从更新表单提取凭证：仅在提供了新凭证时返回，否则返回 null（保持原凭证）
     *
     * @throws \InvalidArgumentException 粘贴内容无法解析出凭证
     */
    protected function credentialFromInputForUpdate(array $input, Account $account): ?array
    {
        $rawJson = trim((string) ($input['auth_json'] ?? ''));
        if ($rawJson !== '') {
            $objects = $this->extractAuthObjects($rawJson);
            if (empty($objects)) {
                throw new \InvalidArgumentException('未从粘贴内容中解析出有效的 auth.json 凭证，请检查格式');
            }
            $credential = $this->extractTokens($objects[0]);
            if ((string) $credential['refresh_token'] === '') {
                throw new \InvalidArgumentException('解析出的凭证缺少 refresh_token');
            }
            return $credential;
        }

        $refreshToken = trim((string) ($input['refresh_token'] ?? ''));
        if ($refreshToken === '') {
            return null;
        }
        // 与现有凭证一致时不做替换，避免无谓刷新授权时间
        if ($refreshToken === (string) $account->refresh_token) {
            return null;
        }
        return [
            'refresh_token' => $refreshToken,
            'access_token'  => trim((string) ($input['access_token'] ?? '')),
            'id_token'      => trim((string) ($input['id_token'] ?? '')),
            'account_id'    => trim((string) ($input['account_id'] ?? '')),
        ];
    }

    /**
     * 组装新增账号入库字段（令牌写明文，由 encrypted cast 加密）
     */
    protected function buildAttributes(array $credential, array $meta): array
    {
        $refreshToken = (string) ($credential['refresh_token'] ?? '');
        $accessToken  = (string) ($credential['access_token'] ?? '');
        $idToken      = (string) ($credential['id_token'] ?? '');
        $accountId    = (string) ($credential['account_id'] ?? '');

        $claims = $idToken !== '' ? $this->apiClient->parseIdToken($idToken) : [];
        // account_id 优先取 tokens.account_id，缺失时用 id_token 解析补齐
        if ($accountId === '' && !empty($claims['account_id'])) {
            $accountId = (string) $claims['account_id'];
        }
        $email = (string) ($meta['email'] ?? '');
        // 用户未填写邮箱时，用 id_token 解析结果补齐
        if ($email === '' && !empty($claims['email'])) {
            $email = (string) $claims['email'];
        }

        return [
            'name'             => (string) ($meta['name'] ?? ''),
            'email'            => $email,
            'account_id'       => $accountId,
            'refresh_token'    => $refreshToken,
            'access_token'     => $accessToken !== '' ? $accessToken : null,
            'id_token'         => $idToken !== '' ? $idToken : null,
            'token_expires_at' => $this->resolveTokenExpiresAt($accessToken ?: null, $idToken ?: null),
            'plan_type'        => (string) ($claims['plan_type'] ?? ''),
            'status'           => (int) ($meta['status'] ?? Account::STATUS_ACTIVE),
            'auth_time'        => now()->format('Y-m-d H:i:s'),
            'auth_failed_at'   => null,
            // last_error 列为 NOT NULL DEFAULT ''，清空错误必须写空串，写 null 会触发 1048
            'last_error'       => '',
            'priority'         => (int) ($meta['priority'] ?? 0),
            'remark'           => (string) ($meta['remark'] ?? ''),
        ];
    }

    /**
     * 组装凭证替换字段（更新场景）
     *
     * 替换凭证视为完成一次重新授权：状态恢复启用、清除失败标记、刷新授权时间。
     * 未携带 access_token 时置空缓存，下次调用由 AccountService 自动刷新。
     */
    protected function buildCredentialUpdate(array $credential): array
    {
        $refreshToken = (string) ($credential['refresh_token'] ?? '');
        $accessToken  = (string) ($credential['access_token'] ?? '');
        $idToken      = (string) ($credential['id_token'] ?? '');
        $accountId    = (string) ($credential['account_id'] ?? '');

        $claims = $idToken !== '' ? $this->apiClient->parseIdToken($idToken) : [];
        if ($accountId === '' && !empty($claims['account_id'])) {
            $accountId = (string) $claims['account_id'];
        }

        $data = [
            'refresh_token'    => $refreshToken,
            'access_token'     => $accessToken !== '' ? $accessToken : null,
            'id_token'         => $idToken !== '' ? $idToken : null,
            'token_expires_at' => $this->resolveTokenExpiresAt($accessToken ?: null, $idToken ?: null),
            'auth_time'        => now()->format('Y-m-d H:i:s'),
            'auth_failed_at'   => null,
            // last_error 列为 NOT NULL DEFAULT ''，清空错误必须写空串，写 null 会触发 1048
            'last_error'       => '',
            'status'           => Account::STATUS_ACTIVE,
        ];
        if ($accountId !== '') {
            $data['account_id'] = $accountId;
        }
        if (!empty($claims['email'])) {
            $data['email'] = (string) $claims['email'];
        }
        if (!empty($claims['plan_type'])) {
            $data['plan_type'] = (string) $claims['plan_type'];
        }
        return $data;
    }

    /**
     * 逐条导入入库（供批量导入调用）
     *
     * @param array $meta prefix / seq / remark / priority / status
     * @return array{id:int, name:string, email:string}
     * @throws \InvalidArgumentException 缺少 refresh_token
     */
    protected function importCredential(array $credential, array $meta): array
    {
        if ((string) ($credential['refresh_token'] ?? '') === '') {
            throw new \InvalidArgumentException('缺少 refresh_token，无法导入');
        }

        $idToken = (string) ($credential['id_token'] ?? '');
        $claims = $idToken !== '' ? $this->apiClient->parseIdToken($idToken) : [];
        $email = (string) ($claims['email'] ?? '');
        $accountId = (string) ($credential['account_id'] ?? '');
        if ($accountId === '' && !empty($claims['account_id'])) {
            $accountId = (string) $claims['account_id'];
        }

        $name = $this->buildImportName(
            (string) ($meta['prefix'] ?? ''),
            (int) ($meta['seq'] ?? 0),
            $email,
            $accountId
        );

        $account = Account::create($this->buildAttributes($credential, [
            'name'     => $name,
            'email'    => $email,
            'remark'   => (string) ($meta['remark'] ?? ''),
            'priority' => (int) ($meta['priority'] ?? 0),
            'status'   => (int) ($meta['status'] ?? Account::STATUS_ACTIVE),
        ]));

        return [
            'id'    => (int) $account->id,
            'name'  => (string) $account->name,
            'email' => (string) $account->email,
        ];
    }

    /**
     * 生成导入账号名称：前缀优先，其次邮箱，再次账号 ID 前 8 位，最后按序号兜底
     */
    protected function buildImportName(string $prefix, int $seq, string $email, string $accountId): string
    {
        if ($prefix !== '') {
            return $seq > 1 ? $prefix . '-' . $seq : $prefix;
        }
        if ($email !== '') {
            return $email;
        }
        if ($accountId !== '') {
            return 'Codex账号-' . substr($accountId, 0, 8);
        }
        return 'Codex账号-' . $seq;
    }

    /**
     * 提取 auth.json 对象中的令牌字段
     *
     * auth.json 结构：{ OPENAI_API_KEY, tokens: {...}, last_refresh }；
     * 若粘贴的是裸 tokens 对象（无 tokens 节点），则按顶层字段读取。
     */
    protected function extractTokens(array $data): array
    {
        $tokens = (isset($data['tokens']) && is_array($data['tokens'])) ? $data['tokens'] : $data;

        return [
            'refresh_token' => trim((string) ($tokens['refresh_token'] ?? '')),
            'access_token'  => trim((string) ($tokens['access_token'] ?? '')),
            'id_token'      => trim((string) ($tokens['id_token'] ?? '')),
            'account_id'    => trim((string) ($tokens['account_id'] ?? '')),
        ];
    }

    /**
     * 判断一个数组是否形如 Codex 凭证（含 tokens 节点或顶层令牌字段）
     */
    protected function looksLikeCredential(array $data): bool
    {
        $tokens = (isset($data['tokens']) && is_array($data['tokens'])) ? $data['tokens'] : $data;

        return !empty($tokens['refresh_token'])
            || !empty($tokens['access_token'])
            || !empty($tokens['id_token']);
    }

    /**
     * 从粘贴文本中解析出全部凭证对象
     *
     * 支持：单份 auth.json / 多份拼接 / JSON 数组 / 裸 tokens 对象。
     * 优先整体 json_decode；失败则按大括号平衡拆分多份对象逐块解析。
     */
    protected function extractAuthObjects(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        // 1) 整体解析：单份对象或 JSON 数组
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            if ($this->looksLikeCredential($decoded)) {
                return [$decoded];
            }
            $list = [];
            foreach ($decoded as $item) {
                if (is_array($item) && $this->looksLikeCredential($item)) {
                    $list[] = $item;
                }
            }
            if (!empty($list)) {
                return $list;
            }
        }

        // 2) 整体解析失败 → 按大括号平衡拆分多份对象
        $objects = [];
        foreach ($this->splitJsonBlocks($raw) as $block) {
            $item = json_decode($block, true);
            if (is_array($item) && $this->looksLikeCredential($item)) {
                $objects[] = $item;
            }
        }
        return $objects;
    }

    /**
     * 字符级大括号平衡扫描，拆分文本中的多个 JSON 对象块
     *
     * 跟踪字符串状态与转义，只统计 {} 深度，故 JSON 数组 [{...},{...}]
     * 亦会被拆分为多个独立对象块。
     *
     * @return string[] 各对象的原始 JSON 文本
     */
    protected function splitJsonBlocks(string $raw): array
    {
        $blocks = [];
        $depth = 0;
        $start = -1;
        $inString = false;
        $escaped = false;
        $length = strlen($raw);

        for ($i = 0; $i < $length; $i++) {
            $ch = $raw[$i];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($ch === '"') {
                $inString = true;
                continue;
            }

            if ($ch === '{') {
                if ($depth === 0) {
                    $start = $i;
                }
                $depth++;
            } elseif ($ch === '}') {
                if ($depth > 0) {
                    $depth--;
                    if ($depth === 0 && $start >= 0) {
                        $blocks[] = substr($raw, $start, $i - $start + 1);
                        $start = -1;
                    }
                }
            }
        }

        return $blocks;
    }

    /**
     * 解析 access_token 的有效期（缺失时回退 id_token 的 exp）
     *
     * CodexApiClient::parseJwtExp() 为 protected 不可直接调用，故本控制器自实现解析。
     * 两者均无 exp 时按当前时间 +1 小时兜底；两者都为空的凭证不产生过期时间。
     */
    protected function resolveTokenExpiresAt(?string $accessToken, ?string $idToken): ?string
    {
        if (($accessToken === null || $accessToken === '') && ($idToken === null || $idToken === '')) {
            return null;
        }

        $exp = $this->parseJwtExp($accessToken);
        if ($exp === null) {
            $exp = $this->parseJwtExp($idToken);
        }
        if ($exp === null) {
            $exp = time() + 3600;
        }

        return date('Y-m-d H:i:s', $exp);
    }

    /**
     * 解析 JWT 的 exp 声明（base64url 解码 payload）
     */
    protected function parseJwtExp(?string $jwt): ?int
    {
        if ($jwt === null || $jwt === '') {
            return null;
        }
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return null;
        }
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')) ?: '', true);
        if (!is_array($payload) || !isset($payload['exp'])) {
            return null;
        }
        return (int) $payload['exp'];
    }

    /**
     * 脱敏 token：保留前6后4字符，中间用 * 打码
     */
    protected function maskToken(?string $token): string
    {
        if (!$token) {
            return '';
        }
        $len = strlen($token);
        if ($len <= 10) {
            return str_repeat('*', $len);
        }
        return substr($token, 0, 6) . str_repeat('*', $len - 10) . substr($token, -4);
    }
}