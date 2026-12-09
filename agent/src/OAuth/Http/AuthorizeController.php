<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Http;

use Filament\Facades\Filament;
use Filament\Models\Contracts\HasTenants;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Packstub\Agents\Facades\Agents;
use Packstub\Agents\Support\AgentTokens;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthClient;
use Quansitech\Cmf\Agent\OAuth\OAuthClientRegistry;
use Quansitech\Cmf\Agent\OAuth\OAuthException;
use Quansitech\Cmf\Agent\OAuth\OAuthIssuer;
use Quansitech\Cmf\Agent\OAuth\Support\Pkce;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * The authorization endpoint and its consent screen. GET renders the tool
 * picker; POST records the decision and either mints an authorization code
 * (redirect with ?code=) or reports access_denied (redirect with ?error=).
 *
 * The consent screen is a plain controller + Blade rather than a Livewire
 * component because the endpoint contract requires POST /oauth/authorize to
 * answer with a 302 straight back to the client. A Livewire component submits
 * through /livewire/update, which cannot honour that contract.
 *
 * Consent is a limited grant: the token is scoped to the tools the person
 * ticks, or to "every tool my role allows" only when they explicitly ask for
 * that (allow_all). An empty selection is refused rather than turned into an
 * unrestricted token (empty tools means "no tool restriction" in AgentTokens).
 */
final class AuthorizeController
{
    public function __construct(
        private readonly OAuthClientRegistry $registry,
        private readonly OAuthIssuer $issuer,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $client = $this->resolveClient($request, $request->query('client_id'), (string) $request->query('redirect_uri'));

        if ($client instanceof Response) {
            return $client;
        }

        $redirectUri = (string) $request->query('redirect_uri');
        $state = $request->query('state');
        $challenge = (string) $request->query('code_challenge');
        $method = (string) $request->query('code_challenge_method', '');

        try {
            if ((string) $request->query('response_type') !== 'code') {
                throw new OAuthException('unsupported_response_type', 'Only response_type=code is supported.');
            }

            $this->assertPkce($challenge, $method);
            $scopes = $this->issuer->normalizeScopes($request->query('scope'));

            if (array_intersect($scopes, ['read', 'write']) === []) {
                throw new OAuthException('invalid_scope', 'A read or write scope is required.');
            }
        } catch (OAuthException $exception) {
            return $this->redirectWith($redirectUri, $this->errorParams($exception, $state));
        }

        abort_unless(AgentPlugin::tokenPageEnabled(), 404);
        abort_unless(Agents::allows(AgentPlugin::MANAGE_TOKENS), 403);

        $actor = Filament::auth()->user();

        if (! $actor instanceof Model) {
            return $this->renderError('access_denied', 'No authenticated user.', 403);
        }

        try {
            $this->establishTenantContext($client, $actor);
        } catch (OAuthException $exception) {
            return $this->redirectWith($redirectUri, $this->errorParams($exception, $state));
        }

        $available = AgentTokens::availableTools();
        $readTools = [];
        $writeTools = [];

        foreach ($available as $name => $meta) {
            if ($meta['readOnly']) {
                $readTools[$name] = $meta;
            } else {
                $writeTools[$name] = $meta;
            }
        }

        return response()->view('cmf-agent::oauth.consent', [
            'action' => url(trim((string) config('cmf-agent.oauth.path', 'oauth'), '/').'/authorize'),
            'clientName' => $client->name,
            'isFirstParty' => $client->is_first_party === true,
            'redirectHost' => $this->host($redirectUri),
            'scopes' => $scopes,
            'wantsRead' => in_array('read', $scopes, true),
            'wantsWrite' => in_array('write', $scopes, true),
            'scopeString' => implode(' ', $scopes),
            'readTools' => $readTools,
            'writeTools' => $writeTools,
            'state' => is_string($state) ? $state : null,
            'clientId' => $client->client_id,
            'redirectUri' => $redirectUri,
            'codeChallenge' => $challenge,
            'codeChallengeMethod' => 'S256',
        ]);
    }

    public function submit(Request $request): Response|RedirectResponse
    {
        $client = $this->resolveClient($request, $request->input('client_id'), (string) $request->input('redirect_uri'));

        if ($client instanceof Response) {
            return $client;
        }

        $redirectUri = (string) $request->input('redirect_uri');
        $state = $request->input('state');
        $challenge = (string) $request->input('code_challenge');
        $method = (string) $request->input('code_challenge_method', '');

        try {
            if ((string) $request->input('response_type') !== 'code') {
                throw new OAuthException('unsupported_response_type', 'Only response_type=code is supported.');
            }

            $this->assertPkce($challenge, $method);
            $scopes = $this->issuer->normalizeScopes($request->input('scope'));

            if (array_intersect($scopes, ['read', 'write']) === []) {
                throw new OAuthException('invalid_scope', 'A read or write scope is required.');
            }
        } catch (OAuthException $exception) {
            return $this->redirectWith($redirectUri, $this->errorParams($exception, $state));
        }

        abort_unless(AgentPlugin::tokenPageEnabled(), 404);
        abort_unless(Agents::allows(AgentPlugin::MANAGE_TOKENS), 403);

        if ((string) $request->input('decision', 'deny') !== 'approve') {
            return $this->redirectWith($redirectUri, $this->errorParams(
                new OAuthException('access_denied', 'The user denied the authorization request.'),
                $state,
            ));
        }

        $actor = Filament::auth()->user();

        if (! $actor instanceof Model) {
            return $this->renderError('access_denied', 'No authenticated user.', 403);
        }

        try {
            $tenantSlug = $this->establishTenantContext($client, $actor);
        } catch (OAuthException $exception) {
            return $this->redirectWith($redirectUri, $this->errorParams($exception, $state));
        }

        $available = AgentTokens::availableTools();
        $allowAll = $request->boolean('allow_all');
        $selected = array_values(array_unique(array_filter((array) $request->input('tools', []), 'is_string')));

        if (! $allowAll && $selected === []) {
            return $this->redirectWith($redirectUri, $this->errorParams(
                new OAuthException('invalid_request', 'Select at least one tool, or choose to allow every tool your role permits.'),
                $state,
            ));
        }

        foreach ($selected as $name) {
            if (! isset($available[$name])) {
                return $this->redirectWith($redirectUri, $this->errorParams(
                    new OAuthException('invalid_request', 'Unknown tool: '.$name),
                    $state,
                ));
            }

            if (! $available[$name]['readOnly'] && ! in_array('write', $scopes, true)) {
                return $this->redirectWith($redirectUri, $this->errorParams(
                    new OAuthException('invalid_request', 'The write tool '.$name.' needs the write scope.'),
                    $state,
                ));
            }

            if ($available[$name]['readOnly'] && ! in_array('read', $scopes, true)) {
                return $this->redirectWith($redirectUri, $this->errorParams(
                    new OAuthException('invalid_request', 'The read-only tool '.$name.' needs the read scope.'),
                    $state,
                ));
            }
        }

        try {
            // Empty tools with allow_all means "every tool the role allows"; a non-empty
            // selection scopes the token to exactly those names.
            $toolsForGrant = $allowAll ? [] : $selected;
            $issued = $this->issuer->issueCode($actor, $client, $redirectUri, $scopes, $toolsForGrant, $challenge, $tenantSlug);
        } catch (OAuthException $exception) {
            return $this->redirectWith($redirectUri, $this->errorParams($exception, $state));
        }

        return $this->redirectWith($redirectUri, array_filter([
            'code' => $issued['code'],
            'state' => is_string($state) ? $state : null,
        ], static fn ($value) => $value !== null));
    }

    /** @throws OAuthException */
    private function assertPkce(string $challenge, string $method): void
    {
        if ($method !== 'S256') {
            throw new OAuthException('invalid_request', 'PKCE with S256 is required.');
        }

        if (! Pkce::isValidChallenge($challenge)) {
            throw new OAuthException('invalid_request', 'Invalid PKCE code_challenge.');
        }
    }

    /**
     * Establish the workspace this authorization is bound to, mirroring the agent
     * access page. On a panel without tenancy there is none. On a tenancy panel
     * the workspace is taken from the client's registration and must resolve to a
     * real tenant the person may access; anything else is refused here rather
     * than minting an unscoped token. Both the consent screen and the submit
     * action call this, so the tenant context is identical on each.
     *
     * @throws OAuthException
     */
    private function establishTenantContext(OAuthClient $client, Model $actor): ?string
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || ! $panel->hasTenancy()) {
            return null;
        }

        $clientSlug = $client->tenant_slug;

        if (! is_string($clientSlug) || trim($clientSlug) === '') {
            throw new OAuthException('access_denied', 'This client is not bound to a workspace.');
        }

        try {
            $tenant = $panel->getTenant(trim($clientSlug));
        } catch (ModelNotFoundException) {
            throw new OAuthException('access_denied', 'The workspace for this authorization could not be determined.');
        }

        if (! $actor instanceof HasTenants || ! $actor->canAccessTenant($tenant)) {
            throw new OAuthException('access_denied', 'You may not access that workspace.');
        }

        Filament::setTenant($tenant);

        $attribute = $panel->getTenantSlugAttribute();
        $slug = $attribute !== null ? $tenant->getAttribute($attribute) : $tenant->getKey();

        if ($slug === null || trim((string) $slug) === '') {
            throw new OAuthException('access_denied', 'The workspace for this authorization could not be determined.');
        }

        return (string) $slug;
    }

    /**
     * Resolve and validate the client + redirect_uri. Returns an error Response
     * (rendered locally, because the redirect target cannot be trusted yet) when
     * either is invalid, otherwise the client.
     */
    private function resolveClient(Request $request, mixed $clientId, string $redirectUri): \Quansitech\Cmf\Agent\OAuth\Models\OAuthClient|Response
    {
        $client = $this->registry->find(is_string($clientId) ? $clientId : null);

        if ($client === null) {
            return $this->renderError('invalid_client', 'Unknown or unregistered client.', 400);
        }

        if (! $this->registry->redirectUriMatches($client, $redirectUri)) {
            return $this->renderError('invalid_request', 'redirect_uri is not registered for this client.', 400);
        }

        return $client;
    }

    /** @return array<string, string> */
    private function errorParams(OAuthException $exception, mixed $state): array
    {
        return array_filter([
            'error' => $exception->error,
            'error_description' => $exception->errorDescription,
            'state' => is_string($state) ? $state : null,
        ], static fn ($value) => $value !== null && $value !== '');
    }

    /** @param  array<string, string>  $params */
    private function redirectWith(string $uri, array $params): RedirectResponse
    {
        if ($params === []) {
            return redirect()->away($uri);
        }

        $separator = str_contains($uri, '?') ? '&' : '?';

        return redirect()->away($uri.$separator.http_build_query($params, '', '&', PHP_QUERY_RFC3986));
    }

    private function renderError(string $error, string $description, int $status): Response
    {
        return response()->view('cmf-agent::oauth.error', [
            'error' => $error,
            'description' => $description,
        ], $status);
    }

    private function host(string $uri): string
    {
        $parts = parse_url($uri);

        return (string) (is_array($parts) ? ($parts['host'] ?? '') : '');
    }
}
