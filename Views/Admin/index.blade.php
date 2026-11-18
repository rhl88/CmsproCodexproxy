<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Codex 代理控制面板</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
    <style>
        .pear-container { padding: 15px; }
        .page-title { font-size: 18px; font-weight: 600; margin-bottom: 15px; color: #333; }
        .page-title i { margin-right: 8px; color: #1e9fff; }
        .stat-card { background: #fff; border-radius: 4px; padding: 20px; margin-bottom: 15px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); border: 1px solid #f0f0f0; }
        .stat-card .stat-icon { float: left; width: 56px; height: 56px; line-height: 56px; text-align: center; border-radius: 50%; color: #fff; font-size: 24px; }
        .stat-card .stat-body { margin-left: 70px; }
        .stat-card .stat-value { font-size: 24px; font-weight: 600; color: #333; line-height: 1.2; }
        .stat-card .stat-label { font-size: 13px; color: #999; margin-top: 4px; }
        .stat-card.bg-blue .stat-icon { background: #1e9fff; }
        .stat-card.bg-green .stat-icon { background: #009688; }
        .stat-card.bg-orange .stat-icon { background: #ffb800; }
        .stat-card.bg-cyan .stat-icon { background: #2f4056; }
        .info-row .layui-card { margin-bottom: 15px; }
        .info-row .info-item { padding: 10px 0; border-bottom: 1px dashed #f0f0f0; }
        .info-row .info-item:last-child { border-bottom: none; }
        .info-row .info-item .label { display: inline-block; color: #666; }
        .info-row .info-item .value { display: inline-block; float: right; color: #333; font-weight: 600; }
        .endpoint-box { background: #f8f8f8; border-radius: 4px; padding: 10px 12px; margin-top: 8px; word-break: break-all; font-family: Consolas, monospace; font-size: 13px; color: #1e9fff; }
        .refresh-btn-wrap { margin-bottom: 15px; text-align: right; }
    </style>
</head>
<body>
<div class="pear-container">
    <div class="page-title"><i class="fa fa-exchange"></i> Codex 代理控制面板</div>

    <div class="refresh-btn-wrap">
        <button class="layui-btn layui-btn-normal layui-btn-sm" id="refreshBtn">
            <i class="layui-icon layui-icon-refresh"></i> 刷新统计
        </button>
    </div>

    {{-- 第一行：4 个统计卡片 --}}
    <div class="layui-row layui-col-space15">
        <div class="layui-col-md3">
            <div class="stat-card bg-blue">
                <div class="stat-icon"><i class="fa fa-phone"></i></div>
                <div class="stat-body">
                    <div class="stat-value" id="statTodayCalls">{{ $stats['today_calls'] ?? 0 }}</div>
                    <div class="stat-label">今日调用数</div>
                </div>
            </div>
        </div>
        <div class="layui-col-md3">
            <div class="stat-card bg-green">
                <div class="stat-icon"><i class="fa fa-check-circle"></i></div>
                <div class="stat-body">
                    <div class="stat-value" id="statTodaySuccessRate">{{ $stats['today_success_rate'] ?? 0 }}%</div>
                    <div class="stat-label">今日成功率</div>
                </div>
            </div>
        </div>
        <div class="layui-col-md3">
            <div class="stat-card bg-orange">
                <div class="stat-icon"><i class="fa fa-coins"></i></div>
                <div class="stat-body">
                    <div class="stat-value" id="statTodayTokens">{{ number_format($stats['today_total_tokens'] ?? 0) }}</div>
                    <div class="stat-label">今日 Tokens</div>
                </div>
            </div>
        </div>
        <div class="layui-col-md3">
            <div class="stat-card bg-cyan">
                <div class="stat-icon"><i class="fa fa-database"></i></div>
                <div class="stat-body">
                    <div class="stat-value" id="statTotalCalls">{{ number_format($stats['total_calls'] ?? 0) }}</div>
                    <div class="stat-label">总调用数</div>
                </div>
            </div>
        </div>
    </div>

    {{-- 第二行：账号状态 + 模型数量 + 代理端点 --}}
    <div class="layui-row layui-col-space15 info-row">
        <div class="layui-col-md4">
            <div class="layui-card">
                <div class="layui-card-header"><i class="fa fa-users"></i> 账号状态概览</div>
                <div class="layui-card-body">
                    <div class="info-item">
                        <span class="label"><span class="layui-badge layui-bg-green">启用</span></span>
                        <span class="value" id="accountActive">{{ $accountStats['active'] ?? 0 }}</span>
                    </div>
                    <div class="info-item">
                        <span class="label"><span class="layui-badge layui-bg-orange">额度耗尽</span></span>
                        <span class="value" id="accountExhausted">{{ $accountStats['exhausted'] ?? 0 }}</span>
                    </div>
                    <div class="info-item">
                        <span class="label"><span class="layui-badge layui-bg-gray">禁用</span></span>
                        <span class="value" id="accountDisabled">{{ $accountStats['disabled'] ?? 0 }}</span>
                    </div>
                    <div class="info-item">
                        <span class="label"><strong>账号总数</strong></span>
                        <span class="value" id="accountTotal">{{ $accountStats['total'] ?? 0 }}</span>
                    </div>
                </div>
            </div>
        </div>
        <div class="layui-col-md4">
            <div class="layui-card">
                <div class="layui-card-header"><i class="fa fa-cubes"></i> 模型数量</div>
                <div class="layui-card-body">
                    <div class="info-item">
                        <span class="label">模型总数</span>
                        <span class="value" id="modelTotal">{{ $modelStats['total'] ?? 0 }}</span>
                    </div>
                    <div class="info-item">
                        <span class="label"><span class="layui-badge layui-bg-green">启用</span></span>
                        <span class="value" id="modelActive">{{ $modelStats['active'] ?? 0 }}</span>
                    </div>
                    <div class="info-item">
                        <span class="label"><span class="layui-badge layui-bg-gray">禁用</span></span>
                        <span class="value" id="modelInactive">{{ ($modelStats['total'] ?? 0) - ($modelStats['active'] ?? 0) }}</span>
                    </div>
                </div>
            </div>
        </div>
        <div class="layui-col-md4">
            <div class="layui-card">
                <div class="layui-card-header"><i class="fa fa-link"></i> 代理端点</div>
                <div class="layui-card-body">
                    <div class="info-item">
                        <span class="label">Chat Completions</span>
                        <div class="endpoint-box" data-endpoint="{{ $proxyApiBase ?? '' }}/chat/completions">
                            <span class="endpoint-url">{{ $proxyApiBase ?? '' }}/chat/completions</span>
                            <i class="fa fa-copy endpoint-copy" title="点击复制" style="cursor:pointer; margin-left:8px; color:#999;"></i>
                        </div>
                    </div>
                    <div class="info-item">
                        <span class="label">Models 列表</span>
                        <div class="endpoint-box" data-endpoint="{{ $proxyApiBase ?? '' }}/models">
                            <span class="endpoint-url">{{ $proxyApiBase ?? '' }}/models</span>
                            <i class="fa fa-copy endpoint-copy" title="点击复制" style="cursor:pointer; margin-left:8px; color:#999;"></i>
                        </div>
                    </div>
                    <div class="info-item">
                        <span class="label">Base URL</span>
                        <div class="endpoint-box" data-endpoint="{{ $proxyApiBase ?? '' }}">
                            <span class="endpoint-url">{{ $proxyApiBase ?? '' }}</span>
                            <i class="fa fa-copy endpoint-copy" title="点击复制" style="cursor:pointer; margin-left:8px; color:#999;"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- 第三行：最近调用日志 --}}
    <div class="layui-card">
        <div class="layui-card-header"><i class="fa fa-history"></i> 最近调用日志</div>
        <div class="layui-card-body">
            <table id="recentLogTable" lay-filter="recentLogTable"></table>
        </div>
    </div>
</div>

{{-- Layui 模板：状态列（status=1 成功 / 0 失败） --}}
<script type="text/html" id="logStatusTpl">
@verbatim
{{# if(d.status === 1 || d.status === '1' || d.status === true){ }}
<span class="layui-badge layui-bg-green">成功</span>
{{# } else { }}
<span class="layui-badge layui-bg-red">失败</span>
{{# } }}
@endverbatim
</script>

{{-- Layui 模板：错误信息列（截断显示） --}}
<script type="text/html" id="logErrorTpl">
@verbatim
{{# if(d.error_msg){ }}
<span title="{{ d.error_msg }}">{{# if(d.error_msg.length > 30){ }}{{ d.error_msg.substring(0, 30) }}...{{# } else { }}{{ d.error_msg }}{{# } }}</span>
{{# } else { }}
<span class="layui-badge layui-bg-gray">无</span>
{{# } }}
@endverbatim
</script>

<script src="{{ asset('CmsProUi/component/layui/layui.js') }}"></script>
<script src="{{ asset('CmsProUi/component/pear/pear.js') }}"></script>
<script>
layui.use(['table', 'layer', 'jquery'], function () {
    var table = layui.table, layer = layui.layer, $ = layui.jquery;

    $.ajaxSetup({
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
        statusCode: {
            401: function () {
                layer.msg('登录已过期，请重新登录', { icon: 2, time: 1500 }, function () {
                    window.location.href = '/admin/login?redirect=' + encodeURIComponent(window.location.pathname + window.location.search);
                });
            }
        }
    });

    // 后端传入的最近日志数据
    var recentLogs = @json($recentLogs ?? []);

    // 渲染最近日志表格
    var renderRecentTable = function () {
        table.render({
            elem: '#recentLogTable',
            data: recentLogs,
            skin: false,
            cols: [[
                { field: 'create_time', title: '时间', width: 170 },
                { field: 'account_name', title: '账号', width: 130, templet: function (d) { return d.account_name || '-'; } },
                { field: 'model_id', title: '模型', minWidth: 200 },
                { field: 'status', title: '状态', width: 100, templet: '#logStatusTpl' },
                { field: 'duration_ms', title: '耗时(ms)', width: 110, align: 'right' },
                { field: 'prompt_tokens', title: 'Tokens', width: 110, align: 'right', templet: function (d) { return (d.prompt_tokens || 0) + (d.completion_tokens || 0); } },
                { field: 'error_msg', title: '错误信息', minWidth: 200, templet: '#logErrorTpl' }
            ]],
            page: false,
            limit: 10
        });
    };
    renderRecentTable();

    // 复制端点地址
    $('.endpoint-copy').on('click', function () {
        var endpoint = $(this).closest('.endpoint-box').attr('data-endpoint');
        var input = document.createElement('input');
        input.value = endpoint;
        document.body.appendChild(input);
        input.select();
        try {
            document.execCommand('copy');
            layer.msg('已复制：' + endpoint, { icon: 1, time: 1500 });
        } catch (e) {
            layer.msg('复制失败，请手动选择复制', { icon: 2, time: 1500 });
        }
        document.body.removeChild(input);
    });

    // 刷新统计
    $('#refreshBtn').on('click', function () {
        var btn = $(this);
        btn.attr('disabled', true).addClass('layui-btn-disabled');
        $.ajax({
            url: '/admin/cmspro/codexproxy/statistics',
            type: 'GET',
            dataType: 'json',
            success: function (res) {
                if (res.code === 0 && res.data) {
                    var d = res.data;
                    $('#statTodayCalls').text(d.today_calls || 0);
                    $('#statTodaySuccessRate').text((d.today_success_rate || 0) + '%');
                    $('#statTodayTokens').text(numberFormat(d.today_total_tokens || 0));
                    $('#statTotalCalls').text(numberFormat(d.total_calls || 0));
                    if (d.account_stats) {
                        $('#accountActive').text(d.account_stats.active || 0);
                        $('#accountExhausted').text(d.account_stats.exhausted || 0);
                        $('#accountDisabled').text(d.account_stats.disabled || 0);
                        $('#accountTotal').text(d.account_stats.total || 0);
                    }
                    if (d.model_stats) {
                        $('#modelTotal').text(d.model_stats.total || 0);
                        $('#modelActive').text(d.model_stats.active || 0);
                        $('#modelInactive').text((d.model_stats.total || 0) - (d.model_stats.active || 0));
                    }
                    if (d.recent_logs) {
                        recentLogs = d.recent_logs;
                        renderRecentTable();
                    }
                    layer.msg('统计已刷新', { icon: 1, time: 1000 });
                } else {
                    layer.msg(res.message || '刷新失败', { icon: 2, time: 1500 });
                }
            },
            error: function () {
                layer.msg('请求失败', { icon: 2, time: 1500 });
            },
            complete: function () {
                btn.attr('disabled', false).removeClass('layui-btn-disabled');
            }
        });
    });

    // 数字千分位格式化
    function numberFormat(num) {
        return String(num).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    }
});
</script>
</body>
</html>