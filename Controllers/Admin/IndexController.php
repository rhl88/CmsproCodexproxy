<?php

namespace App\Apps\CmsproCodexproxy\Controllers\Admin;

use App\Apps\CmsproCodexproxy\Services\AccountService;
use App\Apps\CmsproCodexproxy\Services\LogService;
use App\Apps\CmsproCodexproxy\Services\ModelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

class IndexController extends Controller
{
    protected LogService $logService;
    protected AccountService $accountService;
    protected ModelService $modelService;

    public function __construct()
    {
        $this->logService = app(LogService::class);
        $this->accountService = app(AccountService::class);
        $this->modelService = app(ModelService::class);
    }

    /**
     * 控制面板
     */
    public function index()
    {
        $stats = $this->logService->getStatistics();
        $accountStats = $this->accountService->getStatusStatistics();
        $modelStats = $this->modelService->getStatistics();
        $recentLogs = $this->logService->getRecentLogs(10);
        $proxyPrefix = config('apps.cmspro.codexproxy.proxy_prefix', 'v1');

        // 对外 OpenAI 兼容接口的完整 Base URL（供前端直接展示/复制）
        // 固定应用命名空间 api/codex + 可配置版本号 proxy_prefix
        $proxyApiBase = rtrim($this->getProxyApiBase(), '/') . '/api/codex/' . $proxyPrefix;

        return view('cmspro.codexproxy::Admin.index', compact(
            'stats', 'accountStats', 'modelStats', 'recentLogs', 'proxyPrefix', 'proxyApiBase'
        ));
    }

    /**
     * 获取对外 API 的 Base URL（含协议和域名）
     */
    protected function getProxyApiBase(): string
    {
        $request = request();
        // 优先使用 X-Forwarded-* 头（反向代理场景）
        $scheme = $request->headers->get('X-Forwarded-Proto', $request->getScheme());
        $host = $request->headers->get('X-Forwarded-Host', $request->getHttpHost());
        return $scheme . '://' . $host;
    }

    /**
     * 获取统计数据（AJAX）
     */
    public function statistics(): JsonResponse
    {
        $logStats = $this->logService->getStatistics();

        return response()->json([
            'code'    => 0,
            'message' => '',
            'data'    => [
                'today_calls'        => $logStats['today_calls'] ?? 0,
                'today_success_rate' => $logStats['today_success_rate'] ?? 0,
                'today_total_tokens' => $logStats['today_total_tokens'] ?? 0,
                'total_calls'        => $logStats['total_calls'] ?? 0,
                'account_stats'      => $this->accountService->getStatusStatistics(),
                'model_stats'        => $this->modelService->getStatistics(),
                'recent_logs'        => $this->logService->getRecentLogs(10),
            ],
        ]);
    }
}