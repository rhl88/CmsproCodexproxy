<?php

namespace App\Apps\CmsproCodexproxy\Models;

use Illuminate\Database\Eloquent\Model;

class CodexModel extends Model
{
    protected $table = 'app_cmspro_codexproxy_models';

    const CREATED_AT = 'create_time';
    const UPDATED_AT = 'update_time';

    protected $fillable = [
        'model_id',
        'alias',
        'display_name',
        'capabilities',
        'supported_account_ids',
        'status',
        'sort',
    ];

    protected $casts = [
        'supported_account_ids' => 'array',
        'status'      => 'integer',
        'sort'        => 'integer',
        'create_time' => 'datetime:Y-m-d H:i:s',
        'update_time' => 'datetime:Y-m-d H:i:s',
    ];

    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
    }

    /**
     * 是否具备指定能力（text / vision / tool）
     */
    public function hasCapability(string $capability): bool
    {
        $list = array_filter(array_map('trim', explode(',', (string) $this->capabilities)));
        return in_array($capability, $list, true);
    }

    /**
     * 对外暴露的模型名（别名优先，留空回退真实标识）
     */
    public function getPublicNameAttribute(): string
    {
        return $this->alias !== '' ? $this->alias : $this->model_id;
    }
}