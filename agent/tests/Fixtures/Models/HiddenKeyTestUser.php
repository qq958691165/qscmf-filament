<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

class HiddenKeyTestUser extends Model
{
    protected $table = 'hidden_key_test_users';

    protected $primaryKey = 'legacy_secret';

    public $incrementing = true;

    protected $keyType = 'int';

    public $timestamps = false;

    protected $fillable = ['legacy_secret', 'name', 'email'];

    protected $hidden = ['legacy_secret'];
}
