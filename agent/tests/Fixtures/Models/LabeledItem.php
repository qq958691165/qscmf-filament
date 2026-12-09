<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

class LabeledItem extends Model
{
    protected $table = "labeled_items";

    protected $fillable = ["title", "slug", "status"];
}
