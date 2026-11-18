<?php

namespace App\Apps\CmsproCodexproxy\Controllers\Admin;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Models\ProxyIp;
use App\Apps\CmsproCodexproxy\Services\ProxyIpPoolService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * 代理 IP 池管理控制器（Codex 代理转发）
 *
 * 提供代理出口的增删改查，并展示每个出口的占用/空闲/归属账号状态。
 *
 * 实现要点：
 * - 代理地址为单一完整 URL 字段 proxy_url（如 http://user:pass@host:port），
 *   不拆分主机 / 端口 / 协议 / 认证信息；
 * - 出口唯一标识使用 ProxyIp.id（字符串），本地直连出口为 ProxyIpPoolService::LOCAL_SLOT；
 * - 自动禁用的出口由 health_status=HEALTH_FAILED 标记。
 *
 * 禁用或删除被占用的出口时，同步释放其账号绑定，避免占用状态残留。
 */
class ProxyIpController extends Controller
{
    protected ProxyIpPoolService $proxyPool;

    public function __construct()
    {
        $this->proxyPool = app(ProxyIpPoolService::class);
    }

    /**
     * 代理 IP 池列表页
     */
    public function index()
    {
        return view('cmspro.codexproxy::Admin.proxy-ips.index');
    }

    /**
     * 代理 IP 池列表数据（AJAX），附加占用状态
     *
     * 支持过滤参数：
     * - keyword：匹配名称 / 代理地址 / 备注（模糊）
     * - status：1=启用，0=禁用，其他值忽略
     */
    public function list(Request $request): JsonResponse
    {
        $page = (int) $request->get('page', 1);
        $perPage = (int) min($request->get('per_page', 20), 100);
        $keyword = trim((string) $request->get('keyword', ''));
        $status = $request->get('status');

        $query = ProxyIp::query();
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('proxy_url', 'like', "%{$keyword}%")
                    ->orWhere('remark', 'like', "%{$keyword}%");
            });
        }
        if ($status !== null && $status !== '') {
            $query->where('status', (int) $status);
        }

        $total = $query->count();
        $items = $query->orderBy('id', 'desc')
            ->forPage($page, $perPage)
            ->get();

        // 附加占用状态（占用账号 ID / 最后活动时间）。
        // 出口 key 取 ProxyIp.id，与 ProxyIpPoolService 的占用键保持一致（非 proxy_url）。
        $items->transform(function (ProxyIp $ip) {
            $key = (string) $ip->id;
            $accountId = $this->proxyPool->getOccupiedAccount($key);
            $occupiedData = $this->proxyPool->getOccupiedData($key);

            $ip->occupied = $accountId !== null;
            $ip->occupied_account_id = $accountId;
            // Cache 中存储的是 Unix 时间戳，输出前格式化为 Y-m-d H:i:s
            $lastActiveAt = $occupiedData['last_active_at'] ?? null;
            $ip->last_active_at = $lastActiveAt ? date('Y-m-d H:i:s', (int) $lastActiveAt) : null;
            return $ip;
        });

        // 批量附加占用账号名称，避免 N+1
        $accountIds = $items->pluck('occupied_account_id')->filter()->unique()->values()->toArray();
        $accountNames = [];
        if (!empty($accountIds)) {
            $accountNames = Account::whereIn('id', $accountIds)->pluck('name', 'id')->toArray();
        }
        $items->transform(function ($item) use ($accountNames) {
            $item->occupied_account_name = $item->occupied_account_id !== null
                ? ($accountNames[$item->occupied_account_id] ?? '账号#' . $item->occupied_account_id)
                : null;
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
     * 新增代理 IP 表单页
     */
    public function create()
    {
        return view('cmspro.codexproxy::Admin.proxy-ips.form', ['proxyIp' => null]);
    }

    /**
     * 保存新增代理 IP
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());

        ProxyIp::create([
            'name'          => $validated['name'],
            'proxy_url'     => $validated['proxy_url'],
            'status'        => $validated['status'] ?? ProxyIp::STATUS_ACTIVE,
            // 新建记录视为健康，等待检测更新
            'health_status' => ProxyIp::HEALTH_OK,
            // remark 列非空（默认 ''），空值统一存空串
            'remark'        => (string) ($validated['remark'] ?? ''),
        ]);

        return response()->json(['success' => true, 'message' => '代理 IP 已添加']);
    }

    /**
     * 编辑代理 IP 表单页
     */
    public function edit(int $id)
    {
        $proxyIp = ProxyIp::findOrFail($id);
        return view('cmspro.codexproxy::Admin.proxy-ips.form', compact('proxyIp'));
    }

    /**
     * 更新代理 IP
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $proxyIp = ProxyIp::findOrFail($id);

        $validated = $request->validate($this->rules());

        $data = [
            'name'      => $validated['name'],
            'proxy_url' => $validated['proxy_url'],
            'status'    => $validated['status'] ?? ProxyIp::STATUS_ACTIVE,
            'remark'    => (string) ($validated['remark'] ?? ''),
        ];

        // 人工改动状态即视为人工接管：清除"自动禁用"标记（health_status 复位为正常），
        // 避免后续复检把用户手动停用的出口重新拉起
        if ((int) $data['status'] !== (int) $proxyIp->status) {
            $data['health_status'] = ProxyIp::HEALTH_OK;
            // 人工重新启用：清零失败计数与失败原因，从干净状态开始
            if ((int) $data['status'] === ProxyIp::STATUS_ACTIVE) {
                $data['fail_count'] = 0;
                $data['last_error'] = '';
            }
        }

        // 禁用被占用的出口时，释放其绑定（出口回池供其他账号使用）
        if ((int) $data['status'] === ProxyIp::STATUS_DISABLED
            && (int) $proxyIp->status === ProxyIp::STATUS_ACTIVE) {
            $this->proxyPool->releaseByProxy($proxyIp);
        }

        $proxyIp->update($data);

        return response()->json(['success' => true, 'message' => '代理 IP 已更新']);
    }

    /**
     * 删除代理 IP
     */
    public function destroy(int $id): JsonResponse
    {
        $proxyIp = ProxyIp::findOrFail($id);

        // 删除前释放其绑定（若被账号占用）
        $this->proxyPool->releaseByProxy($proxyIp);

        $proxyIp->delete();

        return response()->json(['success' => true, 'message' => '代理 IP 已删除']);
    }

    /**
     * 批量删除代理 IP
     *
     * 逐条复用单个删除逻辑：删除前释放 Cache 中的账号绑定（若被占用）。
     * 返回实际删除数量，不存在的 ID 自动跳过。
     */
    public function batchDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids'   => 'required|array|min:1|max:500',
            'ids.*' => 'integer',
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));
        $proxies = ProxyIp::whereIn('id', $ids)->get();

        $deleted = 0;
        foreach ($proxies as $proxyIp) {
            // 删除前释放其绑定（若被账号占用）
            $this->proxyPool->releaseByProxy($proxyIp);
            $proxyIp->delete();
            $deleted++;
        }

        return response()->json([
            'success' => true,
            'message' => "已删除 {$deleted} 个代理 IP",
            'data'    => ['deleted' => $deleted, 'requested' => count($ids)],
        ]);
    }

    /**
     * 从订阅链接导入代理 IP 节点
     *
     * 交由 ProxyIpPoolService 解析订阅内容（支持纯文本 / base64 订阅，
     * 节点统一规范化为单一 proxy_url），并返回逐条统计结果。
     */
    public function import(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => 'required|url|max:500',
        ]);

        try {
            $result = $this->proxyPool->importFromSubscription($validated['url']);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => sprintf(
                '导入完成：解析 %d 个节点，新增 %d 个，重复跳过 %d 个，不支持的协议跳过 %d 个',
                $result['total'],
                $result['imported'],
                $result['duplicated'],
                $result['skipped']
            ),
            'data' => $result,
        ]);
    }

    /**
     * 测试代理 IP 连通性
     *
     * 通过该代理请求公开 IP 回显服务，验证连通性并返回出口 IP。
     */
    public function test(int $id): JsonResponse
    {
        $proxyIp = ProxyIp::findOrFail($id);
        $result = $this->proxyPool->testProxy($proxyIp);

        return response()->json([
            'code'    => $result['success'] ? 0 : 1,
            'success' => $result['success'],
            'message' => $result['message'],
            'data'    => ['exit_ip' => $result['exit_ip']],
        ], $result['success'] ? 200 : 400);
    }

    /**
     * 轮询测试全部启用代理连通性
     *
     * 逐个测试所有启用（STATUS_ACTIVE）代理，返回每个代理的测试结果
     * （出口 IP / 失败原因），供前端列表展示。
     */
    public function testAll(): JsonResponse
    {
        $proxyIps = ProxyIp::where('status', ProxyIp::STATUS_ACTIVE)->orderBy('id', 'asc')->get();

        $results = [];
        foreach ($proxyIps as $ip) {
            $result = $this->proxyPool->testProxy($ip);
            $results[] = [
                'id'        => $ip->id,
                'name'      => $ip->name,
                'proxy_url' => $ip->proxy_url,
                'success'   => $result['success'],
                'message'   => $result['message'],
                'exit_ip'   => $result['exit_ip'],
            ];
        }

        $successCount = count(array_filter($results, fn ($r) => $r['success']));

        return response()->json([
            'code'    => 0,
            'success' => true,
            'message' => "测试完成：{$successCount}/" . count($results) . " 个代理连通",
            'data'    => $results,
        ]);
    }

    /**
     * 检测单个代理的可用性（探测到 Codex 上游的真实链路）
     *
     * 与 test()（仅探测出口 IP 回显站点）不同，本接口探测真实转发链路：
     * 能收到任何 HTTP 响应即视为链路可用，传输层失败即禁用该出口，
     * 避免继续把请求调度到已故障的代理上（表现为"对话无输出但日志记成功"）。
     */
    public function checkHealth(int $id): JsonResponse
    {
        $proxyIp = ProxyIp::findOrFail($id);
        $result = $this->proxyPool->checkProxyHealth($proxyIp);

        $disabled = false;
        if ($result['success']) {
            // 链路通：清零失败计数（不自动启用人工禁用的代理）
            $this->proxyPool->recordProxySuccess(['id' => $proxyIp->id]);
        } elseif ((int) $proxyIp->status === ProxyIp::STATUS_ACTIVE) {
            // 主动探测失败即终审：立即禁用，无需等累计到阈值
            $this->proxyPool->disableProxy($proxyIp, $result['message']);
            $disabled = true;
        }

        $proxyIp->refresh();

        return response()->json([
            'code'    => $result['success'] ? 0 : 1,
            'success' => $result['success'],
            'message' => $result['message'],
            'data'    => [
                'disabled'      => $disabled,
                'status'        => (int) $proxyIp->status,
                // 健康状态：1=正常 2=异常（自动禁用）
                'health_status' => (int) $proxyIp->health_status,
                'fail_count'    => (int) $proxyIp->fail_count,
                'last_error'    => $proxyIp->last_error,
                'last_check_at' => $proxyIp->last_check_at ? (string) $proxyIp->last_check_at : null,
            ],
        ]);
    }

    /**
     * 复检全部代理（含已被自动禁用的节点）
     *
     * 链路不可用 → 立即禁用；链路恢复且是自动禁用的 → 自动重新启用。
     * 用户手动停用的代理（health_status != HEALTH_FAILED）不会被自动拉起。
     */
    public function checkAll(): JsonResponse
    {
        $result = $this->proxyPool->checkAllProxies();

        return response()->json([
            'code'    => 0,
            'success' => true,
            'message' => sprintf(
                '检测完成：共 %d 个，禁用 %d 个，恢复 %d 个',
                $result['checked'],
                $result['disabled'],
                $result['recovered']
            ),
            'data' => $result,
        ]);
    }

    /**
     * 校验规则
     *
     * proxy_url 为单一完整地址：必须以 http://、https://、socks5://、socks5h://
     * 之一开头且为合法 URL（可含 user:pass@ 认证段）。
     */
    protected function rules(): array
    {
        return [
            'name'      => 'required|string|max:100',
            'proxy_url' => [
                'required',
                'string',
                'max:255',
                function (string $attribute, $value, $fail) {
                    $url = trim((string) $value);
                    if (!preg_match('#^(https?|socks5h?)://#i', $url)) {
                        $fail('代理地址必须以 http://、https://、socks5:// 或 socks5h:// 开头');
                        return;
                    }
                    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
                        $fail('代理地址格式不合法，请填写完整 URL，如 http://user:pass@host:port');
                    }
                },
            ],
            'status'    => 'nullable|integer|in:0,1',
            'remark'    => 'nullable|string|max:500',
        ];
    }
}