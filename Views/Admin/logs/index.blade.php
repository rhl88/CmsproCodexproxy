<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Codex 代理调用日志</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
    <style>
        .pear-container { padding: 15px; }
        .page-title { font-size: 18px; font-weight: 600; margin-bottom: 15px; color: #333; }
        .page-title i { margin-right: 8px; color: #1e9fff; }
        .search-form .layui-form-item { margin-bottom: 0; }
        .search-form .layui-inline { margin-right: 10px; margin-bottom: 10px; }
        .search-form .layui-form-label { width: auto; padding: 9px 8px 9px 0; }
        .layui-card { margin-bottom: 15px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); }
        /* 客户端 IP + 代理标识 */
        .client-ip-cell { position: relative; display: inline-block; padding-right: 4px; }
        .client-ip-cell .proxy-tag {
            position: absolute;
            top: 0px;
            right: -10px;
            font-size: 10px;
            line-height: 1;
            color: #fff;
            background: #ff6a00;
            border-radius: 2px;
            padding: 1px 3px;
            cursor: help;
            white-space: nowrap;
            font-size: 10px !important;
        }
    </style>
</head>
<body>
<div class="pear-container">
    <div class="page-title"><i class="fa fa-list-alt"></i> 调用日志</div>

    {{-- 搜索卡 --}}
    <div class="layui-card">
        <div class="layui-card-body">
            <form class="layui-form search-form" lay-filter="searchForm">
                <div class="layui-inline">
                    <label class="layui-form-label">状态</label>
                    <div class="layui-input-inline" style="width: 130px;">
                        <select name="status" id="searchStatus">
                            <option value="">全部</option>
                            <option value="1">成功</option>
                            <option value="0">失败</option>
                        </select>
                    </div>
                </div>
                <div class="layui-inline">
                    <label class="layui-form-label">账号</label>
                    <div class="layui-input-inline" style="width: 160px;">
                        <input type="text" name="account" id="searchAccount" placeholder="账号名称/邮箱" autocomplete="off" class="layui-input">
                    </div>
                </div>
                <div class="layui-inline">
                    <label class="layui-form-label">模型</label>
                    <div class="layui-input-inline" style="width: 200px;">
                        <input type="text" name="model_id" id="searchModel" placeholder="模型关键词" autocomplete="off" class="layui-input">
                    </div>
                </div>
                <div class="layui-inline">
                    <label class="layui-form-label">开始日期</label>
                    <div class="layui-input-inline" style="width: 150px;">
                        <input type="text" name="start_date" id="searchStartDate" placeholder="YYYY-MM-DD" autocomplete="off" class="layui-input">
                    </div>
                </div>
                <div class="layui-inline">
                    <label class="layui-form-label">结束日期</label>
                    <div class="layui-input-inline" style="width: 150px;">
                        <input type="text" name="end_date" id="searchEndDate" placeholder="YYYY-MM-DD" autocomplete="off" class="layui-input">
                    </div>
                </div>
                <div class="layui-inline">
                    <button class="layui-btn layui-btn-normal layui-btn-sm" lay-submit lay-filter="search">
                        <i class="layui-icon layui-icon-search"></i> 搜索
                    </button>
                    <button type="reset" class="layui-btn layui-btn-primary layui-btn-sm" id="resetBtn">
                        <i class="layui-icon layui-icon-refresh"></i> 重置
                    </button>
                    <button type="button" class="layui-btn layui-btn-danger layui-btn-sm" id="clearBtn">
                        <i class="layui-icon layui-icon-delete"></i> 清空日志
                    </button>
                </div>
            </form>
        </div>
    </div>

    {{-- 表格卡 --}}
    <div class="layui-card">
        <div class="layui-card-body">
            <table id="logTable" lay-filter="logTable"></table>
        </div>
    </div>
</div>

{{-- Layui 模板：状态列（status=1 成功 / 0 失败；#N=第 N 次重试尝试） --}}
<script type="text/html" id="statusTpl">
@verbatim
{{# if(d.status === 1 || d.status === '1' || d.status === true){ }}
<span class="layui-badge layui-bg-green">成功</span>{{# if(d.attempt > 1){ }} <span style="color:#999;font-size:10px;">#{{ d.attempt }}</span>{{# } }}
{{# } else { }}
<span class="layui-badge layui-bg-red">失败</span>{{# if(d.attempt > 1){ }} <span style="color:#c00;font-size:10px;">#{{ d.attempt }}</span>{{# } }}
{{# } }}
@endverbatim
</script>

{{-- Layui 模板：流式列 --}}
<script type="text/html" id="streamTpl">
@verbatim
{{# if(d.stream === 1 || d.stream === true || d.stream === '1'){ }}
<span class="layui-badge layui-bg-blue">是</span>
{{# } else { }}
<span class="layui-badge layui-bg-gray">否</span>
{{# } }}
@endverbatim
</script>

{{-- Layui 模板：错误信息列（先压缩 URL 再截断，避免长上游地址挤出关键错误） --}}
<script type="text/html" id="errorTpl">
@verbatim
{{# if(d.error_msg){ }}
{{# var msg = String(d.error_msg).replace(/https?:\/\/([^\/\s"']+)/g, '$1'); }}
<span title="{{ d.error_msg }}">{{# if(msg.length > 40){ }}{{ msg.substring(0, 40) }}...{{# } else { }}{{ msg }}{{# } }}</span>
{{# } else { }}
<span class="layui-badge layui-bg-gray">无</span>
{{# } }}
@endverbatim
</script>

{{-- Layui 模板：客户端 IP 列（使用代理时右上角显示"代理"小字，悬停显示代理信息） --}}
<script type="text/html" id="clientIpTpl">
@verbatim
{{# if(d.client_ip){ }}
<div class="client-ip-cell">
    {{ d.client_ip }}
    {{# if(d.proxy_ip){ }}
    <span class="proxy-tag" title="代理：{{ d.proxy_ip }}">代理</span>
    {{# } }}
</div>
{{# } else { }}
<span style="color:#999;">-</span>
{{# } }}
@endverbatim
</script>

<script src="{{ asset('CmsProUi/component/layui/layui.js') }}"></script>
<script src="{{ asset('CmsProUi/component/pear/pear.js') }}"></script>
<script>
layui.use(['table', 'form', 'laydate', 'layer', 'jquery'], function () {
    var table = layui.table, form = layui.form, laydate = layui.laydate, layer = layui.layer, $ = layui.jquery;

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

    // 日期选择器
    laydate.render({ elem: '#searchStartDate', format: 'yyyy-MM-dd' });
    laydate.render({ elem: '#searchEndDate', format: 'yyyy-MM-dd' });

    // 表格列定义（错误信息列作为弹性列，不设 width）
    var cols = [[
        { field: 'id', title: 'ID', width: 80, align: 'center' },
        { field: 'create_time', title: '时间', width: 170 },
        { field: 'account_id', title: '账号', templet: function (d) { return (d.account && d.account.name) ? d.account.name : '-'; } },
        { field: 'model_id', title: '模型', width: 200 },
        { field: 'stream', title: '流式', width: 80, align: 'center', templet: '#streamTpl' },
        { field: 'status', title: '状态', width: 100, align: 'center', templet: '#statusTpl' },
        { field: 'duration_ms', title: '耗时(ms)', width: 110, align: 'right' },
        { field: 'prompt_tokens', title: '输入tokens', width: 110, align: 'right' },
        { field: 'completion_tokens', title: '输出tokens', width: 110, align: 'right' },
        { field: 'total', title: '总tokens', width: 110, align: 'right', templet: function (d) {
            return (parseInt(d.prompt_tokens, 10) || 0) + (parseInt(d.completion_tokens, 10) || 0);
        } },
        { field: 'client_ip', title: '客户端IP', width: 140, align: 'center', templet: '#clientIpTpl' },
        { field: 'error_msg', title: '错误信息', minWidth: 200, templet: '#errorTpl' }
    ]];

    // 渲染表格
    var tableIns = table.render({
        elem: '#logTable',
        url: '/admin/cmspro/codexproxy/logs/list',
        method: 'GET',
        where: getSearchParams(),
        request: {
            pageName: 'page',
            limitName: 'per_page'
        },
        response: {
            statusCode: 0
        },
        parseData: function (res) {
            return {
                code: 0,
                msg: '',
                count: res.pagination ? res.pagination.total : 0,
                data: res.items || []
            };
        },
        cols: cols,
        skin: false,
        page: {
            layout: ['count', 'prev', 'page', 'next', 'limit'],
            groups: 5,
            limit: 15,
            limits: [15, 30, 50, 100]
        },
        text: { none: '暂无调用日志' }
    });

    // 双击行查看日志详情（完整错误信息）
    table.on('rowDouble(logTable)', function (obj) {
        var data = obj.data;
        if (!data || !data.id) {
            return;
        }
        var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
        $.ajax({
            url: '/admin/cmspro/codexproxy/logs/' + data.id,
            type: 'GET',
            dataType: 'json',
            success: function (res) {
                layer.close(loadIdx);
                if (res.code === 0 && res.data) {
                    showLogDetail(res.data);
                } else {
                    layer.msg(res.message || '获取详情失败', { icon: 2 });
                }
            },
            error: function (xhr) {
                layer.close(loadIdx);
                if (xhr.status === 401) {
                    return;
                }
                layer.msg('请求失败', { icon: 2 });
            }
        });
    });

    // 渲染日志详情弹窗
    function showLogDetail(d) {
        var statusHtml = (d.status === 1 || d.status === true || d.status === '1')
            ? '<span class="layui-badge layui-bg-green">成功</span>'
            : '<span class="layui-badge layui-bg-red">失败</span>';
        var streamHtml = (d.stream === 1 || d.stream === true)
            ? '<span class="layui-badge layui-bg-blue">是</span>'
            : '<span class="layui-badge layui-bg-gray">否</span>';
        // 本应用日志表无独立总 token 列，以输入 + 输出折算
        var totalTokens = (parseInt(d.prompt_tokens, 10) || 0) + (parseInt(d.completion_tokens, 10) || 0);
        var accountName = (d.account && d.account.name) ? d.account.name : '';
        // 错误信息完整展示（预格式化保留换行）
        var errorHtml = d.error_msg
            ? '<pre style="white-space:pre-wrap;word-break:break-all;background:#fff5f5;border:1px solid #ffd6d6;border-radius:4px;padding:10px;margin:0;max-height:300px;overflow-y:auto;font-size:13px;line-height:1.6;color:#d32f2f;">' + escapeHtml(d.error_msg) + '</pre>'
            : '<span class="layui-badge layui-bg-gray">无</span>';

        var html = ''
            + '<div style="padding:15px;">'
            + '  <table class="layui-table" lay-size="sm" style="margin:0;">'
            + '    <colgroup><col width="130"><col></colgroup>'
            + '    <tbody>'
            + '      <tr><td style="background:#fafafa;">日志ID</td><td>' + d.id + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">时间</td><td>' + (d.create_time || '-') + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">账号</td><td>' + (accountName ? escapeHtml(accountName) : '<span style="color:#999;">-</span>') + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">模型</td><td>' + escapeHtml(d.model_id || '-') + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">流式</td><td>' + streamHtml + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">状态</td><td>' + statusHtml + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">错误分类</td><td>' + (d.error_kind ? '<span style="color:#ff6a00;">' + errorKindLabel(d.error_kind) + '</span>' : '<span style="color:#999;">-</span>') + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">尝试轮次</td><td>' + (d.attempt > 1 ? '第 ' + d.attempt + ' 次（换号重试中间态）' : '首轮') + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">耗时</td><td>' + (d.duration_ms != null ? d.duration_ms + ' ms' : '-') + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">输入 Tokens</td><td>' + (d.prompt_tokens != null ? d.prompt_tokens : '-') + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">输出 Tokens</td><td>' + (d.completion_tokens != null ? d.completion_tokens : '-') + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">总 Tokens</td><td>' + totalTokens + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">客户端 IP</td><td>' + (d.client_ip || '-') + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">代理</td><td>' + (d.proxy_ip ? '<span style="color:#ff6a00;">' + escapeHtml(d.proxy_ip) + '</span>' : '<span style="color:#999;">直连（未使用代理）</span>') + '</td></tr>'
            + '      <tr><td style="background:#fafafa;">账号 ID</td><td>' + (d.account_id != null ? d.account_id : '-') + '</td></tr>'
            + '      <tr><td style="background:#fafafa;vertical-align:top;">错误信息</td><td>' + errorHtml + '</td></tr>'
            + '    </tbody>'
            + '  </table>'
            + '</div>';

        layer.open({
            type: 1,
            title: '日志详情 #' + d.id,
            area: ['680px', '560px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: html,
            btn: ['复制错误信息', '关闭'],
            btn1: function (idx, layero) {
                if (!d.error_msg) {
                    layer.msg('该日志无错误信息', { icon: 0 });
                    return;
                }
                var input = document.createElement('textarea');
                input.value = d.error_msg;
                document.body.appendChild(input);
                input.select();
                try {
                    document.execCommand('copy');
                    layer.msg('错误信息已复制', { icon: 1, time: 1500 });
                } catch (e) {
                    layer.msg('复制失败，请手动选择', { icon: 2 });
                }
                document.body.removeChild(input);
            },
            btn2: function () { return true; }
        });
    }

    // 错误分类中文标签（与 CallLog 常量值域对应：auth/quota/network/upstream/empty）
    function errorKindLabel(k) {
        var map = {
            auth: '鉴权失败',
            quota: '配额耗尽',
            network: '网络异常',
            upstream: '上游错误',
            empty: '空响应'
        };
        return map[k] || k;
    }

    // HTML 转义，防止错误信息中的 HTML 标签被解析
    function escapeHtml(str) {
        if (str == null) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    // 收集搜索参数
    function getSearchParams() {
        return {
            status: $('#searchStatus').val(),
            account: $('#searchAccount').val(),
            model_id: $('#searchModel').val(),
            start_date: $('#searchStartDate').val(),
            end_date: $('#searchEndDate').val()
        };
    }

    // 搜索
    form.on('submit(search)', function (data) {
        // 使用 Layui 表单字段（data.field），确保 Layui 渲染后的下拉框状态能正确传递
        tableIns.reload({
            where: {
                status: data.field.status || '',
                account: data.field.account || '',
                model_id: data.field.model_id || '',
                start_date: data.field.start_date || '',
                end_date: data.field.end_date || ''
            },
            page: { curr: 1 }
        });
        return false;
    });

    // 重置
    $('#resetBtn').on('click', function () {
        setTimeout(function () {
            $('#searchStatus').val('');
            $('#searchAccount').val('');
            $('#searchModel').val('');
            $('#searchStartDate').val('');
            $('#searchEndDate').val('');
            form.render('select');
            tableIns.reload({
                where: getSearchParams(),
                page: { curr: 1 }
            });
        }, 0);
    });

    // 清空日志（TRUNCATE 不可恢复，二次确认）
    $('#clearBtn').on('click', function () {
        layer.confirm(
            '确定要清空全部调用日志吗？<br><span style="color:#ff5722;">此操作不可恢复，将删除所有日志记录并重置 ID。</span>',
            { icon: 3, title: '确认清空日志', shade: [0.5, '#000'], shadeClose: 0, closeBtn: 1 },
            function (idx) {
                layer.close(idx);
                var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
                $.ajax({
                    url: '/admin/cmspro/codexproxy/logs/clear',
                    type: 'DELETE',
                    dataType: 'json',
                    success: function (res) {
                        layer.close(loadIdx);
                        if (res.code === 0 || res.success) {
                            layer.msg(res.message || '日志已清空', { icon: 1, time: 1500 }, function () {
                                tableIns.reload({ page: { curr: 1 } });
                            });
                        } else {
                            layer.msg(res.message || '清空失败', { icon: 2, time: 2000 });
                        }
                    },
                    error: function (xhr) {
                        layer.close(loadIdx);
                        if (xhr.status === 401) {
                            return;
                        }
                        var msg = '请求失败';
                        try {
                            var er = JSON.parse(xhr.responseText);
                            if (er.message) msg = er.message;
                        } catch (e) {}
                        layer.msg(msg, { icon: 2, time: 2000 });
                    }
                });
            }
        );
    });
});
</script>
</body>
</html>