<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Stringable;

class StringableValueTestUser extends Model
{
    protected $table = 'stringable_value_test_users';

    public $timestamps = false;

    protected $fillable = ['name', 'payload'];

    public function getPayloadAttribute(?string $value): Stringable
    {
        return new class($value) implements Stringable
        {
            public function __construct(private ?string $raw) {}

            public function __toString(): string
            {
                return 'LEAK_SECRET:'.(string) $this->raw;
            }
        };
    }
}
