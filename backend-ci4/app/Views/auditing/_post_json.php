<?php
/**
 * window.AuPost.post(url, fields, {keepalive}): the Auditing screens' background POST (the reasons auto-save,
 * the Reject dialog). Sent like App.fetch (X-Requested-With: a signed-out answer is short JSON, never the
 * login page's HTML; redirect 'manual': a redirect means signed out, never followed), with the page's CSRF
 * token. Unlike App.fetch it never leaves the page: the caller keeps what was typed on screen and shows
 * the problem itself. An expired token (419) gets a fresh one for every token field on the page (so the
 * page's other forms work too) and this one request is sent once more.
 *
 * Resolves {status, data, signedOut, network}; never rejects. Only status 200 with the caller's own
 * success flag in data means it worked.
 */
?>
<script>
window.AuPost = window.AuPost || (() => {
    const csrfName = <?= json_encode(csrf_token()) ?>;
    const token = () => (document.querySelector('input[name="' + csrfName + '"]') || {}).value || '';
    const freshToken = () => fetch((window.APP_SESSION && window.APP_SESSION.csrfUrl) || '/session/csrf', {
        headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store', redirect: 'manual',
    }).then((r) => (r.ok ? r.json() : null)).then((t) => {
        if (!t || !t.name || !t.token) { return false; }
        document.querySelectorAll('input[name="' + t.name + '"]').forEach((i) => { i.value = t.token; });
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) { meta.setAttribute('content', t.token); }
        return true;
    }, () => false);
    const once = (url, fields, keepalive) => {
        const body = new FormData();
        body.append(csrfName, token());
        Object.keys(fields).forEach((k) => body.append(k, fields[k]));
        return fetch(url, {
            method: 'POST', body, credentials: 'same-origin', cache: 'no-store', redirect: 'manual', keepalive: !!keepalive,
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
        }).then((r) => {
            if (r.type === 'opaqueredirect') { return { status: 401, data: null, signedOut: true }; }
            return r.json().then((data) => ({ status: r.status, data }), () => ({ status: r.status, data: null })).then((res) => {
                const d = res.data || {};
                res.signedOut = res.status === 401 || d.signedOut === true || d.reason === 'no_access' || d.reason === 'set_password';
                return res;
            });
        }, () => ({ status: 0, data: null, network: true }));
    };
    return {
        post(url, fields, opts = {}) {
            return once(url, fields, opts.keepalive).then((res) => {
                if (res.status !== 419 || !(res.data && res.data.csrfExpired)) { return res; }
                return freshToken().then((ok) => (ok ? once(url, fields, opts.keepalive) : { status: 401, data: null, signedOut: true }));
            });
        },
    };
})();
</script>
