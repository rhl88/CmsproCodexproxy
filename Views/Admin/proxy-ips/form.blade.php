<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ isset($proxyIp) && $proxyIp ? '编辑代理 IP' : '新增代理 IP' }}</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
    <style>
        html, body { height: 100%; margin: 0; padding: 0; overflow: hidden; }
        *, *::before, *::after { box-sizing: border-box; }
        .layui-form { height: 100%; }
        .layui-form > .layui-row { height: calc(100vh - 52px); overflow-y: auto; padding: 15px; margin: 0; }
        .bottom { height: 52px; background: #fff; border-top: 1px solid #e6e6e6; text-align: right; }
        .bottom .button-container { display: inline-block; line-height: 52px; padding-right: 15px; }
        .bottom .button-container button { margin-left: 10px; }
        .layui-form-label { white-space: nowrap; }
        .field-tip { margin-top: 4px; color: #999; font-size: 12px; line-height: 1.7; }
    </style>
</head>
<body>
<form class="layui-form" lay-filter="proxyForm">
    <input type="hidden" id="id" name="id" value="@if(isset($proxyIp) && $proxyIp){{ $proxyIp->id }}@endif">
    <div class="layui-row">
        <div class="layui-col-md12">
            <div class="layui-card-body layui-row">
                <div class="layui-col-md12">
                    <div class="layui-form-item">
                        <label class="layui-form-label">名称</label>
                        <div class="layui-input-block">
                            <input type="text" id="name" name="name" lay-verify="required" maxlength="100" placeholder="便于识别的名称，如：香港机房 01" autocomplete="off" class="layui-input" value="@if(isset($proxyIp) && $proxyIp){{ $proxyIp->name }}@endif">
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">代理地址</label>
                        <div class="layui-input-block">
                            <input type="text" id="proxy_url" name="proxy_url" lay-verify="required|proxyUrl" maxlength="255" placeholder="如 http://user:pass@host:port 或 socks5://host:port" autocomplete="off" class="layui-input" value="@if(isset($proxyIp) && $proxyIp){{ $proxyIp->proxy_url }}@endif">
                            <div class="field-tip">
                                <i class="fa fa-info-circle"></i>
                                填写完整代理地址，支持 http / https / socks5 / socks5h 协议；含认证信息时写成 <code>http://用户名:密码@主机:端口</code>，无认证时写成 <code>socks5://主机:端口</code>。
                            </div>
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">状态</label>
                        <div class="layui-input-block">
                            <select name="status" id="status">
                                <option value="1" {{ ((isset($proxyIp) && $proxyIp && (int)$proxyIp->status === 1) || (!isset($proxyIp) || !$proxyIp)) ? 'selected' : '' }}>启用</option>
                                <option value="0" {{ (isset($proxyIp) && $proxyIp && (int)$proxyIp->status === 0) ? 'selected' : '' }}>禁用</option>
                            </select>
                            <div class="field-tip">
                                <i class="fa fa-pause-circle-o"></i> 停用后该出口不再参与分配，已绑定的账号会自动释放回池。
                            </div>
                        </div>
                    </div>
                    <div class="layui-form-item layui-form-text">
                        <label class="layui-form-label">备注</label>
                        <div class="layui-input-block">
                            <textarea id="remark" name="remark" maxlength="500" placeholder="可选，如：香港机房 / 住宅代理 / 包月独享等" class="layui-textarea" rows="3">@if(isset($proxyIp) && $proxyIp){{ $proxyIp->remark }}@endif</textarea>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="bottom">
        <div class="button-container">
            <button type="submit" class="layui-btn layui-btn-normal layui-btn-sm" lay-submit lay-filter="save">
                <i class="layui-icon layui-icon-ok"></i> 提交
            </button>
            <button type="reset" class="layui-btn layui-btn-primary layui-btn-sm">
                <i class="layui-icon layui-icon-refresh"></i> 重置
            </button>
        </div>
    </div>
</form>

<script src="{{ asset('CmsProUi/component/layui/layui.js') }}"></script>
<script src="{{ asset('CmsProUi/component/pear/pear.js') }}"></script>
<script>
layui.use(['form', 'layer', 'jquery'], function () {
    var form = layui.form,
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

    var editId = $('#id').val();
    var isEdit = !!editId;

    form.render();

    // 代理地址校验：必须以 http(s):// 或 socks5(h):// 开头且为合法 URL
    form.verify({
        proxyUrl: function (value) {
            var v = (value || '').trim();
            if (v === '') return '代理地址不能为空';
            if (!/^(https?|socks5h?):\/\//i.test(v)) {
                return '代理地址必须以 http:// 、https:// 、socks5:// 或 socks5h:// 开头';
            }
            var valid = false;
            try {
                var parsed = new URL(v);
                valid = !!parsed.hostname;
            } catch (e) {
                valid = false;
            }
            if (!valid) {
                return '代理地址格式不合法，示例：http://user:pass@host:port 或 socks5://host:port';
            }
        }
    });

    // 提交
    form.on('submit(save)', function (data) {
        var url = isEdit ? '/admin/cmspro/codexproxy/proxy-ips/' + editId : '/admin/cmspro/codexproxy/proxy-ips';
        var method = isEdit ? 'PUT' : 'POST';
        var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
        $.ajax({
            url: url,
            type: method,
            dataType: 'json',
            data: data.field,
            success: function (res) {
                layer.close(loadIdx);
                if (res.success) {
                    layer.msg(res.message || (isEdit ? '编辑成功' : '新增成功'), { icon: 1, time: 1000 }, function () {
                        // 刷新父表格（带存在性判断兜底）
                        try {
                            if (parent && parent.layui && parent.layui.table) {
                                parent.layui.table.reload('proxyTable');
                            }
                        } catch (e) {
                            if (window.console) console.warn('刷新父表格失败:', e);
                        }
                        // 关闭弹窗
                        if (parent && parent.layui && parent.layui.layer) {
                            parent.layui.layer.closeAll();
                        }
                    });
                } else {
                    layer.msg(res.message || '操作失败', { icon: 2, time: 1500 });
                }
            },
            error: function (xhr) {
                layer.close(loadIdx);
                // 优先判断 401（已由 ajaxSetup 处理，此处兜底）
                if (xhr.status === 401) {
                    return;
                }
                var msg = '请求失败';
                try {
                    var er = JSON.parse(xhr.responseText);
                    if (er.message) {
                        msg = er.message;
                    } else if (er.errors) {
                        msg = Object.keys(er.errors).map(function (k) { return er.errors[k].join(' '); }).join(' ');
                    }
                } catch (e) {}
                layer.msg(msg, { icon: 2, time: 2000 });
            }
        });
        return false;
    });
});
</script>
</body>
</html>