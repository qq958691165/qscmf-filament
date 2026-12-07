<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Models;

use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * A user that belongs to a set of workspaces, listed in the users.tenant_slugs
 * JSON column. Used to exercise a tenancy panel's OAuth authorization path.
 */
final class TenantMemberUser extends TestUser implements HasTenants
{
    protected $fillable = ['name', 'email', 'password', 'abilities', 'tenant_slugs'];

    protected $casts = [
        'abilities' => 'array',
        'tenant_slugs' => 'array',
    ];

    public function canAccessTenant(Model $tenant): bool
    {
        return in_array((string) $tenant->getAttribute('slug'), (array) ($this->tenant_slugs ?? []), true);
    }

    public function getTenants(Panel $panel): array|Collection
    {
        return Tenant::query()->whereIn('slug', (array) ($this->tenant_slugs ?? []))->get();
    }
}
