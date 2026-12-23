<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Assistant;

use Illuminate\Database\Eloquent\Model;

/**
 * 当前生效的助手 LLM 配置（单例行，表 cmf_agent_assistant_settings）。
 *
 * api_key 走 Laravel 的 encrypted cast（密文落库），并列入 $hidden，序列化时不会带出。
 * 该类只被后台「助手设置」页与其服务使用，不是 Filament Resource，也不进入任何
 * Agent 工具清单——助手业务工具无法列出或读取这张表。
 *
 * @property int $id
 * @property string $provider
 * @property string|null $base_url
 * @property string|null $model
 * @property string|null $api_key
 * @property string|null $updated_by
 */
final class AssistantSetting extends Model
{
    public const TABLE = 'cmf_agent_assistant_settings';

    protected $table = self::TABLE;

    protected $fillable = ['provider', 'base_url', 'model', 'api_key', 'updated_by'];

    protected $hidden = ['api_key'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
        ];
    }
}
