<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>模型管理</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
    <style>
        .pear-container { padding: 15px; }
        .page-title { font-size: 18px; font-weight: 600; margin-bottom: 15px; color: #333; }
        .page-title i { margin-right: 8px; color: #1e9fff; }
        .alias-tip { background: #fff8e6; border: 1px solid #ffe58f; border-radius: 4px; padding: 8px 12px; margin-bottom: 10px; font-size: 12px; color: #ad6800; line-height: 1.6; }
        .alias-tip code { background: #fff; padding: 1px 5px; border-radius: 2px; color: #d48806; }
    </style>
</head>
<body>
<div class="pear-container">
    <div class="page-title"><i class="fa fa-cubes"></i> 模型管理</div>
    <div class="alias-tip">
        <i class="fa fa-info-circle"></i>
        <strong>模型名称（对外别名）</strong>是对外暴露的名称，客户端调用 API 时 <code>model</code> 参数填此名称即可，无需使用真实模型ID；
        留空则对外直接使用真实模型ID。例：真实ID为 <code>gpt-5.6-luna</code>，别名设为 <code>codex-luna</code>，客户端只需传 <code>codex-luna</code>。
    </div>
    {{-- 搜索条件卡 --}}
    <div class="layui-card">
        <div class="layui-card-body">
            <form class="layui-form" lay-filter="modelFilter">
                <div class="layui-form-item layui-inline-group">
                    <div class="layui-inline">
                        <label class="layui-form-label">关键词</label>
                        <div class="layui-input-inline" style="width:220px;">
                            <input type="text" name="keyword" id="keyword" placeholder="模型ID / 别名 / 显示名称" autocomplete="off" class="layui-input">
                        </div>
                    </div>
                    <div class="layui-inline">
                        <button class="layui-btn layui-btn-sm" lay-submit lay-filter="btnSearch"><i class="fa fa-search"></i> 搜索</button>
                        <button type="reset" class="layui-btn layui-btn-sm layui-btn-primary" id="btnReset"><i class="fa fa-refresh"></i> 重置</button>
                        <button type="button" class="layui-btn layui-btn-sm layui-btn-normal" id="btnRefreshModels"><i class="fa fa-cloud-download"></i> 同步上游模型</button>
                    </div>
                </div>
            </form>
            <table id="modelTable" lay-filter="modelTable"></table>
        </div>
    </div>
</div>

{{-- 状态列模板 --}}
<script type="text/html" id="statusTpl">
@verbatim
    {{# if(d.status === 1 || d.status === '1' || d.status === true){ }}
    <span class="layui-badge layui-bg-green">启用</span>
    {{# } else { }}
    <span class="layui-badge layui-bg-gray">禁用</span>
    {{# } }}
@endverbatim
</script>

{{-- 图片能力列模板（取 capabilities 串中的 vision） --}}
<script type="text/html" id="imageTpl">
@verbatim
    {{# if(d.supports_vision === true || d.supports_vision === 1){ }}
    <span class="layui-badge layui-bg-blue">支持图片</span>
    {{# } else { }}
    <span class="layui-badge layui-bg-gray">仅文本</span>
    {{# } }}
@endverbatim
</script>

{{-- 操作列模板 --}}
<script type="text/html" id="actionTpl">
@verbatim
    <a class="layui-btn layui-btn-xs" lay-event="edit">编辑</a>
    {{# if(d.status === 1 || d.status === '1' || d.status === true){ }}
    <a class="layui-btn layui-btn-xs layui-btn-warm" lay-event="disable">禁用</a>
    {{# } else { }}
    <a class="layui-btn layui-btn-xs layui-btn-normal" lay-event="enable">启用</a>
    {{# } }}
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

    // HTML 转义（templet 拼装 data-name 属性时防引号截断）
    function escapeHtml(text) {
        return String(text == null ? '' : text).replace(/[&<>"']/g, function (s) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[s];
        });
    }

    var cols = [[
        { title: 'ID', field: 'id', align: 'center', width: 70, sort: true },
        { title: '模型名称（对外别名）', field: 'alias', minWidth: 200, templet: function (d) {
            var name = d.alias || d.model_id || '';
            return '<span style="display:inline-flex;align-items:flex-start;gap:4px;">'
                + '<strong style="color:#1e9fff;">' + escapeHtml(name) + '</strong>'
                + '<a class="chat-test-btn" data-id="' + d.id + '" data-name="' + escapeHtml(name) + '" title="对话测试（验证模型可用性）" style="color:#5FB878;cursor:pointer;font-size:12px;margin-top:1px;"><i class="fa fa-comments-o"></i></a>'
                + '</span>';
        } },
        { title: '真实模型ID', field: 'model_id', minWidth: 200 },
        { title: '显示名称', field: 'display_name', minWidth: 160, templet: function (d) { return d.display_name || '-'; } },
        { title: '支持账号', field: 'supported_account_names', minWidth: 180, templet: function (d) {
            var list = d.supported_account_names || [];
            if (!list.length) {
                return '<span class="layui-badge layui-bg-gray">全部账号</span>';
            }
            return list.map(function (name) {
                return '<span class="layui-badge layui-bg-green" style="margin:1px;">' + escapeHtml(name) + '</span>';
            }).join(' ');
        } },
        { title: '图片输入', field: 'supports_vision', align: 'center', width: 110, templet: '#imageTpl' },
        { title: '状态', field: 'status', align: 'center', width: 100, templet: '#statusTpl' },
        { title: '排序', field: 'sort', align: 'center', width: 80, sort: true },
        { title: '操作', toolbar: '#actionTpl', align: 'center', width: 160, fixed: 'right' }
    ]];

    table.render({
        elem: '#modelTable',
        url: '/admin/cmspro/codexproxy/models/list',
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
        table.reload('modelTable', { where: data.field, page: { curr: 1 } });
        return false;
    });

    // 重置
    $('#btnReset').on('click', function () {
        $('#keyword').val('');
        table.reload('modelTable', { where: { keyword: '' }, page: { curr: 1 } });
    });

    // 同步上游模型（拉取上游 /models 清单：清单内写入/更新，清单外自动禁用）
    $('#btnRefreshModels').on('click', function () {
        layer.confirm('确认从上游同步可用模型？<br>将遍历全部启用账号，取各自套餐清单的并集（付费账号可获取更完整模型）；<br>清单内的模型将被新增或更新（保留别名与启停设置）；<br>仅当全部账号同步成功时，才禁用不在清单内的模型。', { icon: 3, title: '同步上游模型' }, function (idx) {
            layer.close(idx);
            var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
            $.ajax({
                url: '/admin/cmspro/codexproxy/models/refresh',
                type: 'POST',
                dataType: 'json',
                success: function (res) {
                    layer.close(loadIdx);
                    if (res.success) {
                        layer.msg(res.message || '模型已同步', { icon: 1, time: 2000 }, function () {
                            table.reload('modelTable', { page: { curr: 1 } });
                        });
                    } else {
                        layer.msg(res.message || '同步失败', { icon: 2, time: 3000 });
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
        });
    });

    // 模型对话测试（名称列右上角图标，事件委托兼容表格重载）
    $(document).on('click', '.chat-test-btn', function (e) {
        e.stopPropagation();
        var id = $(this).data('id');
        var name = $(this).data('name');
        layer.open({
            type: 2,
            title: '对话测试 - ' + name,
            area: ['92%', '780px'],
            maxmin: true,
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: '/admin/cmspro/codexproxy/models/' + id + '/test'
        });
    });

    // 切换启用状态 / 编辑
    table.on('tool(modelTable)', function (obj) {
        var data = obj.data;
        if (obj.event === 'edit') {
            layer.open({
                type: 2,
                title: '编辑模型 - ' + (data.alias || data.model_id),
                area: ['550px', '560px'],
                shade: [0.5, '#000'],
                shadeClose: 0,
                closeBtn: 1,
                content: '/admin/cmspro/codexproxy/models/' + data.id + '/edit',
                end: function () {
                    table.reload('modelTable');
                }
            });
        } else if (obj.event === 'enable' || obj.event === 'disable') {
            var action = obj.event === 'enable' ? '启用' : '禁用';
            layer.confirm('确定' + action + '模型「' + (data.alias || data.model_id) + '」？', { icon: 3, title: '确认操作' }, function (idx) {
                layer.close(idx);
                var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
                $.ajax({
                    url: '/admin/cmspro/codexproxy/models/' + data.id + '/toggle',
                    type: 'PUT',
                    dataType: 'json',
                    success: function (res) {
                        layer.close(loadIdx);
                        if (res.success) {
                            layer.msg(res.message || (action + '成功'), { icon: 1, time: 1000 }, function () {
                                table.reload('modelTable');
                            });
                        } else {
                            layer.msg(res.message || (action + '失败'), { icon: 2 });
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
});
</script>
</body>
</html>