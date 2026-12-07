{{--
    模块自有的首轮预初始化：不改 vendor 或发布后的 agent-chat.js。
    composer.tools 位于聊天 Alpine 组件内；只包装首轮 pump，其余操作仍交给原组件。
--}}
@php($prestartUrl = $prestartUrl ?? '')
@if ($prestartUrl !== '')
    <span data-agents-ignore>
        <script>
            (function () {
                if (window.__cmfAgentPrestart) {
                    return;
                }

                window.__cmfAgentPrestart = function (rootEl, url) {
                    if (!rootEl || rootEl.__cmfPrestartInstalled || !url) {
                        return;
                    }

                    var Alpine = window.Alpine;
                    var cmp = (Alpine && typeof Alpine.$data === 'function') ? Alpine.$data(rootEl) : null;

                    if (!cmp || typeof cmp.pump !== 'function') {
                        // 等待父聊天组件完成初始化，最多约 1s。
                        var tries = rootEl.__cmfPrestartTries || 0;
                        if (tries < 50) {
                            rootEl.__cmfPrestartTries = tries + 1;
                            window.setTimeout(function () {
                                window.__cmfAgentPrestart(rootEl, url);
                            }, 20);
                        }
                        return;
                    }

                    rootEl.__cmfPrestartInstalled = true;
                    cmp.cmfPrestartError = '';
                    cmp.cmfPrestartPending = false;
                    var originalPump = cmp.pump.bind(cmp);
                    var starting = null;

                    function state() {
                        var el = rootEl.querySelector('[x-ref="state"]');
                        return (el && el.dataset) || {};
                    }

                    function requestId(c) {
                        if (!c.__cmfPrestartId) {
                            var crypto = window.crypto;
                            c.__cmfPrestartId = (crypto && typeof crypto.randomUUID === 'function')
                                ? crypto.randomUUID()
                                : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (char) {
                                    var random = Math.random() * 16 | 0;
                                    return (char === 'x' ? random : (random & 0x3 | 0x8)).toString(16);
                                });
                        }
                        return c.__cmfPrestartId;
                    }

                    async function ensure(c) {
                        var id = requestId(c);
                        var response = await fetch(url, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'Accept': 'application/json',
                                'Content-Type': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                                'X-CSRF-TOKEN': state().csrf || ''
                            },
                            body: JSON.stringify({ id: id, model: c.model || null, context: state().context || null })
                        });
                        if (!response.ok) throw new Error('Prestart request failed');

                        var json = await response.json();
                        // 三项信息必须完整且与本组件 UUID 一致；残缺响应不能降级为无会话发送。
                        if (!json || json.conversation !== id
                            || typeof json.poll !== 'string' || json.poll.trim() === ''
                            || typeof json.stream !== 'string' || json.stream.trim() === '') {
                            throw new Error('Incomplete prestart response');
                        }
                        if (c.destroyed) return;

                        c.conversation = json.conversation;
                        c.pollUrl = json.poll;
                        c.streamUrl = json.stream;

                        // 与 vendor 一致：侧滑/嵌入聊天不能改写承载它的业务页地址。
                        if (!state().embedded && typeof json.url === 'string' && json.url
                            && window.history && window.history.replaceState) {
                            try {
                                window.history.replaceState({}, '', json.url);
                            } catch (e) {
                                // 地址栏更新失败不影响监听。
                            }
                        }
                        if (typeof c.schedule === 'function') c.schedule(0);
                    }

                    cmp.pump = function () {
                        if (this.destroyed) return Promise.resolve();
                        if (this.conversation || !this.outbox || this.outbox.length === 0) {
                            return originalPump();
                        }
                        // 包括连续点击/入队：同一次初始化只发一个请求、只衔接一次原 pump。
                        if (starting) return starting;

                        var self = this;
                        self.cmfPrestartError = '';
                        self.cmfPrestartPending = true;
                        starting = ensure(self).then(function () {
                            self.cmfPrestartPending = false;
                            if (!self.destroyed) return originalPump();
                        }, function () {
                            if (self.destroyed) return;
                            // outbox（含文件/mentions）和 UUID 均原样保留；用户显式重试才再初始化。
                            self.cmfPrestartError = state().failed || 'Unable to start chat. Please retry.';
                            if (typeof self.notify === 'function') {
                                self.notify({ level: 'danger', title: self.cmfPrestartError });
                            }
                        }).finally(function () {
                            starting = null;
                            self.cmfPrestartPending = false;
                        });
                        return starting;
                    };
                };
            })();
        </script>
        <span x-init="window.__cmfAgentPrestart && window.__cmfAgentPrestart($el.closest('[data-agents-chat]'), @js($prestartUrl))"></span>
        <span x-cloak x-show="typeof cmfPrestartError !== 'undefined' && cmfPrestartError" role="alert">
            <span x-text="typeof cmfPrestartError !== 'undefined' ? cmfPrestartError : ''"></span>
            <button type="button" x-on:click="pump()" x-bind:disabled="typeof cmfPrestartPending !== 'undefined' && cmfPrestartPending">{{ __('Retry') }}</button>
        </span>
    </span>
@endif
