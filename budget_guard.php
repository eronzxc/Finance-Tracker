<?php // Pre-save overspending warning. Include before </body>. Hooks any <form data-guard>. ?>
<style>
    .bg-overlay { position: fixed; inset: 0; z-index: 3000; display: none; align-items: center; justify-content: center; padding: 16px; background: rgba(4,8,20,.7); backdrop-filter: blur(6px); }
    .bg-overlay.open { display: flex; }
    .bg-card { width: 100%; max-width: 440px; background: var(--bg2, #072a24); border: 1px solid rgba(212,168,58,.45); border-radius: var(--r-lg, 20px); padding: 22px; box-shadow: 0 24px 60px rgba(0,0,0,.45); }
    .bg-head { display: flex; align-items: center; gap: 12px; margin-bottom: 14px; }
    .bg-icon { width: 40px; height: 40px; border-radius: 12px; display: grid; place-items: center; background: rgba(251,191,36,.14); color: #FBBF24; flex-shrink: 0; }
    .bg-icon.high { background: var(--expense-bg); color: var(--expense-clr); }
    .bg-icon svg { width: 20px; height: 20px; }
    .bg-head h3 { font-size: 1rem; font-weight: 700; color: var(--text-1); }
    .bg-head p { font-size: .76rem; color: var(--text-2); margin-top: 2px; }
    .bg-list { display: flex; flex-direction: column; gap: 10px; margin-bottom: 18px; }
    .bg-item { padding: 11px 13px; border-radius: var(--r-md, 14px); background: var(--surface); border: 1px solid var(--border); border-left: 3px solid #FBBF24; }
    .bg-item.high { border-left-color: var(--expense-clr); }
    .bg-item.low { border-left-color: var(--blue-light, #3ecf8e); }
    .bg-item strong { display: block; font-size: .82rem; color: var(--text-1); margin-bottom: 3px; }
    .bg-item span { font-size: .78rem; color: var(--text-2); line-height: 1.5; }
    .bg-actions { display: flex; gap: 10px; }
    .bg-actions button { flex: 1; padding: 11px 14px; border-radius: var(--r-sm, 8px); font: 600 .85rem 'Inter', sans-serif; cursor: pointer; border: 1px solid var(--border); }
    .bg-back { background: var(--blue); border-color: var(--blue) !important; color: #fff; }
    .bg-go { background: transparent; color: var(--text-2); }
    .bg-go:hover { color: var(--expense-clr); border-color: var(--expense-clr) !important; }
</style>

<div class="bg-overlay" id="bgOverlay" role="dialog" aria-modal="true" aria-labelledby="bgTitle">
    <div class="bg-card">
        <div class="bg-head">
            <div class="bg-icon" id="bgIcon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
            </div>
            <div>
                <h3 id="bgTitle">Heads up before you save</h3>
                <p>This entry may push you past your plan.</p>
            </div>
        </div>
        <div class="bg-list" id="bgList"></div>
        <div class="bg-actions">
            <button type="button" class="bg-back" id="bgBack">Change amount</button>
            <button type="button" class="bg-go" id="bgGo">Save anyway</button>
        </div>
    </div>
</div>

<script>
(function () {
    var overlay = document.getElementById('bgOverlay');
    var list    = document.getElementById('bgList');
    var icon    = document.getElementById('bgIcon');
    var pending = null; // {form, submitterName}

    function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

    function realSubmit(form, name) {
        if (name) {
            var h = document.createElement('input');
            h.type = 'hidden'; h.name = name; h.value = '1';
            form.appendChild(h);
        }
        form.dataset.guardOk = '1';
        form.submit();
    }

    function close() { overlay.classList.remove('open'); pending = null; }

    document.getElementById('bgBack').addEventListener('click', function () {
        var f = pending && pending.form;
        close();
        var a = f && f.querySelector('input[name="amount"]');
        if (a) { a.focus(); a.select(); }
    });
    document.getElementById('bgGo').addEventListener('click', function () {
        var p = pending; close();
        if (p) realSubmit(p.form, p.name);
    });
    overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && overlay.classList.contains('open')) close(); });

    document.querySelectorAll('form[data-guard]').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            if (form.dataset.guardOk === '1') return;
            if (!form.checkValidity()) return;          // let the browser show its own messages
            e.preventDefault();
            var name = e.submitter && e.submitter.name ? e.submitter.name : '';

            var fd = new FormData();
            ['amount', 'category_id', 'date', 'transaction_id'].forEach(function (k) {
                var el = form.elements[k];
                if (el) fd.append(k, el.value);
            });

            fetch('check_spend.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : { warnings: [] }; })
                .catch(function () { return { warnings: [] }; })   // never block saving on a failed check
                .then(function (data) {
                    var w = data.warnings || [];
                    if (!w.length) return realSubmit(form, name);
                    list.innerHTML = w.map(function (x) {
                        return '<div class="bg-item ' + esc(x.severity) + '"><strong>' + esc(x.title) + '</strong><span>' + esc(x.text) + '</span></div>';
                    }).join('');
                    icon.classList.toggle('high', w.some(function (x) { return x.severity === 'high'; }));
                    pending = { form: form, name: name };
                    overlay.classList.add('open');
                    document.getElementById('bgBack').focus();
                });
        });
    });
})();
</script>
