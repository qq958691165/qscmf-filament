{{-- 共享正文：/agent-connect 渲染完整接入文档，/admin/agent-guide 渲染同一份并追加授权客户端表格。 --}}
<div class="cmf-connect-content">
    @include('cmf-agent::partials.connect-guide-style')

    <h1>{{ __('Agent connection guide') }}</h1>
    <p class="lead">{{ __('This page is the only complete integration document. Copy the prompt below to your agent, or read it yourself and run the official script. The agent acts as you, inside your current role and tenant.') }}</p>

    @if (! $enabled)
        <section class="card notice">
            <h2>{{ __('Agent MCP is not enabled yet') }}</h2>
            <p>{{ __('An administrator has to enable agent access for this deployment. This link can be shared now and starts working as soon as it is on; refresh the page afterwards.') }}</p>
        </section>
    @elseif ($tenantScoped)
        <section class="card notice">
            <h2>{{ __('This deployment needs workspace-specific connection settings') }}</h2>
            <p>{{ __('The MCP address contains a workspace identifier, so this page does not provide a ready-to-use address or connection command. Contact an administrator to confirm whether this deployment supports workspace MCP access and obtain verified settings; do not replace or guess the workspace identifier yourself.') }}</p>
        </section>
    @else
        <section class="card">
            <div class="card-head">
                <h2>{{ __('Agent prompt: hand this to your agent') }}</h2>
                <button type="button" class="copy" data-copy="agent-prompt" data-copied="{{ __('Copied') }}">{{ __('Copy') }}</button>
            </div>
            <p class="hint">{{ __('The prompt is strict on purpose: it forbids guessing URLs, endpoints, tool names and arguments, and it makes the agent follow this page instead.') }}</p>
            <pre id="agent-prompt">{{ $prompt }}</pre>
            <p class="fallback" data-fallback hidden>{{ __('Copying from the browser is unavailable here; select the text above and copy it manually.') }}</p>
        </section>

        <section class="card">
            <h2>{{ __('MCP server URL') }}</h2>
            <p>{{ __('The only MCP endpoint. It speaks JSON-RPC over HTTP POST. Without a valid credential it answers the system tools only; business data always needs an authorized token.') }}</p>
            <p><code class="url">{{ $mcpUrl }}</code></p>
        </section>

        <section class="card">
            <div class="card-head">
                <h2>{{ __('Official script (recommended)') }}</h2>
                <button type="button" class="copy" data-copy="agent-script-command" data-copied="{{ __('Copied') }}">{{ __('Copy') }}</button>
            </div>
            <p>{{ __('Supported environment: Python 3.10 or newer with the standard library only — no pip install, no localhost callback port. The script registers a public client, starts device authorization, prints the address and confirmation code, polls until you approve, stores the credential with owner-only permissions and then calls the system tools.') }}</p>
            <p class="hint">{{ __('Download:') }} <a href="{{ $scriptUrl }}" download="agent-connect.py">{{ $scriptUrl }}</a></p>
            <pre id="agent-script-command">curl -fsSL {{ $scriptUrl }} -o agent-connect.py
python3 agent-connect.py --base-url {{ $baseUrl }}</pre>
            <p class="fallback" data-fallback hidden>{{ __('Copying from the browser is unavailable here; select the text above and copy it manually.') }}</p>
            <p class="hint">{{ __('Then use it for the business tools:') }} <code>python3 agent-connect.py --base-url {{ $baseUrl }} --schema &lt;tool_name&gt;</code> {{ __('or') }} <code>python3 agent-connect.py --base-url {{ $baseUrl }} --call &lt;tool_name&gt; --arguments '{...}'</code></p>
        </section>

        <section class="card">
            <div class="card-head">
                <h2>{{ __('Claude Code: one command') }}</h2>
                <button type="button" class="copy" data-copy="claude-command" data-copied="{{ __('Copied') }}">{{ __('Copy') }}</button>
            </div>
            <p class="hint">{{ __('Run it in a terminal. Claude Code then walks you through signing in.') }}</p>
            <pre id="claude-command">{{ $command }}</pre>
            <p class="fallback" data-fallback hidden>{{ __('Copying from the browser is unavailable here; select the text above and copy it manually.') }}</p>
        </section>

        <section class="card">
            <h2>{{ __('Device authorization (RFC 8628 style)') }}</h2>
            <ol>
                <li>{{ __('POST') }} <code>{{ $deviceAuthorizationUrl }}</code> {{ __('with the JSON body') }} <code>{"client_id": "&lt;id&gt;", "grant_types": ["urn:ietf:params:oauth:grant-type:device_code"]}</code>. {{ __('The answer holds') }} <code>device_code</code>, <code>user_code</code>, <code>verification_uri</code>, <code>verification_uri_complete</code>, <code>expires_in</code> {{ __('and') }} <code>interval</code>.</li>
                <li>{{ __('Show the user') }} <code>verification_uri_complete</code> {{ __('and the confirmation code') }} <code>user_code</code>. {{ __('The user opens it, signs in on this site and approves once.') }}</li>
                <li>{{ __('Poll') }} <code>{{ $tokenUrl }}</code> {{ __('every') }} <code>interval</code> {{ __('seconds with') }} <code>{"grant_type": "urn:ietf:params:oauth:grant-type:device_code", "device_code": "...", "client_id": "..."}</code>.</li>
                <li>{{ __('The poll answers') }} <code>authorization_pending</code> {{ __('(keep waiting)') }}, <code>slow_down</code> {{ __('(wait longer)') }}, <code>access_denied</code> {{ __('(stop)') }}, <code>expired_token</code> {{ __('(start again)') }}{{ __(', or an access token with a refresh token.') }}</li>
            </ol>
            <p>{{ __('No localhost callback is involved, so nothing has to listen on the user machine. A public client is registered once at') }} <code>{{ $baseUrl }}/{{ trim((string) config('cmf-agent.oauth.path', 'oauth'), '/') }}/register</code> {{ __('with') }} <code>token_endpoint_auth_method: "none"</code>, {{ __('empty') }} <code>redirect_uris</code> {{ __('and the device grant in') }} <code>grant_types</code>.</p>
            <p>{{ __('Approval page:') }} <code>{{ $verificationUrl }}</code></p>
        </section>

        <section class="card">
            <h2>{{ __('The four fixed MCP tools') }}</h2>
            <p>{{ __('Only these four system tools are exposed. Business tools are never registered as MCP tools, so the client always starts from the current list.') }}</p>
            <table>
                <tr><th>{{ __('Tool') }}</th><th>{{ __('Purpose') }}</th></tr>
                <tr><td><code>cmf_authenticate</code></td><td>{{ __('Without a credential: how to authorize and where the device endpoints are. With one: the current connection state.') }}</td></tr>
                <tr><td><code>cmf_list_tools</code></td><td>{{ __('Every business tool the signed-in user may call right now: name, title, description and a read-only flag. No pagination and no full schema.') }}</td></tr>
                <tr><td><code>cmf_get_tool_schema</code></td><td>{{ __('The complete input schema of one tool, looked up by its exact name.') }}</td></tr>
                <tr><td><code>cmf_call_tool</code></td><td>{{ __('Runs one business tool with its arguments, using that tool implementation and its own permission checks.') }}</td></tr>
            </table>
            <p class="hint">{{ __('Read-only is only an informational flag. Writes are not confirmed again in chat: verify current state before writing, and if a write times out or its result is unclear, read the state again before retrying.') }}</p>
        </section>

        <section class="card">
            <h2>{{ __('Summary, schema and call examples') }}</h2>
            <p class="hint">{{ __('The examples contain placeholders only. Send a real token in the Authorization header and never print it.') }}</p>
            <pre>POST {{ $mcpUrl }}
Authorization: Bearer <access token>
Accept: application/json, text/event-stream
Content-Type: application/json

{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"cmf_list_tools","arguments":{}}}
{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"cmf_get_tool_schema","arguments":{"tool_name":"&lt;tool_name&gt;"}}}
{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"cmf_call_tool","arguments":{"tool_name":"&lt;tool_name&gt;","arguments":{"&lt;parameter&gt;":"&lt;value&gt;"}}}}</pre>
            <p>{{ __('The list is computed live for the current user, role, tenant and business policies. It is the list of tools you may call; every call checks permission again, so a role change takes effect immediately.') }}</p>
        </section>

        <section class="card">
            <h2>{{ __('Credentials, refresh and errors') }}</h2>
            <ul>
                <li>{{ __('The script stores') }} <code>access_token</code>, <code>refresh_token</code> {{ __('and') }} <code>expires_at</code> {{ __('in') }} <code>cmf-agent-credentials.json</code> {{ __('with owner-only permissions (0600). Never commit it, paste it into chat, or send it anywhere else.') }}</li>
                <li>{{ __('Before expiry the script refreshes with') }} <code>grant_type=refresh_token</code> {{ __('at') }} <code>{{ $tokenUrl }}</code>. {{ __('Old tokens are revoked on every rotation.') }}</li>
                <li><code>HTTP 401</code>: {{ __('the credential is missing, expired or revoked. Refresh once; if that fails, run the script again to authorize again.') }}</li>
                <li><code>HTTP 403</code>: {{ __('the signed-in user is not allowed to do this. Do not sign in again or switch identity; ask for the required role or permission.') }}</li>
                <li>{{ __('Revoking a client in the admin panel ends its whole token chain, including refresh tokens.') }}</li>
                <li>{{ __('Never ask the user for a password, cookie or existing token. Authorization happens on this site.') }}</li>
            </ul>
        </section>

        <section class="card">
            <h2>{{ __('Expected output') }}</h2>
            <pre>Open this URL in your browser and approve the request:
{{ $verificationUrl }}?user_code=ABCD-EFGH
Confirmation code: ABCD-EFGH
Do not enter a password here. Waiting for approval...
{"authorized":true,"tool_count":3,"next_step":"Call cmf_list_tools to read the current tool list."}
{"count":3,"tools":[{"name":"...","title":"...","description":"...","readOnly":true}]}</pre>
            <p>{{ __('If the browser address or the confirmation code is missing, or the script stops with a denial, an expiry or an HTTP error, report that exact message and stop. Do not invent endpoints or tool names.') }}</p>
        </section>

        <section class="card">
            <h2>{{ __('What happens next') }}</h2>
            <ul>
                <li>{{ __('The user approves once in the browser; the client then acts as that signed-in user.') }}</li>
                <li>{{ __('Every list, schema and call is checked again against the current role, tenant and business policy, so role changes apply immediately and there is no stale per-tool snapshot.') }}</li>
                <li>{{ __('Revoke an authorization at any time in the admin panel; it ends every token of that client.') }}</li>
            </ul>
        </section>
    @endif

    <footer>{{ __('This connection guide contains no account data and is safe to share.') }}</footer>
</div>
@include('cmf-agent::partials.connect-guide-script')
