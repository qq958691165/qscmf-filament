<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Http;

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Packstub\Agents\Facades\Agents;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthClient;
use Quansitech\Cmf\Agent\OAuth\OAuthException;
use Quansitech\Cmf\Agent\OAuth\OAuthIssuer;

/**
 * Browser-side confirmation for a device authorization request.
 *
 * The device flow has no redirect back to the client, so the consent screen and
 * its POST are the only place a person can be checked. They therefore apply the
 * same gates as the authorization-code consent screen (AuthorizeController):
 * the token page must be enabled, the signed-in person must currently hold
 * Manage:AgentToken, the current panel must be a CMF panel, and on a tenancy
 * panel the client must be bound to a workspace the person can access. Without
 * these, anyone who could reach this page could approve a device and hand a
 * client a token for their account.
 */
final class DeviceController
{
    public function __construct(private readonly OAuthIssuer $issuer) {}

    public function show(Request $request): View
    {
        $userCode = trim((string) $request->input('user_code', ''));
        $row = $userCode !== '' ? $this->issuer->findUserCode($userCode) : null;
        $client = null;
        if ($row !== null) {
            $client = OAuthClient::query()
                ->where('client_id', $row->client_id)
                ->first();
        }

        return view('cmf-agent::oauth.device', [
            'userCode' => $userCode,
            'found' => $row !== null && $client !== null,
            'expired' => $row?->expires_at?->isPast() ?? false,
            'denied' => $row?->denied_at !== null,
            'approved' => $row?->approved_at !== null,
            'consumed' => $row?->consumed_at !== null,
            'clientName' => $client?->name ?? 'CMF agent client',
        ]);
    }

    public function submit(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'user_code' => ['required', 'string', 'max:32'],
            'decision' => ['required', 'in:approve,deny'],
        ]);

        $back = static fn (): RedirectResponse => redirect()->route('cmf-agent.oauth.device', ['user_code' => $validated['user_code']]);

        $row = $this->issuer->findUserCode((string) $validated['user_code']);
        if ($row === null) {
            return $back()->withErrors(['user_code' => 'This confirmation code was not found. Ask the script to start again.']);
        }

        $actor = Filament::auth()->user();
        if (! $actor instanceof Authenticatable) {
            return redirect()->route('filament.admin.auth.login');
        }

        // 与 AuthorizeController::show() 相同的门禁，顺序也一致：先看开关，再看人。
        abort_unless(AgentPlugin::tokenPageEnabled(), 404);
        abort_unless(Agents::allows(AgentPlugin::MANAGE_TOKENS), 403);

        $panel = Filament::getCurrentPanel();
        if ($panel === null || ! $panel->hasPlugin(AgentPlugin::ID)) {
            abort(403);
        }

        if (! $actor instanceof Model) {
            return redirect()->route('filament.admin.auth.login');
        }

        try {
            if ($this->tenantIsBound($panel)) {
                $this->issuer->assertDeviceTenantAccess($row, $actor, static fn (string $slug): ?Model => self::resolveTenant($panel, $slug));
            }

            if ($validated['decision'] === 'deny') {
                $this->issuer->denyDeviceCode($row);
            } else {
                $this->issuer->approveDeviceCode($row, $actor);
            }
        } catch (OAuthException $exception) {
            return $back()->withErrors(['user_code' => $exception->getMessage()]);
        }

        return redirect()->route('cmf-agent.oauth.device', [
            'user_code' => $validated['user_code'],
            'result' => $validated['decision'],
        ]);
    }

    /**
     * The token endpoint resolves the tenant the same way when exchanging.
     *
     * @internal
     */
    public static function resolveTenant(?Panel $panel, string $slug): ?Model
    {
        if ($panel === null || ! $panel->hasTenancy()) {
            return null;
        }

        try {
            $tenant = $panel->getTenant(trim($slug));
        } catch (ModelNotFoundException) {
            return null;
        }

        return $tenant instanceof Model ? $tenant : null;
    }

    /** Whether this panel scopes access to a workspace at all. */
    private function tenantIsBound(?Panel $panel): bool
    {
        return $panel !== null && $panel->hasTenancy();
    }
}
