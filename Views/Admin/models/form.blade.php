<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>编辑模型</title>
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
        /* 只读字段：用底色表达不可编辑，非说明文字 */
        .readonly-input { background: whitesmoke !important; color: #5f5f5f !important; }
        .cap-checkbox-group .layui-form-checkbox { margin-right: 10px; }
    </style>
</head>
<body>
<form class="layui-form" lay-filter="modelForm">
    <input type="hidden" id="id" name="id" value="{{ $model->id ?? '' }}">
    <div class="layui-row">
        <div class="layui-col-md12">
            <div class="layui-form-item">
                <label class="layui-form-label">真实模型<i class="layui-icon layui-icon-tips field-tips" data-tips="Codex 上游真实模型 ID，由「模型同步」写入，不可在此修改；调用上游时使用此值"></i></label>
                <div class="layui-input-block">
                    <input type="text" class="layui-input readonly-input" value="{{ $model->model_id ?? '' }}" readonly style="width:100%;max-width:400px;">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label">模型名称<i class="layui-icon layui-icon-tips field-tips" data-tips="对外暴露的别名，客户端 model 参数填此名称即可；留空则直接使用真实模型 ID；别名不可重复，否则映射冲突。例：真实 ID gpt-5.6-luna 可设为 codex-luna"></i></label>
                <div class="layui-input-block">
                    <input type="text" id="alias" name="alias" placeholder="对外暴露的别名（可留空）" autocomplete="off" class="layui-input" value="{{ $model->alias ?? '' }}" style="width:100%;max-width:400px;">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label">显示名称<i class="layui-icon layui-icon-tips field-tips" data-tips="后台列表展示用的中文名称，不参与接口映射与客户端调用"></i></label>
                <div class="layui-input-block">
                    <input type="text" id="display_name" name="display_name" placeholder="用于后台展示的名称" autocomplete="off" class="layui-input" value="{{ $model->display_name ?? '' }}" style="width:100%;max-width:400px;">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label">能力<i class="layui-icon layui-icon-tips field-tips" data-tips="声明该模型具备的能力：文本（text）/ 图片（vision）/ 工具调用（tool）；保存为逗号分隔的能力串，供模型列表与测试页按能力筛选"></i></label>
                <div class="layui-input-block cap-checkbox-group">
                    <input type="checkbox" name="capabilities[]" value="text" title="文本" lay-skin="primary" {{ (isset($model) && $model->hasCapability('text')) ? 'checked' : '' }}>
                    <input type="checkbox" name="capabilities[]" value="vision" title="图片" lay-skin="primary" {{ (isset($model) && $model->hasCapability('vision')) ? 'checked' : '' }}>
                    <input type="checkbox" name="capabilities[]" value="tool" title="工具" lay-skin="primary" {{ (isset($model) && $model->hasCapability('tool')) ? 'checked' : '' }}>
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label">排序<i class="layui-icon layui-icon-tips field-tips" data-tips="数字越小越靠前，默认 99；只影响后台列表与 /v1/models 的返回顺序"></i></label>
                <div class="layui-input-block">
                    <input type="number" id="sort" name="sort" placeholder="99" autocomplete="off" class="layui-input" value="{{ $model->sort ?? 99 }}" style="width:150px;">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label">状态<i class="layui-icon layui-icon-tips field-tips" data-tips="禁用后不出现在 /v1/models 列表；客户端强行调用该模型会返回「模型不存在」"></i></label>
                <div class="layui-input-block">
                    <select name="status" id="status" style="width:200px;">
                        <option value="1" {{ (isset($model) && (int)$model->status === 1) ? 'selected' : '' }}>启用</option>
                        <option value="0" {{ (isset($model) && (int)$model->status === 0) ? 'selected' : '' }}>禁用</option>
                    </select>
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
    form.render();

    form.on('submit(save)', function (data) {
        // 能力多选收集为逗号分隔串（与后端 capabilities 字段约定一致）
        var caps = [];
        $('input[name="capabilities[]"]:checked').each(function () {
            caps.push($(this).val());
        });
        data.field.capabilities = caps.join(',');
        delete data.field['capabilities[]'];

        var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
        $.ajax({
            url: '/admin/cmspro/codexproxy/models/' + editId,
            type: 'PUT',
            dataType: 'json',
            data: data.field,
            success: function (res) {
                layer.close(loadIdx);
                if (res.success) {
                    layer.msg(res.message || '保存成功', { icon: 1, time: 1000 }, function () {
                        try {
                            if (parent && parent.layui && parent.layui.table) {
                                parent.layui.table.reload('modelTable');
                            }
                        } catch (e) {
                            if (window.console) console.warn('刷新父表格失败:', e);
                        }
                        if (parent && parent.layui && parent.layui.layer) {
                            parent.layui.layer.closeAll();
                        }
                    });
                } else {
                    layer.msg(res.message || '保存失败', { icon: 2, time: 1500 });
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
                layer.msg(msg, { icon: 2, time: 1500 });
            }
        });
        return false;
    });
});
</script>
</body>
</html>
