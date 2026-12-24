{{--
    Global in-page confirmation modal (replaces window.confirm so browser automation is never blocked).

    Usage:
      <form data-confirm="Pesan..."> ... </form>        -> asks before the form is submitted
      <button data-confirm="Pesan...">                   -> asks before the button's click/submit
      await window.appConfirm('Pesan...')                -> Promise<boolean> from JavaScript

    Plain vanilla JS on purpose: the project ships no Alpine/CDN, and this must work without a Vite rebuild.
--}}
<div id="confirm-modal" role="dialog" aria-modal="true" aria-labelledby="confirm-modal-title" aria-describedby="confirm-modal-message"
     hidden style="position:fixed;inset:0;z-index:9999;display:none;align-items:center;justify-content:center;padding:1rem;background:rgba(2,6,23,.75);">
    <div class="w-full max-w-md rounded-2xl border border-slate-700 bg-slate-900 p-6 shadow-2xl" style="max-width:28rem;">
        <h2 id="confirm-modal-title" class="text-base font-bold text-white">Konfirmasi</h2>
        <p id="confirm-modal-message" class="mt-2 text-sm leading-relaxed text-slate-300"></p>
        <div class="mt-5 flex items-center justify-end gap-3">
            <button type="button" data-testid="confirm-cancel"
                    class="px-4 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 text-xs font-semibold text-slate-200 border border-slate-700">Batal</button>
            <button type="button" data-testid="confirm-ok"
                    class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-xs font-bold text-white border border-indigo-400/40">Lanjutkan</button>
        </div>
    </div>
</div>

<script>
    (function () {
        var modal = document.getElementById('confirm-modal');
        if (!modal) { return; }

        var messageEl = document.getElementById('confirm-modal-message');
        var cancelBtn = modal.querySelector('[data-testid="confirm-cancel"]');
        var okBtn = modal.querySelector('[data-testid="confirm-ok"]');
        var resolver = null;
        var lastFocus = null;

        function close(result) {
            modal.hidden = true;
            modal.style.display = 'none';
            if (lastFocus && typeof lastFocus.focus === 'function') { lastFocus.focus(); }
            var done = resolver;
            resolver = null;
            if (done) { done(result); }
        }

        // Promise<boolean>; a second call while open cancels the first.
        window.appConfirm = function (message) {
            if (resolver) { close(false); }
            return new Promise(function (resolve) {
                resolver = resolve;
                lastFocus = document.activeElement;
                messageEl.textContent = message;
                modal.hidden = false;
                modal.style.display = 'flex';
                okBtn.focus();
            });
        };

        okBtn.addEventListener('click', function () { close(true); });
        cancelBtn.addEventListener('click', function () { close(false); });
        modal.addEventListener('mousedown', function (e) { if (e.target === modal) { close(false); } });

        document.addEventListener('keydown', function (e) {
            if (modal.hidden) { return; }
            if (e.key === 'Escape') { e.preventDefault(); close(false); return; }
            if (e.key === 'Tab') { // keep focus inside the dialog
                e.preventDefault();
                (document.activeElement === okBtn ? cancelBtn : okBtn).focus();
            }
        });

        function resubmit(form, submitter) {
            if (form.hasAttribute('data-confirm')) { form.setAttribute('data-confirmed', '1'); }
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit(submitter || undefined); // keeps the submitter's name/value (e.g. clear=1)
            } else {
                form.submit();
            }
        }

        // <form data-confirm>: hold the submit, continue only after "Lanjutkan".
        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (!form || !form.hasAttribute || !form.hasAttribute('data-confirm')) { return; }
            if (form.hasAttribute('data-confirmed')) { form.removeAttribute('data-confirmed'); return; }

            e.preventDefault();
            e.stopImmediatePropagation();
            var submitter = e.submitter;
            window.appConfirm(form.getAttribute('data-confirm')).then(function (ok) {
                if (ok) { resubmit(form, submitter); }
            });
        }, true);

        // <button|a data-confirm>: hold the click, then replay it after "Lanjutkan".
        document.addEventListener('click', function (e) {
            var el = e.target.closest ? e.target.closest('[data-confirm]') : null;
            if (!el || el.tagName === 'FORM') { return; }
            if (el.hasAttribute('data-confirmed')) { el.removeAttribute('data-confirmed'); return; }

            e.preventDefault();
            e.stopImmediatePropagation();
            window.appConfirm(el.getAttribute('data-confirm')).then(function (ok) {
                if (!ok) { return; }
                if (el.form && (el.type === 'submit' || el.tagName === 'BUTTON')) {
                    resubmit(el.form, el);
                } else {
                    el.setAttribute('data-confirmed', '1');
                    el.click();
                }
            });
        }, true);
    })();
</script>
