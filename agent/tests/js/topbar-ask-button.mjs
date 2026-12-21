// 顶栏助手按钮的 JS 行为回归：按真实渲染出的 HTML 执行 blade 里的 Alpine x-data，
// 使用浏览器同款 `new RegExp(pattern)` 语义验证 livewire:navigated 后的显示/隐藏与 click.prevent 行为。
// 由 tests/Feature/TopbarAskButtonTest.php 读取渲染结果后通过 stdin JSON 传入：
//   node tests/js/topbar-ask-button.mjs < rendered.json
import assert from 'node:assert/strict';

function decodeHtml(value) {
    return value
        .replace(/&quot;/g, '"')
        .replace(/&#0*39;/g, "'")
        .replace(/&#x27;/gi, "'")
        .replace(/&lt;/g, '<')
        .replace(/&gt;/g, '>')
        .replace(/&amp;/g, '&');
}

function attribute(html, name) {
    const escaped = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const matches = [...html.matchAll(new RegExp('\\s' + escaped + '="([^"]*)"', 'g'))];
    assert.equal(matches.length, 1, `expected exactly one [${name}] attribute`);
    return decodeHtml(matches[0][1]);
}

function runInScope(code, component, $el, windowObj, extras = {}) {
    const names = Object.keys(extras);
    const values = names.map((name) => extras[name]);
    const factory = new Function('$el', 'window', ...names, 'return function () { with (this) { ' + code + ' } }');
    const handler = factory($el, windowObj, ...values);
    return handler.call(component);
}

function scenario(html, options) {
    const patternsB64 = attribute(html, 'data-cmf-ask-patterns');
    const patterns = atob(patternsB64).split('\n').filter(Boolean);
    assert.ok(patterns.length > 0, 'expected at least one hidden URL pattern');

    for (const pattern of patterns) {
        assert.ok(pattern.startsWith('^') && pattern.endsWith('$'), `pattern must be bare JS regex source: ${pattern}`);
        assert.ok(!pattern.startsWith('#') && !pattern.endsWith('#'), `pattern must not carry PHP delimiters: ${pattern}`);
        assert.ok(!pattern.startsWith('/') || pattern.startsWith('^/'), `unexpected delimiter in pattern: ${pattern}`);
    }

    const xData = attribute(html, 'x-data');
    const xInit = attribute(html, 'x-init');
    const navigated = attribute(html, 'x-on:livewire:navigated.window');
    const xShow = attribute(html, 'x-show');
    const clickPrevent = attribute(html, 'x-on:click.prevent');

    const windowObj = { location: { pathname: options.initialPath } };
    const $el = { dataset: { cmfAskPatterns: patternsB64 } };
    const component = new Function('$el', 'window', 'return (' + xData + ')')($el, windowObj);

    const isHiddenOnScreen = () => new Function('hidden', 'return (' + xShow + ')')(component.hidden);

    assert.equal(component.hidden, options.initialHidden, 'server-rendered initial hidden state');
    runInScope(xInit, component, $el, windowObj);
    assert.equal(component.hidden, options.initialHidden, 'x-init sync() initial state');
    assert.equal(isHiddenOnScreen(), !options.initialHidden, 'x-show matches hidden state');

    for (const [path, expectedHidden] of options.navigations) {
        windowObj.location.pathname = path;
        runInScope(navigated, component, $el, windowObj);
        assert.equal(component.hidden, expectedHidden, `livewire:navigated to ${path}`);
        assert.equal(isHiddenOnScreen(), !expectedHidden, `x-show after navigating to ${path}`);

        const regexMatched = patterns.some((pattern) => new RegExp(pattern).test(path));
        assert.equal(regexMatched, expectedHidden, `JS RegExp semantics for ${path}`);
    }

    // 点击仍然 prevent 默认跳转，只派发抽屉事件，不改地址。
    let dispatched = null;
    const $dispatch = (name, payload) => {
        dispatched = { name, payload };
    };
    runInScope(clickPrevent, component, $el, windowObj, { $dispatch });
    assert.equal(dispatched?.name, 'open-agent-drawer');
    assert.ok(String(dispatched?.payload?.url).includes('/admin/chat'));
    assert.ok(!/location/.test(clickPrevent), 'click handler must not navigate');
    assert.ok(html.includes('x-on:click.prevent='), 'click handler must keep Alpine .prevent modifier');
}

const chunks = [];
process.stdin.setEncoding('utf8');
process.stdin.on('data', (chunk) => chunks.push(chunk));
process.stdin.on('end', () => {
    try {
        const { normal, chat } = JSON.parse(chunks.join(''));

        scenario(normal, {
            initialPath: '/admin',
            initialHidden: false,
            navigations: [
                ['/admin/chat', true],
                ['/admin/chat/123', true],
                ['/admin/chats', false],
                ['/admin', false],
            ],
        });

        scenario(chat, {
            initialPath: '/admin/chat',
            initialHidden: true,
            navigations: [
                ['/admin', false],
                ['/admin/chat/123', true],
                ['/admin/chat', true],
            ],
        });

        console.log('OK: topbar ask button JS regression (normal/chat paths, livewire:navigated, click.prevent)');
    } catch (error) {
        console.error(error);
        process.exit(1);
    }
});
