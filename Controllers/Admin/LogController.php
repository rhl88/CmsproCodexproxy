<?php

namespace App\Apps\CmsproCodexproxy\Controllers\Admin;

use App\Apps\CmsproCodexproxy\Models\CallLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 调用日志控制器
 */
class LogController extends Controller
{
    /**
     * 日志列表页
     */
    public function index()
    {
        return view('cmspro.codexproxy::Admin.logs.index');
    }

    /**
     * 日志列表数据（AJAX）
     */
    public function list(Request $request): JsonResponse
    {
        $page = (int) $request->get('page', 1);
        $perPage = (int) min($request->get('per_page', 20), 100);
        $status = trim((string) $request->get('status', ''));
        $modelId = trim((string) $request->get('model_id', ''));
        $account = trim((string) $request->get('account', ''));
        $startDate = trim((string) $request->get('start_date', ''));
        $endDate = trim((string) $request->get('end_date', ''));

        // 预加载账号，列表渲染账号名时直接从关联读取，避免逐行查询
        $query = CallLog::query()->with('account');

        if ($status !== '') {
            $query->where('status', (int) $status);
        }
        if ($modelId !== '') {
            $query->where('model_id', 'like', "%{$modelId}%");
        }
        if ($account !== '') {
            $query->whereHas('account', function ($q) use ($account) {
                $q->where('name', 'like', "%{$account}%")
                  ->orWhere('email', 'like', "%{$account}%");
            });
        }
        if ($startDate !== '') {
            $query->where('create_time', '>=', $startDate . ' 00:00:00');
        }
        if ($endDate !== '') {
            $query->where('create_time', '<=', $endDate . ' 23:59:59');
        }

        $total = $query->count();
        $items = $query->orderBy('id', 'desc')
            ->forPage($page, $perPage)
            ->get();

        return response()->json([
            'code'       => 0,
            'message'    => '',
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
     * 日志详情（AJAX）
     *
     * 双击行时调用，返回单条日志完整信息（含账号、完整错误信息）
     */
    public function show(int $id): JsonResponse
    {
        $log = CallLog::with('account')->find($id);

        if (!$log) {
            return response()->json([
                'code'    => 404,
                'success' => false,
                'message' => '日志不存在',
            ], 404);
        }

        return response()->json([
            'code' => 0,
            'data' => $log,
        ]);
    }

    /**
     * 清空全部调用日志
     *
     * 使用 TRUNCATE 重置自增 ID，比 DELETE 更快且不产生大量 binlog。
     * 注意：TRUNCATE 是 DDL 操作，无法回滚，需前端二次确认。
     */
    public function clear(): JsonResponse
    {
        try {
            $tableName = (new CallLog())->getTable();
            // TRUNCATE 重置自增ID，清空全部数据
            DB::table($tableName)->truncate();

            Log::info('[Codexproxy] 调用日志已清空', ['operator_ip' => request()->ip()]);

            return response()->json([
                'code'    => 0,
                'success' => true,
                'message' => '日志已清空',
            ]);
        } catch (\Throwable $e) {
            Log::error('[Codexproxy] 清空日志失败', ['error' => $e->getMessage()]);

            return response()->json([
                'code'    => 500,
                'success' => false,
                'message' => '清空失败：' . $e->getMessage(),
            ], 500);
        }
    }
}