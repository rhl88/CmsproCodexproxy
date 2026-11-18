<?php

namespace App\Apps\CmsproCodexproxy\Models;

use Illuminate\Database\Eloquent\Model;

class Account extends Model
{
    protected $table = 'app_cmspro_codexproxy_accounts';

    const CREATED_AT = 'create_time';
    const UPDATED_AT = 'update_time';

    // 账号状态常量
    public const STATUS_DISABLED    = 0;
    public const STATUS_ACTIVE      = 1;
    public const STATUS_EXHAUSTED   = 2;
    public const STATUS_AUTH_FAILED = 3; // 登录失效（refresh_token 无效），需重新授权

    protected $fillable = [
        'name',
        'email',
        'account_id',
        'access_token',
        'refresh_token',
        'id_token',
        'token_expires_at',
        'plan_type',
        'status',
        'exhausted_at',
        'auth_time',
        'auth_failed_at',
        'last_error',
        'last_used_at',
        'last_proxy_ip',
        'call_count',
        'priority',
        'remark',
        'usage_snapshot',
        'usage_updated_at',
    ];

    protected $casts = [
        // 令牌字段自动加解密（底层即 Crypt::encryptString/decryptString）
        'access_token'     => 'encrypted',
        'refresh_token'    => 'encrypted',
        'id_token'         => 'encrypted',
        'status'           => 'integer',
        'call_count'       => 'integer',
        'priority'         => 'integer',
        'usage_snapshot'   => 'array',
        'token_expires_at' => 'datetime:Y-m-d H:i:s',
        'exhausted_at'     => 'datetime:Y-m-d H:i:s',
        'auth_time'        => 'datetime:Y-m-d H:i:s',
        'auth_failed_at'   => 'datetime:Y-m-d H:i:s',
        'last_used_at'     => 'datetime:Y-m-d H:i:s',
        'usage_updated_at' => 'datetime:Y-m-d H:i:s',
        'create_time'      => 'datetime:Y-m-d H:i:s',
        'update_time'      => 'datetime:Y-m-d H:i:s',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
        'id_token',
    ];

    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
    }

    /**
     * 账号是否可用
     */
    public function isAvailable(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * 账号是否需要自动恢复（额度耗尽超时）
     */
    public function needsRecover(int $autoRecoverHours): bool
    {
        if ($this->status !== self::STATUS_EXHAUSTED || !$this->exhausted_at) {
            return false;
        }
        return $this->exhausted_at->addHours($autoRecoverHours)->isPast();
    }

    /**
     * 账号状态文案
     */
    public function getStatusTextAttribute(): string
    {
        return match ($this->status) {
            self::STATUS_ACTIVE      => '正常',
            self::STATUS_EXHAUSTED   => '额度耗尽',
            self::STATUS_AUTH_FAILED => '认证失败',
            self::STATUS_DISABLED    => '已禁用',
            default                  => '未知',
        };
    }
}