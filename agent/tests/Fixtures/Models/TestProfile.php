<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 测试用关联模型：bio 公开，secret 隐藏。用于验证阻断2（关联模型敏感字段逐段拦截）。
 */
class TestProfile extends Model
{
    protected $table = 'test_profiles';

    protected $fillable = ['user_id', 'bio', 'secret'];

    protected $hidden = ['secret'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(TestUser::class, 'user_id');
    }
}
