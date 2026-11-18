<?php

namespace App\Apps\CmsproCodexproxy\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 账号-模型额度耗尽记录
 */
class AccountQuota extends Model
{
    protected $table = 'app_cmspro_codexproxy_account_quota';

    const CREATED_AT = 'create_time';
    const UPDATED_AT = 'update_time';

    protected $fillable = [
        'account_id',
        'model_id',
        'exhausted_at',
    ];

    protected $casts = [
        'account_id'   => 'integer',
        'exhausted_at' => 'datetime:Y-m-d H:i:s',
        'create_time'  => 'datetime:Y-m-d H:i:s',
        'update_time'  => 'datetime:Y-m-d H:i:s',
    ];

    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
    }
}