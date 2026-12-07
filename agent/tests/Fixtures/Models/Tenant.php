<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

final class Tenant extends Model
{
    protected $table = 'test_tenants';

    protected $fillable = ['name', 'slug'];
}
