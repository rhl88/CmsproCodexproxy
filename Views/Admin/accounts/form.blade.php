<!DOCTYPE html>
<html lang="zh-CN">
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
        /* 当前凭证：展示用只读片段，非字段说明文字 */
        .token-chip { display: inline-block; padding: 1px 6px; border-radius: 3px; background: whitesmoke; font-family: Consolas, Monaco, monospace; font-size: 12px; color: #333; }
        /* 获取教程：折叠面板内为富文本说明，正文用常规色 */
        .guide-colla .layui-colla-content { line-height: 1.9; padding: 10px 15px; color: #333; }
        .guide-colla .layui-colla-content code { padding: 1px 4px; border-radius: 3px; background: #f0f0f0; font-family: Consolas, Monaco, monospace; font-size: 12px; }
    </style>
</head>
<body>
<form class="layui-form" lay-filter="accountForm">
    <input type="hidden" id="id" name="id" value="@if(isset($account) && $account){{ $account->id }}@endif">
    <div class="layui-row">
        <div class="layui-col-md12">
            <div class="layui-form-item">
                <label class="layui-form-label">账号名称<i class="layui-icon layui-icon-tips field-tips" data-tips="仅作记录便于区分多个账号，如「工作号」「小号A」；不参与上游调用"></i></label>
                <div class="layui-input-block">
                    <input type="text" id="name" name="name" lay-verify="required" maxlength="100" placeholder="如：工作号、小号A" autocomplete="off" class="layui-input" value="@if(isset($account) && $account){{ $account->name }}@endif" style="width:100%;max-width:400px;">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label">邮箱<i class="layui-icon layui-icon-tips field-tips" data-tips="可选。留空时由 ID Token 自动解析补齐，用于后台识别账号归属"></i></label>
                <div class="layui-input-block">
                    <input type="text" id="email" name="email" maxlength="190" placeholder="可选，留空则由 ID Token 自动解析补齐" autocomplete="off" class="layui-input" value="@if(isset($account) && $account){{ $account->email }}@endif" style="width:100%;max-width:400px;">
                </div>
            </div>
            <div class="layui-form-item layui-form-text">
                <label class="layui-form-label">授权导入<i class="layui-icon layui-icon-tips field-tips" data-tips="粘贴 ~/.codex/auth.json 全文后点「解析并回填」，自动填充下方令牌字段；解析成功后本框会自动清空，避免重复提交"></i></label>
                <div class="layui-input-block">
                    <textarea id="auth_json" name="auth_json" class="layui-textarea" rows="5" placeholder="粘贴 ~/.codex/auth.json 的全部内容，点击下方「解析并回填」自动填入令牌字段" style="width:100%;max-width:760px;"></textarea>
                    <div style="margin-top:8px;">
                        <button type="button" class="layui-btn layui-btn-sm layui-btn-normal" id="btnParseAuthJson">
                            <i class="layui-icon layui-icon-ok"></i> 解析并回填
                        </button>
                    </div>
                    <div class="layui-collapse guide-colla" style="margin-top:8px;max-width:760px;">
                        <div class="layui-colla-item">
                            <h2 class="layui-colla-title" style="font-size:13px;font-weight:normal;">
                                <i class="layui-icon layui-colla-icon" style="font-size:14px;">&#xe61f;</i> 如何获取 auth.json？
                            </h2>
                            <div class="layui-colla-content">
                                <p>1. 在已安装 Codex 的机器上完成一次登录授权</p>
                                <p>2. 打开本机文件：<code>C:\Users\你的用户名\.codex\auth.json</code></p>
                                <p>3. 复制文件全部内容，粘贴到上方输入框，点击「解析并回填」即可自动填入 refresh_token 等字段</p>
                                <p>也可以直接分字段手动填写下方的刷新令牌等信息</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="layui-form-item layui-form-text">
                <label class="layui-form-label">刷新令牌<i class="layui-icon layui-icon-tips field-tips" data-tips="Codex 长期凭证（refresh_token），用于自动换取 access_token；编辑时留空表示保持原凭证不变，要替换请粘贴新值"></i></label>
                <div class="layui-input-block">
                    <textarea id="refresh_token" name="refresh_token" placeholder="@if(isset($account) && $account)留空表示保持原凭证不变；如需替换请粘贴新的 refresh_token@else请粘贴 refresh_token 值，或改用上方「授权导入」@endif" class="layui-textarea" rows="4" style="width:100%;max-width:760px;"></textarea>
                    @if(isset($account) && $account)
                    <div style="margin-top:6px;font-size:13px;color:#5f5f5f;">
                        当前凭证：<span class="token-chip">{{ $account->refresh_token ? substr($account->refresh_token, 0, 6) . '****' . substr($account->refresh_token, -4) : '未设置' }}</span>
                    </div>
                    @endif
                </div>
            </div>
            <div class="layui-form-item layui-form-text">
                <label class="layui-form-label">访问令牌<i class="layui-icon layui-icon-tips field-tips" data-tips="可选（access_token）。留空则下次调用时自动用刷新令牌换取，无需手动维护"></i></label>
                <div class="layui-input-block">
                    <textarea id="access_token" name="access_token" placeholder="可选，粘贴 access_token 值；留空则下次调用时自动用 refresh_token 刷新" class="layui-textarea" rows="3" style="width:100%;max-width:760px;"></textarea>
                </div>
            </div>
            <div class="layui-form-item layui-form-text">
                <label class="layui-form-label">ID 令牌<i class="layui-icon layui-icon-tips field-tips" data-tips="可选（id_token）。用于解析邮箱、账号 ID 与订阅类型；从 auth.json 导入时会自动填充"></i></label>
                <div class="layui-input-block">
                    <textarea id="id_token" name="id_token" placeholder="可选，粘贴 id_token 值；用于解析邮箱与订阅类型" class="layui-textarea" rows="3" style="width:100%;max-width:760px;"></textarea>
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label">账号 ID<i class="layui-icon layui-icon-tips field-tips" data-tips="可选。留空时优先取 auth.json 的 tokens.account_id，其次由 ID 令牌解析"></i></label>
                <div class="layui-input-block">
                    <input type="text" id="account_id" name="account_id" maxlength="100" placeholder="可选，留空则由令牌自动解析" autocomplete="off" class="layui-input" value="@if(isset($account) && $account){{ $account->account_id }}@endif" style="width:100%;max-width:400px;">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label">状态<i class="layui-icon layui-icon-tips field-tips" data-tips="禁用后调度器不再选用该账号；「认证失败」是令牌失效后系统自动标记的状态，重新导入凭证并改为「启用」即可恢复"></i></label>
                <div class="layui-input-block">
                    <select name="status" id="status" style="width:220px;">
                        <option value="1" {{ ((isset($account) && $account && (int)$account->status === 1) || (!isset($account) || !$account)) ? 'selected' : '' }}>启用</option>
                        <option value="0" {{ (isset($account) && $account && (int)$account->status === 0) ? 'selected' : '' }}>禁用</option>
                        <option value="3" {{ (isset($account) && $account && (int)$account->status === 3) ? 'selected' : '' }}>认证失败</option>
                    </select>
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label">优先级<i class="layui-icon layui-icon-tips field-tips" data-tips="设为「优先」后请求优先选择该账号；多个优先账号按 priority 降序、调用次数升序轮询"></i></label>
                <div class="layui-input-block">
                    <select name="priority" id="priority" style="width:220px;">
                        <option value="0" {{ ((isset($account) && $account && (int)$account->priority === 0) || (!isset($account) || !$account)) ? 'selected' : '' }}>普通</option>
                        <option value="1" {{ (isset($account) && $account && (int)$account->priority === 1) ? 'selected' : '' }}>优先</option>
                    </select>
                </div>
            </div>
            <div class="layui-form-item layui-form-text">
                <label class="layui-form-label">备注<i class="layui-icon layui-icon-tips field-tips" data-tips="可选，便于日后识别用途，如：主号 / 备用 / 包月套餐"></i></label>
                <div class="layui-input-block">
                    <textarea id="remark" name="remark" maxlength="500" placeholder="可选，如：主号 / 备用 / 包月套餐等" class="layui-textarea" rows="3" style="width:100%;max-width:760px;">@if(isset($account) && $account){{ $account->remark }}@endif</textarea>
                </div>
            </div>
            @if(isset($account) && $account)
            <div class="layui-form-item">
                <label class="layui-form-label">上次出口<i class="layui-icon layui-icon-tips field-tips" data-tips="账号恢复后优先分配此出口，仅作展示，不可在此修改"></i></label>
                <div class="layui-input-block">
                    <input type="text" class="layui-input" value="{{ $account->last_proxy_ip ?: '暂无记录（尚未分配过出口）' }}" disabled style="width:100%;max-width:400px;">
                </div>
            </div>
            @endif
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
            layer.msg('请粘贴 auth.json 内容并解析，或直接填写刷新令牌', { icon: 2, time: 2500 });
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
