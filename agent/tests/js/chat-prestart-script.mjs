// 首轮 prestart 内联脚本的独立 DOM/JS 行为探针。
// 在 Alpine 组件与浏览器 API 的最小 stub 上真实执行 blade 中的 <script>，
// 覆盖成功/失败/embedded/重试/单飞/已有会话。测试机无 node 时可在开发机执行：
//   node tests/js/chat-prestart-script.mjs
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const viewPath = fileURLToPath(new URL('../../resources/views/chat/prestart.blade.php', import.meta.url));
const blade = fs.readFileSync(viewPath, 'utf8');
const scripts = [...blade.matchAll(/<script>([\s\S]*?)<\/script>/g)];
assert.equal(scripts.length, 1, 'expected exactly one inline script in prestart.blade.php');
const script = scripts[0][1];

const UUID = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

function boot(options = {}) {
    const stateEl = {
        dataset: {
            csrf: 'csrf-token',
            context: '',
            embedded: options.embedded ? '1' : '',
            failed: 'Unable to start chat. Please retry.',
        },
    };
    const rootEl = {
        __cmfPrestartInstalled: false,
        querySelector(selector) {
            return selector === '[x-ref="state"]' ? stateEl : null;
        },
    };
    const calls = [];
    const cmp = {
        model: 'gpt-4o',
        outbox: [{ id: 1, text: 'hello' }],
        conversation: null,
        pollUrl: null,
        streamUrl: null,
        destroyed: false,
        notify(message) {
            calls.push(['notify', message]);
        },
        schedule(delay) {
            calls.push(['schedule', delay]);
        },
        pump() {
            calls.push(['pump']);
            return Promise.resolve();
        },
    };
    let fetchImpl = options.fetch || (async () => ({
        ok: true,
        json: async () => ({ conversation: UUID, poll: '/turn', stream: '/stream', url: '/chat/x' }),
    }));
    const sandbox = {
        window: {
            Alpine: { $data: () => cmp },
            crypto: { randomUUID: () => UUID },
            history: { replaceState: (_state, _title, url) => calls.push(['replaceState', url]) },
            setTimeout: (fn, ms) => setTimeout(fn, ms),
        },
        fetch: async (url, init) => {
            calls.push(['fetch', JSON.parse(init.body).id]);
            return fetchImpl(url, init);
        },
        console,
    };
    vm.createContext(sandbox);
    vm.runInContext(script, sandbox);
    sandbox.window.__cmfAgentPrestart(rootEl, '/admin/packstub-agents/chat/prestart');
    return {
        cmp,
        calls,
        types: () => calls.map((c) => c[0]),
        setFetch: (fn) => { fetchImpl = fn; },
    };
}

async function main() {
    {
        const env = boot();
        await env.cmp.pump();
        assert.deepEqual(env.types(), ['fetch', 'replaceState', 'schedule', 'pump'], 'prestart must finish before original pump');
        assert.equal(env.cmp.conversation, UUID);
        assert.equal(env.cmp.pollUrl, '/turn');
        assert.equal(env.cmp.streamUrl, '/stream');
        assert.equal(env.cmp.cmfPrestartError, '');
        console.log('PASS success: fetch -> replaceState -> schedule -> original pump');
    }

    {
        const env = boot({ embedded: true });
        await env.cmp.pump();
        assert.equal(env.types().includes('replaceState'), false, 'embedded chat must not change business page URL');
        assert.equal(env.types().includes('pump'), true, 'embedded chat still sends');
        assert.equal(env.cmp.conversation, UUID);
        console.log('PASS embedded/sidebar: no replaceState, chat still starts');
    }

    {
        const env = boot({ fetch: async () => ({ ok: false, json: async () => ({}) }) });
        await env.cmp.pump();
        assert.equal(env.types().includes('pump'), false, 'failed prestart must not fall back to original pump');
        assert.equal(env.cmp.conversation, null);
        assert.equal(env.cmp.outbox.length, 1, 'outbox must be preserved');
        assert.equal(env.cmp.cmfPrestartError, 'Unable to start chat. Please retry.');
        assert.equal(env.calls.some((c) => c[0] === 'notify' && c[1].level === 'danger'), true);
        console.log('PASS http failure: no send, outbox and UUID preserved, visible retry');
    }

    {
        const env = boot({ fetch: async () => ({ ok: true, json: async () => ({ conversation: UUID, poll: '/turn' }) }) });
        await env.cmp.pump();
        assert.equal(env.types().includes('pump'), false, 'incomplete response must not send');
        assert.equal(env.cmp.conversation, null);
        console.log('PASS incomplete response: no send');
    }

    {
        const env = boot({ fetch: async () => ({ ok: false }) });
        await env.cmp.pump();
        const firstId = env.cmp.__cmfPrestartId;
        assert.equal(firstId, UUID);
        env.setFetch(async () => ({
            ok: true,
            json: async () => ({ conversation: firstId, poll: '/turn', stream: '/stream', url: '/chat/x' }),
        }));
        await env.cmp.pump();
        assert.equal(env.cmp.__cmfPrestartId, firstId, 'retry must reuse the same UUID');
        assert.equal(env.calls.filter((c) => c[0] === 'fetch').length, 2);
        assert.equal(env.calls.filter((c) => c[0] === 'pump').length, 1);
        console.log('PASS retry: same UUID, original pump runs once');
    }

    {
        let resolveFetch;
        const env = boot({ fetch: () => new Promise((resolve) => { resolveFetch = resolve; }) });
        const first = env.cmp.pump();
        const second = env.cmp.pump();
        assert.equal(env.calls.filter((c) => c[0] === 'fetch').length, 1, 'concurrent pumps must single-flight');
        resolveFetch({ ok: true, json: async () => ({ conversation: UUID, poll: '/turn', stream: '/stream', url: '/chat/x' }) });
        await Promise.all([first, second]);
        assert.equal(env.calls.filter((c) => c[0] === 'pump').length, 1);
        console.log('PASS concurrent clicks: one prestart request, one send');
    }

    {
        const env = boot();
        env.cmp.outbox = [];
        await env.cmp.pump();
        assert.equal(env.types().includes('fetch'), false);
        assert.equal(env.types().includes('pump'), true);
        console.log('PASS empty outbox: no prestart');
    }

    {
        const env = boot();
        env.cmp.conversation = 'existing-conversation';
        await env.cmp.pump();
        assert.equal(env.types().includes('fetch'), false);
        assert.equal(env.types().includes('pump'), true);
        console.log('PASS existing conversation: no prestart');
    }
}

main().catch((error) => {
    console.error('FAIL', error);
    process.exitCode = 1;
});
