<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>代理 IP 池管理</title>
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
    <div class="page-title"><i class="fa fa-server"></i> 代理 IP 池管理</div>
    {{-- 说明卡 --}}
    <div class="layui-card" style="margin-bottom:15px;">
        <div class="layui-card-body" style="padding:10px 15px;color:#666;font-size:13px;line-height:1.8;">
            <i class="fa fa-info-circle" style="color:#1e9fff;"></i>
            账号请求时优先分配空闲代理出口（支持 http / https / socks5 / socks5h），代理不足时降级直连本地 IP（本地限 1 会话）。
            占用中的代理会绑定到对应账号，账号额度耗尽 / 认证失败 / 禁用 / 删除时自动释放回池。
            <br>
            <i class="fa fa-heartbeat" style="color:#ff6a00;"></i>
            <b>可用性检测</b>：探测每个出口到 Codex 上游的真实链路，链路不通即自动禁用并释放其账号绑定；
            再次检测时链路恢复则自动重新启用（仅针对自动禁用的出口，手动停用的不会被拉起）。运行期调用连续失败达阈值（默认 3 次）也会立即停用该出口。
            注：<b>「代理测试」只探测出口 IP 回显站点</b>，能通不代表到 Codex 上游可用，<b>健康状态请以「检测」为准</b>。
        </div>
    </div>
    <div class="layui-card">
        <div class="layui-card-body">
            <form class="layui-form" lay-filter="proxyFilter">
                <div class="layui-form-item layui-inline-group" style="margin-bottom:10px;">
                    <div class="layui-inline">
                        <label class="layui-form-label">关键词</label>
                        <div class="layui-input-inline" style="width:200px;">
                            <input type="text" name="keyword" id="keyword" placeholder="名称 / 代理地址 / 备注" autocomplete="off" class="layui-input">
                        </div>
                    </div>
                    <div class="layui-inline">
                        <label class="layui-form-label">状态</label>
                        <div class="layui-input-inline" style="width:110px;">
                            <select name="status" id="status" lay-filter="statusSelect">
                                <option value="">全部</option>
                                <option value="1">启用</option>
                                <option value="0">禁用</option>
                            </select>
                        </div>
                    </div>
                    <div class="layui-inline">
                        <button class="layui-btn layui-btn-sm" lay-submit lay-filter="btnSearch"><i class="fa fa-search"></i> 搜索</button>
                        <button type="reset" class="layui-btn layui-btn-sm layui-btn-primary" id="btnReset"><i class="fa fa-refresh"></i> 重置</button>
                    </div>
                </div>
            </form>
            <div class="layui-form-item layui-inline-group" style="margin-bottom:10px;">
                <div class="layui-inline">
                    <button class="layui-btn layui-btn-sm layui-btn-normal" id="btnAdd"><i class="fa fa-plus"></i> 新增代理 IP</button>
                    <button class="layui-btn layui-btn-sm" id="btnImport"><i class="fa fa-download"></i> 订阅导入</button>
                    <button class="layui-btn layui-btn-sm" id="btnRefresh"><i class="fa fa-refresh"></i> 刷新状态</button>
                    <button class="layui-btn layui-btn-sm layui-btn-warm" id="btnTestAll"><i class="fa fa-stethoscope"></i> 代理测试</button>
                    <button class="layui-btn layui-btn-sm layui-btn-danger" id="btnCheckAll"><i class="fa fa-heartbeat"></i> 可用性检测</button>
                    <button class="layui-btn layui-btn-sm layui-btn-danger" id="btnBatchDelete" style="display:none;"><i class="fa fa-trash"></i> 批量删除</button>
                    <span id="selCountTip" style="display:none;color:#ff5722;font-size:12px;margin-left:6px;"></span>
                </div>
            </div>
            <table id="proxyTable" lay-filter="proxyTable"></table>
        </div>
    </div>
</div>

{{-- 状态列模板 --}}
<script type="text/html" id="statusTpl">
@verbatim
    {{# if(d.status === 1){ }}
    <span class="layui-badge layui-bg-green">启用</span>
    {{# } else { }}
    <span class="layui-badge layui-bg-gray">禁用</span>
    {{# } }}
@endverbatim
</script>

{{-- 占用状态列模板 --}}
<script type="text/html" id="occupiedTpl">
@verbatim
    {{# if(d.occupied){ }}
    <span class="layui-badge layui-bg-red" title="最后活动：{{ d.last_active_at || '-' }}">占用中</span>
    {{# } else { }}
    <span class="layui-badge layui-bg-green">空闲</span>
    {{# } }}
@endverbatim
</script>

{{-- 操作列模板 --}}
<script type="text/html" id="actionTpl">
@verbatim
    <a class="layui-btn layui-btn-xs layui-btn-danger" lay-event="check">检测</a>
    <a class="layui-btn layui-btn-xs layui-btn-normal" lay-event="test">测试</a>
    <a class="layui-btn layui-btn-xs" lay-event="edit">编辑</a>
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

    // HTML 转义：代理地址 / 名称 / 备注等由管理员录入，拼入模板前统一转义，防注入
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
        { type: 'checkbox', fixed: 'left' },
        { title: 'ID', field: 'id', align: 'center', width: 70, sort: true },
        { title: '名称', field: 'name', minWidth: 120, templet: function (d) {
            return d.name ? escapeHtml(d.name) : '<span style="color:#999;">-</span>';
        } },
        { title: '代理地址', field: 'proxy_url', minWidth: 240, templet: function (d) {
            return '<span style="font-family:monospace;font-size:12px;">' + escapeHtml(d.proxy_url) + '</span>';
        } },
        { title: '状态', field: 'status', align: 'center', width: 80, templet: '#statusTpl' },
        { title: '健康状态', field: 'health_status', align: 'center', width: 100, templet: function (d) {
            if (parseInt(d.health_status, 10) === 2) {
                return '<span class="layui-badge layui-bg-red" title="'
                    + escapeHtml(d.last_error || '链路不可用，已自动禁用') + '">异常</span>';
            }
            return '<span class="layui-badge layui-bg-green" title="最近检测：'
                + escapeHtml(d.last_check_at || '未检测') + '">正常</span>';
        } },
        { title: '失败次数', field: 'fail_count', align: 'center', width: 90, templet: function (d) {
            var n = parseInt(d.fail_count || 0, 10);
            return n > 0
                ? '<span class="layui-badge layui-bg-orange">' + n + ' 次</span>'
                : '<span style="color:#999;">0</span>';
        } },
        { title: '最后检测', field: 'last_check_at', align: 'center', width: 170, templet: function (d) {
            return d.last_check_at ? escapeHtml(d.last_check_at) : '<span style="color:#999;">未检测</span>';
        } },
        { title: '占用状态', field: 'occupied', align: 'center', width: 100, templet: '#occupiedTpl' },
        { title: '归属账号', field: 'occupied_account_name', minWidth: 120, templet: function (d) {
            return d.occupied_account_name ? escapeHtml(d.occupied_account_name) : '<span style="color:#999;">-</span>';
        } },
        { title: '备注', field: 'remark', minWidth: 140, templet: function (d) {
            return d.remark ? escapeHtml(d.remark) : '<span style="color:#999;">-</span>';
        } },
        { title: '创建时间', field: 'create_time', align: 'center', width: 170 },
        { title: '操作', toolbar: '#actionTpl', align: 'center', width: 240, fixed: 'right' }
    ]];

    function renderTable() {
        table.render({
            elem: '#proxyTable',
            url: '/admin/cmspro/codexproxy/proxy-ips/list',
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
    }

    renderTable();

    // 搜索
    form.on('submit(btnSearch)', function (data) {
        table.reload('proxyTable', { where: data.field, page: { curr: 1 } });
        return false;
    });

    // 重置
    $('#btnReset').on('click', function () {
        $('#keyword').val('');
        $('#status').val('');
        form.render('select');
        table.reload('proxyTable', { where: { keyword: '', status: '' }, page: { curr: 1 } });
    });

    // 勾选联动：显示批量删除按钮与已选数量提示
    table.on('checkbox(proxyTable)', function () {
        updateBatchState();
    });

    function updateBatchState() {
        var checked = table.checkStatus('proxyTable').data;
        var btn = $('#btnBatchDelete'), tip = $('#selCountTip');
        if (checked.length > 0) {
            btn.show();
            tip.text('已选 ' + checked.length + ' 项').show();
        } else {
            btn.hide();
            tip.hide();
        }
        return checked;
    }

    // 批量删除
    $('#btnBatchDelete').on('click', function () {
        var checked = table.checkStatus('proxyTable').data;
        if (checked.length === 0) {
            layer.msg('请先勾选要删除的代理 IP', { icon: 2 });
            return;
        }
        var occupiedCount = checked.filter(function (d) { return d.occupied; }).length;
        var tipText = '确定删除选中的 ' + checked.length + ' 个代理 IP？删除后无法恢复。';
        if (occupiedCount > 0) {
            tipText += '其中 ' + occupiedCount + ' 个正被账号占用，删除后将自动释放绑定。';
        }
        layer.confirm(tipText, { icon: 3, title: '批量删除确认' }, function (idx) {
            layer.close(idx);
            var ids = checked.map(function (d) { return d.id; });
            var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
            $.ajax({
                url: '/admin/cmspro/codexproxy/proxy-ips/batch',
                type: 'DELETE',
                dataType: 'json',
                data: { ids: ids },
                success: function (res) {
                    layer.close(loadIdx);
                    if (res.success) {
                        layer.msg(res.message || '批量删除成功', { icon: 1, time: 1500 }, function () {
                            reloadTable();
                        });
                    } else {
                        layer.msg(res.message || '批量删除失败', { icon: 2 });
                    }
                },
                error: function (xhr) {
                    layer.close(loadIdx);
                    if (xhr.status === 401) return;
                    var msg = '请求失败';
                    try {
                        var er = JSON.parse(xhr.responseText);
                        msg = er.message || (er.errors ? Object.keys(er.errors).map(function (k) { return er.errors[k].join(' '); }).join(' ') : msg);
                    } catch (e) {}
                    layer.msg(msg, { icon: 2 });
                }
            });
        });
    });

    // 新增代理 IP
    $('#btnAdd').on('click', function () {
        layer.open({
            type: 2,
            title: '新增代理 IP',
            area: ['560px', '500px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: '/admin/cmspro/codexproxy/proxy-ips/create',
            end: function () {
                reloadTable();
            }
        });
    });

    // 订阅链接导入代理 IP
    $('#btnImport').on('click', function () {
        layer.open({
            type: 1,
            title: '订阅链接导入代理 IP',
            area: ['520px', '300px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: '<div style="padding:20px;">' +
                '<div class="layui-form-item">' +
                '<label class="layui-form-label" style="text-align:left;padding-left:0;">订阅链接</label>' +
                '<div class="layui-input-block" style="margin-left:0;">' +
                '<input type="text" id="importUrl" placeholder="如：https://example.com/sub?token=xxxxxx" class="layui-input" autocomplete="off">' +
                '</div>' +
                '<div style="color:#999;font-size:12px;margin-top:8px;line-height:1.7;">' +
                '支持 http / https / socks5 / socks5h 协议节点（含 base64 编码订阅），加密协议（ss / vmess / trojan 等）自动跳过，同一地址自动去重。' +
                '</div>' +
                '</div>' +
                '<button class="layui-btn layui-btn-normal" id="btnImportSubmit" style="margin-top:14px;">开始导入</button>' +
                '</div>',
            success: function (layero) {
                layero.find('#btnImportSubmit').on('click', function () {
                    var url = layero.find('#importUrl').val().trim();
                    if (!url) {
                        layer.msg('请输入订阅链接', { icon: 2 });
                        return;
                    }
                    var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
                    $.ajax({
                        url: '/admin/cmspro/codexproxy/proxy-ips/import',
                        type: 'POST',
                        dataType: 'json',
                        data: { url: url },
                        success: function (res) {
                            layer.close(loadIdx);
                            if (res.success) {
                                layer.msg(res.message, { icon: 1, time: 2500 }, function () {
                                    layer.closeAll();
                                    reloadTable();
                                });
                            } else {
                                layer.msg(res.message || '导入失败', { icon: 2, time: 2000 });
                            }
                        },
                        error: function (xhr) {
                            layer.close(loadIdx);
                            if (xhr.status === 401) return;
                            var msg = '请求失败';
                            try {
                                var er = JSON.parse(xhr.responseText);
                                msg = er.message || (er.errors ? Object.keys(er.errors).map(function (k) { return er.errors[k].join(' '); }).join(' ') : msg);
                            } catch (e) {}
                            layer.msg(msg, { icon: 2, time: 2000 });
                        }
                    });
                });
            }
        });
    });

    // 刷新状态
    $('#btnRefresh').on('click', function () {
        table.reload('proxyTable');
    });

    // 执行中进度弹窗：旋转图标 + 说明文案 + 动态耗时计时，遮罩防重复点击
    function openRunningDialog(text) {
        var startTime = Date.now();
        var html = '<div style="padding:35px 30px;text-align:center;">' +
            '<i class="fa fa-spinner fa-spin fa-2x" style="color:#1e9fff;"></i>' +
            '<div style="margin-top:14px;font-size:14px;color:#333;">' + text + '</div>' +
            '<div style="margin-top:8px;color:#999;font-size:12px;">已耗时 <span class="run-elapsed">0</span> 秒，代理数量较多时请耐心等待</div>' +
            '</div>';
        var idx = layer.open({
            type: 1,
            title: '正在执行',
            area: ['360px', '190px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 0,
            content: html
        });
        // 每秒更新耗时显示
        var timer = setInterval(function () {
            var $el = $('#layui-layer' + idx).find('.run-elapsed');
            if ($el.length === 0) {
                clearInterval(timer);
                return;
            }
            $el.text(Math.floor((Date.now() - startTime) / 1000));
        }, 1000);
        return { idx: idx, timer: timer };
    }

    function closeRunningDialog(running) {
        if (!running) return;
        clearInterval(running.timer);
        layer.close(running.idx);
    }

    // 代理测试：轮询测试所有启用代理，完成后弹窗展示结果
    $('#btnTestAll').on('click', function () {
        var running = openRunningDialog('正在逐个测试所有启用代理的连通性（探测出口 IP）…');
        $.ajax({
            url: '/admin/cmspro/codexproxy/proxy-ips/test-all',
            type: 'POST',
            dataType: 'json',
            success: function (res) {
                closeRunningDialog(running);
                if (res.success) {
                    var rows = res.data || [];
                    var html = '<div style="padding:15px 20px;max-height:420px;overflow-y:auto;">';
                    html += '<div style="margin-bottom:10px;color:#666;font-size:13px;">' + (res.message || '') + '</div>';
                    html += '<table class="layui-table" style="margin:0;">';
                    html += '<thead><tr><th style="width:40px;text-align:center;">#</th><th style="width:140px;">名称</th><th>代理地址</th><th style="width:80px;text-align:center;">结果</th><th>信息</th></tr></thead><tbody>';
                    for (var i = 0; i < rows.length; i++) {
                        var r = rows[i];
                        var badge = r.success
                            ? '<span class="layui-badge layui-bg-green">成功</span>'
                            : '<span class="layui-badge layui-bg-red">失败</span>';
                        html += '<tr>';
                        html += '<td style="text-align:center;color:#999;">' + (i + 1) + '</td>';
                        html += '<td>' + escapeHtml(r.name || '-') + '</td>';
                        html += '<td style="font-family:monospace;font-size:12px;">' + escapeHtml(r.proxy_url || '-') + '</td>';
                        html += '<td style="text-align:center;">' + badge + '</td>';
                        html += '<td style="color:#666;font-size:12px;">' + escapeHtml(r.message || '-') + '</td>';
                        html += '</tr>';
                    }
                    html += '</tbody></table></div>';

                    layer.open({
                        type: 1,
                        title: '代理测试结果',
                        area: ['760px', '520px'],
                        shade: [0.5, '#000'],
                        shadeClose: 0,
                        closeBtn: 1,
                        content: html
                    });
                } else {
                    layer.msg(res.message || '代理测试失败', { icon: 2, time: 2000 });
                }
            },
            error: function (xhr) {
                closeRunningDialog(running);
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

    // 可用性检测：探测每个出口到 Codex 上游的真实链路，不可用即自动禁用，已恢复的自动启用
    $('#btnCheckAll').on('click', function () {
        var running = openRunningDialog('正在检测每个出口到 Codex 上游的真实链路…');
        $.ajax({
            url: '/admin/cmspro/codexproxy/proxy-ips/check-all',
            type: 'POST',
            dataType: 'json',
            success: function (res) {
                closeRunningDialog(running);
                var rows = (res.data && res.data.details) || [];
                var html = '<div style="padding:15px 20px;max-height:420px;overflow-y:auto;">';
                html += '<div style="margin-bottom:10px;color:#666;font-size:13px;">' + (res.message || '') + '</div>';
                html += '<table class="layui-table" style="margin:0;">';
                html += '<thead><tr><th style="width:40px;text-align:center;">#</th><th style="width:140px;">名称</th><th>代理地址</th><th style="width:90px;text-align:center;">结果</th><th>信息</th></tr></thead><tbody>';
                for (var i = 0; i < rows.length; i++) {
                    var r = rows[i];
                    var badge = r.success
                        ? '<span class="layui-badge layui-bg-green">可用</span>'
                        : '<span class="layui-badge layui-bg-red">已停用</span>';
                    html += '<tr>';
                    html += '<td style="text-align:center;color:#999;">' + (i + 1) + '</td>';
                    html += '<td>' + escapeHtml(r.name || '-') + '</td>';
                    html += '<td style="font-family:monospace;font-size:12px;">' + escapeHtml(r.proxy_url || '-') + '</td>';
                    html += '<td style="text-align:center;">' + badge + '</td>';
                    html += '<td style="color:#666;font-size:12px;">' + escapeHtml(r.message || '-') + '</td>';
                    html += '</tr>';
                }
                html += '</tbody></table>';
                html += '<div style="margin-top:10px;color:#999;font-size:12px;line-height:1.7;">' +
                    '检测目标为 Codex 上游真实链路（非 IP 回显站点）：能收到任何 HTTP 响应即视为可用，' +
                    '传输层失败（连接重置 / TLS 握手失败 / 超时）即停用并释放其账号绑定。</div>';
                html += '</div>';

                layer.open({
                    type: 1,
                    title: '代理可用性检测',
                    area: ['760px', '520px'],
                    shade: [0.5, '#000'],
                    shadeClose: 0,
                    closeBtn: 1,
                    content: html,
                    end: function () {
                        reloadTable();
                    }
                });
                reloadTable();
            },
            error: function (xhr) {
                closeRunningDialog(running);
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

    // 工具条事件
    table.on('tool(proxyTable)', function (obj) {
        var data = obj.data;
        if (obj.event === 'check') {
            var checkLoadIdx = layer.load(1, { shade: [0.3, '#000'] });
            $.ajax({
                url: '/admin/cmspro/codexproxy/proxy-ips/' + data.id + '/check',
                type: 'POST',
                dataType: 'json',
                success: function (res) {
                    layer.close(checkLoadIdx);
                    var tip = res.message || (res.success ? '链路正常' : '链路不可用');
                    if (res.success) {
                        layer.msg(tip, { icon: 1, time: 2500 });
                    } else {
                        layer.msg(tip + '，已停用该出口', { icon: 2, time: 3000 });
                    }
                    reloadTable();
                },
                error: function (xhr) {
                    layer.close(checkLoadIdx);
                    if (xhr.status === 401) return;
                    var msg = '请求失败';
                    try {
                        var er = JSON.parse(xhr.responseText);
                        if (er.message) msg = er.message;
                    } catch (e) {}
                    layer.msg(msg, { icon: 2, time: 2500 });
                }
            });
        } else if (obj.event === 'test') {
            var testLoadIdx = layer.load(1, { shade: [0.3, '#000'] });
            $.ajax({
                url: '/admin/cmspro/codexproxy/proxy-ips/' + data.id + '/test',
                type: 'POST',
                dataType: 'json',
                success: function (res) {
                    layer.close(testLoadIdx);
                    if (res.success) {
                        layer.msg(res.message || '代理连通性测试成功', { icon: 1, time: 2500 });
                    } else {
                        layer.msg(res.message || '代理连通性测试失败', { icon: 2, time: 2500 });
                    }
                },
                error: function (xhr) {
                    layer.close(testLoadIdx);
                    if (xhr.status === 401) return;
                    var msg = '请求失败';
                    try {
                        var er = JSON.parse(xhr.responseText);
                        if (er.message) msg = er.message;
                    } catch (e) {}
                    layer.msg(msg, { icon: 2, time: 2500 });
                }
            });
        } else if (obj.event === 'edit') {
            layer.open({
                type: 2,
                title: '编辑代理 IP - ' + (data.name || data.proxy_url || data.id),
                area: ['560px', '500px'],
                shade: [0.5, '#000'],
                shadeClose: 0,
                closeBtn: 1,
                content: '/admin/cmspro/codexproxy/proxy-ips/' + data.id + '/edit',
                end: function () {
                    reloadTable();
                }
            });
        } else if (obj.event === 'del') {
            layer.confirm('确定删除代理 IP「' + (data.name || data.proxy_url || data.id) + '」？删除后无法恢复。' + (data.occupied ? '（当前被账号占用，删除后将自动释放）' : ''), { icon: 3, title: '确认删除' }, function (idx) {
                layer.close(idx);
                var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
                $.ajax({
                    url: '/admin/cmspro/codexproxy/proxy-ips/' + data.id,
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
                    error: function (xhr) {
                        layer.close(loadIdx);
                        if (xhr.status === 401) return;
                        var msg = '请求失败';
                        try {
                            var er = JSON.parse(xhr.responseText);
                            if (er.message) msg = er.message;
                        } catch (e) {}
                        layer.msg(msg, { icon: 2 });
                    }
                });
            });
        }
    });

    // 刷新表格（本页表格优先；本页无表格容器时回退 iframe 父窗口，兼容嵌套场景）
    function reloadTable() {
        if (document.getElementById('proxyTable')) {
            table.reload('proxyTable');
        } else if (parent && parent.layui && parent.layui.table) {
            parent.layui.table.reload('proxyTable');
        } else {
            table.reload('proxyTable');
        }
    }
});
</script>
</body>
</html>