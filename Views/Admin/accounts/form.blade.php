<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@if(isset($account) && $account)编辑账号@else新增账号@endif</title>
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
<form class="layui-form" lay-filter="accountForm">
    <input type="hidden" id="id" name="id" value="@if(isset($account) && $account){{ $account->id }}@endif">
    <div class="layui-row">
        <div class="layui-col-md12">
            <div class="layui-card-body layui-row">
                <div class="layui-col-md12">
                    <div class="layui-form-item">
                        <label class="layui-form-label">账号名称</label>
                        <div class="layui-input-block">
                            <input type="text" id="name" name="name" lay-verify="required" maxlength="100" placeholder="仅作记录用，便于区分多个账号（如：工作号、小号A）" autocomplete="off" class="layui-input" value="@if(isset($account) && $account){{ $account->name }}@endif">
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">邮箱</label>
                        <div class="layui-input-block">
                            <input type="text" id="email" name="email" maxlength="190" placeholder="可选，留空则由 id_token 自动解析补齐" autocomplete="off" class="layui-input" value="@if(isset($account) && $account){{ $account->email }}@endif">
                        </div>
                    </div>
                    <div class="layui-form-item layui-form-text">
                        <label class="layui-form-label">授权导入</label>
                        <div class="layui-input-block">
                            <textarea id="auth_json" name="auth_json" class="layui-textarea" rows="5" placeholder="粘贴 ~/.codex/auth.json 的全部内容，点击下方「解析并回填」自动填入令牌字段"></textarea>
                            <div style="margin-top:8px;">
                                <button type="button" class="layui-btn layui-btn-sm layui-btn-normal" id="btnParseAuthJson">
                                    <i class="layui-icon layui-icon-ok"></i> 解析并回填
                                </button>
                            </div>
                            <div class="layui-collapse" style="margin-top: 8px;">
                                <div class="layui-colla-item">
                                    <h2 class="layui-colla-title" style="font-size: 13px; font-weight: normal;">
                                        <i class="layui-icon layui-colla-icon" style="font-size: 14px;">&#xe61f;</i> 如何获取 auth.json？
                                    </h2>
                                    <div class="layui-colla-content" style="line-height: 1.8; padding: 10px 15px;">
                                        <p>1. 在已安装 Codex 的机器上完成一次登录授权</p>
                                        <p>2. 打开本机文件：<code>C:\Users\你的用户名\.codex\auth.json</code></p>
                                        <p>3. 复制文件全部内容，粘贴到上方输入框，点击「解析并回填」即可自动填入 refresh_token 等字段</p>
                                        <p>也可以直接分字段手动填写下方的 Refresh Token 等信息</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="layui-form-item layui-form-text">
                        <label class="layui-form-label">Refresh Token</label>
                        <div class="layui-input-block">
                            <textarea id="refresh_token" name="refresh_token" placeholder="@if(isset($account) && $account)留空表示保持原凭证不变；如需替换请粘贴新的 refresh_token@else请粘贴 refresh_token 值，或改用上方「授权导入」@endif" class="layui-textarea" rows="4"></textarea>
                            @if(isset($account) && $account)
                            <div class="field-tip">
                                <i class="fa fa-info-circle"></i> 当前凭证：<span style="font-family:monospace;">{{ $account->refresh_token ? substr($account->refresh_token, 0, 6) . '****' . substr($account->refresh_token, -4) : '未设置' }}</span>
                            </div>
                            @endif
                        </div>
                    </div>
                    <div class="layui-form-item layui-form-text">
                        <label class="layui-form-label">Access Token</label>
                        <div class="layui-input-block">
                            <textarea id="access_token" name="access_token" placeholder="可选，粘贴 access_token 值；留空则下次调用时自动用 refresh_token 刷新" class="layui-textarea" rows="3"></textarea>
                        </div>
                    </div>
                    <div class="layui-form-item layui-form-text">
                        <label class="layui-form-label">ID Token</label>
                        <div class="layui-input-block">
                            <textarea id="id_token" name="id_token" placeholder="可选，粘贴 id_token 值；用于解析邮箱与订阅类型" class="layui-textarea" rows="3"></textarea>
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">账号 ID</label>
                        <div class="layui-input-block">
                            <input type="text" id="account_id" name="account_id" maxlength="100" placeholder="可选，留空则优先取 auth.json 的 tokens.account_id，其次由 id_token 解析" autocomplete="off" class="layui-input" value="@if(isset($account) && $account){{ $account->account_id }}@endif">
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">状态</label>
                        <div class="layui-input-block">
                            <select name="status" id="status">
                                <option value="1" {{ ((isset($account) && $account && (int)$account->status === 1) || (!isset($account) || !$account)) ? 'selected' : '' }}>启用</option>
                                <option value="0" {{ (isset($account) && $account && (int)$account->status === 0) ? 'selected' : '' }}>禁用</option>
                                <option value="3" {{ (isset($account) && $account && (int)$account->status === 3) ? 'selected' : '' }}>认证失败</option>
                            </select>
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">优先级</label>
                        <div class="layui-input-block">
                            <select name="priority" id="priority">
                                <option value="0" {{ ((isset($account) && $account && (int)$account->priority === 0) || (!isset($account) || !$account)) ? 'selected' : '' }}>普通</option>
                                <option value="1" {{ (isset($account) && $account && (int)$account->priority === 1) ? 'selected' : '' }}>优先</option>
                            </select>
                            <div class="field-tip">
                                <i class="fa fa-info-circle"></i> 设为优先后，请求将优先选择该账号（多账号可选多个优先，按 priority 降序、调用次数升序轮询）。
                            </div>
                        </div>
                    </div>
                    <div class="layui-form-item layui-form-text">
                        <label class="layui-form-label">备注</label>
                        <div class="layui-input-block">
                            <textarea id="remark" name="remark" maxlength="500" placeholder="可选，如：主号 / 备用 / 包月套餐等" class="layui-textarea" rows="3">@if(isset($account) && $account){{ $account->remark }}@endif</textarea>
                        </div>
                    </div>
                    @if(isset($account) && $account)
                    <div class="layui-form-item">
                        <label class="layui-form-label">上次使用出口</label>
                        <div class="layui-input-block">
                            <input type="text" class="layui-input" value="{{ $account->last_proxy_ip ?: '暂无记录（尚未分配过出口）' }}" disabled>
                            <div class="field-tip"><i class="fa fa-info-circle"></i> 账号恢复后优先分配此出口，仅作展示</div>
                        </div>
                    </div>
                    @endif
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
layui.use(['form', 'layer', 'jquery', 'element'], function () {
    var form = layui.form,
        layer = layui.layer,
        $ = layui.jquery,
        element = layui.element;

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
    element.render('collapse');

    // 解析 auth.json 并回填令牌字段（纯前端解析，取 tokens 节点，缺失时按顶层字段读取）
    $('#btnParseAuthJson').on('click', function () {
        var raw = $('#auth_json').val().trim();
        if (!raw) {
            layer.msg('请先在上方输入框粘贴 auth.json 内容', { icon: 2 });
            return;
        }
        var data;
        try {
            data = JSON.parse(raw);
        } catch (e) {
            layer.msg('内容不是合法的 JSON，请检查是否完整复制了 auth.json', { icon: 2, time: 2500 });
            return;
        }
        var tokens = (data && typeof data.tokens === 'object' && data.tokens !== null) ? data.tokens : data;
        if (!tokens || (!tokens.refresh_token && !tokens.access_token && !tokens.id_token)) {
            layer.msg('未从内容中解析出令牌字段，请确认粘贴的是 auth.json 全文', { icon: 2, time: 2500 });
            return;
        }
        if (tokens.refresh_token) {
            $('#refresh_token').val(tokens.refresh_token);
        }
        if (tokens.access_token) {
            $('#access_token').val(tokens.access_token);
        }
        if (tokens.id_token) {
            $('#id_token').val(tokens.id_token);
        }
        if (tokens.account_id) {
            $('#account_id').val(tokens.account_id);
        }
        // 回填完成后清空粘贴框，提交时以解析出的令牌字段为准
        $('#auth_json').val('');
        layer.msg('解析成功，已自动回填令牌字段', { icon: 1, time: 2000 });
    });

    // 提交
    form.on('submit(save)', function (data) {
        var authJson = ($('#auth_json').val() || '').trim();
        var refreshToken = ($('#refresh_token').val() || '').trim();
        // 新增时必须有凭证来源；编辑时留空表示保持原凭证不变
        if (!isEdit && !authJson && !refreshToken) {
            layer.msg('请粘贴 auth.json 内容并解析，或直接填写 Refresh Token', { icon: 2, time: 2500 });
            return false;
        }

        var url = isEdit ? '/admin/cmspro/codexproxy/accounts/' + editId : '/admin/cmspro/codexproxy/accounts';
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
                                parent.layui.table.reload('accountTable');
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