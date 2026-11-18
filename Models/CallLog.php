<?php

namespace App\Apps\CmsproCodexproxy\Models;

use Illuminate\Database\Eloquent\Model;

class CallLog extends Model
{
    protected $table = 'app_cmspro_codexproxy_logs';

    const CREATED_AT = 'create_time';
    // 日志表无 update_time，禁止 Eloquent 自动维护
    const UPDATED_AT = null;

    // 调用结果
    public const STATUS_FAILED  = 0;
    public const STATUS_SUCCESS = 1;

    // 错误类型
    public const KIND_AUTH     = 'auth';
    public const KIND_QUOTA    = 'quota';
    public const KIND_NETWORK  = 'network';
    public const KIND_UPSTREAM = 'upstream';
    public const KIND_EMPTY    = 'empty';

    protected $fillable = [
        'account_id',
        'model_id',
        'request_id',
        'stream',
        'status',
        'error_kind',
        'attempt',
        'http_code',
        'prompt_tokens',
        'completion_tokens',
        'duration_ms',
        'first_byte_ms',
        'error_msg',
        'proxy_ip',
        'client_ip',
    ];

    protected $casts = [
        'account_id'        => 'integer',
        'stream'            => 'integer',
        'status'            => 'integer',
        'attempt'           => 'integer',
        'http_code'         => 'integer',
        'prompt_tokens'     => 'integer',
        'completion_tokens' => 'integer',
        'duration_ms'       => 'integer',
        'first_byte_ms'     => 'integer',
        'create_time'       => 'datetime:Y-m-d H:i:s',
    ];

    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
    }

    /**
     * 关联账号
     */
    public function account()
    {
        return $this->belongsTo(Account::class, 'account_id', 'id');
    }
}