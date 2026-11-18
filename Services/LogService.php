<?php

namespace App\Apps\CmsproCodexproxy\Services;

use App\Apps\CmsproCodexproxy\Models\CallLog;
use Illuminate\Support\Facades\DB;

/**
 * 调用日志服务
 *
 * 职责：记录调用日志、统计聚合、日志查询
 */
class LogService
{
    /**
     * 记录一条调用日志
     *
     * 日志开关关闭时返回 null（不落库）。
     *
     * @param array $data 日志字段，见 CallLog::$fillable
     */
    public function log(array $data): ?CallLog
    {
        if (! config('apps.cmspro.codexproxy.log_enabled', true)) {
            return null;
        }

        return CallLog::create([
            'account_id'        => $data['account_id'] ?? null,
            'model_id'          => $data['model_id'] ?? '',
            'request_id'        => $data['request_id'] ?? '',
            'stream'            => $data['stream'] ?? 1,
            'status'            => $data['status'] ?? CallLog::STATUS_SUCCESS,
            'error_kind'        => $data['error_kind'] ?? '',
            'attempt'           => $data['attempt'] ?? 1,
            'http_code'         => $data['http_code'] ?? 0,
            'prompt_tokens'     => $data['prompt_tokens'] ?? 0,
            'completion_tokens' => $data['completion_tokens'] ?? 0,
            'duration_ms'       => $data['duration_ms'] ?? 0,
            'first_byte_ms'     => $data['first_byte_ms'] ?? 0,
            'error_msg'         => $data['error_msg'] ?? '',
            'proxy_ip'          => $data['proxy_ip'] ?? '',
            'client_ip'         => $data['client_ip'] ?? '',
        ]);
    }

    /**
     * 获取控制面板统计数据
     *
     * 本应用日志表无 total_tokens 字段，此处以 prompt_tokens + completion_tokens 折算，
     * 输出键名与后台视图保持一致。
     */
    public function getStatistics(): array
    {
        $driver = DB::connection()->getDriverName();
        // 跨库日期截取：sqlite 用 strftime，其余用 DATE()
        $dateExpr = $driver === 'sqlite'
            ? "strftime('%Y-%m-%d', create_time)"
            : 'DATE(create_time)';

        $todayStats = CallLog::whereRaw("{$dateExpr} = ?", [now()->format('Y-m-d')])
            ->selectRaw('COUNT(*) as total_calls')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as success_calls', [CallLog::STATUS_SUCCESS])
            ->selectRaw('COALESCE(SUM(prompt_tokens), 0) as prompt_tokens')
            ->selectRaw('COALESCE(SUM(completion_tokens), 0) as completion_tokens')
            ->first();

        $totalStats = CallLog::selectRaw('COUNT(*) as total_calls')
            ->selectRaw('COALESCE(SUM(prompt_tokens), 0) as prompt_tokens')
            ->selectRaw('COALESCE(SUM(completion_tokens), 0) as completion_tokens')
            ->first();

        $successRate = 0;
        $todayCalls  = (int) ($todayStats->total_calls ?? 0);
        if ($todayCalls > 0) {
            $successRate = round(((int) $todayStats->success_calls / $todayCalls) * 100, 2);
        }

        $todayPrompt     = (int) ($todayStats->prompt_tokens ?? 0);
        $todayCompletion = (int) ($todayStats->completion_tokens ?? 0);
        $totalPrompt     = (int) ($totalStats->prompt_tokens ?? 0);
        $totalCompletion = (int) ($totalStats->completion_tokens ?? 0);

        return [
            'today_calls'         => $todayCalls,
            'today_success_rate'  => $successRate,
            'today_total_tokens'  => $todayPrompt + $todayCompletion,
            'today_prompt_tokens' => $todayPrompt,
            'today_output_tokens' => $todayCompletion,
            'total_calls'         => (int) ($totalStats->total_calls ?? 0),
            'total_tokens'        => $totalPrompt + $totalCompletion,
        ];
    }

    /**
     * 获取最近日志（用于控制面板展示）
     *
     * 关联账号表附加 account_name 字段，便于前端展示账号名称。
     */
    public function getRecentLogs(int $limit = 10)
    {
        return CallLog::leftJoin('app_cmspro_codexproxy_accounts as a', 'app_cmspro_codexproxy_logs.account_id', '=', 'a.id')
            ->select('app_cmspro_codexproxy_logs.*')
            ->selectRaw('a.name as account_name')
            ->orderBy('app_cmspro_codexproxy_logs.id', 'desc')
            ->limit($limit)
            ->get();
    }

    /**
     * 获取按模型分组的调用统计
     */
    public function getModelStats(int $days = 7): array
    {
        $startDate = now()->subDays($days)->format('Y-m-d');

        return CallLog::where('create_time', '>=', $startDate)
            ->select(
                'model_id',
                DB::raw('COUNT(*) as call_count'),
                DB::raw('COALESCE(SUM(prompt_tokens) + SUM(completion_tokens), 0) as tokens')
            )
            ->groupBy('model_id')
            ->orderByDesc('call_count')
            ->get()
            ->toArray();
    }
}