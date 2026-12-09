{{-- 共享正文：/agent-connect 与 /admin/agent-guide 都渲染这一份，避免两处内容漂移。 --}}
<div class="cmf-connect-content">
    <style>
        .cmf-connect-content h1 { color: #111827; font-size: 22px; margin: 0 0 8px; }
        .cmf-connect-content .lead { margin: 0 0 24px; color: #4b5563; font-size: 14px; line-height: 1.6; }
        .cmf-connect-content .card { background: #fff; color: #111827; border: 1px solid #e5e7eb; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,.06); padding: 18px 20px; margin-bottom: 16px; }
        .cmf-connect-content .card h2 { color: #111827; font-size: 15px; margin: 0 0 8px; }
        .cmf-connect-content .card p { margin: 0 0 10px; color: #4b5563; font-size: 14px; line-height: 1.6; }
        .cmf-connect-content .card p:last-child { margin-bottom: 0; }
        .cmf-connect-content .card-head { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; margin-bottom: 6px; }
        .cmf-connect-content .card-head h2 { margin: 0; }
        .cmf-connect-content .hint { font-size: 13px; }
        .cmf-connect-content code, .cmf-connect-content pre { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        .cmf-connect-content code.url { display: inline-block; background: #eef2ff; color: #3730a3; border-radius: 6px; padding: 4px 8px; font-size: 13px; word-break: break-all; }
        .cmf-connect-content pre { background: #111827; color: #f9fafb; border-radius: 10px; padding: 12px 14px; font-size: 13px; line-height: 1.6; white-space: pre-wrap; word-break: break-word; margin: 0; }
        .cmf-connect-content .copy { font-size: 13px; padding: 5px 12px; border-radius: 8px; border: 1px solid #d1d5db; background: #fff; color: #374151; cursor: pointer; }
        .cmf-connect-content .copy:hover { background: #f9fafb; }
        .cmf-connect-content .fallback { color: #b45309; font-size: 13px; margin-top: 8px; }
        .cmf-connect-content ul { margin: 0; padding-left: 20px; color: #4b5563; font-size: 14px; line-height: 1.7; }
        .cmf-connect-content footer { margin-top: 24px; color: #9ca3af; font-size: 12px; text-align: center; }
        .cmf-connect-content .notice { border-left: 3px solid #9ca3af; }
        /* 只响应面板的 dark 祖先，不改变公开页的默认浅色外观。 */
        .dark .cmf-connect-content h1 { color: #f9fafb; }
        .dark .cmf-connect-content .card { background: #1f2937; color: #f9fafb; border-color: #4b5563; }
        .dark .cmf-connect-content .card h2 { color: #f9fafb; }
        .dark .cmf-connect-content .lead,
        .dark .cmf-connect-content .card p,
        .dark .cmf-connect-content ul { color: #d1d5db; }
        .dark .cmf-connect-content code.url { background: #312e81; color: #e0e7ff; }
        .dark .cmf-connect-content .copy { background: #374151; color: #f9fafb; border-color: #6b7280; }
        .dark .cmf-connect-content .copy:hover { background: #4b5563; }
        .dark .cmf-connect-content .card p.fallback { color: #fcd34d; }
    </style>

    <h1>{{ __('Agent connection guide') }}</h1>
    <p class="lead">{{ __('Copy one line below and hand it to your agent. It then connects to this assistant on its own and works as you, inside your role.') }}</p>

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
            <h2>{{ __('MCP server URL') }}</h2>
            <p>{{ __('Point the client at this address. It is protected by OAuth, so without an authorized token it returns no data.') }}</p>
            <p><code class="url">{{ $mcpUrl }}</code></p>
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
            <div class="card-head">
                <h2>{{ __('Any agent: one sentence') }}</h2>
                <button type="button" class="copy" data-copy="agent-prompt" data-copied="{{ __('Copied') }}">{{ __('Copy') }}</button>
            </div>
            <p class="hint">{{ __('Paste it into the agent chat. It completes the connection and asks you to sign in when needed.') }}</p>
            <pre id="agent-prompt">{{ $prompt }}</pre>
            <p class="fallback" data-fallback hidden>{{ __('Copying from the browser is unavailable here; select the text above and copy it manually.') }}</p>
        </section>

        <section class="card">
            <h2>{{ __('What happens next') }}</h2>
            <ul>
                <li>{{ __('The client opens this panel consent screen; sign in, check the requested read/write access, and confirm once.') }}</li>
                <li>{{ __('The grant is limited to those scopes and the tools your role allows at confirmation; later role reductions still apply, while tools newly allowed by a role expansion require a new authorization. You can revoke it at any time.') }}</li>
            </ul>
        </section>
    @endif

    <footer>{{ __('This connection guide contains no account data and is safe to share.') }}</footer>
</div>

<script>
    (function () {
        var root = document.currentScript ? document.currentScript.previousElementSibling : null;
        var scope = root && root.classList && root.classList.contains('cmf-connect-content') ? root : document;

        scope.querySelectorAll('[data-copy]').forEach(function (button) {
            button.addEventListener('click', function () {
                var target = document.getElementById(button.getAttribute('data-copy'));

                if (!target) {
                    return;
                }

                var label = button.textContent;
                var restore = function () {
                    window.setTimeout(function () {
                        button.textContent = label;
                    }, 2000);
                };

                var failed = function () {
                    var fallback = button.closest('.card').querySelector('[data-fallback]');

                    if (fallback) {
                        fallback.hidden = false;
                    }

                    var range = document.createRange();
                    range.selectNodeContents(target);
                    var selection = window.getSelection();

                    if (selection) {
                        selection.removeAllRanges();
                        selection.addRange(range);
                    }
                };

                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(target.textContent).then(function () {
                        button.textContent = button.dataset.copied;
                        restore();
                    }, failed);

                    return;
                }

                failed();
            });
        });
    })();
</script>
