{{-- 共享复制脚本：/agent-connect 与 /admin/agent-guide 共用，事件委托让 Livewire 重渲染后的按钮仍然生效。 --}}
<script>
    (function () {
        if (window.cmfConnectCopyBound) {
            return;
        }

        window.cmfConnectCopyBound = true;

        document.addEventListener('click', function (event) {
            var button = event.target && event.target.closest
                ? event.target.closest('.cmf-connect-content [data-copy]')
                : null;

            if (!button) {
                return;
            }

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
                var card = button.closest('.card');
                var fallback = card ? card.querySelector('[data-fallback]') : null;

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
                    button.textContent = button.getAttribute('data-copied') || label;
                    restore();
                }, failed);

                return;
            }

            failed();
        });
    })();
</script>
