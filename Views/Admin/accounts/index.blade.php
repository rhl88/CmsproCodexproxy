<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Codex 账号管理</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
    <style>
        .pear-container { padding: 15px; }
        .page-title { font-size: 18px; font-weight: 600; margin-bottom: 15px; color: #333; }
        .page-title i { margin-right: 8px; color: #1e9fff; }
    </style>
</head>
<body>
<div class="pear-container">
    <div class="page-title"><i class="fa fa-user-circle"></i> Codex 账号管理</div>
    {{-- 搜索条件卡 --}}
    <div class="layui-card">
        <div class="layui-card-body">
            <form class="layui-form" lay-filter="accountFilter">
                <div class="layui-form-item layui-inline-group">
                    <div class="layui-inline">
                        <label class="layui-form-label">关键词</label>
                        <div class="layui-input-inline" style="width:220px;">
                            <input type="text" name="keyword" id="keyword" placeholder="账号名称 / 邮箱 / 账号ID / 备注" autocomplete="off" class="layui-input">
                        </div>
                    </div>
                    <div class="layui-inline">
                        <button class="layui-btn layui-btn-sm" lay-submit lay-filter="btnSearch"><i class="fa fa-search"></i> 搜索</button>
                        <button type="reset" class="layui-btn layui-btn-sm layui-btn-primary" id="btnReset"><i class="fa fa-refresh"></i> 重置</button>
                        <button type="button" class="layui-btn layui-btn-sm layui-btn-normal" id="btnAdd"><i class="fa fa-plus"></i> 新增账号</button>
                        <button type="button" class="layui-btn layui-btn-sm" id="btnImport"><i class="fa fa-download"></i> 批量导入</button>
                        <button type="button" class="layui-btn layui-btn-sm layui-btn-warm" id="btnTestAll"><i class="fa fa-stethoscope"></i> 测试全部</button>
                        <button type="button" class="layui-btn layui-btn-sm layui-btn-primary" id="btnRefreshUsageAll"><i class="fa fa-tachometer"></i> 刷新用量</button>
                    </div>
                </div>
            </form>
            <table id="accountTable" lay-filter="accountTable"></table>
        </div>
    </div>
</div>

{{-- 状态列模板：文案取模型 status_text 访问器，颜色按 status 数值区分 --}}
<script type="text/html" id="statusTpl">
@verbatim
    {{# if(d.status === 1){ }}
    <span class="layui-badge layui-bg-green">{{ d.status_text || '正常' }}</span>
    {{# } else if(d.status === 2){ }}
    <span class="layui-badge layui-bg-orange">{{ d.status_text || '额度耗尽' }}</span>
    {{# } else if(d.status === 3){ }}
    <span class="layui-badge layui-bg-red">{{ d.status_text || '认证失败' }}</span>
    {{# } else { }}
    <span class="layui-badge layui-bg-gray">{{ d.status_text || '已禁用' }}</span>
    {{# } }}
@endverbatim
</script>

{{-- 优先级列模板 --}}
<script type="text/html" id="priorityTpl">
@verbatim
    {{# if(d.priority === 1){ }}
    <span class="layui-badge layui-bg-red">优先</span>
    {{# } else { }}
    <span class="layui-badge layui-bg-gray">普通</span>
    {{# } }}
@endverbatim
</script>

{{-- 耗尽模型列模板 --}}
{{-- 显示耗尽模型数量，点击查看详情（鼠标悬停样式提示可点击） --}}
<script type="text/html" id="quotaTpl">
@verbatim
    {{# if(d.quotas && d.quotas.length > 0){ }}
    <a lay-event="viewQuota" style="cursor:pointer;color:#FF5722;" title="点击查看耗尽模型详情">
        {{ d.quotas.length }} 个
    </a>
    {{# } else { }}
    <span style="color:#999;">-</span>
    {{# } }}
@endverbatim
</script>

{{-- 用量列模板：显示主窗口已用百分比与周期，点击查看完整用量详情 --}}
<script type="text/html" id="usageTpl">
@verbatim
    {{# if(!d.usage_snapshot || !d.usage_snapshot.primary_window){ }}
    <a lay-event="viewUsage" style="cursor:pointer;color:#999;" title="点击查看用量详情">未刷新</a>
    {{# } else { }}
    {{# var p = d.usage_snapshot.primary_window; var cls = p.used_percent >= 90 ? 'layui-bg-red' : (p.used_percent >= 70 ? 'layui-bg-orange' : 'layui-bg-green'); }}
    <a lay-event="viewUsage" style="cursor:pointer;" title="点击查看用量详情">
        <span class="layui-badge {{ cls }}">{{ p.used_percent }}%</span>
        <span style="color:#999;font-size:12px;margin-left:4px;">{{ p.window_label }}</span>
    </a>
    {{# } }}
@endverbatim
</script>

{{-- 操作列模板 --}}
<script type="text/html" id="actionTpl">
@verbatim
    <a class="layui-btn layui-btn-xs" lay-event="edit">编辑</a>
    {{# if(d.status === 3){ }}
    <a class="layui-btn layui-btn-xs layui-btn-danger" lay-event="reauth">重新授权</a>
    {{# } }}
    {{# if(d.priority === 1){ }}
    <a class="layui-btn layui-btn-xs layui-btn-warm" lay-event="unpriority">取消</a>
    {{# } else { }}
    <a class="layui-btn layui-btn-xs" lay-event="priority">优先</a>
    {{# } }}
    <a class="layui-btn layui-btn-xs layui-btn-normal" lay-event="test">测试</a>
    <a class="layui-btn layui-btn-xs layui-btn-danger" lay-event="del">删除</a>
@endverbatim
</script>

<script src="{{ asset('CmsProUi/component/layui/layui.js') }}"></script>
<script src="{{ asset('CmsProUi/component/pear/pear.js') }}"></script>
<script>
layui.use(['table', 'form', 'layer', 'jquery'], function () {
    var table = layui.table,
        form = layui.form,
        layer = layui.layer,
        $ = layui.jquery;

    // HTML 转义：名称 / 邮箱 / 备注 / 错误信息等由外部录入，拼入模板前统一转义，防注入
    function escapeHtml(s) {
        return s == null ? '' : String(s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    // CSRF Token + 401 处理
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

    var cols = [[
        { title: 'ID', field: 'id', align: 'center', width: 70, sort: true },
        { title: '账号名称', field: 'name', minWidth: 150, templet: function (d) {
            return d.name ? escapeHtml(d.name) : '<span style="color:#999;">-</span>';
        } },
        { title: '邮箱', field: 'email', minWidth: 180, templet: function (d) {
            return d.email ? escapeHtml(d.email) : '<span style="color:#999;">-</span>';
        } },
        { title: '订阅类型', field: 'plan_type', align: 'center', width: 140, templet: function (d) {
            if (!d.plan_type) {
                return '<span style="color:#999;">-</span>';
            }
            return '<span class="layui-badge layui-bg-blue" title="' + escapeHtml(d.plan_type) + '">' + escapeHtml(d.plan_name || d.plan_type) + '</span>';
        } },
        { title: '用量', field: 'usage_snapshot', align: 'center', width: 200, templet: '#usageTpl' },
        { title: '状态', field: 'status', align: 'center', width: 100, templet: '#statusTpl' },
        { title: '优先级', field: 'priority', align: 'center', width: 90, templet: '#priorityTpl' },
        { title: '调用次数', field: 'call_count', align: 'center', width: 100, sort: true },
        { title: '最后使用时间', field: 'last_used_at', align: 'center', width: 170, templet: function (d) { return d.last_used_at || '-'; } },
        { title: '占用出口', field: 'bound_proxy', align: 'center', width: 150, templet: function (d) {
            if (!d.bound_proxy) return '<span style="color:#999;">-</span>';
            if (d.bound_proxy === '直连本地') return '<span class="layui-badge layui-bg-cyan">直连本地</span>';
            return '<span style="font-family:monospace;font-size:12px;color:#1e9fff;">' + escapeHtml(d.bound_proxy) + '</span>';
        } },
        { title: '耗尽模型', field: 'quotas', align: 'center', width: 110, templet: '#quotaTpl' },
        { title: '备注', field: 'remark', minWidth: 130, templet: function (d) {
            return d.remark ? escapeHtml(d.remark) : '<span style="color:#999;">-</span>';
        } },
        { title: '最后错误', field: 'last_error', minWidth: 160, templet: function (d) {
            if (!d.last_error) return '<span style="color:#999;">-</span>';
            return '<span style="color:#FF5722;font-size:12px;" title="' + escapeHtml(d.last_error) + '">' + escapeHtml(d.last_error) + '</span>';
        } },
        { title: '创建时间', field: 'create_time', align: 'center', width: 170 },
        { title: '操作', toolbar: '#actionTpl', align: 'center', width: 360, fixed: 'right' }
    ]];

    table.render({
        elem: '#accountTable',
        url: '/admin/cmspro/codexproxy/accounts/list',
        request: { pageName: 'page', limitName: 'per_page' },
        response: { statusCode: 0 },
        page: {
            layout: ['count', 'prev', 'page', 'next', 'limit'],
            groups: 5,
            limit: 15,
            limits: [15, 30, 50, 100]
        },
        cols: cols,
        skin: false,
        parseData: function (res) {
            return {
                code: 0,
                msg: '',
                count: res.pagination ? res.pagination.total : 0,
                data: res.items || []
            };
        }
    });

    // 搜索
    form.on('submit(btnSearch)', function (data) {
        table.reload('accountTable', { where: data.field, page: { curr: 1 } });
        return false;
    });

    // 重置
    $('#btnReset').on('click', function () {
        $('#keyword').val('');
        table.reload('accountTable', { where: { keyword: '' }, page: { curr: 1 } });
    });

    // 新增账号
    $('#btnAdd').on('click', function () {
        layer.open({
            type: 2,
            title: '新增账号',
            area: ['620px', '620px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: '/admin/cmspro/codexproxy/accounts/create',
            end: function () {
                reloadTable();
            }
        });
    });

    // 批量导入：粘贴一份或多份 auth.json 内容，一次导入多个账号
    $('#btnImport').on('click', function () {
        var html = '<div style="padding:18px 20px;">';
        html += '<div class="layui-form-item layui-form-text" style="margin-bottom:12px;">';
        html += '<label class="layui-form-label" style="width:80px;">auth.json</label>';
        html += '<div class="layui-input-block" style="margin-left:80px;">';
        html += '<textarea id="importAuthJson" class="layui-textarea" rows="10" placeholder="粘贴一份或多份 auth.json 内容&#10;支持：单份 JSON、多份拼接、JSON 数组"></textarea>';
        html += '<div style="margin-top:6px;color:#999;font-size:12px;line-height:1.7;">';
        html += '<i class="fa fa-info-circle"></i> 凭证来源：本机 <code>~/.codex/auth.json</code>，可一次粘贴多份批量导入，逐条解析入库，单条失败不影响其它条目。';
        html += '</div></div></div>';
        html += '<div class="layui-form-item" style="margin-bottom:12px;">';
        html += '<label class="layui-form-label" style="width:80px;">名称前缀</label>';
        html += '<div class="layui-input-block" style="margin-left:80px;">';
        html += '<input type="text" id="importNamePrefix" class="layui-input" placeholder="可选，留空则默认用邮箱命名，多条时自动追加序号" autocomplete="off">';
        html += '</div></div>';
        html += '<div class="layui-form-item" style="margin-bottom:12px;">';
        html += '<label class="layui-form-label" style="width:80px;">备注</label>';
        html += '<div class="layui-input-block" style="margin-left:80px;">';
        html += '<input type="text" id="importRemark" class="layui-input" placeholder="可选，统一写入本批账号备注" autocomplete="off">';
        html += '</div></div>';
        html += '<div class="layui-form-item" style="margin-bottom:12px;">';
        html += '<label class="layui-form-label" style="width:80px;">优先级</label>';
        html += '<div class="layui-input-block" style="margin-left:80px;">';
        html += '<select id="importPriority"><option value="0" selected>普通</option><option value="1">优先</option></select>';
        html += '</div></div>';
        html += '<div class="layui-form-item" style="margin-bottom:12px;">';
        html += '<label class="layui-form-label" style="width:80px;">状态</label>';
        html += '<div class="layui-input-block" style="margin-left:80px;">';
        html += '<select id="importStatus"><option value="1" selected>启用</option><option value="0">禁用</option></select>';
        html += '</div></div>';
        html += '<div style="text-align:right;margin-top:6px;">';
        html += '<button type="button" class="layui-btn layui-btn-normal layui-btn-sm" id="btnImportSubmit"><i class="fa fa-upload"></i> 开始导入</button>';
        html += '</div>';
        html += '</div>';

        layer.open({
            type: 1,
            title: '批量导入 Codex 账号',
            area: ['720px', '640px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: html,
            success: function (layero) {
                form.render('select');
                layero.find('#btnImportSubmit').on('click', function () {
                    var authJson = layero.find('#importAuthJson').val().trim();
                    if (!authJson) {
                        layer.msg('请粘贴 auth.json 内容', { icon: 2 });
                        return;
                    }
                    var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
                    $.ajax({
                        url: '/admin/cmspro/codexproxy/accounts/import',
                        type: 'POST',
                        dataType: 'json',
                        data: {
                            auth_json: authJson,
                            name_prefix: layero.find('#importNamePrefix').val().trim(),
                            remark: layero.find('#importRemark').val().trim(),
                            priority: layero.find('#importPriority').val(),
                            status: layero.find('#importStatus').val()
                        },
                        success: function (res) {
                            layer.close(loadIdx);
                            if (res.success) {
                                showImportResult(res);
                                reloadTable();
                            } else {
                                layer.msg(res.message || '导入失败', { icon: 2, time: 2500 });
                            }
                        },
                        error: function (xhr) {
                            layer.close(loadIdx);
                            if (xhr.status === 401) return;
                            var msg = '请求失败';
                            try {
                                var er = JSON.parse(xhr.responseText);
                                if (er.message) msg = er.message;
                            } catch (e) {}
                            layer.msg(msg, { icon: 2, time: 2500 });
                        }
                    });
                });
            }
        });
    });

    // 展示批量导入结果明细
    function showImportResult(res) {
        var data = res.data || {};
        var details = data.details || [];
        var html = '<div style="padding:15px 20px;max-height:420px;overflow-y:auto;">';
        html += '<div style="margin-bottom:10px;color:#666;font-size:13px;">' + escapeHtml(res.message || '') + '</div>';
        if (details.length > 0) {
            html += '<table class="layui-table" style="margin:0;">';
            html += '<thead><tr><th style="width:40px;text-align:center;">#</th><th>账号名称</th><th>邮箱</th><th style="width:80px;text-align:center;">结果</th><th>信息</th></tr></thead><tbody>';
            for (var i = 0; i < details.length; i++) {
                var r = details[i];
                var badge = r.success
                    ? '<span class="layui-badge layui-bg-green">成功</span>'
                    : '<span class="layui-badge layui-bg-red">失败</span>';
                html += '<tr>';
                html += '<td style="text-align:center;color:#999;">' + escapeHtml(r.index) + '</td>';
                html += '<td>' + escapeHtml(r.name || '-') + '</td>';
                html += '<td>' + (r.email ? escapeHtml(r.email) : '<span style="color:#999;">-</span>') + '</td>';
                html += '<td style="text-align:center;">' + badge + '</td>';
                html += '<td style="color:#666;font-size:12px;">' + escapeHtml(r.message || '-') + '</td>';
                html += '</tr>';
            }
            html += '</tbody></table>';
        }
        html += '</div>';

        layer.open({
            type: 1,
            title: '导入结果',
            area: ['760px', '520px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: html
        });
    }

    // 测试全部：轮询测试所有账号，完成后刷新列表
    $('#btnTestAll').on('click', function () {
        var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
        $.ajax({
            url: '/admin/cmspro/codexproxy/accounts/test-all',
            type: 'POST',
            dataType: 'json',
            success: function (res) {
                layer.close(loadIdx);
                if (res.success) {
                    // 展示每个账号的测试结果
                    var rows = res.data || [];
                    var html = '<div style="padding:15px 20px;max-height:400px;overflow-y:auto;">';
                    html += '<div style="margin-bottom:10px;color:#666;font-size:13px;">' + escapeHtml(res.message || '') + '</div>';
                    html += '<table class="layui-table" style="margin:0;">';
                    html += '<thead><tr><th style="width:40px;text-align:center;">#</th><th>账号名称</th><th style="width:80px;text-align:center;">结果</th><th>信息</th></tr></thead><tbody>';
                    for (var i = 0; i < rows.length; i++) {
                        var r = rows[i];
                        var badge = r.success
                            ? '<span class="layui-badge layui-bg-green">成功</span>'
                            : '<span class="layui-badge layui-bg-red">失败</span>';
                        html += '<tr>';
                        html += '<td style="text-align:center;color:#999;">' + (i + 1) + '</td>';
                        html += '<td>' + escapeHtml(r.name || '-') + '</td>';
                        html += '<td style="text-align:center;">' + badge + '</td>';
                        html += '<td style="color:#666;font-size:12px;">' + escapeHtml(r.message || '-') + '</td>';
                        html += '</tr>';
                    }
                    html += '</tbody></table></div>';

                    layer.open({
                        type: 1,
                        title: '测试全部结果',
                        area: ['700px', '500px'],
                        shade: [0.5, '#000'],
                        shadeClose: 0,
                        closeBtn: 1,
                        content: html
                    });
                    // 测试完成后刷新列表，同步最新状态
                    table.reload('accountTable');
                } else {
                    layer.msg(res.message || '测试全部失败', { icon: 2, time: 2000 });
                }
            },
            error: function (xhr) {
                layer.close(loadIdx);
                if (xhr.status === 401) return;
                var msg = '请求失败';
                try {
                    var er = JSON.parse(xhr.responseText);
                    if (er.message) msg = er.message;
                } catch (e) {}
                layer.msg(msg, { icon: 2, time: 2000 });
            }
        });
    });

    // 刷新用量：逐个实时拉取全部非禁用账号的上游用量，展示结果明细后刷新列表
    $('#btnRefreshUsageAll').on('click', function () {
        var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
        $.ajax({
            url: '/admin/cmspro/codexproxy/accounts/refresh-usage-all',
            type: 'POST',
            dataType: 'json',
            success: function (res) {
                layer.close(loadIdx);
                if (res.success) {
                    showRefreshUsageResult(res);
                } else {
                    layer.msg(res.message || '刷新用量失败', { icon: 2, time: 2000 });
                }
            },
            error: function (xhr) {
                layer.close(loadIdx);
                if (xhr.status === 401) return;
                var msg = '请求失败';
                try {
                    var er = JSON.parse(xhr.responseText);
                    if (er.message) msg = er.message;
                } catch (e) {}
                layer.msg(msg, { icon: 2, time: 2000 });
            }
        });
    });

    // 展示批量刷新用量结果明细
    function showRefreshUsageResult(res) {
        var rows = res.data || [];
        var html = '<div style="padding:15px 20px;max-height:420px;overflow-y:auto;">';
        html += '<div style="margin-bottom:10px;color:#666;font-size:13px;">' + escapeHtml(res.message || '') + '</div>';
        html += '<table class="layui-table" style="margin:0;">';
        html += '<thead><tr><th style="width:40px;text-align:center;">#</th><th>账号名称</th><th style="width:140px;text-align:center;">订阅类型</th><th style="width:80px;text-align:center;">结果</th><th>信息</th></tr></thead><tbody>';
        for (var i = 0; i < rows.length; i++) {
            var r = rows[i];
            var badge = r.success
                ? '<span class="layui-badge layui-bg-green">成功</span>'
                : '<span class="layui-badge layui-bg-red">失败</span>';
            var planName = (r.usage && r.usage.plan_name) ? escapeHtml(r.usage.plan_name) : '-';
            html += '<tr>';
            html += '<td style="text-align:center;color:#999;">' + (i + 1) + '</td>';
            html += '<td>' + escapeHtml(r.name || '-') + '</td>';
            html += '<td style="text-align:center;">' + planName + '</td>';
            html += '<td style="text-align:center;">' + badge + '</td>';
            html += '<td style="color:#666;font-size:12px;">' + escapeHtml(r.message || '-') + '</td>';
            html += '</tr>';
        }
        html += '</tbody></table></div>';

        layer.open({
            type: 1,
            title: '刷新用量结果',
            area: ['760px', '500px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            // 关闭结果弹窗后刷新列表，确保页面展示最新用量数据
            end: function () {
                reloadTable();
            },
            content: html
        });
    }

    // 双击行：展示账号详细信息
    table.on('rowDouble(accountTable)', function (obj) {
        showAccountDetail(obj.data);
    });

    // 工具条事件
    table.on('tool(accountTable)', function (obj) {
        var data = obj.data;
        if (obj.event === 'viewQuota') {
            // 查看账号耗尽模型详情
            showQuotaDetail(data);
        } else if (obj.event === 'viewUsage') {
            // 查看账号用量详情（按订阅类型展示，可实时刷新）
            showUsageDetail(data);
        } else if (obj.event === 'edit') {
            layer.open({
                type: 2,
                title: '编辑账号 - ' + (data.name || ''),
                area: ['620px', '620px'],
                shade: [0.5, '#000'],
                shadeClose: 0,
                closeBtn: 1,
                content: '/admin/cmspro/codexproxy/accounts/' + data.id + '/edit',
                end: function () {
                    reloadTable();
                }
            });
        } else if (obj.event === 'reauth') {
            // 重新授权：打开账号编辑弹窗，粘贴新的 auth.json 替换凭证
            layer.open({
                type: 2,
                title: '重新授权 - ' + (data.name || ''),
                area: ['620px', '620px'],
                shade: [0.5, '#000'],
                shadeClose: 0,
                closeBtn: 1,
                content: '/admin/cmspro/codexproxy/accounts/' + data.id + '/edit',
                end: function () {
                    reloadTable();
                }
            });
        } else if (obj.event === 'priority' || obj.event === 'unpriority') {
            // 设置/取消优先使用
            var isPriority = obj.event === 'priority';
            var actionText = isPriority ? '设为优先使用' : '取消优先使用';
            layer.confirm(
                '确定将账号「' + (data.name || '') + '」' + actionText + '？',
                { icon: 3, title: '确认操作' },
                function (idx) {
                    layer.close(idx);
                    $.ajax({
                        url: '/admin/cmspro/codexproxy/accounts/' + data.id + '/priority',
                        type: 'PUT',
                        contentType: 'application/json',
                        data: JSON.stringify({ priority: isPriority ? 1 : 0 }),
                        dataType: 'json',
                        success: function (res) {
                            if (res.code === 0 || res.success) {
                                layer.msg(res.message || (actionText + '成功'), { icon: 1, time: 1500 }, function () {
                                    table.reload('accountTable');
                                });
                            } else {
                                layer.msg(res.message || (actionText + '失败'), { icon: 2 });
                            }
                        },
                        error: function (xhr) {
                            if (xhr.status === 401) return;
                            var msg = '请求失败';
                            try {
                                var er = JSON.parse(xhr.responseText);
                                if (er.message) msg = er.message;
                            } catch (e) {}
                            layer.msg(msg, { icon: 2 });
                        }
                    });
                }
            );
        } else if (obj.event === 'test') {
            var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
            $.ajax({
                url: '/admin/cmspro/codexproxy/accounts/' + data.id + '/test',
                type: 'POST',
                dataType: 'json',
                success: function (res) {
                    layer.close(loadIdx);
                    if (res.success) {
                        // 测试成功：仅提示，不刷新列表
                        layer.msg(res.message || '连通性测试成功', { icon: 1, time: 1500 });
                    } else {
                        // 测试失败：提示并刷新列表，同步展示认证失败等状态变化
                        layer.msg(res.message || '连通性测试失败', { icon: 2, time: 2000 }, function () {
                            table.reload('accountTable');
                        });
                    }
                },
                error: function (xhr) {
                    layer.close(loadIdx);
                    var msg = '请求失败';
                    try {
                        var er = JSON.parse(xhr.responseText);
                        if (er.message) msg = er.message;
                    } catch (e) {}
                    layer.msg(msg, { icon: 2, time: 3000 });
                }
            });
        } else if (obj.event === 'del') {
            layer.confirm('确定删除账号「' + (data.name || '') + '」？删除后无法恢复。', { icon: 3, title: '确认删除' }, function (idx) {
                layer.close(idx);
                var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
                $.ajax({
                    url: '/admin/cmspro/codexproxy/accounts/' + data.id,
                    type: 'DELETE',
                    dataType: 'json',
                    success: function (res) {
                        layer.close(loadIdx);
                        if (res.success) {
                            layer.msg('删除成功', { icon: 1, time: 1000 }, function () {
                                reloadTable();
                            });
                        } else {
                            layer.msg(res.message || '删除失败', { icon: 2 });
                        }
                    },
                    error: function () {
                        layer.close(loadIdx);
                        layer.msg('请求失败', { icon: 2 });
                    }
                });
            });
        }
    });

    // 刷新表格（本页表格优先；本页无表格容器时回退 iframe 父窗口，兼容嵌套场景）
    function reloadTable() {
        if (document.getElementById('accountTable')) {
            table.reload('accountTable');
        } else if (parent && parent.layui && parent.layui.table) {
            parent.layui.table.reload('accountTable');
        } else {
            table.reload('accountTable');
        }
    }

    // 显示账号详细信息（双击行触发）
    function showAccountDetail(d) {
        var statusMap = { 0: '已禁用', 1: '正常', 2: '额度耗尽', 3: '认证失败' };
        var status = d.status_text || statusMap[d.status] || ('未知(' + d.status + ')');

        // 授权时长计算（对比授权时间）
        var authInfo = '';
        if (d.auth_time) {
            var authTime = new Date(d.auth_time.replace(/-/g, '/'));
            var now = new Date();
            var diffMs = now - authTime;
            var diffMin = Math.floor(diffMs / 60000);
            var diffText = '';
            if (diffMin < 60) {
                diffText = diffMin + ' 分钟';
            } else if (diffMin < 1440) {
                diffText = Math.floor(diffMin / 60) + ' 小时 ' + (diffMin % 60) + ' 分钟';
            } else {
                diffText = Math.floor(diffMin / 1440) + ' 天 ' + Math.floor((diffMin % 1440) / 60) + ' 小时';
            }
            authInfo = '<tr><td style="width:140px;color:#999;">授权时间</td><td>' + escapeHtml(d.auth_time) + '</td></tr>';
            authInfo += '<tr><td style="color:#999;">当前时间</td><td>' + formatNow() + '</td></tr>';
            authInfo += '<tr><td style="color:#999;">已用时长</td><td><b style="color:#FF5722;">' + diffText + '</b></td></tr>';
        } else {
            authInfo = '<tr><td style="color:#999;">授权时间</td><td>未记录</td></tr>';
        }

        var html = '<div style="padding:15px 20px;">';
        html += '<div style="margin-bottom:10px;color:#666;font-size:13px;">账号「<b style="color:#333;">' + escapeHtml(d.name || '') + '</b>」详细信息</div>';
        html += '<table class="layui-table" style="margin:0;">';
        html += '<tbody>';
        html += '<tr><td style="width:140px;color:#999;">ID</td><td>' + (d.id || '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">账号名称</td><td>' + escapeHtml(d.name || '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">邮箱</td><td>' + (d.email ? escapeHtml(d.email) : '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">账号 ID</td><td style="font-family:monospace;font-size:12px;">' + (d.account_id ? escapeHtml(d.account_id) : '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">订阅类型</td><td>' + (d.plan_type ? escapeHtml(d.plan_type) : '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">状态</td><td>' + escapeHtml(status) + '</td></tr>';
        html += '<tr><td style="color:#999;">优先级</td><td>' + (d.priority === 1 ? '<span class="layui-badge layui-bg-red">优先</span>' : '普通') + '</td></tr>';
        html += '<tr><td style="color:#999;">调用次数</td><td>' + (d.call_count || 0) + '</td></tr>';
        html += '<tr><td style="color:#999;">最后使用时间</td><td>' + (d.last_used_at ? escapeHtml(d.last_used_at) : '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">占用出口</td><td>' + (d.bound_proxy ? escapeHtml(d.bound_proxy) : '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">令牌过期时间</td><td>' + (d.token_expires_at ? escapeHtml(d.token_expires_at) : '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">创建时间</td><td>' + (d.create_time || '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">更新时间</td><td>' + (d.update_time || '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">备注</td><td>' + (d.remark ? escapeHtml(d.remark) : '-') + '</td></tr>';
        html += authInfo;
        html += '<tr><td style="color:#999;">Refresh Token</td><td style="font-family:monospace;font-size:12px;">' + (d.refresh_token_preview || '-') + '</td></tr>';
        if (d.last_error) {
            html += '<tr><td style="color:#999;">最后错误</td><td style="color:#FF5722;font-size:12px;">' + escapeHtml(d.last_error) + '</td></tr>';
        }
        html += '</tbody></table>';

        // 额度耗尽详情
        var quotas = d.quotas || [];
        if (quotas.length > 0) {
            html += '<div style="margin-top:15px;margin-bottom:8px;color:#666;font-size:13px;">额度耗尽 / 恢复时刻：</div>';
            html += '<table class="layui-table" style="margin:0;">';
            html += '<thead><tr><th>模型名称</th><th>真实模型ID</th><th style="width:170px;text-align:center;">恢复时刻</th></tr></thead><tbody>';
            for (var i = 0; i < quotas.length; i++) {
                var q = quotas[i];
                html += '<tr>';
                html += '<td><span class="layui-badge layui-bg-blue">' + escapeHtml(q.model_name || '-') + '</span></td>';
                html += '<td style="color:#666;font-family:monospace;font-size:12px;">' + escapeHtml(q.model_id || '-') + '</td>';
                html += '<td style="text-align:center;">' + (q.exhausted_at ? escapeHtml(q.exhausted_at) : '-') + '</td>';
                html += '</tr>';
            }
            html += '</tbody></table>';
        }

        html += '</div>';

        layer.open({
            type: 1,
            title: '账号详情 - ' + (d.name || ''),
            area: ['680px', '600px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: html
        });
    }

    // 格式化当前时间为 Y-m-d H:i:s
    function formatNow() {
        var d = new Date();
        function p(n) { return n < 10 ? '0' + n : '' + n; }
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
    }

    // 显示账号耗尽模型详情
    function showQuotaDetail(data) {
        var quotas = data.quotas || [];
        if (quotas.length === 0) {
            layer.msg('该账号暂无额度耗尽记录', { icon: 1 });
            return;
        }

        var html = '<div style="padding:15px 20px;">';
        html += '<div style="margin-bottom:10px;color:#666;font-size:13px;">';
        html += '账号「<b style="color:#333;">' + escapeHtml(data.name || '') + '</b>」共有 <b style="color:#FF5722;">' + quotas.length + '</b> 个模型额度耗尽';
        html += '</div>';
        html += '<table class="layui-table" style="margin:0;">';
        html += '<thead><tr>';
        html += '<th style="width:50px;text-align:center;">#</th>';
        html += '<th>模型名称</th>';
        html += '<th>真实模型ID</th>';
        html += '<th style="width:100px;text-align:center;">总tokens</th>';
        html += '<th style="width:80px;text-align:center;">调用数</th>';
        html += '<th style="width:170px;text-align:center;">恢复时刻</th>';
        html += '</tr></thead><tbody>';
        for (var i = 0; i < quotas.length; i++) {
            var q = quotas[i];
            html += '<tr>';
            html += '<td style="text-align:center;color:#999;">' + (i + 1) + '</td>';
            html += '<td><span class="layui-badge layui-bg-blue">' + escapeHtml(q.model_name || '-') + '</span></td>';
            html += '<td style="color:#666;font-family:monospace;font-size:12px;">' + escapeHtml(q.model_id || '-') + '</td>';
            html += '<td style="text-align:center;">' + (q.total_tokens || 0) + '</td>';
            html += '<td style="text-align:center;">' + (q.call_count || 0) + '</td>';
            html += '<td style="text-align:center;">' + (q.exhausted_at ? escapeHtml(q.exhausted_at) : '-') + '</td>';
            html += '</tr>';
        }
        html += '</tbody></table>';
        html += '<div style="margin-top:10px;color:#999;font-size:12px;">';
        html += '<i class="fa fa-info-circle"></i> 到达恢复时刻后记录会被自动清除，恢复该账号+模型组合的可用性';
        html += '</div></div>';

        layer.open({
            type: 1,
            title: '耗尽模型详情',
            area: ['1000px', '500px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: html
        });
    }

    // 滚动窗口 → 单行文字（附加限额表格复用）
    function usageWindowText(w) {
        if (!w) {
            return '<span style="color:#999;">未提供</span>';
        }
        var color = w.used_percent >= 90 ? '#FF5722' : (w.used_percent >= 70 ? '#FFB800' : '#16b777');
        var text = '周期 <b>' + escapeHtml(w.window_label || '-') + '</b>　已用 <b style="color:' + color + ';">' + w.used_percent + '%</b>';
        if (w.reset_at) {
            text += '　重置于 <b>' + escapeHtml(w.reset_at) + '</b>';
        }
        return text;
    }

    // 渲染单个滚动窗口信息行
    function usageWindowRow(label, w) {
        if (!w) {
            return '<tr><td style="width:150px;color:#999;">' + label + '</td><td><span style="color:#999;">未提供</span></td></tr>';
        }
        return '<tr><td style="color:#999;">' + label + '</td><td>' + usageWindowText(w) + '</td></tr>';
    }

    // 渲染点数余额与手动重置次数（Enterprise / Business 等按点数计费套餐）
    function usageCreditsHtml(u) {
        var c = u.credits, r = u.reset_credits;
        if (!c && !r) {
            return '';
        }
        var html = '<div style="margin-top:15px;margin-bottom:8px;color:#666;font-size:13px;">点数与重置次数：</div>';
        html += '<table class="layui-table" style="margin:0;"><tbody>';
        if (c) {
            var balance = c.unlimited ? '不限' : ((c.balance === null || c.balance === undefined) ? '-' : c.balance);
            html += '<tr><td style="width:150px;color:#999;">点数余额</td><td>' + escapeHtml(balance) + '</td></tr>';
            html += '<tr><td style="color:#999;">是否持有可用点数</td><td>' + (c.has_credits ? '是' : '否') + '</td></tr>';
            html += '<tr><td style="color:#999;">超支是否已达上限</td><td>' + (c.overage_limit_reached ? '<span style="color:#FF5722;">已达上限</span>' : '未达上限') + '</td></tr>';
            var local = (c.approx_local_messages === null || c.approx_local_messages === undefined) ? '-' : c.approx_local_messages;
            var cloud = (c.approx_cloud_messages === null || c.approx_cloud_messages === undefined) ? '-' : c.approx_cloud_messages;
            html += '<tr><td style="color:#999;">预计可发消息（本地 / 云端）</td><td>' + escapeHtml(local) + ' / ' + escapeHtml(cloud) + '</td></tr>';
        }
        if (r) {
            html += '<tr><td style="color:#999;">可用手动重置次数</td><td><b>' + r.available_count + '</b> 次（其中 ' + r.applicable_available_count + ' 次可用于本账号）</td></tr>';
        }
        html += '</tbody></table>';
        return html;
    }

    // 渲染附加限额（Pro 专属模型、代码审查等独立额度）
    function usageAdditionalHtml(u) {
        var list = u.additional_rate_limits || [];
        if (list.length === 0) {
            return '';
        }
        var html = '<div style="margin-top:15px;margin-bottom:8px;color:#666;font-size:13px;">附加限额（' + list.length + ' 项）：</div>';
        html += '<table class="layui-table" style="margin:0;">';
        html += '<thead><tr><th style="width:170px;">限额名称</th><th>窗口 / 已用 / 重置</th></tr></thead><tbody>';
        for (var i = 0; i < list.length; i++) {
            html += '<tr><td>' + escapeHtml(list[i].name || '-') + '</td><td style="font-size:12px;line-height:1.9;">';
            html += usageWindowText(list[i].primary_window);
            if (list[i].secondary_window) {
                html += '<br>' + usageWindowText(list[i].secondary_window);
            }
            if (list[i].limit_reached) {
                html += '<br><span style="color:#FF5722;">已达上限</span>';
            }
            html += '</td></tr>';
        }
        html += '</tbody></table>';
        return html;
    }

    // 构建用量详情弹窗内容（按订阅类型展示完整窗口 / 点数 / 附加限额）
    function buildUsageDetailHtml(d) {
        var u = d.usage_snapshot || {};
        var html = '<div style="padding:15px 20px;max-height:520px;overflow-y:auto;">';
        html += '<table class="layui-table" style="margin:0;"><tbody>';
        html += '<tr><td style="width:150px;color:#999;">账号名称</td><td>' + escapeHtml(d.name || '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">邮箱</td><td>' + (d.email ? escapeHtml(d.email) : '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">订阅类型</td><td>' + escapeHtml(u.plan_name || d.plan_name || '-');
        if (d.plan_type) {
            html += ' <span style="color:#999;font-size:12px;">（' + escapeHtml(d.plan_type) + '）</span>';
        }
        html += '</td></tr>';
        html += '<tr><td style="color:#999;">用量重置规则</td><td style="font-size:12px;line-height:1.9;">' + escapeHtml(u.reset_rule || d.reset_rule || '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">数据时间</td><td>' + escapeHtml(d.usage_updated_at || u.updated_at || '尚未刷新') + '</td></tr>';
        html += usageWindowRow('主窗口', u.primary_window);
        html += usageWindowRow('次级窗口', u.secondary_window);
        html += '</tbody></table>';
        html += usageCreditsHtml(u);
        html += usageAdditionalHtml(u);
        if (!u.primary_window && !u.secondary_window) {
            html += '<div style="margin-top:12px;color:#999;font-size:12px;"><i class="fa fa-info-circle"></i> 该账号尚未刷新用量，点击下方「刷新该账号用量」实时拉取上游数据。</div>';
        }
        html += '</div>';
        return html;
    }

    // 显示账号用量详情（按订阅类型展示，支持实时刷新）
    function showUsageDetail(d) {
        layer.open({
            type: 1,
            title: '账号用量 - ' + (d.name || ''),
            area: ['760px', '640px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: buildUsageDetailHtml(d),
            btn: ['刷新该账号用量', '关闭'],
            yes: function (index) {
                refreshAccountUsage(d, index);
            }
        });
    }

    // 实时刷新单个账号用量，成功后重开弹窗并同步列表
    function refreshAccountUsage(d, layerIndex) {
        var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
        $.ajax({
            url: '/admin/cmspro/codexproxy/accounts/' + d.id + '/refresh-usage',
            type: 'POST',
            dataType: 'json',
            success: function (res) {
                layer.close(loadIdx);
                if (res.success && res.usage) {
                    d.usage_snapshot = res.usage;
                    d.usage_updated_at = res.usage.updated_at;
                    d.plan_type = res.usage.plan_type || d.plan_type;
                    d.plan_name = res.usage.plan_name || d.plan_name;
                    d.reset_rule = res.usage.reset_rule || d.reset_rule;
                    if (layerIndex) {
                        layer.close(layerIndex);
                    }
                    showUsageDetail(d);
                    reloadTable();
                } else {
                    layer.msg(res.message || '刷新用量失败', { icon: 2, time: 2500 });
                }
            },
            error: function (xhr) {
                layer.close(loadIdx);
                if (xhr.status === 401) return;
                var msg = '请求失败';
                try {
                    var er = JSON.parse(xhr.responseText);
                    if (er.message) msg = er.message;
                } catch (e) {}
                layer.msg(msg, { icon: 2, time: 3000 });
            }
        });
    }
});
</script>
</body>
</html>