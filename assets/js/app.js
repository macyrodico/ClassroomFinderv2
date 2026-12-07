/* ===================== helpers ===================== */
const $ = (id) => document.getElementById(id);

let currentUser = null;
let refreshTimer = null;
let lastRooms = [];

const ROLE_LABELS = {
  student_leader: 'Student Leader',
  class_officer: 'Class Officer',
  faculty: 'Faculty',
  admin: 'Admin',
};

function esc(v) {
  return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function showAlert(el, message, isError = false) {
  el.textContent = message;
  el.className = `alert show ${isError ? 'error' : 'success'}`;
}

function clearAlert(el) {
  el.textContent = '';
  el.className = 'alert';
}

function toDateString(d) {
  const yyyy = d.getFullYear();
  const mm = String(d.getMonth() + 1).padStart(2, '0');
  const dd = String(d.getDate()).padStart(2, '0');
  return `${yyyy}-${mm}-${dd}`;
}

function getTodayDateString() {
  return toDateString(new Date());
}

function shiftDate(dateStr, days) {
  const d = new Date(`${dateStr}T00:00:00`);
  d.setDate(d.getDate() + days);
  return toDateString(d);
}

// "07:30" -> "7:30 AM"
function fmtTime(hhmm) {
  const [h, m] = String(hhmm).split(':').map(Number);
  return `${h % 12 || 12}:${String(m).padStart(2, '0')} ${h >= 12 ? 'PM' : 'AM'}`;
}

function roomLabel(room) {
  return `Room ${room.room_code}${room.room_type ? ` — ${room.room_type}` : ''}`;
}

// fetch wrapper: never throws on non-JSON/PHP errors, always returns {ok, status, data}
async function api(url, options) {
  try {
    const res = await fetch(url, { credentials: 'same-origin', ...options });
    const text = await res.text();
    let data;
    try {
      data = JSON.parse(text);
    } catch {
      console.error('Non-JSON response from', url, text);
      return { ok: false, status: res.status, data: { error: 'Server error (see PHP error log / browser console).' } };
    }
    if (res.status === 401 && currentUser && !url.includes('login')) {
      handleSignedOut('Your session expired. Please log in again.');
    }
    return { ok: res.ok, status: res.status, data };
  } catch {
    return { ok: false, status: 0, data: { error: 'Cannot reach the server. Is Apache running?' } };
  }
}

/* ===================== auth / views ===================== */
function applyRole() {
  const role = currentUser.role;

  // Show only the modules this role may use (the server enforces this too)
  document.querySelectorAll('[data-roles]').forEach((el) => {
    const allowed = role === 'admin' || el.dataset.roles.split(' ').includes(role);
    el.classList.toggle('hidden', !allowed);
  });

  const title = { student_leader: 'Reserve a Room — Org Meeting', class_officer: 'Reserve a Room — Class Use', admin: 'Reserve a Room' }[role];
  if (title) $('reserveTitle').textContent = title;

  $('purposeField').classList.toggle('hidden', role !== 'admin');
  $('purposeSelect').required = role === 'admin';

  $('approvalField').classList.toggle('hidden', role === 'class_officer');
  $('approvalInput').required = role === 'student_leader';
  $('approvalLabel').textContent = role === 'student_leader'
    ? 'Approval Document (PDF, JPG, PNG — max 5 MB, required)'
    : 'Approval Document (optional — PDF, JPG, PNG, max 5 MB)';
}

async function refreshAll() {
  await loadRooms();
  loadSchedule();
  refreshAvailability();
}

function showApp(user) {
  currentUser = user;
  $('authView').classList.add('hidden');
  $('appView').classList.remove('hidden');
  $('userBar').classList.remove('hidden');
  $('userName').textContent = user.full_name;
  $('userRole').textContent = ROLE_LABELS[user.role] || user.role;
  $('borrowerName').textContent = user.full_name;
  $('scheduleDateInput').min = getTodayDateString();
  $('viewDate').value = getTodayDateString();

  applyRole();
  refreshAll();
  loadEquipmentLogs();
  if (user.role === 'admin') loadUsers();

  clearInterval(refreshTimer);
  refreshTimer = setInterval(refreshAll, 60000); // statuses are time-based, so refresh every minute
}

function handleSignedOut(message) {
  currentUser = null;
  clearInterval(refreshTimer);
  $('appView').classList.add('hidden');
  $('userBar').classList.add('hidden');
  $('authView').classList.remove('hidden');
  clearAlert($('loginAlert'));
  if (message) showAlert($('loginAlert'), message, true);
}

$('loginForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const alertEl = $('loginAlert');
  const payload = Object.fromEntries(new FormData(e.target).entries());
  const { ok, data } = await api('api/login.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  if (!ok) {
    showAlert(alertEl, data.error || 'Login failed.', true);
    return;
  }
  e.target.reset();
  clearAlert(alertEl);
  showApp(data.user);
});

$('logoutBtn').addEventListener('click', async () => {
  await api('api/logout.php', { method: 'POST' });
  handleSignedOut();
});

const roleSelect = $('roleSelect');
function syncIdField() {
  $('idPhotoLabel').textContent = roleSelect.value === 'faculty'
    ? 'Faculty ID or Certificate (JPG, PNG or PDF — max 5 MB)'
    : 'Student ID (JPG, PNG or PDF — max 5 MB)';
}
roleSelect.addEventListener('change', syncIdField);

$('registerForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const alertEl = $('registerAlert');
  const formData = new FormData(e.target);

  if (formData.get('password') !== formData.get('password_confirm')) {
    showAlert(alertEl, 'Passwords do not match.', true);
    return;
  }

  const { ok, data } = await api('api/register.php', { method: 'POST', body: formData });
  if (!ok) {
    showAlert(alertEl, data.error || 'Registration failed.', true);
    return;
  }
  showAlert(alertEl, data.message, false);
  e.target.reset();
  syncIdField();
});

/* ===================== rooms dashboard ===================== */
function roomNowText(room) {
  switch (room.status) {
    case 'Checked-In':
      return `In use: ${esc(room.current_title)} until ${fmtTime(room.current_end)}`;
    case 'Reserved':
      return `Reserved: ${esc(room.current_title)} until ${fmtTime(room.current_end)} (awaiting check-in)`;
    case 'Scheduled':
      return `Class: ${esc(room.current_title)} until ${fmtTime(room.current_end)}`;
    default:
      return room.next_title
        ? `Free until ${fmtTime(room.next_start)} — next: ${esc(room.next_title)}`
        : 'Free for the rest of today';
  }
}

function slotsHtml(slots) {
  if (!slots || slots.length === 0) return '';
  const shown = slots.slice(0, 4).map(
    (s) => `<li>${fmtTime(s.start)} – ${fmtTime(s.end)} · ${esc(s.title)}</li>`
  ).join('');
  const more = slots.length > 4 ? `<li>+${slots.length - 4} more — see Room Bookings below</li>` : '';
  return `<ul class="room-slots">${shown}${more}</ul>`;
}

function renderRooms() {
  const grid = $('roomsGrid');
  const busyOnly = $('busyOnly').checked;
  const rooms = busyOnly ? lastRooms.filter((r) => r.status !== 'Vacant') : lastRooms;

  grid.innerHTML = '';
  if (rooms.length === 0) {
    grid.innerHTML = `<p class="hint">${busyOnly ? 'All rooms are vacant right now.' : 'No rooms found.'}</p>`;
    return;
  }

  // keep the order the server sent (floor 1 → 4, then Chemistry Lab)
  const groups = [];
  rooms.forEach((room) => {
    let g = groups.find((x) => x.name === room.category);
    if (!g) {
      g = { name: room.category, rooms: [] };
      groups.push(g);
    }
    g.rooms.push(room);
  });

  groups.forEach((g) => {
    const h = document.createElement('h3');
    h.className = 'floor-title';
    h.textContent = g.name;
    grid.appendChild(h);

    const wrap = document.createElement('div');
    wrap.className = 'rooms-grid';
    g.rooms.forEach((room) => {
      const tile = document.createElement('div');
      tile.className = 'room-tile';
      tile.innerHTML = `
        <div class="room-header">
          <span class="room-code">Room ${esc(room.room_code)}${room.room_type ? `<span class="room-type">${esc(room.room_type)}</span>` : ''}</span>
          <span class="badge badge-${esc(room.status)}">${esc(room.status)}</span>
        </div>
        ${room.capacity ? `<div class="room-meta">Capacity: ${esc(room.capacity)}</div>` : ''}
        <div class="room-now">${roomNowText(room)}</div>
        ${slotsHtml(room.today_slots)}
        ${room.checkin_schedule_id
          ? `<button type="button" class="checkin-btn" data-sid="${esc(room.checkin_schedule_id)}">Check In</button>`
          : ''}
      `;
      wrap.appendChild(tile);
    });
    grid.appendChild(wrap);
  });

  document.querySelectorAll('.checkin-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      btn.disabled = true;
      const r = await api('api/checkin.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ schedule_id: Number(btn.dataset.sid) }),
      });
      showAlert($('roomsAlert'), r.ok ? r.data.message : (r.data.error || 'Check-in failed.'), !r.ok);
      refreshAll();
    });
  });
}

function fillSelect(select, rooms, valueKey, labelFn, firstOption) {
  const keep = select.value;
  select.innerHTML = firstOption ? `<option value="">${firstOption}</option>` : '';
  const seen = new Map();
  rooms.forEach((room) => {
    let group = seen.get(room.category);
    if (!group) {
      group = document.createElement('optgroup');
      group.label = room.category;
      seen.set(room.category, group);
      select.appendChild(group);
    }
    const opt = document.createElement('option');
    opt.value = room[valueKey];
    opt.textContent = labelFn(room);
    group.appendChild(opt);
  });
  if (keep) select.value = keep;
}

async function loadRooms() {
  const alertEl = $('roomsAlert');
  const { ok, data } = await api('api/rooms.php');
  if (!ok) {
    if (currentUser) showAlert(alertEl, data.error || 'Could not load rooms from server. Check XAMPP Apache/MySQL.', true);
    return;
  }
  if (alertEl.classList.contains('error')) clearAlert(alertEl);

  lastRooms = data.rooms || [];
  $('serverTime').textContent = data.server_time || '—';

  fillSelect($('reserveRoomSelect'), lastRooms, 'id', roomLabel);
  fillSelect($('equipRoomSelect'), lastRooms, 'room_code', roomLabel);
  fillSelect($('viewRoom'), lastRooms, 'id', roomLabel, 'All rooms');
  renderRooms();
}

$('busyOnly').addEventListener('change', renderRooms);

/* ===================== bookings by date ===================== */
async function loadSchedule() {
  const date = $('viewDate').value || getTodayDateString();
  const room = $('viewRoom').value;
  const qs = `date=${encodeURIComponent(date)}${room ? `&room_id=${encodeURIComponent(room)}` : ''}`;
  const { ok, data } = await api(`api/schedule.php?${qs}`);
  const body = $('scheduleBody');
  if (!ok) {
    body.innerHTML = `<tr><td colspan="5" style="text-align:center; color:#6e1224;">${esc(data.error || 'Could not load bookings.')}</td></tr>`;
    return;
  }

  $('scheduleTitle').textContent = `Bookings — ${data.date_label}`;
  body.innerHTML = '';

  if (data.bookings.length === 0) {
    body.innerHTML = `<tr><td colspan="5" style="text-align:center; color:var(--text-muted);">
      Nothing is booked ${room ? 'in this room ' : ''}on this date — everything is free.</td></tr>`;
    return;
  }

  data.bookings.forEach((b) => {
    const status = b.released ? 'Released' : b.status;
    const tr = document.createElement('tr');
    if (b.released) tr.className = 'released';
    tr.innerHTML = `
      <td>Room ${esc(b.room_code)}${b.room_type ? ` <span class="room-type">${esc(b.room_type)}</span>` : ''}</td>
      <td>${fmtTime(b.start)} – ${fmtTime(b.end)}</td>
      <td>${esc(b.title)}${b.reserved_by ? `<br><small>by ${esc(b.reserved_by)}</small>` : ''}</td>
      <td>${esc(b.kind)}</td>
      <td><span class="badge badge-${esc(status)}">${esc(status)}</span></td>
    `;
    body.appendChild(tr);
  });
}

$('viewDate').addEventListener('change', loadSchedule);
$('viewRoom').addEventListener('change', loadSchedule);
$('viewPrev').addEventListener('click', () => {
  $('viewDate').value = shiftDate($('viewDate').value || getTodayDateString(), -1);
  loadSchedule();
});
$('viewNext').addEventListener('click', () => {
  $('viewDate').value = shiftDate($('viewDate').value || getTodayDateString(), 1);
  loadSchedule();
});
$('viewToday').addEventListener('click', () => {
  $('viewDate').value = getTodayDateString();
  loadSchedule();
});

/* ===================== reservation ===================== */
// Shows what is already booked for the chosen room + date, right inside the form
async function refreshAvailability() {
  const box = $('availabilityBox');
  const roomId = $('reserveRoomSelect').value;
  const date = $('scheduleDateInput').value;
  if (!roomId || !date || $('reserveCard').classList.contains('hidden')) {
    box.classList.add('hidden');
    return;
  }
  const { ok, data } = await api(`api/schedule.php?date=${encodeURIComponent(date)}&room_id=${encodeURIComponent(roomId)}`);
  if (!ok) {
    box.classList.add('hidden');
    return;
  }
  const active = data.bookings.filter((b) => !b.released);
  box.classList.remove('hidden');
  box.innerHTML = active.length === 0
    ? `<strong>${esc(data.date_label)}</strong> — this room has no bookings yet. All times are free.`
    : `<strong>Already booked on ${esc(data.date_label)}:</strong><ul>${active
        .map((b) => `<li>${fmtTime(b.start)} – ${fmtTime(b.end)} · ${esc(b.title)} (${esc(b.kind)})</li>`)
        .join('')}</ul>Choose a time outside these slots.`;
}

$('reserveRoomSelect').addEventListener('change', refreshAvailability);
$('scheduleDateInput').addEventListener('change', refreshAvailability);

$('reserveForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const alertEl = $('reserveAlert');
  const formData = new FormData(e.target);
  const selectedDate = formData.get('schedule_date');
  const start = formData.get('start_time');
  const end = formData.get('end_time');

  if (selectedDate < getTodayDateString()) {
    showAlert(alertEl, 'Past dates cannot be selected for room reservations.', true);
    return;
  }

  if (start >= end) {
    showAlert(alertEl, 'End time must be later than start time.', true);
    return;
  }

  const { ok, data } = await api('api/reserve.php', { method: 'POST', body: formData });
  if (!ok) {
    showAlert(alertEl, data.error || 'Reservation failed.', true);
    refreshAvailability(); // someone may have just booked it
    return;
  }
  showAlert(alertEl, data.message, false);
  e.target.reset();
  $('scheduleDateInput').min = getTodayDateString();

  // Jump the bookings view to the date just reserved so the new booking is visible right away
  $('viewDate').value = data.date || selectedDate;
  $('viewRoom').value = '';
  refreshAll();
});

/* ===================== equipment ===================== */
async function loadEquipmentLogs() {
  const tbody = $('equipmentTableBody');
  const { ok, data } = await api('api/equipment.php');
  if (!ok) {
    if (currentUser) {
      tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; color:#6e1224;">Unable to load equipment logs from server.</td></tr>`;
    }
    return;
  }
  tbody.innerHTML = '';

  if (!data.logs || data.logs.length === 0) {
    tbody.innerHTML = `
      <tr>
        <td colspan="6" style="text-align:center; color:var(--text-muted);">
          No equipment checkout logs yet. Borrow a Remote or HDMI above to log one.
        </td>
      </tr>`;
    return;
  }

  data.logs.forEach((row) => {
    const tr = document.createElement('tr');
    tr.innerHTML = `
      <td>${esc(row.item_name)}</td>
      <td>${esc(row.borrower_name)}</td>
      <td>Room ${esc(row.room_code)}</td>
      <td>${esc(row.quantity)}</td>
      <td>${esc(row.state)}</td>
      <td>${row.can_return
        ? `<button type="button" class="secondary return-btn" data-id="${esc(row.id)}">Mark Returned</button>`
        : (row.state === 'Returned' ? 'Returned' : '—')}</td>
    `;
    tbody.appendChild(tr);
  });

  document.querySelectorAll('.return-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const { ok: done, data: out } = await api('api/equipment.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'return', log_id: Number(btn.dataset.id) }),
      });
      if (done) {
        loadEquipmentLogs();
      } else {
        showAlert($('equipmentAlert'), out.error || 'Could not update equipment.', true);
      }
    });
  });
}

$('equipmentForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const alertEl = $('equipmentAlert');
  const formData = new FormData(e.target);
  const payload = { item_name: formData.get('item_name'), room_code: formData.get('room_code') };

  const { ok, data } = await api('api/equipment.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  if (!ok) {
    showAlert(alertEl, data.error || 'Could not log equipment.', true);
    return;
  }
  showAlert(alertEl, data.message, false);
  loadEquipmentLogs();
});

/* ===================== CSV seeding (faculty/admin) ===================== */
$('csvForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const alertEl = $('csvAlert');
  const formData = new FormData(e.target);
  const { ok, data } = await api('api/seed_csv.php', { method: 'POST', body: formData });
  if (!ok) {
    showAlert(alertEl, data.error || 'CSV seeding failed.', true);
    return;
  }
  const warningText = data.warnings && data.warnings.length > 0 ? ` (${data.warnings.join(' ')})` : '';
  showAlert(alertEl, data.message + warningText, false);
  e.target.reset();
  refreshAll();
});

/* ===================== account verification + users (admin) ===================== */
const STATUS_LABELS = { pending: 'Pending review', verified: 'Verified', rejected: 'Rejected' };

async function loadUsers() {
  const tbody = $('usersTableBody');
  const alertEl = $('usersAlert');
  const { ok, data } = await api('api/users.php');
  if (!ok) {
    showAlert(alertEl, data.error || 'Could not load users.', true);
    return;
  }
  tbody.innerHTML = '';

  const pending = data.users.filter((u) => u.status === 'pending').length;
  $('pendingCount').textContent = pending > 0 ? `${pending} pending` : '';

  data.users.forEach((u) => {
    const isMe = Number(u.id) === Number(data.me);
    const tr = document.createElement('tr');

    let actions = 'You';
    if (!isMe) {
      actions = '';
      if (u.status !== 'verified') {
        actions += `<button type="button" class="user-status-btn" data-id="${esc(u.id)}" data-status="verified">Verify</button> `;
      }
      if (u.status !== 'rejected') {
        actions += `<button type="button" class="secondary user-status-btn" data-id="${esc(u.id)}" data-status="rejected">${u.status === 'verified' ? 'Revoke' : 'Reject'}</button>`;
      }
    }

    tr.innerHTML = `
      <td>${esc(u.full_name)}</td>
      <td>${esc(u.email)}</td>
      <td>
        <select class="user-role-select" data-id="${esc(u.id)}" ${isMe ? 'disabled' : ''} aria-label="Role for ${esc(u.full_name)}">
          ${Object.entries(ROLE_LABELS)
            .map(([val, label]) => `<option value="${val}" ${val === u.role ? 'selected' : ''}>${label}</option>`)
            .join('')}
        </select>
      </td>
      <td>${u.status === 'pending' ? `<strong>${STATUS_LABELS.pending}</strong>` : esc(STATUS_LABELS[u.status] || u.status)}</td>
      <td>${Number(u.has_doc) ? `<a href="api/verification_doc.php?user_id=${esc(u.id)}" target="_blank" rel="noopener">View document</a>` : '—'}</td>
      <td>${actions}</td>
    `;
    tbody.appendChild(tr);
  });

  document.querySelectorAll('.user-role-select').forEach((sel) => {
    sel.addEventListener('change', async () => {
      const r = await api('api/users.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'set_role', user_id: Number(sel.dataset.id), role: sel.value }),
      });
      showAlert(alertEl, r.ok ? r.data.message : (r.data.error || 'Could not change role.'), !r.ok);
      loadUsers();
    });
  });

  document.querySelectorAll('.user-status-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const r = await api('api/users.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'set_status', user_id: Number(btn.dataset.id), status: btn.dataset.status }),
      });
      showAlert(alertEl, r.ok ? r.data.message : (r.data.error || 'Could not update account.'), !r.ok);
      loadUsers();
    });
  });
}

/* ===================== DPA modal + boot ===================== */
const dpaModal = $('dpaModal');
$('openDpaBtn').addEventListener('click', () => dpaModal.classList.add('show'));
$('closeDpaBtn').addEventListener('click', () => dpaModal.classList.remove('show'));

syncIdField();

(async function boot() {
  const { data } = await api('api/me.php');
  if (data && data.user) {
    showApp(data.user);
  }
})();
