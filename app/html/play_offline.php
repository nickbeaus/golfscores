<?php
// Offline-ready hole-by-hole scoring.
// This file is a static shell: the service worker (sw.js) keeps a copy on the phone, and all round data
// comes from round_data.php and is stored in localStorage. Scores are saved on the phone after every
// hole and uploaded to sync_scores.php whenever there's signal. Don't add per-round PHP output here:
// the cached copy is reused for every round. It needs no login itself (it holds no data);
// round_data.php and sync_scores.php answer 401 when the phone's login has expired.
require __DIR__ . '/../includes/bootstrap.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Offline Scoring - Golf Tracker</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/../includes/head.php'; ?>
    <style>
        /* Mobile-First Tweaks (matches play_hole.php) */
        body { background-color: var(--bs-tertiary-bg); }
        .tap-btn { width: 50px; height: 50px; font-size: 1.5rem; display: flex; align-items: center; justify-content: center; border-radius: 50%; }
        .score-display { font-size: 2rem; font-weight: bold; width: 60px; text-align: center; }
        .score-display.unentered { color: var(--bs-secondary-color); opacity: 0.5; }
        .stat-toggle { opacity: 0.4; transition: 0.2s; cursor: pointer; border: 2px solid #ccc; padding: 10px; border-radius: 10px; text-align: center; font-weight: bold; user-select: none; }
        .stat-toggle.active { opacity: 1; border-color: #198754; background-color: #d1e7dd; color: #0f5132; }
        .hole-strip { display: flex; gap: 6px; overflow-x: auto; padding-bottom: 4px; }
        .hole-dot { flex: 0 0 auto; width: 36px; height: 36px; border-radius: 50%; padding: 0; font-weight: bold; font-size: 0.9rem; }
        .running-total { min-width: 90px; }
    </style>
</head>
<body>

<?php include __DIR__ . '/../includes/navbar.php'; ?>

<div class="container pb-5">
    <div id="syncBar" class="alert py-2 px-3 d-flex justify-content-between align-items-center gap-2 small" role="status" hidden>
        <span id="syncText"></span>
        <button type="button" id="syncBtn" class="btn btn-sm btn-outline-secondary text-nowrap">Sync now</button>
    </div>
    <div id="app">
        <div class="text-center text-muted py-5">Loading round&hellip;</div>
    </div>
</div>

<script>
// ---------- Storage (localStorage; one key per round) ----------
const KEY_PREFIX = 'golf-round-';
let storageOk = true;

function loadRound(id) {
    try { return JSON.parse(localStorage.getItem(KEY_PREFIX + id)); } catch (e) { storageOk = false; return null; }
}
function persist() {
    try { localStorage.setItem(KEY_PREFIX + round.outing_id, JSON.stringify(round)); }
    catch (e) { storageOk = false; }
}
function savedRounds() {
    const list = [];
    try {
        for (let i = 0; i < localStorage.length; i++) {
            const k = localStorage.key(i);
            if (k.startsWith(KEY_PREFIX)) list.push(JSON.parse(localStorage.getItem(k)));
        }
    } catch (e) { storageOk = false; }
    return list.filter(Boolean).sort((a, b) => b.play_date.localeCompare(a.play_date));
}

// ---------- Helpers ----------
function esc(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
function fetchJSON(url, options = {}, ms = 10000) {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), ms);
    return fetch(url, { cache: 'no-store', ...options, signal: ctrl.signal })
        .then(r => r.json().then(body => ({ status: r.status, body }))) // a non-JSON reply (e.g. a login page) throws
        .finally(() => clearTimeout(timer));
}
function toParStr(n) { return n > 0 ? '+' + n : (n < 0 ? String(n) : 'E'); }
function formatDate(d) {
    return new Date(d + 'T12:00:00').toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
}

// ---------- State ----------
const params = new URLSearchParams(location.search);
const onOfflinePage = location.pathname.endsWith('play_offline.php');
const outingId = onOfflinePage ? parseInt(params.get('outing_id')) || null : null;

let round = null;     // {outing_id, play_date, course_name, holes, players, server: {hole_id: {op_id: score}}, pending: {hole_id: {scores, saved_at}}, downloaded_at}
let holeIdx = 0;
let draft = {};       // op_id -> {strokes, putts, fir, gir, entered, girManual} for the hole on screen
let touched = false;  // anything changed on the hole on screen
let syncing = false;
let loginNeeded = false; // the server said this phone's login expired; scores wait on the phone
let message = '';     // one-off notice shown above the scorecard

// Scores for a hole: unsynced phone copy wins over the server copy
function effective(holeId) {
    return round.pending[holeId]?.scores || round.server[holeId] || null;
}
function pendingCount() { return round ? Object.keys(round.pending).length : 0; }

// ---------- Startup ----------
async function init() {
    if (!outingId) { renderList(); return; }

    round = loadRound(outingId);
    try {
        const { status, body } = await fetchJSON('round_data.php?outing_id=' + outingId, {}, 6000);
        if (status === 200 && body.ok) {
            // Fresh server copy; keep anything scored on the phone that hasn't uploaded yet
            round = {
                outing_id: body.outing_id,
                play_date: body.play_date,
                course_name: body.course_name,
                holes: body.holes,
                players: body.players,
                server: body.scores,
                pending: round?.pending || {},
                downloaded_at: Date.now()
            };
            persist();
        } else if (status === 404 && !round) {
            renderError('This round no longer exists.');
            return;
        } else if (status === 401) {
            loginNeeded = true;
            if (!round) {
                renderError("You're not logged in on this phone. Log in, then open this round again.");
                return;
            }
        }
    } catch (e) {
        // No signal: carry on with the copy stored on the phone
    }

    if (!round) {
        renderError("This round hasn't been downloaded to this phone yet. Open it once while you have signal, before you tee off.");
        return;
    }

    // Start at the requested hole, or the hole after the last one scored
    const requested = parseInt(params.get('hole'));
    let idx = round.holes.findIndex(h => h.hole_number === requested);
    if (idx < 0) {
        const lastScored = round.holes.reduce((last, h, i) => effective(h.hole_id) ? i : last, -1);
        idx = Math.min(lastScored + 1, round.holes.length - 1);
    }
    loadHole(idx);
    trySync();
    showOfflineReady();
}

// ---------- Hole navigation ----------
function loadHole(idx) {
    holeIdx = Math.max(0, Math.min(round.holes.length - 1, idx));
    const hole = round.holes[holeIdx];
    const eff = effective(hole.hole_id);
    draft = {};
    for (const p of round.players) {
        const s = eff && eff[p.outing_player_id];
        draft[p.outing_player_id] = s
            ? { strokes: s.strokes, putts: s.putts ?? 2, fir: s.fir == 1, gir: s.gir == 1, entered: true, girManual: false }
            : { strokes: hole.par, putts: 2, fir: false, gir: false, entered: false, girManual: false }; // defaults, greyed out
    }
    touched = false;
    history.replaceState(null, '', 'play_offline.php?outing_id=' + round.outing_id + '&hole=' + hole.hole_number);
    draw();
    window.scrollTo(0, 0);
}

// Store the hole on screen in the phone's unsynced list
function saveHole() {
    const hole = round.holes[holeIdx];
    const scores = {};
    for (const p of round.players) {
        const d = draft[p.outing_player_id];
        if (d.strokes < 1) continue; // 0 strokes = player skipped this hole
        scores[p.outing_player_id] = {
            strokes: d.strokes,
            putts: d.putts,
            fir: hole.par > 3 ? (d.fir ? 1 : 0) : null, // no fairway on a par 3
            gir: d.gir ? 1 : 0
        };
    }
    round.pending[hole.hole_id] = { scores, saved_at: Date.now() };
    persist();
}

function goNext() {
    // An unscored hole accepts the defaults (same as "Save & Next" on the online page)
    if (touched || !effective(round.holes[holeIdx].hole_id)) saveHole();
    loadHole(holeIdx + 1);
    trySync();
}
function goTo(idx) {
    // Moving back or jumping only saves real changes, so par defaults never become fake scores
    if (touched) saveHole();
    loadHole(idx);
    trySync();
}
async function finish() {
    if (touched || !effective(round.holes[holeIdx].hole_id)) saveHole();
    touched = false;
    const synced = await trySync();
    if (synced && pendingCount() === 0) {
        location.href = 'view_round.php?outing_id=' + round.outing_id;
    } else {
        message = 'Round saved on this phone. It will upload automatically when you have signal &mdash; keep this page or the app open, or tap "Sync now" later.';
        draw();
    }
}

// ---------- Score entry ----------
function adjust(opId, field, delta) {
    const d = draft[opId];
    const min = field === 'strokes' ? 1 : 0;
    d[field] = Math.max(min, Math.min(field === 'strokes' ? 20 : 10, d[field] + delta));
    d.entered = true;
    touched = true;
    autoGir(opId);
    draw();
}
function toggle(opId, field) {
    const d = draft[opId];
    d[field] = !d[field];
    if (field === 'gir') d.girManual = true; // user's choice wins over auto-GIR
    touched = true;
    draw();
}
// GIR = on the green in (par - 2) strokes or fewer, i.e. strokes - putts <= par - 2
function autoGir(opId) {
    const d = draft[opId];
    if (d.girManual) return;
    d.gir = d.strokes > 0 && (d.strokes - d.putts) <= round.holes[holeIdx].par - 2;
}

// ---------- Sync ----------
async function trySync() {
    if (!round || syncing) return false;
    const ids = Object.keys(round.pending);
    if (ids.length === 0) { updateSyncBar(); return true; }

    syncing = true;
    updateSyncBar();
    let ok = false;
    try {
        // Fresh token every time: the server session may have expired during the round
        const tok = await fetchJSON('sync_scores.php');
        loginNeeded = tok.status === 401;
        if (!tok.body.ok) throw new Error('no token');

        const sent = ids.map(id => ({ hole_id: parseInt(id), scores: round.pending[id].scores, saved_at: round.pending[id].saved_at }));
        const res = await fetchJSON('sync_scores.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': tok.body.csrf_token },
            body: JSON.stringify({ outing_id: round.outing_id, holes: sent.map(h => ({ hole_id: h.hole_id, scores: h.scores })) })
        }, 15000);

        if (res.status === 200 && res.body.ok) {
            for (const h of sent) {
                const p = round.pending[h.hole_id];
                // Only clear a hole if it wasn't edited again while this upload was in flight
                if (res.body.synced.includes(h.hole_id) && p && p.saved_at === h.saved_at) {
                    round.server[h.hole_id] = p.scores;
                    delete round.pending[h.hole_id];
                }
            }
            persist();
            ok = true;
        }
    } catch (e) {
        // No signal / timeout / unexpected reply: everything stays saved on the phone for next time
    }
    syncing = false;
    updateSyncBar();
    if (outingId) draw(); // refresh the hole strip colours
    return ok;
}

function updateSyncBar() {
    const bar = document.getElementById('syncBar');
    const text = document.getElementById('syncText');
    const btn = document.getElementById('syncBtn');
    if (!round) { bar.hidden = true; return; }
    const n = pendingCount();
    bar.hidden = false;
    btn.hidden = n === 0 || syncing;
    bar.className = 'alert py-2 px-3 d-flex justify-content-between align-items-center gap-2 small ' +
        (syncing ? 'alert-info' : n > 0 ? 'alert-warning' : 'alert-success');
    if (syncing) text.textContent = 'Uploading scores…';
    else if (n > 0 && loginNeeded) {
        // Log in, then come straight back here; the scores stay on the phone meanwhile
        const back = 'play_offline.php' + (round ? '?outing_id=' + round.outing_id : '');
        text.innerHTML = esc(n + ' hole' + (n === 1 ? '' : 's') + ' saved on this phone. Your login has expired: ') +
            '<a href="login.php?next=' + encodeURIComponent(back) + '" class="alert-link">log in</a> to upload them.';
    }
    else if (n > 0) text.textContent = n + ' hole' + (n === 1 ? '' : 's') + ' saved on this phone, waiting for signal to upload.';
    else text.textContent = '✓ All scores uploaded.' + (storageOk ? '' : ' (Warning: this browser is blocking local storage, so offline saving won’t work.)');
}

async function showOfflineReady() {
    if (!('serviceWorker' in navigator)) return;
    try {
        await navigator.serviceWorker.ready;
        const el = document.getElementById('offlineReady');
        if (el) el.hidden = false;
    } catch (e) {}
}

// ---------- Rendering ----------
function renderError(msg) {
    document.getElementById('app').innerHTML =
        `<div class="alert alert-danger">${esc(msg)}</div>` + listHtml();
}

function listHtml() {
    const rounds = savedRounds();
    if (rounds.length === 0) return '<p class="text-muted">No rounds are saved on this phone.</p>';
    return `
        <h5 class="mt-4">Rounds saved on this phone</h5>
        <div class="list-group">
            ${rounds.map(r => {
                const n = Object.keys(r.pending || {}).length;
                return `
                <div class="list-group-item d-flex justify-content-between align-items-center gap-2">
                    <a href="play_offline.php?outing_id=${r.outing_id}" class="text-decoration-none flex-grow-1">
                        <div class="fw-bold">${esc(r.course_name)}</div>
                        <div class="small text-muted">${formatDate(r.play_date)} &middot; ${r.players.map(p => esc(p.name)).join(', ')}</div>
                    </a>
                    ${n > 0
                        ? `<span class="badge text-bg-warning">${n} not uploaded</span>`
                        : `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="forget" data-id="${r.outing_id}" title="Remove the copy on this phone (the round stays on the server)">Remove</button>`}
                </div>`;
            }).join('')}
        </div>`;
}

function renderList() {
    const offlineNote = onOfflinePage ? '' :
        `<div class="alert alert-secondary">You're offline, so that page can't load. Rounds saved on this phone can still be scored.</div>`;
    document.getElementById('app').innerHTML = offlineNote + '<h2>Offline Scoring</h2>' + listHtml();
}

function draw() {
    const hole = round.holes[holeIdx];
    const isLast = holeIdx === round.holes.length - 1;
    const holePending = !!round.pending[hole.hole_id];

    // Running totals (everything scored so far, including holes not uploaded yet)
    const totals = round.players.map(p => {
        let strokes = 0, par = 0, holes = 0;
        for (const h of round.holes) {
            const s = effective(h.hole_id)?.[p.outing_player_id];
            if (s) { strokes += s.strokes; par += h.par; holes++; }
        }
        return { name: p.name, strokes, toPar: strokes - par, holes };
    });

    document.getElementById('app').innerHTML = `
        ${message ? `<div class="alert alert-info">${message}</div>` : ''}

        <div class="card shadow-sm border-0 bg-dark text-white mb-4">
            <div class="card-body text-center py-4">
                <h5 class="text-uppercase text-muted mb-1">${esc(round.course_name)}</h5>
                <h1 class="display-4 fw-bold mb-0">Hole ${hole.hole_number}</h1>
                <div class="d-flex justify-content-center gap-4 mt-2 fs-5">
                    <div><span class="text-secondary">Par</span> ${hole.par}</div>
                    <div><span class="text-secondary">Yds</span> ${hole.yardage || '--'}</div>
                </div>
                <div class="d-flex justify-content-center flex-wrap gap-2 mt-3">
                    ${totals.map(t => `
                        <div class="running-total bg-body text-body rounded px-2 py-1 small">
                            <div class="fw-bold text-truncate">${esc(t.name)}</div>
                            ${t.holes > 0
                                ? `<div>${t.strokes} <span class="fw-bold ${t.toPar > 0 ? 'text-danger-emphasis' : t.toPar < 0 ? 'text-success-emphasis' : 'text-secondary'}">(${toParStr(t.toPar)})</span></div>
                                   <div class="text-muted" style="font-size: 0.75rem;">thru ${t.holes}</div>`
                                : `<div class="text-muted">&mdash;</div>`}
                        </div>`).join('')}
                </div>
                <div id="offlineReady" class="mt-3" hidden><span class="badge text-bg-success fs-6 fw-normal">✓ Available offline on this phone</span></div>
            </div>
        </div>

        <div class="hole-strip mb-4" aria-label="Jump to hole">
            ${round.holes.map((h, i) => {
                const cls = i === holeIdx ? 'btn-primary'
                    : round.pending[h.hole_id] ? 'btn-warning'      // scored, not uploaded yet
                    : round.server[h.hole_id] ? 'btn-success'       // scored and uploaded
                    : 'btn-outline-secondary';
                return `<button type="button" class="btn hole-dot ${cls}" data-action="goto" data-idx="${i}" title="Hole ${h.hole_number}" ${i === holeIdx ? 'aria-current="true"' : ''}>${h.hole_number}</button>`;
            }).join('')}
        </div>

        ${holePending ? '<div class="small text-warning-emphasis mb-3">This hole is saved on the phone but not uploaded yet.</div>' : ''}

        ${round.players.map(p => {
            const id = p.outing_player_id;
            const d = draft[id];
            const grey = d.entered ? '' : 'unentered';
            return `
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-header bg-body fs-4 fw-bold py-3">
                    ${esc(p.name)}
                    ${d.entered ? '' : '<span class="badge text-bg-secondary fw-normal fs-6 ms-2 align-middle">not entered</span>'}
                </div>
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h5 class="mb-0 text-muted">Strokes</h5>
                        <div class="d-flex align-items-center gap-3">
                            <button type="button" class="btn btn-outline-danger tap-btn" data-action="adjust" data-id="${id}" data-field="strokes" data-delta="-1">-</button>
                            <div class="score-display ${grey}">${d.strokes}</div>
                            <button type="button" class="btn btn-outline-primary tap-btn" data-action="adjust" data-id="${id}" data-field="strokes" data-delta="1">+</button>
                        </div>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mb-4 border-top pt-4">
                        <h5 class="mb-0 text-muted">Putts</h5>
                        <div class="d-flex align-items-center gap-3">
                            <button type="button" class="btn btn-outline-danger tap-btn" data-action="adjust" data-id="${id}" data-field="putts" data-delta="-1">-</button>
                            <div class="score-display ${grey}">${d.putts}</div>
                            <button type="button" class="btn btn-outline-primary tap-btn" data-action="adjust" data-id="${id}" data-field="putts" data-delta="1">+</button>
                        </div>
                    </div>
                    <div class="row g-2 border-top pt-4">
                        ${hole.par > 3 ? `
                        <div class="col-6">
                            <div class="stat-toggle ${d.fir ? 'active' : ''}" role="button" aria-pressed="${d.fir}" data-action="toggle" data-id="${id}" data-field="fir">Hit Fairway (FIR)</div>
                        </div>` : ''}
                        <div class="${hole.par > 3 ? 'col-6' : 'col-12'}">
                            <div class="stat-toggle ${d.gir ? 'active' : ''}" role="button" aria-pressed="${d.gir}" data-action="toggle" data-id="${id}" data-field="gir">Hit Green (GIR)</div>
                        </div>
                    </div>
                </div>
            </div>`;
        }).join('')}

        <div class="d-flex gap-2 sticky-bottom bg-body-tertiary p-3 border-top shadow-lg" style="margin: 0 -15px -50px -15px;">
            ${holeIdx > 0 ? `<button type="button" class="btn btn-secondary btn-lg flex-grow-0 px-4" data-action="goto" data-idx="${holeIdx - 1}">&larr;</button>` : ''}
            ${isLast
                ? `<button type="button" class="btn btn-primary btn-lg flex-grow-1 fw-bold" data-action="finish">Finish Round ⛳</button>`
                : `<button type="button" class="btn btn-success btn-lg flex-grow-1 fw-bold" data-action="next">Save &amp; Next Hole &rarr;</button>`}
        </div>`;

    showOfflineReady();
}

// ---------- Events (one delegated handler; the view is re-drawn after each change) ----------
document.getElementById('app').addEventListener('click', e => {
    const el = e.target.closest('[data-action]');
    if (!el) return;
    const id = el.dataset.id;
    switch (el.dataset.action) {
        case 'adjust': adjust(id, el.dataset.field, parseInt(el.dataset.delta)); break;
        case 'toggle': toggle(id, el.dataset.field); break;
        case 'next':   message = ''; goNext(); break;
        case 'goto':   message = ''; goTo(parseInt(el.dataset.idx)); break;
        case 'finish': finish(); break;
        case 'forget':
            try { localStorage.removeItem(KEY_PREFIX + id); } catch (err) {}
            renderList();
            break;
    }
});
document.getElementById('syncBtn').addEventListener('click', () => trySync());

// Upload as soon as signal comes back, when the app is reopened, and every 30 seconds just in case
window.addEventListener('online', () => trySync());
document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') trySync(); });
setInterval(() => trySync(), 30000);

// Keep the phone screen on during the round
async function requestWakeLock() {
    try {
        if ('wakeLock' in navigator && document.visibilityState === 'visible') await navigator.wakeLock.request('screen');
    } catch (e) { /* battery saver or unsupported: not fatal */ }
}
document.addEventListener('visibilitychange', requestWakeLock);
requestWakeLock();

init();
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
