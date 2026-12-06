<!DOCTYPE html>
<html lang="zh-CN">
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
        /* 色彩：仅使用 UI 规范 4.1.2 语义色板与主题变量，禁止色板外硬编码色 */
        html, body { height: 100%; margin: 0; overflow: hidden; background: var(--global-bg-color, #fff); }
        *, *::before, *::after { box-sizing: border-box; }
        .layui-form { height: 100%; }
        .layui-form > .layui-row { height: calc(100vh - 52px); overflow-y: auto; padding: 15px; margin: 0; }
        .bottom { height: 52px; background: #fff; border-top: 1px solid #e6e6e6; text-align: right; }
        .bottom .button-container { display: inline-block; line-height: 52px; padding-right: 15px; }
        .bottom .button-container button { margin-left: 10px; }
        .layui-form-label { white-space: nowrap; }
        .field-tips { font-size: 14px; color: #5f5f5f; cursor: help; margin-left: 4px; vertical-align: middle; }
        .field-tips:hover { color: var(--global-primary-color); }
    </style>
</head>
<body>
<form class="layui-form" lay-filter="proxyForm">
    <input type="hidden" id="id" name="id" value="@if(isset($proxyIp) && $proxyIp){{ $proxyIp->id }}@endif">
    <div class="layui-row">
        <div class="layui-col-md12">
            <div class="layui-form-item">
                <label class="layui-form-label">名称<i class="layui-icon layui-icon-tips field-tips" data-tips="便于识别的名称，如「香港机房 01」「住宅-广州」；仅后台展示用"></i></label>
                <div class="layui-input-block">
                    <input type="text" id="name" name="name" lay-verify="required" maxlength="100" placeholder="如：香港机房 01" autocomplete="off" class="layui-input" value="@if(isset($proxyIp) && $proxyIp){{ $proxyIp->name }}@endif" style="width:100%;max-width:400px;">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label">代理地址<i class="layui-icon layui-icon-tips field-tips" data-tips="完整代理地址，支持 http / https / socks5 / socks5h；含认证写成 http://用户名:密码@主机:端口，无认证写成 socks5://主机:端口"></i></label>
                <div class="layui-input-block">
                    <input type="text" id="proxy_url" name="proxy_url" lay-verify="required|proxyUrl" maxlength="255" placeholder="如 http://user:pass@host:port 或 socks5://host:port" autocomplete="off" class="layui-input" value="@if(isset($proxyIp) && $proxyIp){{ $proxyIp->proxy_url }}@endif" style="width:100%;max-width:560px;">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label">状态<i class="layui-icon layui-icon-tips field-tips" data-tips="停用后该出口不再参与分配，已绑定的账号会自动释放回池"></i></label>
                <div class="layui-input-block">
                    <select name="status" id="status" style="width:200px;">
                        <option value="1" {{ ((isset($proxyIp) && $proxyIp && (int)$proxyIp->status === 1) || (!isset($proxyIp) || !$proxyIp)) ? 'selected' : '' }}>启用</option>
                        <option value="0" {{ (isset($proxyIp) && $proxyIp && (int)$proxyIp->status === 0) ? 'selected' : '' }}>禁用</option>
                    </select>
                </div>
            </div>
            <div class="layui-form-item layui-form-text">
                <label class="layui-form-label">备注<i class="layui-icon layui-icon-tips field-tips" data-tips="可选，便于日后识别出口用途，如：香港机房 / 住宅代理 / 包月独享"></i></label>
                <div class="layui-input-block">
                    <textarea id="remark" name="remark" maxlength="500" placeholder="可选，如：香港机房 / 住宅代理 / 包月独享等" class="layui-textarea" rows="3" style="width:100%;max-width:760px;">@if(isset($proxyIp) && $proxyIp){{ $proxyIp->remark }}@endif</textarea>
                </div>
            </div>
        </div>
    </div>
    <div class="bottom">
        <div class="button-container">
            <button type="submit" class="layui-btn" lay-submit lay-filter="save">
                <i class="layui-icon layui-icon-ok"></i> 提交
            </button>
            <button type="reset" class="layui-btn layui-btn-primary">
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
                if (window.__redirecting) { return; }
                window.__redirecting = true;
                layer.msg('登录已过期，请重新登录', { icon: 2, time: 1500 }, function () {
                    window.location.href = '/admin/login?redirect=' + encodeURIComponent(window.location.pathname + window.location.search);
                });
            }
        }
    });

    // 字段说明：悬停名称右侧问号图标展示 tips
    $(document).on('mouseenter', '.field-tips', function () {
        var $icon = $(this);
        if (!$icon.attr('data-tips')) { return; }
        layer.tips($icon.attr('data-tips'), $icon, { tips: [1, '#5f5f5f'], time: 8000, maxWidth: 320 });
    }).on('mouseleave', '.field-tips', function () {
        layer.closeAll('tips');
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
                // 401 已由 ajaxSetup 处理，此处兜底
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
