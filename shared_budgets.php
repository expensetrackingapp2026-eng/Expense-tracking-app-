<?php
include("config/database.php");
Security::requireAuth();

$user_id = Security::getUserId();
$me = Security::fetchOne($conn, "SELECT name, email FROM users WHERE id = ?", [$user_id], 'i');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Shared Budgets - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
<?php echo Security::csrfMeta(); ?>
<style>
.ws-list-item { border: 1px solid var(--border-color); border-radius: 8px; padding: 10px 12px; margin-bottom: 8px; cursor: pointer; background: var(--bg-secondary); transition: border-color .15s; }
.ws-list-item:hover { border-color: var(--green-dim); }
.ws-list-item.active { border-color: var(--green); }
.ws-list-item .ws-name { font-weight: 600; letter-spacing: 1px; font-size: .9rem; }
.ws-net-pos { color: var(--green); }
.ws-net-neg { color: #ff5555; }
.ws-net-zero { color: var(--text-secondary); }
.live-dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: var(--green); box-shadow: 0 0 6px var(--green); animation: pulse 1.4s infinite; }
.live-dot.off { background: #ff5555; box-shadow: none; animation: none; }
@keyframes pulse { 50% { opacity: .35; } }
.split-pill { border: 1px solid var(--border-color); background: var(--bg-secondary); color: var(--text-secondary); border-radius: 20px; padding: 4px 14px; font-size: .8rem; margin-right: 6px; }
.split-pill.on { border-color: var(--green); color: var(--green); background: var(--green-dark); }
.ws-exp { border-bottom: 1px solid var(--border-color); padding: 10px 0; }
.ws-exp:last-child { border-bottom: none; }
.splits-line { font-size: .78rem; color: var(--text-secondary); }
.splits-line b { color: var(--text-primary); font-weight: 600; }
.transfer-row { display: flex; justify-content: space-between; align-items: center; border: 1px dashed var(--border-color); border-radius: 8px; padding: 8px 12px; margin-bottom: 8px; font-size: .9rem; }
#toast { position: fixed; bottom: 20px; right: 20px; z-index: 2000; max-width: 340px; }
.split-total-ok { color: var(--green); font-size: .78rem; }
.split-total-bad { color: #ff5555; font-size: .78rem; }
#splitError { font-size: .8rem; }
.ws-badge { font-size: .7rem; border: 1px solid var(--border-color); color: var(--text-secondary); border-radius: 10px; padding: 1px 8px; }
.ws-badge.owner { border-color: var(--green); color: var(--green); }
.link-box { font-size: .75rem; background: var(--bg-primary); border: 1px solid var(--border-color); padding: 6px 8px; border-radius: 6px; width: 100%; }
</style>
</head>
<body>

<div class="money-particles">
    <div class="money-particle">$</div><div class="money-particle">₹</div>
    <div class="money-particle">€</div><div class="money-particle">£</div>
    <div class="money-particle">¥</div><div class="money-particle">💰</div>
    <div class="money-particle">💵</div><div class="money-particle">💸</div>
    <div class="money-particle">🪙</div><div class="money-particle">₹</div>
</div>

<nav class="navbar navbar-expand-lg navbar-dark">
<div class="container">
<a class="navbar-brand" href="dashboard.php"><img src="assets/images/logo.svg" alt="Logo" style="height: 30px; margin-right: 8px; vertical-align: middle;"> EXPENSE TRACKER</a>
<div class="navbar-nav ms-auto">
<a class="nav-link" href="dashboard.php">DASHBOARD</a>
<a class="nav-link" href="add_expense.php">+ ADD EXPENSE</a>
<a class="nav-link" href="view_expense.php">VIEW ALL</a>
<a class="nav-link" href="shared_budgets.php">👥 SHARED</a>
<a class="nav-link" href="edit_profile.php">👤 PROFILE</a>
<a class="nav-link" href="logout.php">LOGOUT</a>
</div>
</div>
</nav>

<div class="container mt-4">
<div id="toast"></div>
<div class="row g-3">

  <!-- ── LEFT: my workspaces + invites ─────────────────────────── -->
  <div class="col-lg-4">
    <div class="card fade-in mb-3">
      <div class="card-header"><h5 style="letter-spacing:2px;">➕ NEW SHARED BUDGET</h5></div>
      <div class="card-body">
        <form id="createForm">
          <div class="input-group">
            <input type="text" id="newWsName" class="form-control" placeholder="e.g. Flat 203, Family Trip" maxlength="100" required minlength="2">
            <button class="btn btn-success" type="submit">CREATE</button>
          </div>
        </form>
      </div>
    </div>

    <div class="card fade-in mb-3" id="linkInviteCard" style="display:none;">
      <div class="card-header"><h5 style="letter-spacing:2px;">💌 INVITE LINK</h5></div>
      <div class="card-body">
        <p style="font-size:.85rem;" class="text-secondary">You were invited to a shared budget via link.</p>
        <div class="d-flex gap-2">
          <button class="btn btn-success btn-sm" data-act="accept-token">✓ ACCEPT</button>
          <button class="btn btn-secondary btn-sm" data-act="decline-token">✗ DECLINE</button>
        </div>
      </div>
    </div>

    <div class="card fade-in mb-3">
      <div class="card-header"><h5 style="letter-spacing:2px;">📥 INVITATIONS</h5></div>
      <div class="card-body" id="myInvitesBox"><small class="text-secondary">Loading…</small></div>
    </div>

    <div class="card fade-in">
      <div class="card-header"><h5 style="letter-spacing:2px;">👥 MY SHARED BUDGETS</h5></div>
      <div class="card-body" id="wsListBox"><small class="text-secondary">Loading…</small></div>
    </div>
  </div>

  <!-- ── RIGHT: workspace detail ───────────────────────────────── -->
  <div class="col-lg-8">
    <div id="emptyState" class="card fade-in">
      <div class="card-body text-center text-secondary" style="padding:48px 20px;">
        <div style="font-size:2.4rem;">👥</div>
        <h5 style="letter-spacing:2px;">SHARED BUDGETS &amp; BILL SPLITTING</h5>
        <p style="font-size:.88rem;">Create a shared budget, invite your partner or roommates,<br>and split any bill — everyone sees the same numbers instantly.</p>
      </div>
    </div>

    <div id="detail" style="display:none;">
      <div class="card fade-in mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h3 id="wsName">…</h3>
          <div class="d-flex gap-2 align-items-center">
            <span id="liveBadge" style="font-size:.7rem; color:var(--text-secondary);"><span class="live-dot" id="liveDot"></span> LIVE</span>
            <button class="btn btn-outline-danger btn-sm" data-act="leave">LEAVE</button>
          </div>
        </div>
        <div class="card-body">
          <div class="d-flex gap-2 flex-wrap align-items-center mb-2">
            <span class="ws-badge" id="roleBadge"></span>
            <span class="text-secondary" style="font-size:.78rem;" id="memberCount"></span>
          </div>
          <div class="input-group" style="max-width:520px;">
            <input type="email" id="inviteEmail" class="form-control" placeholder="Invite by email (existing users)" maxlength="100">
            <button class="btn btn-outline-success" data-act="do-invite">✉ INVITE</button>
          </div>
          <div id="inviteResult" class="mt-2" style="font-size:.78rem;"></div>
        </div>
      </div>

      <div class="card fade-in mb-3">
        <div class="card-header"><h5 style="letter-spacing:2px;">💰 BALANCES</h5></div>
        <div class="card-body" id="balancesBox"></div>
      </div>

      <div class="card fade-in mb-3">
        <div class="card-header"><h5 style="letter-spacing:2px;">🔁 WHO OWES WHOM</h5></div>
        <div class="card-body" id="transfersBox"></div>
      </div>

      <div class="card fade-in mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5 style="letter-spacing:2px; margin:0;">🧾 SHARED EXPENSES</h5>
          <button class="btn btn-success btn-sm" data-act="open-expense">+ SPLIT A BILL</button>
        </div>
        <div class="card-body" id="expensesBox"></div>
      </div>

      <div class="card fade-in mb-3">
        <div class="card-header"><h5 style="letter-spacing:2px;">🤝 SETTLEMENTS</h5></div>
        <div class="card-body" id="settlementsBox"></div>
      </div>

      <div class="card fade-in mb-3">
        <div class="card-header"><h5 style="letter-spacing:2px;">✉ PENDING INVITES</h5></div>
        <div class="card-body" id="wsInvitesBox"></div>
      </div>
    </div>
  </div>
</div>
</div>

<!-- ── Add shared expense modal ─────────────────────────────────── -->
<div class="modal fade" id="expenseModal" tabindex="-1">
 <div class="modal-dialog modal-lg">
  <div class="modal-content" style="background:var(--bg-card); border:1px solid var(--border-color);">
   <form id="expenseForm">
   <div class="modal-header" style="border-color:var(--border-color);">
     <h5 class="modal-title" style="letter-spacing:2px;">🧾 SPLIT A BILL</h5>
     <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
   </div>
   <div class="modal-body">
     <div id="exError" class="alert alert-danger" style="display:none;"></div>
     <div class="row g-2 mb-2">
       <div class="col-md-6"><label class="form-label">Title</label>
         <input type="text" id="exTitle" class="form-control" maxlength="100" required placeholder="Groceries, Dinner…"></div>
       <div class="col-md-3"><label class="form-label">Amount (₹)</label>
         <input type="number" id="exAmount" class="form-control" step="0.01" min="0.01" max="99999999.99" required placeholder="0.00"></div>
       <div class="col-md-3"><label class="form-label">Date</label>
         <input type="date" id="exDate" class="form-control" required max="<?php echo date('Y-m-d', strtotime('+1 year')); ?>"></div>
     </div>
     <div class="row g-2 mb-3">
       <div class="col-md-4"><label class="form-label">Category</label>
         <select id="exCategory" class="form-control" required>
           <option value="">Select…</option><option>Food</option><option>Travel</option><option>Shopping</option><option>Bills</option><option>Others</option>
         </select></div>
       <div class="col-md-4"><label class="form-label">Paid by</label>
         <select id="exPayer" class="form-control"></select></div>
       <div class="col-md-4"><label class="form-label">Description</label>
         <input type="text" id="exDesc" class="form-control" maxlength="255" placeholder="Optional"></div>
     </div>

     <label class="form-label">Split method</label>
     <div class="mb-2">
       <button type="button" class="split-pill on" data-split="equal">EQUALLY</button>
       <button type="button" class="split-pill" data-split="exact">EXACT ₹</button>
       <button type="button" class="split-pill" data-split="percent">PERCENT %</button>
       <button type="button" class="split-pill" data-split="shares">SHARES ×</button>
     </div>

     <div class="table-responsive">
       <table class="table" style="margin-bottom:4px;">
         <thead><tr style="color:var(--text-secondary); font-size:.75rem;">
           <th style="width:40%;">MEMBER</th><th style="width:32%;" id="valHead">SPLIT</th><th>OWES</th>
         </tr></thead>
         <tbody id="splitTable"></tbody>
       </table>
     </div>
     <div class="d-flex justify-content-between">
       <span id="splitTotals" class="split-total-ok"></span>
       <span id="splitError" class="split-total-bad"></span>
     </div>
   </div>
   <div class="modal-footer" style="border-color:var(--border-color);">
     <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">CANCEL</button>
     <button type="submit" class="btn btn-success">💾 SAVE SPLIT</button>
   </div>
   </form>
  </div>
 </div>
</div>

<!-- ── Settle modal ─────────────────────────────────────────────── -->
<div class="modal fade" id="settleModal" tabindex="-1">
 <div class="modal-dialog">
  <div class="modal-content" style="background:var(--bg-card); border:1px solid var(--border-color);">
   <form id="settleForm">
   <div class="modal-header" style="border-color:var(--border-color);">
     <h5 class="modal-title" style="letter-spacing:2px;">🤝 RECORD A SETTLEMENT</h5>
     <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
   </div>
   <div class="modal-body">
     <div id="stError" class="alert alert-danger" style="display:none;"></div>
     <p class="text-secondary" style="font-size:.82rem;">You paid someone in real life? Record it here to update the group balance.</p>
     <div class="mb-3"><label class="form-label">I paid</label>
       <select id="stTo" class="form-control" required></select></div>
     <div class="mb-3"><label class="form-label">Amount (₹)</label>
       <input type="number" id="stAmount" class="form-control" step="0.01" min="0.01" required></div>
     <div class="mb-2"><label class="form-label">Note</label>
       <input type="text" id="stNote" class="form-control" maxlength="255" placeholder="Optional"></div>
   </div>
   <div class="modal-footer" style="border-color:var(--border-color);">
     <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">CANCEL</button>
     <button type="submit" class="btn btn-success">💾 RECORD</button>
   </div>
   </form>
  </div>
 </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ══════════════════════════════════════════════════════════════════
// Shared Budgets — frontend
// ══════════════════════════════════════════════════════════════════
const CSRF = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
let listData = { workspaces: [], invites: [] };
let state = null;          // workspace_state payload
let currentWs = 0;
let es = null;
let refreshTimer = null;
let splitType = 'equal';

const $ = function (id) { return document.getElementById(id); };
function esc(s) {
    return String(s == null ? '' : s)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}
function fmtPaisa(p) { return '₹' + (p / 100).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
function fmtPlain(p) { return (p / 100).toFixed(2); }
function toPaisa(v) { return Math.round(parseFloat(v) * 100); }
function toast(msg, type) {
    const el = $('toast');
    el.innerHTML = '<div class="alert alert-' + (type || 'info') + ' mb-0">' + esc(msg) + '</div>';
    clearTimeout(el._t);
    el._t = setTimeout(function () { el.innerHTML = ''; }, 4000);
}

async function apiGet(path) {
    const r = await fetch(path, { credentials: 'same-origin' });
    return r.json().catch(function () { return { success: false, error: 'Bad server response.' }; });
}
async function apiPost(path, data) {
    const body = new URLSearchParams(data || {});
    const r = await fetch(path, {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': CSRF, 'Content-Type': 'application/x-www-form-urlencoded' },
        credentials: 'same-origin',
        body: body
    });
    const j = await r.json().catch(function () { return { success: false, error: 'Bad server response.' }; });
    if (r.status === 403 && j && j.code) {
        // Session or token went stale: say so and recover instead of dead-ending.
        toast(j.error, 'danger');
        setTimeout(function () {
            window.location.href = j.login_required ? 'login.php?expired=1' : 'shared_budgets.php';
        }, 1600);
    }
    return j;
}

// ── Split math (mirror of SplitEngine — server is authoritative) ───
function largestRemainder(total, ids, weights) {
    let sumW = 0;
    ids.forEach(function (id) { sumW += weights[id]; });
    const out = {}, fr = [];
    ids.forEach(function (id, i) {
        const exact = total * weights[id] / sumW;
        const f = Math.floor(exact);
        out[id] = f;
        fr.push({ id: id, frac: exact - f, idx: i });
    });
    let rem = total;
    ids.forEach(function (id) { rem -= out[id]; });
    fr.sort(function (a, b) { return (b.frac - a.frac) || (a.idx - b.idx); });
    for (let i = 0; i < fr.length && rem > 0; i++) { out[fr[i].id]++; rem--; }
    return out;
}
function sharesJS(type, totalPaisa, ids, values) {
    if (!ids.length) throw new Error('Choose at least one participant.');
    const n = ids.length;
    const out = {};
    if (type === 'equal') {
        const base = Math.floor(totalPaisa / n), rem = totalPaisa - base * n;
        ids.forEach(function (id, i) { out[id] = base + (i < rem ? 1 : 0); });
        return out;
    }
    if (type === 'exact') {
        let sum = 0;
        ids.forEach(function (id) {
            const v = values[id];
            if (v === '' || v == null) throw new Error('Enter an amount for every participant.');
            const p = toPaisa(v);
            if (p <= 0) throw new Error('Each split amount must be greater than zero.');
            out[id] = p; sum += p;
        });
        if (sum !== totalPaisa) {
            const diff = sum - totalPaisa;
            throw new Error('Split amounts total ₹' + fmtPlain(sum) + ' but the expense is ₹' +
                fmtPlain(totalPaisa) + ' (difference ₹' + fmtPlain(Math.abs(diff)) + (diff > 0 ? ' over' : ' short') + ').');
        }
        return out;
    }
    const weights = {};
    if (type === 'percent') {
        let sp = 0;
        ids.forEach(function (id) {
            const v = parseFloat(values[id]);
            if (isNaN(v) || v <= 0) throw new Error('Percentages must be greater than zero.');
            weights[id] = v; sp += v;
        });
        if (Math.abs(sp - 100) > 0.005) throw new Error('Percentages must add up to 100% (currently ' + parseFloat(sp.toFixed(2)) + '%).');
    } else {
        ids.forEach(function (id) {
            const w = parseInt(values[id], 10);
            if (isNaN(w) || w <= 0) throw new Error('Shares must be positive whole numbers.');
            weights[id] = w;
        });
    }
    return largestRemainder(totalPaisa, ids, weights);
}

// ── Workspace list + my invites ─────────────────────────────────────
async function loadList() {
    const d = await apiGet('api/workspace_list.php');
    if (!d.success) { $('wsListBox').innerHTML = '<small class="text-secondary">' + esc(d.error || 'Failed to load.') + '</small>'; return; }
    listData = d;
    renderList();
}
function renderList() {
    const box = $('wsListBox');
    if (!listData.workspaces.length) {
        box.innerHTML = '<small class="text-secondary">No shared budgets yet — create one above.</small>';
    } else {
        box.innerHTML = listData.workspaces.map(function (w) {
            const netCls = w.my_paisa > 0 ? 'ws-net-pos' : (w.my_paisa < 0 ? 'ws-net-neg' : 'ws-net-zero');
            const netTxt = w.my_paisa > 0 ? 'gets back ' + fmtPaisa(w.my_paisa) : (w.my_paisa < 0 ? 'owes ' + fmtPaisa(-w.my_paisa) : 'settled up');
            return '<div class="ws-list-item' + (w.id === currentWs ? ' active' : '') + '" data-act="open-ws" data-id="' + w.id + '">' +
                '<div class="d-flex justify-content-between">' +
                '<span class="ws-name">' + esc(w.name) + '</span>' +
                '<span class="ws-badge' + (w.role === 'owner' ? ' owner' : '') + '">' + esc(w.role) + '</span>' +
                '</div>' +
                '<div class="d-flex justify-content-between mt-1" style="font-size:.78rem;">' +
                '<span class="text-secondary">' + w.member_count + ' member' + (w.member_count === 1 ? '' : 's') + '</span>' +
                '<span class="' + netCls + '">' + netTxt + '</span>' +
                '</div></div>';
        }).join('');
    }

    const ib = $('myInvitesBox');
    if (!listData.invites.length) {
        ib.innerHTML = '<small class="text-secondary">No pending invitations.</small>';
    } else {
        ib.innerHTML = listData.invites.map(function (inv) {
            return '<div class="ws-list-item" style="cursor:default;">' +
                '<div class="ws-name">' + esc(inv.workspace_name) + '</div>' +
                '<div class="text-secondary" style="font-size:.78rem;">invited by ' + esc(inv.inviter_name) + ' · expires ' + esc(inv.expires_at) + '</div>' +
                '<div class="d-flex gap-2 mt-2">' +
                '<button class="btn btn-success btn-sm" data-act="accept-invite" data-id="' + inv.id + '">ACCEPT</button>' +
                '<button class="btn btn-secondary btn-sm" data-act="decline-invite" data-id="' + inv.id + '">DECLINE</button>' +
                '</div></div>';
        }).join('');
    }

    // invite-link card (?token=)
    const tok = new URLSearchParams(location.search).get('token');
    $('linkInviteCard').style.display = tok ? 'block' : 'none';
}

// ── Workspace state ─────────────────────────────────────────────────
async function loadState() {
    if (!currentWs) return;
    const d = await apiGet('api/workspace_state.php?id=' + currentWs);
    if (!d.success) {
        toast(d.error || 'Could not load this budget.', 'danger');
        showEmpty();
        loadList();
        return;
    }
    state = d;
    renderState();
}
function scheduleRefresh() {
    clearTimeout(refreshTimer);
    refreshTimer = setTimeout(loadState, 200);
}
function renderState() {
    const ws = state.workspace;
    $('wsName').textContent = ws.name;
    $('roleBadge').textContent = ws.role.toUpperCase();
    $('roleBadge').className = 'ws-badge' + (ws.role === 'owner' ? ' owner' : '');
    const active = state.members.filter(function (m) { return m.status === 'active'; });
    $('memberCount').textContent = active.length + ' active member' + (active.length === 1 ? '' : 's');

    // balances
    if (!state.members.length) {
        $('balancesBox').innerHTML = '<small class="text-secondary">No members yet.</small>';
    } else {
        $('balancesBox').innerHTML = '<div class="d-flex flex-wrap gap-2">' + state.members.map(function (m) {
            const cls = m.net_paisa > 0 ? 'ws-net-pos' : (m.net_paisa < 0 ? 'ws-net-neg' : 'ws-net-zero');
            let txt = 'settled up';
            if (m.net_paisa > 0) txt = 'gets back ' + fmtPaisa(m.net_paisa);
            else if (m.net_paisa < 0) txt = 'owes ' + fmtPaisa(-m.net_paisa);
            return '<div style="border:1px solid var(--border-color); border-radius:8px; padding:6px 10px; font-size:.8rem;">' +
                '<b>' + esc(m.name) + '</b>' + (m.role === 'owner' ? ' 👑' : '') + (m.status === 'left' ? ' <span class="text-secondary">(left)</span>' : '') +
                ' — <span class="' + cls + '">' + txt + '</span></div>';
        }).join('') + '</div>';
    }

    // transfers
    if (!state.transfers.length) {
        $('transfersBox').innerHTML = '<small class="text-secondary">🎉 All settled up — nobody owes anybody.</small>';
    } else {
        $('transfersBox').innerHTML = state.transfers.map(function (t) {
            return '<div class="transfer-row">' +
                '<span>' + esc(t.from_name) + ' owes <b>' + esc(t.to_name) + '</b> <strong class="ws-net-neg">' + fmtPaisa(t.paisa) + '</strong></span>' +
                (t.mine
                    ? '<button class="btn btn-outline-success btn-sm" data-act="open-settle" data-to="' + t.to + '" data-amount="' + t.amount + '">I PAID →</button>'
                    : '<span class="text-secondary" style="font-size:.72rem;">waiting for ' + esc(t.from_name) + '</span>') +
                '</div>';
        }).join('') +
        '<button class="btn btn-outline-success btn-sm mt-1" data-act="open-settle">+ RECORD A PAYMENT</button>';
    }

    // expenses
    if (!state.expenses.length) {
        $('expensesBox').innerHTML = '<small class="text-secondary">No shared expenses yet. Split your first bill!</small>';
    } else {
        $('expensesBox').innerHTML = state.expenses.map(function (e) {
            const mine = e.payer_id === state.viewer_id;
            const canDelete = mine || state.workspace.role === 'owner';
            const splits = e.splits.map(function (s) {
                return '<b>' + esc(s.user_id === state.viewer_id ? 'You' : s.name) + '</b> ' + fmtPaisa(s.amount_paisa);
            }).join(' · ');
            return '<div class="ws-exp"><div class="d-flex justify-content-between">' +
                '<div><b>' + esc(e.title) + '</b> <span class="ws-badge">' + esc(e.category) + '</span>' +
                (e.description ? ' <span class="text-secondary" style="font-size:.78rem;">— ' + esc(e.description) + '</span>' : '') +
                '<div class="text-secondary" style="font-size:.75rem;">' + esc(e.expense_date) + ' · paid by ' + esc(mine ? 'You' : e.payer_name) + ' · ' + esc(e.split_type) + '</div>' +
                '<div class="splits-line">' + splits + '</div></div>' +
                '<div class="text-end"><strong style="font-size:1.05rem;">' + fmtPaisa(Math.round(e.amount * 100)) + '</strong><br>' +
                (canDelete ? '<button class="btn btn-outline-danger btn-sm mt-1" data-act="delete-expense" data-id="' + e.id + '">DELETE</button>' : '') +
                '</div></div></div>';
        }).join('');
    }

    // settlements
    if (!state.settlements.length) {
        $('settlementsBox').innerHTML = '<small class="text-secondary">No settlements recorded yet.</small>';
    } else {
        $('settlementsBox').innerHTML = state.settlements.map(function (s) {
            return '<div class="ws-exp" style="font-size:.85rem;">🤝 ' +
                '<b>' + esc(s.payer_id === state.viewer_id ? 'You' : s.payer_name) + '</b> paid <b>' +
                esc(s.payee_id === state.viewer_id ? 'You' : s.payee_name) + '</b> ' +
                '<strong class="ws-net-pos">' + fmtPaisa(Math.round(s.amount * 100)) + '</strong>' +
                (s.note ? ' <span class="text-secondary">— ' + esc(s.note) + '</span>' : '') +
                ' <span class="text-secondary" style="font-size:.72rem;">' + esc(s.created_at) + '</span></div>';
        }).join('');
    }

    // workspace pending invites
    if (!state.invites.length) {
        $('wsInvitesBox').innerHTML = '<small class="text-secondary">No pending invitations.</small>';
    } else {
        $('wsInvitesBox').innerHTML = state.invites.map(function (i) {
            return '<div style="font-size:.82rem;">✉ <b>' + esc(i.email) + '</b> invited by ' + esc(i.inviter_name) +
                ' <span class="text-secondary">(expires ' + esc(i.expires_at) + ')</span></div>';
        }).join('');
    }
}

// ── SSE real-time stream ────────────────────────────────────────────
function setLive(on) {
    $('liveDot').className = 'live-dot' + (on ? '' : ' off');
    $('liveBadge').innerHTML = '<span class="live-dot' + (on ? '' : ' off') + '" id="liveDot"></span> ' + (on ? 'LIVE' : 'RECONNECTING');
}
function connectStream() {
    disconnectStream();
    if (!currentWs) return;
    if (typeof EventSource === 'undefined') { setLive(false); return; }   // poll fallback below
    es = new EventSource('api/workspace_stream.php?id=' + currentWs);
    es.addEventListener('version', function () { setLive(true); scheduleRefresh(); });
    es.addEventListener('ping', function () { setLive(true); });
    es.addEventListener('closed', function () {
        disconnectStream();
        toast('You are no longer a member of this budget.', 'warning');
        showEmpty();
        loadList();
    });
    es.onerror = function () { setLive(false); };   // EventSource auto-reconnects
}
function disconnectStream() {
    if (es) { es.close(); es = null; }
}

// ── Selection ───────────────────────────────────────────────────────
function selectWs(id) {
    currentWs = id;
    $('emptyState').style.display = 'none';
    $('detail').style.display = 'block';
    renderList();
    loadState();
    connectStream();
}
function showEmpty() {
    currentWs = 0;
    state = null;
    disconnectStream();
    $('detail').style.display = 'none';
    $('emptyState').style.display = 'block';
    renderList();
}

// ── Mutations ───────────────────────────────────────────────────────
async function createWorkspace(name) {
    const d = await apiPost('api/workspace_create.php', { name: name });
    if (!d.success) { toast(d.error, 'danger'); return; }
    toast('Shared budget "' + d.workspace.name + '" created!', 'success');
    $('newWsName').value = '';
    await loadList();
    selectWs(d.workspace.id);
}
async function inviteMember() {
    const email = $('inviteEmail').value.trim();
    if (!email) { toast('Enter an email address.', 'warning'); return; }
    const d = await apiPost('api/workspace_invite.php', { workspace_id: currentWs, email: email });
    if (!d.success) { toast(d.error, 'danger'); return; }
    $('inviteEmail').value = '';
    $('inviteResult').innerHTML = '✅ Invite sent to <b>' + esc(d.invite.email) + '</b>. Shareable link:<br>' +
        '<input class="link-box mt-1" readonly value="' + esc(location.origin + '/ExpenseTracker/' + d.invite.link) + '">';
    toast('Invitation created.', 'success');
    loadState();
}
async function respondInvite(inviteId, action) {
    const d = await apiPost('api/invite_respond.php', { invite_id: inviteId, action: action });
    if (!d.success) { toast(d.error, 'danger'); return; }
    toast(action === 'accept' ? 'Joined the shared budget!' : 'Invitation declined.', 'success');
    await loadList();
    if (action === 'accept') selectWs(d.workspace_id);
}
async function respondToken(action) {
    const tok = new URLSearchParams(location.search).get('token');
    if (!tok) return;
    const d = await apiPost('api/invite_respond.php', { token: tok, action: action });
    if (!d.success) { toast(d.error, 'danger'); return; }
    history.replaceState({}, '', 'shared_budgets.php');
    toast(action === 'accept' ? 'Joined the shared budget!' : 'Invitation declined.', 'success');
    await loadList();
    if (action === 'accept') selectWs(d.workspace_id);
}
async function leaveWs() {
    if (!currentWs) return;
    const name = state ? state.workspace.name : '';
    if (!confirm('Leave shared budget "' + name + '"? Your past expenses stay in it.')) return;
    const d = await apiPost('api/workspace_leave.php', { workspace_id: currentWs });
    if (!d.success) { toast(d.error, 'danger'); return; }
    toast('You left the budget.', 'success');
    showEmpty();
    loadList();
}
async function deleteExpense(id) {
    if (!confirm('Delete this shared expense? Balances will be recalculated.')) return;
    const d = await apiPost('api/shared_expense_delete.php', { expense_id: id });
    if (!d.success) { toast(d.error, 'danger'); return; }
    toast('Expense deleted.', 'success');
    loadState();
    loadList();
}

// ── Expense modal ───────────────────────────────────────────────────
function activeMembers() {
    return state ? state.members.filter(function (m) { return m.status === 'active'; }) : [];
}
function openExpenseModal() {
    if (!state) return;
    $('exError').style.display = 'none';
    $('splitError').textContent = '';
    $('expenseForm').reset();
    const now = new Date();
    $('exDate').value = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');

    const act = activeMembers();
    $('exPayer').innerHTML = act.map(function (m) {
        return '<option value="' + m.user_id + '">' + esc(m.name) + (m.user_id === state.viewer_id ? ' (you)' : '') + '</option>';
    }).join('');
    $('exPayer').value = String(state.viewer_id);

    splitType = 'equal';
    document.querySelectorAll('.split-pill').forEach(function (p) { p.classList.toggle('on', p.dataset.split === 'equal'); });

    $('splitTable').innerHTML = act.map(function (m) {
        return '<tr data-uid="' + m.user_id + '">' +
            '<td><label style="font-size:.85rem;"><input type="checkbox" class="ex-inc" checked> ' + esc(m.name) +
            (m.user_id === state.viewer_id ? ' <span class="text-secondary">(you)</span>' : '') + '</label></td>' +
            '<td class="ex-val-cell" style="display:none;"><input type="number" class="form-control form-control-sm ex-val" step="0.01" min="0.01"></td>' +
            '<td class="ex-preview text-secondary" style="font-size:.8rem;">—</td></tr>';
    }).join('');
    prefillValues();
    previewSplit();
    new bootstrap.Modal($('expenseModal')).show();
}
function splitIds() {
    const ids = [];
    document.querySelectorAll('#splitTable tr').forEach(function (tr) {
        if (tr.querySelector('.ex-inc').checked) ids.push(parseInt(tr.dataset.uid, 10));
    });
    return ids;
}
function splitValues() {
    const vals = {};
    document.querySelectorAll('#splitTable tr').forEach(function (tr) {
        if (tr.querySelector('.ex-inc').checked) {
            vals[parseInt(tr.dataset.uid, 10)] = tr.querySelector('.ex-val').value;
        }
    });
    return vals;
}
function prefillValues() {
    const ids = splitIds();
    document.querySelectorAll('#splitTable tr').forEach(function (tr) {
        const uid = parseInt(tr.dataset.uid, 10);
        const input = tr.querySelector('.ex-val');
        input.dataset.dirty = '';
        if (ids.indexOf(uid) === -1 || splitType === 'equal') { input.value = ''; return; }
        if (splitType === 'shares') { input.value = '1'; return; }
        if (splitType === 'exact') {
            const total = parseFloat($('exAmount').value);
            if (total > 0) input.value = fmtPlain(Math.floor((toPaisa(total) / ids.length + (ids.indexOf(uid) < (toPaisa(total) % ids.length) ? 1 : 0))));
            return;
        }
        if (splitType === 'percent') {
            const n = ids.length;
            const base = parseFloat((100 / n).toFixed(2));
            if (ids.indexOf(uid) === n - 1) {
                let others = 0;
                for (let i = 0; i < n - 1; i++) others += base;
                input.value = (100 - others).toFixed(2);
            } else input.value = base;
        }
    });
}
function previewSplit() {
    const total = parseFloat($('exAmount').value);
    const ids = splitIds();
    const errors = document.querySelectorAll('#splitTable tr');
    let shares = null, err = '';
    if (!(total > 0)) {
        err = '';
    } else {
        try {
            shares = sharesJS(splitType, toPaisa(total), ids, splitValues());
        } catch (e) { err = e.message; }
    }
    // value column visibility + header
    const showVal = splitType !== 'equal';
    document.querySelectorAll('.ex-val-cell').forEach(function (c) { c.style.display = showVal ? '' : 'none'; });
    $('valHead').textContent = splitType === 'exact' ? 'AMOUNT ₹' : (splitType === 'percent' ? 'PERCENT %' : (splitType === 'shares' ? 'SHARES ×' : 'SPLIT'));

    errors.forEach(function (tr) {
        const uid = parseInt(tr.dataset.uid, 10);
        const cell = tr.querySelector('.ex-preview');
        if (shares && shares[uid] != null) cell.innerHTML = '<b>' + fmtPaisa(shares[uid]) + '</b>';
        else cell.textContent = '—';
        cell.className = 'ex-preview ' + (shares && shares[uid] != null ? '' : 'text-secondary');
    });

    // totals line
    const tot = $('splitTotals');
    if (splitType === 'equal') {
        tot.textContent = total > 0 ? fmtPaisa(toPaisa(total)) + ' ÷ ' + ids.length + ' people' : '';
        tot.className = 'split-total-ok';
    } else if (splitType === 'exact') {
        let s = 0;
        ids.forEach(function (id) { const v = parseFloat(splitValues()[id]); if (v > 0) s += toPaisa(v); });
        const ok = total > 0 && s === toPaisa(total);
        tot.textContent = 'Entered ' + fmtPaisa(s) + (total > 0 ? ' of ' + fmtPaisa(toPaisa(total)) : '');
        tot.className = ok ? 'split-total-ok' : (total > 0 ? 'split-total-bad' : 'split-total-ok');
    } else if (splitType === 'percent') {
        let s = 0;
        ids.forEach(function (id) { const v = parseFloat(splitValues()[id]); if (v > 0) s += v; });
        tot.textContent = 'Total ' + parseFloat(s.toFixed(2)) + '% of 100%';
        tot.className = Math.abs(s - 100) <= 0.005 ? 'split-total-ok' : 'split-total-bad';
    } else {
        let s = 0;
        ids.forEach(function (id) { const v = parseInt(splitValues()[id], 10); if (v > 0) s += v; });
        tot.textContent = 'Total weight ' + s;
        tot.className = s > 0 ? 'split-total-ok' : 'split-total-bad';
    }
    $('splitError').textContent = err;
}

async function submitExpense() {
    const errBox = $('exError');
    errBox.style.display = 'none';
    const total = parseFloat($('exAmount').value);
    const ids = splitIds();
    const payload = {
        workspace_id: currentWs,
        title: $('exTitle').value.trim(),
        amount: $('exAmount').value,
        category: $('exCategory').value,
        expense_date: $('exDate').value,
        description: $('exDesc').value.trim(),
        payer_id: $('exPayer').value,
        split_type: splitType
    };
    // client-side validation mirrors the server (server is authoritative)
    try {
        const shares = sharesJS(splitType, toPaisa(total || 0), ids, splitValues());
        payload.splits = JSON.stringify(ids.map(function (id) {
            const row = { user_id: id };
            if (splitType !== 'equal') row.value = splitValues()[id];
            return row;
        }));
        void shares;
    } catch (e) {
        $('splitError').textContent = e.message;
        return;
    }
    const d = await apiPost('api/shared_expense_add.php', payload);
    if (!d.success) { errBox.textContent = d.error; errBox.style.display = 'block'; return; }
    bootstrap.Modal.getInstance($('expenseModal')).hide();
    toast('Bill split! Everyone sees it instantly.', 'success');
    loadState();
    loadList();   // balances in the left list changed too
}

// ── Settlement modal ────────────────────────────────────────────────
function openSettleModal(toId, amount) {
    if (!state) return;
    $('stError').style.display = 'none';
    $('settleForm').reset();
    const others = state.members.filter(function (m) { return m.user_id !== state.viewer_id; });
    if (!others.length) { toast('No other members to settle with.', 'warning'); return; }
    $('stTo').innerHTML = others.map(function (m) {
        return '<option value="' + m.user_id + '">' + esc(m.name) + (m.status === 'left' ? ' (left)' : '') + '</option>';
    }).join('');
    if (toId) $('stTo').value = String(toId);
    if (amount) $('stAmount').value = amount;
    new bootstrap.Modal($('settleModal')).show();
}
async function submitSettlement() {
    const d = await apiPost('api/settlement_add.php', {
        workspace_id: currentWs,
        to_user_id: $('stTo').value,
        amount: $('stAmount').value,
        note: $('stNote').value.trim()
    });
    if (!d.success) { $('stError').textContent = d.error; $('stError').style.display = 'block'; return; }
    bootstrap.Modal.getInstance($('settleModal')).hide();
    toast('Settlement recorded — balances updated.', 'success');
    loadState();
    loadList();
}

// ── Global event wiring (delegated) ─────────────────────────────────
document.addEventListener('click', function (e) {
    const btn = e.target.closest('[data-act]');
    if (!btn) return;
    const act = btn.dataset.act;
    if (act === 'open-ws') selectWs(parseInt(btn.dataset.id, 10));
    else if (act === 'leave') leaveWs();
    else if (act === 'do-invite') inviteMember();
    else if (act === 'accept-invite') respondInvite(btn.dataset.id, 'accept');
    else if (act === 'decline-invite') respondInvite(btn.dataset.id, 'decline');
    else if (act === 'accept-token') respondToken('accept');
    else if (act === 'decline-token') respondToken('decline');
    else if (act === 'open-expense') openExpenseModal();
    else if (act === 'delete-expense') deleteExpense(parseInt(btn.dataset.id, 10));
    else if (act === 'open-settle') openSettleModal(btn.dataset.to ? parseInt(btn.dataset.to, 10) : 0, btn.dataset.amount || '');
});

$('createForm').addEventListener('submit', function (e) {
    e.preventDefault();
    createWorkspace($('newWsName').value.trim());
});
$('expenseForm').addEventListener('submit', function (e) { e.preventDefault(); submitExpense(); });
$('settleForm').addEventListener('submit', function (e) { e.preventDefault(); submitSettlement(); });

document.querySelectorAll('.split-pill').forEach(function (pill) {
    pill.addEventListener('click', function () {
        splitType = pill.dataset.split;
        document.querySelectorAll('.split-pill').forEach(function (p) { p.classList.toggle('on', p === pill); });
        prefillValues();
        previewSplit();
    });
});
$('splitTable').addEventListener('input', function (e) {
    if (e.target.classList.contains('ex-val')) e.target.dataset.dirty = '1';
    previewSplit();
});
$('splitTable').addEventListener('change', function (e) {
    if (e.target.classList.contains('ex-inc')) {
        const row = e.target.closest('tr');
        row.querySelector('.ex-val').disabled = !e.target.checked;
        row.style.opacity = e.target.checked ? '1' : '.45';
        prefillValues();
        previewSplit();
    }
});
$('exAmount').addEventListener('input', function () {
    document.querySelectorAll('.ex-val').forEach(function (i) { i.dataset.dirty = ''; });
    prefillValues();
    previewSplit();
});

// ── Boot ────────────────────────────────────────────────────────────
(function init() {
    loadList();
    const params = new URLSearchParams(location.search);
    if (params.get('ws')) selectWs(parseInt(params.get('ws'), 10));
    // safety-net polling (also picks up new invites): every 30 s
    setInterval(function () {
        loadList();
        if (currentWs) scheduleRefresh();
    }, 30000);
})();
</script>
</body>
</html>
