<?php

namespace App\Apps\CmsproCodexproxy\Models;

use Illuminate\Database\Eloquent\Model;

class ProxyIp extends Model
{
    protected $table = 'app_cmspro_codexproxy_proxy_ips';

    const CREATED_AT = 'create_time';
    const UPDATED_AT = 'update_time';

    // 启用状态
    public const STATUS_DISABLED = 0;
    public const STATUS_ACTIVE   = 1;

    // 健康状态
    public const HEALTH_OK      = 1;
    public const HEALTH_FAILED  = 2;

    protected $fillable = [
        'name',
        'proxy_url',
        'status',
        'health_status',
        'fail_count',
        'last_check_at',
        'last_error',
        'remark',
    ];

    protected $casts = [
        'status'        => 'integer',
        'health_status' => 'integer',
        'fail_count'    => 'integer',
        'last_check_at' => 'datetime:Y-m-d H:i:s',
        'create_time'   => 'datetime:Y-m-d H:i:s',
        'update_time'   => 'datetime:Y-m-d H:i:s',
    ];

    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
    }

    /**
     * 代理是否可用于调度
     */
    public function isUsable(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}