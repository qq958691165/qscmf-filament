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
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthClient;
use Quansitech\Cmf\Agent\OAuth\OAuthClientRegistry;
use Quansitech\Cmf\Agent\OAuth\OAuthException;
use Quansitech\Cmf\Agent\OAuth\OAuthIssuer;
use Quansitech\Cmf\Agent\OAuth\Support\Pkce;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * The authorization endpoint and its consent screen. GET renders one
 * confirmation for the requested read/write scopes; POST records the decision
 * and either mints an authorization code (redirect with ?code=) or reports
 * access_denied (redirect with ?error=).
 *
 * The consent screen is a plain controller + Blade rather than a Livewire
 * component because the endpoint contract requires POST /oauth/authorize to
 * answer with a 302 straight back to the client. A Livewire component submits
 * through /livewire/update, which cannot honour that contract.
 *
 * Consent is a scoped grant: the token carries the requested read/write
 * abilities plus a snapshot of the tool names the role allowed at confirmation.
 * The role is checked again on every later tool call.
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
            $tenantSlug = $this->establishTenantContext($client, $actor);
        } catch (OAuthException $exception) {
            return $this->redirectWith($redirectUri, $this->errorParams($exception, $state));
        }

        [$accountName, $accountEmail] = $this->accountIdentity($actor);
        $refreshPolicy = $this->refreshPolicy($scopes, $client);
        $consentNonce = Pkce::random(32);
        $this->rememberPendingRequest($request, $consentNonce, $client, $redirectUri, $challenge, $scopes, $state, $actor, $tenantSlug, $refreshPolicy);

        return response()->view('cmf-agent::oauth.consent', [
            'action' => url(trim((string) config('cmf-agent.oauth.path', 'oauth'), '/').'/authorize'),
            'clientName' => $client->name,
            'accountName' => $accountName,
            'accountEmail' => $accountEmail,
            'isFirstParty' => $client->is_first_party === true,
            'redirectHost' => $this->host($redirectUri),
            'scopes' => $scopes,
            'wantsRead' => in_array('read', $scopes, true),
            'wantsWrite' => in_array('write', $scopes, true),
            'scopeString' => implode(' ', $scopes),
            'state' => is_string($state) ? $state : null,
            'clientId' => $client->client_id,
            'redirectUri' => $redirectUri,
            'consentNonce' => $consentNonce,
            'codeChallenge' => $challenge,
            'codeChallengeMethod' => 'S256',
            'willIssueRefreshToken' => $refreshPolicy['will_issue_refresh_token'],
            'refreshTokenTtlDays' => $refreshPolicy['refresh_token_ttl_days'],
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
        $clientSlug = $client->tenant_slug;
        $panel = Filament::getCurrentPanel();

        if ($panel !== null && $panel->hasTenancy() && (! is_string($clientSlug) || trim($clientSlug) === '')) {
            return $this->redirectWith($redirectUri, $this->errorParams(
                new OAuthException('access_denied', 'This client is not bound to a workspace.'),
                $state,
            ));
        }

        if ((string) $request->input('decision', 'deny') !== 'approve') {
            return $this->redirectWith($redirectUri, $this->errorParams(
                new OAuthException('access_denied', 'The user denied the authorization request.'),
                $state,
            ));
        }

        $nonce = $request->input('consent_nonce');

        if (! is_string($nonce) || $nonce === '') {
            return $this->redirectWith($redirectUri, $this->errorParams(
                new OAuthException('invalid_request', 'The consent form is missing its one-time request identifier.'),
                $state,
            ));
        }

        $pending = $request->session()->get($this->pendingRequestKey($nonce));

        if (! is_array($pending)) {
            return $this->redirectWith($redirectUri, $this->errorParams(
                new OAuthException('invalid_request', 'The consent form has expired or was already used. Start again from the client.'),
                $state,
            ));
        }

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

        $actor = Filament::auth()->user();

        if (! $actor instanceof Model) {
            return $this->renderError('access_denied', 'No authenticated user.', 403);
        }

        try {
            $tenantSlug = $this->establishTenantContext($client, $actor);
            $this->assertPendingRequest($request, $pending, $client, $redirectUri, $challenge, $scopes, $state, $actor);
            $this->assertTenantContextUnchanged($request, $pending, $tenantSlug);
            $this->assertRefreshPolicyUnchanged($request, $pending, $client, $scopes);
        } catch (OAuthException $exception) {
            $this->forgetPendingRequest($request, $nonce, $pending);

            return $this->redirectWith($redirectUri, $this->errorParams($exception, $state));
        }

        try {
            $tools = $this->issuer->toolsForScopes($scopes);
            $issued = $this->issuer->issueCode(
                $actor,
                $client,
                $redirectUri,
                $scopes,
                $tools,
                $challenge,
                $tenantSlug,
                $pending['will_issue_refresh_token'],
                $pending['refresh_token_ttl_days'],
            );
        } catch (OAuthException $exception) {
            $this->forgetPendingRequest($request, $nonce, $pending);

            return $this->redirectWith($redirectUri, $this->errorParams($exception, $state));
        }

        $this->forgetPendingRequest($request, $nonce, $pending);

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

    /** @return array{0: string, 1: string|null} */
    private function accountIdentity(Model $actor): array
    {
        $name = $actor->getAttribute('name');
        $email = $actor->getAttribute('email');
        $name = is_string($name) ? trim($name) : '';
        $email = is_string($email) ? trim($email) : '';

        return [
            $name !== '' ? $name : __('Current account'),
            $email !== '' ? $email : null,
        ];
    }

    /**
     * Bind the browser-approved scope to the exact authorization request that
     * rendered the consent screen. The client cannot turn a read request into a
     * read/write grant by changing the POST body.
     *
     * @param  list<string>  $scopes
     * @param  array{will_issue_refresh_token: bool, refresh_token_ttl_days: int}  $refreshPolicy
     */
    private function rememberPendingRequest(
        Request $request,
        string $nonce,
        OAuthClient $client,
        string $redirectUri,
        string $challenge,
        array $scopes,
        mixed $state,
        Model $actor,
        ?string $tenantSlug,
        array $refreshPolicy,
    ): void {
        $previousNonce = $request->session()->get($this->pendingPointerKey($client->client_id, $challenge));

        if (is_string($previousNonce) && $previousNonce !== '') {
            $request->session()->forget($this->pendingRequestKey($previousNonce));
        }

        $request->session()->put($this->pendingRequestKey($nonce), [
            'client_id' => $client->client_id,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'consent_nonce' => $nonce,
            'scopes' => $this->canonicalScopes($scopes),
            'state' => is_string($state) ? $state : null,
            'user_type' => $actor->getMorphClass(),
            'user_id' => (string) $actor->getKey(),
            'tenant_slug' => $tenantSlug,
            'will_issue_refresh_token' => $refreshPolicy['will_issue_refresh_token'],
            'refresh_token_ttl_days' => $refreshPolicy['refresh_token_ttl_days'],
            'expires_at' => now()->addMinutes(10)->getTimestamp(),
        ]);

        $request->session()->put($this->pendingPointerKey($client->client_id, $challenge), $nonce);
    }

    /**
     * @param  list<string>  $scopes
     * @return array<string, mixed>
     *
     * @throws OAuthException
     */
    private function assertPendingRequest(
        Request $request,
        array $pending,
        OAuthClient $client,
        string $redirectUri,
        string $challenge,
        array $scopes,
        mixed $state,
        Model $actor,
    ): array {
        if ((int) ($pending['expires_at'] ?? 0) < now()->getTimestamp()) {
            throw new OAuthException('invalid_request', 'The authorization request is missing or has expired. Start again from the client.');
        }

        $sameRequest = ($pending['client_id'] ?? null) === $client->client_id
            && ($pending['redirect_uri'] ?? null) === $redirectUri
            && ($pending['code_challenge'] ?? null) === $challenge
            && ($pending['consent_nonce'] ?? null) === (is_string($request->input('consent_nonce')) ? $request->input('consent_nonce') : null)
            && ($pending['state'] ?? null) === (is_string($state) ? $state : null)
            && ($pending['user_type'] ?? null) === $actor->getMorphClass()
            && (string) ($pending['user_id'] ?? '') === (string) $actor->getKey();

        if (! $sameRequest) {
            throw new OAuthException('invalid_request', 'The authorization request changed after consent was shown.');
        }

        if (($pending['scopes'] ?? null) !== $this->canonicalScopes($scopes)) {
            throw new OAuthException('invalid_scope', 'The requested scopes cannot be changed after consent is shown.');
        }

        return $pending;
    }

    /**
     * The tenant was resolved and shown by GET. A later POST must resolve the
     * same server-side workspace; client fields and the actor's broader
     * membership are never enough to move an already-rendered grant.
     *
     * @param  array<string, mixed>  $pending
     *
     * @throws OAuthException
     */
    private function assertTenantContextUnchanged(
        Request $request,
        array $pending,
        ?string $tenantSlug,
    ): void {
        if (($pending['tenant_slug'] ?? null) !== $tenantSlug) {
            $this->forgetPendingRequest($request, (string) $pending['consent_nonce'], $pending);

            throw new OAuthException('invalid_request', 'The workspace changed after consent was shown. Start again from the client.');
        }
    }

    /**
     * Refresh can be promised on the consent screen only with the exact decision
     * and TTL shown there. If mutable configuration or client grants move while
     * the form is open, force a fresh render rather than widening or narrowing
     * the grant silently.
     *
     * @param  array<string, mixed>  $pending
     * @param  list<string>  $scopes
     *
     * @throws OAuthException
     */
    private function assertRefreshPolicyUnchanged(
        Request $request,
        array $pending,
        OAuthClient $client,
        array $scopes,
    ): void {
        $confirmed = $pending['will_issue_refresh_token'] ?? null;
        $confirmedTtl = $pending['refresh_token_ttl_days'] ?? null;

        if (! is_bool($confirmed) || ! is_int($confirmedTtl)) {
            $this->forgetPendingRequest($request, (string) $pending['consent_nonce'], $pending);

            throw new OAuthException('invalid_request', 'The authorization request is missing its confirmed refresh policy. Start again from the client.');
        }

        $current = $this->refreshPolicy($scopes, $client);
        $changed = $confirmed !== $current['will_issue_refresh_token'];

        if (! $changed && $confirmed && $confirmedTtl !== $current['refresh_token_ttl_days']) {
            $changed = true;
        }

        if ($changed) {
            $this->forgetPendingRequest($request, (string) $pending['consent_nonce'], $pending);

            throw new OAuthException('invalid_request', 'The refresh policy changed after consent was shown. Start again from the client.');
        }
    }

    /**
     * @param  list<string>  $scopes
     * @return array{will_issue_refresh_token: bool, refresh_token_ttl_days: int}
     */
    private function refreshPolicy(array $scopes, OAuthClient $client): array
    {
        return [
            'will_issue_refresh_token' => $this->issuer->willIssueRefreshToken($scopes, $client),
            'refresh_token_ttl_days' => $this->issuer->refreshTokenTtlDays(),
        ];
    }

    private function forgetPendingRequest(Request $request, string $nonce, array $pending): void
    {
        $request->session()->forget($this->pendingRequestKey($nonce));

        $clientId = (string) ($pending['client_id'] ?? '');
        $challenge = (string) ($pending['code_challenge'] ?? '');
        $pointerKey = $this->pendingPointerKey($clientId, $challenge);

        if ($request->session()->get($pointerKey) === $nonce) {
            $request->session()->forget($pointerKey);
        }
    }

    private function pendingRequestKey(string $nonce): string
    {
        return 'cmf_agent_oauth_pending.nonce.'.$nonce;
    }

    private function pendingPointerKey(string $clientId, string $challenge): string
    {
        return 'cmf_agent_oauth_pending.pointer.'.hash('sha256', $clientId."\0".$challenge);
    }

    /**
     * @param  list<string>  $scopes
     * @return list<string>
     */
    private function canonicalScopes(array $scopes): array
    {
        sort($scopes);

        return array_values($scopes);
    }
}
