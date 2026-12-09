<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * W35 混合场景夹具：与 WritableItem 同时存在，但固定使用默认数据库连接。
 * 用于证明「非默认连接资源只读」不会误伤同一次发现/调用里的默认连接资源。
 */
class DefaultWritableItem extends Model
{
    protected $table = 'default_writable_items';

    protected $fillable = ['title', 'status'];

    /** 与 WritableItem 保持同一契约：显式列出 NOT NULL 无默认列（本夹具为空）。 */
    public static array $requiredColumns = [];
}
