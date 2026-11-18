<!DOCTYPE html>
<html>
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
        html, body { height: 100%; margin: 0; padding: 0; overflow: hidden; }
        *, *::before, *::after { box-sizing: border-box; }
        .layui-form { height: 100%; }
        .layui-form > .layui-row { height: calc(100vh - 52px); overflow-y: auto; padding: 15px; margin: 0; }
        .bottom { height: 52px; background: #fff; border-top: 1px solid #e6e6e6; text-align: right; }
        .bottom .button-container { display: inline-block; line-height: 52px; padding-right: 15px; }
        .bottom .button-container button { margin-left: 10px; }
        .layui-form-label { white-space: nowrap; }
        .hint-text { color: #999; font-size: 12px; margin-top: 5px; line-height: 1.6; }
        .readonly-input { background: #f2f2f2 !important; color: #666 !important; }
        .cap-checkbox-group .layui-form-checkbox { margin-right: 10px; }
    </style>
</head>
<body>
<form class="layui-form" lay-filter="modelForm">
    <input type="hidden" id="id" name="id" value="{{ $model->id ?? '' }}">
    <div class="layui-row">
        <div class="layui-col-md12">
            <div class="layui-card-body layui-row">
                <div class="layui-col-md12">
                    <div class="layui-form-item">
                        <label class="layui-form-label">真实模型ID</label>
                        <div class="layui-input-block">
                            <input type="text" class="layui-input readonly-input" value="{{ $model->model_id ?? '' }}" readonly>
                            <div class="hint-text">Codex 上游真实模型ID，不可修改。调用上游 API 时使用此值。</div>
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">模型名称</label>
                        <div class="layui-input-block">
                            <input type="text" id="alias" name="alias" placeholder="对外暴露的别名（可留空）" autocomplete="off" class="layui-input" value="{{ $model->alias ?? '' }}">
                            <div class="hint-text">
                                对外暴露的简短别名，客户端调用 <code>/api/codex/v1/chat/completions</code> 时 model 参数填此名称即可。<br>
                                例：真实ID为 <code>gpt-5.6-luna</code>，可设为 <code>codex-luna</code>，客户端只需传 <code>codex-luna</code>。<br>
                                留空则对外直接使用真实模型ID。<strong style="color:#ff5722;">注意：别名不可重复，否则映射会冲突。</strong>
                            </div>
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">显示名称</label>
                        <div class="layui-input-block">
                            <input type="text" id="display_name" name="display_name" placeholder="用于后台展示的名称" autocomplete="off" class="layui-input" value="{{ $model->display_name ?? '' }}">
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">能力</label>
                        <div class="layui-input-block cap-checkbox-group">
                            <input type="checkbox" name="capabilities[]" value="text" title="文本" lay-skin="primary" {{ (isset($model) && $model->hasCapability('text')) ? 'checked' : '' }}>
                            <input type="checkbox" name="capabilities[]" value="vision" title="图片" lay-skin="primary" {{ (isset($model) && $model->hasCapability('vision')) ? 'checked' : '' }}>
                            <input type="checkbox" name="capabilities[]" value="tool" title="工具" lay-skin="primary" {{ (isset($model) && $model->hasCapability('tool')) ? 'checked' : '' }}>
                            <div class="hint-text">声明该模型具备的能力：文本（text）/ 图片（vision）/ 工具调用（tool），将保存为逗号分隔的能力串。</div>
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">排序</label>
                        <div class="layui-input-block">
                            <input type="number" id="sort" name="sort" placeholder="数字越小越靠前" autocomplete="off" class="layui-input" value="{{ $model->sort ?? 99 }}">
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">状态</label>
                        <div class="layui-input-block">
                            <select name="status" id="status">
                                <option value="1" {{ (isset($model) && (int)$model->status === 1) ? 'selected' : '' }}>启用</option>
                                <option value="0" {{ (isset($model) && (int)$model->status === 0) ? 'selected' : '' }}>禁用</option>
                            </select>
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