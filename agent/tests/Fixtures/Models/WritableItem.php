<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WritableItem extends Model
{
    protected $table = 'writable_items';

    /** 测试开关：为 true 时全局 scope 隐藏 title = '__hidden__' 的记录（模拟“写后记录不在资源查询范围”）。 */
    public static bool $hideHiddenTitle = false;

    /** 测试开关：指定后覆盖连接名（模拟资源使用独立连接）。 */
    public static ?string $connectionOverride = null;

    /** 测试开关：为 true 时 getFillable()/getGuarded() 均返回空数组（模拟空白名单 + $guarded=[] 的宽松模型）。 */
    public static bool $emptyFillable = false;

    public static ?array $guardedOverride = null;
    public static bool $stringKey = false;

    /** 测试开关：为 true 时全局作用域把主键投影改写成 quantity（模拟投影主键 ≠ 真实主键）。 */
    public static bool $keyProjectionScope = false;

    public function getKeyType()
    {
        return static::$stringKey ? "string" : parent::getKeyType();
    }

    protected $fillable = [
        'slug',
        'title',
        'body',
        'quantity',
        'is_active',
        'secret',
        'status',
        'alt_only',
        'body.detail',
        'display_name',
        'category',
        'opt_status',
        'sku',
        'locked',
        'edit_locked',
        'dyn_status',
    ];

    protected $hidden = ['secret'];

    /** 测试开关：非空时列出「NOT NULL 无默认」的列名，供 ResourceWriteTool 的必填预检使用。 */
    public static array $requiredColumns = ['slug'];

    protected $casts = [
        'quantity' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        // 默认关闭；仅当测试打开开关时才过滤，模拟租户/软删/全局 scope 使写后记录查不到。
        static::addGlobalScope('test_hide_hidden', function (Builder $builder): void {
            if (static::$hideHiddenTitle) {
                $builder->where('title', '!=', '__hidden__');
            }
        });

        // 复审 R2：作用域把主键投影改写成 quantity（真实 id=1 / quantity=2 → 投影主键 2），
        // 用来复现“update 写 A 却回显 id=2”的身份错配窗口。
        static::addGlobalScope('test_key_projection', function (Builder $builder): void {
            if (! static::$keyProjectionScope) {
                return;
            }

            $table = $builder->getModel()->getTable();
            $builder->selectRaw($table.'.quantity as id, '.$table.'.title');
        });
    }

    /**
     * @return list<string>
     */
    public function getFillable(): array
    {
        if (static::$emptyFillable) {
            return [];
        }

        return parent::getFillable();
    }

    /**
     * @return list<string>
     */
    public function getGuarded(): array
    {
        if (static::$guardedOverride !== null) {
            return static::$guardedOverride;
        }
        if (static::$emptyFillable) {
            return [];
        }

        return parent::getGuarded();
    }

    public function getConnectionName(): ?string
    {
        // 显式 setConnection()（如资源 getEloquentQuery() 指定命名连接）优先，
        // 其次是测试静态覆盖，最后回落模型默认。否则静态默认连接会盖掉资源查询指定的
        // 命名连接，无法真实模拟“资源查询连接 ≠ 模型默认连接”的跨连接场景。
        return $this->connection ?? static::$connectionOverride ?? parent::getConnectionName();
    }

    /**
     * 模拟“表单里有访问器字段，但模型表上没有对应真实列”的情况。
     * write_fields_include 即使点名它也不得放行。
     */
    public function getDisplayNameAttribute(): string
    {
        return strtoupper((string) $this->title);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(self::class);
    }

    /**
     * 模拟“访问器/修改器带出白名单外字段”的情况：当 body 被写为 __escape__ 时，
     * 顺带把 hidden 的 secret 也塞进 attributes，用来验证 ResourceWriteTool 的
     * assertDirtyWithinWhitelist() 会整笔拒绝这类越界写入。
     */
    public function setBodyAttribute(mixed $value): void
    {
        $this->attributes['body'] = (string) $value;

        if ($value === '__escape__') {
            $this->attributes['secret'] = 'leaked-secret';
        }
    }
}
