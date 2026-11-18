<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>对话测试 - {{ $model->public_name }}</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
</head>
<style>
    .test-layout { display: flex; gap: 20px; }
    .test-config { flex: 0 0 300px; }
    .test-chat { flex: 1; min-width: 0; }
    .test-card { border: 1px solid #e6e6e6; border-radius: 6px; padding: 18px; background: #fafbfc; }
    .test-card-title { font-size: 14px; font-weight: 600; color: #333; margin-bottom: 15px; padding-bottom: 10px; border-bottom: 1px solid #e6e6e6; }
    .test-card-title i { margin-right: 6px; color: #1e9fff; }
    .model-info-row { display: flex; justify-content: space-between; padding: 7px 0; font-size: 13px; border-bottom: 1px dashed #eee; }
    .model-info-row:last-child { border-bottom: none; }
    .model-info-label { color: #999; }
    .model-info-value { color: #333; word-break: break-all; text-align: right; max-width: 60%; }
    .test-tips { font-size: 12px; color: #aaa; margin-top: 12px; line-height: 1.6; }
    .chat-container { border: 1px solid #e8e8e8; border-radius: 6px; background: #fff; display: flex; flex-direction: column; height: 620px; }
    .chat-messages { flex: 1; overflow-y: auto; padding: 15px; }
    .chat-empty { color: #bbb; text-align: center; margin-top: 200px; font-size: 14px; }
    .chat-msg { margin-bottom: 12px; animation: fadeIn 0.3s; }
    @keyframes fadeIn { from { opacity: 0; transform: translateY(5px); } to { opacity: 1; transform: translateY(0); } }
    /* 尊重系统「减弱动态效果」偏好：关闭消息入场动画 */
    @media (prefers-reduced-motion: reduce) { .chat-msg { animation: none; } }
    .chat-user-role { font-weight: 600; color: #333; font-size: 13px; margin-bottom: 4px; }
    .chat-user-bubble { background: #f5f5f5; padding: 8px 12px; border-radius: 4px; display: inline-block; max-width: 85%; word-break: break-word; font-size: 13px; }
    .chat-assistant-role { font-weight: 600; color: #1e9fff; font-size: 13px; margin-bottom: 4px; }
    .chat-assistant-bubble { background: linear-gradient(135deg, #e8f4ff 0%, #f0f7ff 100%); padding: 8px 12px; border-radius: 4px; display: inline-block; max-width: 85%; word-break: break-word; font-size: 13px; border-left: 3px solid #1e9fff; }
    .chat-thinking-wrap { margin: 0 0 6px 0; padding: 6px 8px; background: #f7f9fc; border-left: 2px solid #c5cdd9; border-radius: 3px; font-size: 12px; color: #8a94a6; font-style: italic; white-space: pre-wrap; word-break: break-word; max-height: 180px; overflow-y: auto; line-height: 1.5; }
    .chat-thinking-label { display: inline-block; font-style: normal; font-weight: 600; color: #9aa3b2; font-size: 11px; margin-right: 4px; letter-spacing: 0.5px; }
    .chat-assistant-bubble .md-content h1,
    .chat-assistant-bubble .md-content h2,
    .chat-assistant-bubble .md-content h3,
    .chat-assistant-bubble .md-content h4 { margin: 8px 0 4px; font-weight: 600; color: #333; }
    .chat-assistant-bubble .md-content p { margin: 4px 0; line-height: 1.6; }
    .chat-assistant-bubble .md-content ul,
    .chat-assistant-bubble .md-content ol { margin: 4px 0; padding-left: 20px; }
    .chat-assistant-bubble .md-content li { margin: 2px 0; }
    .chat-assistant-bubble .md-content pre { background: #1e1e1e; color: #d4d4d4; padding: 10px 12px; border-radius: 4px; overflow-x: auto; margin: 6px 0; font-size: 12px; line-height: 1.5; }
    .chat-assistant-bubble .md-content code { font-family: Consolas, 'Courier New', monospace; }
    .chat-assistant-bubble .md-content p > code,
    .chat-assistant-bubble .md-content li > code { background: #f0f0f0; padding: 1px 4px; border-radius: 3px; font-size: 12px; color: #d63384; }
    .chat-assistant-bubble .md-content pre code { background: none; padding: 0; color: inherit; font-size: 12px; }
    .chat-assistant-bubble .md-content table { border-collapse: collapse; margin: 6px 0; width: 100%; font-size: 12px; }
    .chat-assistant-bubble .md-content th,
    .chat-assistant-bubble .md-content td { border: 1px solid #ddd; padding: 4px 8px; text-align: left; }
    .chat-assistant-bubble .md-content th { background: #f5f5f5; font-weight: 600; }
    .chat-assistant-bubble .md-content blockquote { margin: 6px 0; padding: 4px 12px; border-left: 3px solid #1e9fff; color: #666; background: #f8f9fa; }
    .chat-assistant-bubble .md-content hr { border: none; border-top: 1px solid #e0e0e0; margin: 10px 0; }
    .quick-phrases { padding: 8px 15px 0; display: flex; flex-wrap: wrap; gap: 8px; }
    .quick-phrase-tag { display: inline-block; padding: 3px 12px; background: #f0f7ff; border: 1px solid #d6e8ff; border-radius: 14px; color: #1e9fff; font-size: 12px; cursor: pointer; transition: background 0.2s, border-color 0.2s; white-space: nowrap; user-select: none; }
    .quick-phrase-tag:hover { background: #e6f3ff; border-color: #1e9fff; }
    .chat-input-area { padding: 12px 15px; border-top: 1px solid #e8e8e8; background: #fafbfc; border-radius: 0 0 6px 6px; }
    .chat-input-row { display: flex; gap: 10px; align-items: flex-end; }
    .chat-textarea { flex: 1; border-radius: 4px; border-color: #d9d9d9; font-size: 13px; }
    .chat-textarea:focus { border-color: #1e9fff; }
    .chat-actions { display: flex; gap: 8px; }
    .chat-actions .layui-btn-disabled { background: #c9c9c9; }
    .error-text { color: #ff4d4f; }
    .btn-open-new-window { position: absolute; top: 15px; right: 15px; z-index: 10; display: inline-flex; align-items: center; gap: 4px; padding: 5px 12px; font-size: 13px; color: #1e9fff; background: #fff; border: 1px solid #d9d9d9; border-radius: 4px; text-decoration: none; transition: color 0.2s, background 0.2s, border-color 0.2s; }
    .btn-open-new-window:hover { color: #fff; background: #1e9fff; border-color: #1e9fff; }
</style>
<body>
<div class="pear-container" style="padding: 15px; position: relative;">
    <a href="{{ url()->current() }}" target="_blank" class="btn-open-new-window" title="新窗口打开">
        <i class="fa fa-external-link"></i> 新窗口打开
    </a>
    <div class="layui-card">
        <div class="layui-card-body" style="padding: 20px;">
            <div class="test-layout">
                <!-- 左侧：当前模型信息 -->
                <div class="test-config">
                    <div class="test-card">
                        <div class="test-card-title"><i class="fa fa-cube"></i> 当前模型</div>
                        <div class="model-info-row">
                            <span class="model-info-label">模型名称（别名）</span>
                            <span class="model-info-value" style="color:#1e9fff;font-weight:600;">{{ $model->public_name }}</span>
                        </div>
                        <div class="model-info-row">
                            <span class="model-info-label">真实模型 ID</span>
                            <span class="model-info-value">{{ $model->model_id }}</span>
                        </div>
                        <div class="model-info-row">
                            <span class="model-info-label">显示名称</span>
                            <span class="model-info-value">{{ $model->display_name ?: '-' }}</span>
                        </div>
                        <div class="model-info-row">
                            <span class="model-info-label">能力</span>
                            <span class="model-info-value">
                                {{ $model->hasCapability('text') ? '文本' : '' }}{{ $model->hasCapability('text') && ($model->hasCapability('vision') || $model->hasCapability('tool')) ? ' / ' : '' }}{{ $model->hasCapability('vision') ? '图片' : '' }}{{ $model->hasCapability('vision') && $model->hasCapability('tool') ? ' / ' : '' }}{{ $model->hasCapability('tool') ? '工具' : '' }}
                            </span>
                        </div>
                        <div class="model-info-row">
                            <span class="model-info-label">图片输入</span>
                            <span class="model-info-value">{{ $model->hasCapability('vision') ? '支持' : '仅文本' }}</span>
                        </div>
                        <div class="model-info-row">
                            <span class="model-info-label">状态</span>
                            <span class="model-info-value">{{ $model->status ? '启用' : '禁用' }}</span>
                        </div>
                        <div class="test-tips">
                            <i class="fa fa-info-circle"></i>
                            对话测试走真实生产链路：自动选择可用账号、刷新令牌、分配代理出口，并记录调用日志。
                            测试会真实消耗对应账号额度，请谨慎使用。
                        </div>
                    </div>
                </div>

                <!-- 右侧：对话测试 -->
                <div class="test-chat">
                    <div class="chat-container">
                        <div class="chat-messages" id="chat-box">
                            <div class="chat-empty">请输入消息开始测试</div>
                        </div>
                        <div class="quick-phrases">
                            <span class="quick-phrase-tag" data-text="你是什么模型，什么版本？上下文， 最大输出是多少？例如：上下文窗口：1048576，最大输出：8192（单位：token）给我实际数值，而不是多少K，多少M"> 询问模型</span>
                            <span class="quick-phrase-tag" data-text="请用三点总结一下人工智能的发展趋势">总结趋势</span>
                            <span class="quick-phrase-tag" data-text="请写一首关于春天的古诗">写首古诗</span>
                            <span class="quick-phrase-tag" data-text="用通俗易懂的语言解释一下什么是机器学习">解释概念</span>
                            <span class="quick-phrase-tag" data-text="请把'Hello, how are you?'翻译成中文">英译中</span>
                            <span class="quick-phrase-tag" data-text="给我讲一个简短的笑话">讲个笑话</span>
                        </div>
                        <div class="chat-input-area">
                            <div class="chat-input-row">
                                <textarea id="chat-message" class="layui-textarea chat-textarea" placeholder="输入测试消息..." rows="2"></textarea>
                                <div class="chat-actions">
                                    <button id="send-chat" class="layui-btn"><i class="layui-icon layui-icon-send"></i> 发送</button>
                                    <button id="clear-chat" class="layui-btn layui-btn-primary">清空</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="{{ asset('CmsProUi/component/layui/layui.js') }}"></script>
<script src="{{ asset('CmsProUi/component/pear/pear.js') }}"></script>
<script src="{{ asset('CmsProUi/component/marked/marked.min.js') }}"></script>
<script>
layui.use(['jquery', 'layer'], function() {
    var $ = layui.jquery;
    var layer = layui.layer;

    var modelId = {{ $model->id }};
    var testUrl = '/admin/cmspro/codexproxy/models/' + modelId + '/test-chat';

    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' } });

    // 对话历史（含助手回复，供多轮上下文延续）
    var chatMessages = [];

    function escapeText(text) {
        return $('<div>').text(text == null ? '' : text).html();
    }

    function appendChat(role, content) {
        var box = $('#chat-box');
        if (box.find('.chat-empty').length) box.empty();
        var div = $('<div class="chat-msg"></div>');
        if (role === 'user') {
            div.html('<div class="chat-user-role">用户</div><div class="chat-user-bubble">' + escapeText(content) + '</div>');
        } else {
            var html = typeof marked !== 'undefined' ? marked.parse(content) : escapeText(content);
            div.html('<div class="chat-assistant-role">助手</div><div class="chat-assistant-bubble"><div class="md-content">' + html + '</div></div>');
        }
        box.append(div);
        box.scrollTop(box[0].scrollHeight);
    }

    // 创建助手回复气泡（预留思考过程容器 + Markdown 内容容器）
    function appendAssistantBubble() {
        var box = $('#chat-box');
        if (box.find('.chat-empty').length) box.empty();
        var div = $('<div class="chat-msg"><div class="chat-assistant-role">助手</div><div class="chat-assistant-bubble"><div class="chat-thinking-wrap" style="display:none;"><span class="chat-thinking-label">思考过程</span><span class="thinking-text"></span></div><div class="md-content"><span class="stream-text"></span></div></div></div>');
        box.append(div);
        box.scrollTop(box[0].scrollHeight);
        return {
            thinking: div.find('.thinking-text'),
            thinkingWrap: div.find('.chat-thinking-wrap'),
            content: div.find('.stream-text'),
            mdContent: div.find('.md-content')
        };
    }

    function scrollChatToBottom() {
        var box = $('#chat-box');
        box.scrollTop(box[0].scrollHeight);
    }

    var sending = false;
    function setSending(state) {
        sending = state;
        $('#send-chat').prop('disabled', state).toggleClass('layui-btn-disabled', state);
    }

    $('#send-chat').on('click', function () {
        if (sending) return;
        var message = $('#chat-message').val().trim();
        if (!message) {
            layer.msg('请输入测试消息', { icon: 2, time: 1500 });
            return;
        }

        appendChat('user', message);
        chatMessages.push({ role: 'user', content: message });
        $('#chat-message').val('');
        setSending(true);

        var loading = layer.load();
        var els = appendAssistantBubble();

        // 后端经编排层（ProxyService）真实转发，一次性返回 OpenAI 兼容完整响应
        fetch(testUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            body: JSON.stringify({ messages: chatMessages })
        }).then(function (response) {
            return response.json().catch(function () { return null; }).then(function (data) {
                layer.close(loading);

                // 错误分支：入参校验、模型不存在、上游错误均含 error.message
                if (!response.ok || !data || data.error) {
                    var errMsg = (data && data.error && data.error.message) || ('HTTP ' + response.status);
                    els.content.html('<span class="error-text">' + escapeText(errMsg) + '</span>');
                    return;
                }

                var messageObj = (data.choices && data.choices[0] && data.choices[0].message) || {};
                var thinking = messageObj.reasoning_content || '';
                var content = messageObj.content || '';

                if (thinking) {
                    els.thinkingWrap.show();
                    els.thinking.text(thinking);
                }
                if (content) {
                    chatMessages.push({ role: 'assistant', content: content });
                    if (typeof marked !== 'undefined') {
                        els.mdContent.html(marked.parse(content));
                    } else {
                        els.content.text(content);
                    }
                } else if (!thinking) {
                    els.content.html('<span style="color:#999;">（模型未返回内容，请检查日志）</span>');
                }
                scrollChatToBottom();
            });
        }).catch(function (err) {
            layer.close(loading);
            els.content.html('<span class="error-text">请求失败：' + escapeText(err.message || err) + '</span>');
        }).finally(function () {
            setSending(false);
        });
    });

    // 快捷测试语
    $('.quick-phrase-tag').on('click', function () {
        $('#chat-message').val($(this).data('text')).focus();
    });

    $('#clear-chat').on('click', function () {
        chatMessages = [];
        $('#chat-box').html('<div class="chat-empty">请输入消息开始测试</div>');
    });

    // Enter 发送 / Shift+Enter 换行
    $('#chat-message').on('keydown', function (e) {
        if (e.keyCode === 13 && !e.shiftKey) {
            e.preventDefault();
            $('#send-chat').trigger('click');
        }
    });
});
</script>
</body>
</html>