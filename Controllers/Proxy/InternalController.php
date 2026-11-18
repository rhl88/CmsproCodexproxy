<?php

namespace App\Apps\CmsproCodexproxy\Controllers\Proxy;

use App\Apps\CmsproCodexproxy\Services\DispatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Go 透传内部接口控制器
 *
 * 端点（仅供本机 CmsproLocalservice 的 Go AI 透传处理器调用）：
 * - POST /api/codex/internal/dispatch       决策：分配账号与出口
 * - POST /api/codex/internal/log-callback   回调：落日志与账号/出口维护
 *
 * 响应统一使用 ApiResponse 结构（code/message/data/timestamp），
 * Go 侧按 code!==0 判定决策失败并以错误 chunk 透出客户端
 *
 * 端点定位：Codex 上游只有 Responses API，Go 侧仅做原样转发不做协议转换，
 * 故默认转发路径为 responses（Chat Completions 继续由 PHP 通道承担转换）
 */
class InternalController extends Controller
{
    protected DispatchService $dispatchService;

    public function __construct()
    {
        $this->dispatchService = app(DispatchService::class);
    }

    /**
     * 决策接口：Go 收到客户端请求后先调用本接口获取上游地址/凭证/出口
     */
    public function dispatch(Request $request): JsonResponse
    {
        $result = $this->dispatchService->dispatch(
            (string) $request->getContent(),
            (string) $request->header('Authorization', ''),
            (string) $request->header('X-Cmspro-Dispatch-Path', 'responses'),
        );

        // HTTP 状态码对齐业务码（401/429/503），Go 侧两处均校验
        $code = (int) ($result['code'] ?? 0);
        $httpCode = $code === 0 ? 200 : ($code >= 400 && $code < 600 ? $code : 502);

        return response()->json($result, $httpCode);
    }

    /**
     * 日志回调接口：Go 流转发结束后调用（成功/失败/中断均回调）
     */
    public function logCallback(Request $request): JsonResponse
    {
        $result = $this->dispatchService->logCallback((array) $request->json()->all());
        $code = (int) ($result['code'] ?? 0);
        $httpCode = $code === 0 ? 200 : ($code >= 400 && $code < 600 ? $code : 400);

        return response()->json($result, $httpCode);
    }
}