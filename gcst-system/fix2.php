<?php
$file = 'c:\\xampp\\htdocs\\gcst-system\\backend\\js\\script.js';
$content = file_get_contents($file);

$new_block = <<<EOT
  /* RESERVATION APPROVAL */
  async function loadReservations(search = '', status = '') {
    const data = await api.get(API.reservations, { search, status });
    if (!data.success) return;
    const { reservations, stats } = data;

    if (stats) {
      const s = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
      s('stat-total-res',    stats.total);
      s('stat-pending-res',  stats['Pending']  || 0);
      s('stat-approved-res', stats['Approved'] || 0);
      s('stat-rejected-res', stats['Rejected'] || 0);
    }

    const tbody = document.getElementById('resTableBody');
    if (!tbody) return;
    
    const emptyDiv = document.getElementById('resTableEmpty');
    
    if (!reservations.length) {
      if (emptyDiv) emptyDiv.style.display = 'block';
      tbody.innerHTML = '';
      return;
    }
    
    if (emptyDiv) emptyDiv.style.display = 'none';
    
    tbody.innerHTML = reservations.map(r => `
      <tr>
        <td><code style="font-size:.75rem;background:var(--slate-100);padding:2px 7px;border-radius:5px">\${r.display_res_id || r.res_id}</code></td>
        <td>\${r.faculty_name}</td>
        <td><strong>\${r.display_room_id || r.room_id}</strong>\${r.room_name ? `<br><span style="font-size:.72rem;color:var(--slate-400)">\${r.room_name}</span>` : ''}</td>
        <td>\${fmtDate(r.res_date)}</td>
        <td style="white-space:nowrap">\${fmtTime(r.time_start)} – \${fmtTime(r.time_end)}</td>
        <td style="max-width:160px;white-space:normal;font-size:.8rem">\${r.purpose || '—'}</td>
        <td><span class="badge-pill \${r.status.toLowerCase()}">\${r.status}</span></td>
        <td><div class="action-btns">
          \${r.status === 'Pending' ? `
            <button class="action-btn" onclick="actReservation(\${r.id},'approve')">
              <svg viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg>Approve
            </button>
            <button class="action-btn reject" onclick="actReservation(\${r.id},'reject')">
              <svg viewBox="0 0 24 24"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>Reject
            </button>` : `<span style="font-size:.75rem;color:var(--slate-400)">\${r.status}</span>`}
          <button class="action-btn" onclick="deleteReservation(\${r.id},'\${r.res_id}')">
            <i class="fa-solid fa-trash"></i>
          </button>
        </div></td>
      </tr>`).join('');
  }

  document.getElementById('resSearch')?.addEventListener('input', e =>
    loadReservations(e.target.value, currentResFilter));
  document.getElementById('resStatusFilter')?.addEventListener('change', e =>
    loadReservations(document.getElementById('resSearch')?.value || '', e.target.value));

  // Filter buttons for modern UI
  let currentResFilter = '';
  document.querySelectorAll('.filter-btn').forEach(btn => {
    btn.addEventListener('click', function() {
      document.querySelectorAll('.filter-btn').forEach(b => b.removeAttribute('data-active'));
      this.setAttribute('data-active', 'true');
      currentResFilter = this.dataset.filter === 'all' ? '' : this.dataset.filter;
      loadReservations(document.getElementById('resSearch')?.value || '', currentResFilter);
    });
  });

  // Load and populate room status grid
  async function populateRoomStatusGrid() {
    const grid = document.getElementById('room-grid-approve');
    if (!grid) return;
    
    const data = await api.get(API.rooms);
    if (!data.success || !data.rooms) return;
    
    grid.innerHTML = data.rooms.map(r => {
      const status = r.status.toLowerCase();
      const statusClass = status === 'occupied' ? 'occupied' : status === 'available' ? 'available' : 'maintenance';
      return `<div class="room-item \${statusClass}" title="\${r.room_id}: \${r.room_name} (\${r.status})">\${r.room_id}</div>`;
    }).join('');
  }

  async function updateWeeklyStats() {
    const data = await api.get(API.reservations);
    if (!data.success || !data.reservations) return;
    
    const roomData = await api.get(API.rooms);
    if (!roomData.success) return;
    
    const today = new Date();
    const weekStart = new Date(today);
    weekStart.setDate(today.getDate() - today.getDay());
    const weekEnd = new Date(weekStart);
    weekEnd.setDate(weekStart.getDate() + 6);
    
    let bookedRooms = 0;
    let pending = 0;
    let rejected = 0;
    
    data.reservations.forEach(r => {
      if (r.status === 'Pending') pending++;
      if (r.status === 'Rejected') rejected++;
      
      const resDate = new Date(r.res_date);
      if (r.status === 'Approved' && resDate >= weekStart && resDate <= weekEnd) {
        bookedRooms++;
      }
    });
    
    const s = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
    s('weekly-booked', bookedRooms);
    s('weekly-pending', pending);
    s('weekly-rejected', rejected);
    s('weekly-total', roomData.rooms.length);
  }

  const tabEl = document.querySelector('[data-tab="reservations"]');
  if (tabEl) {
    tabEl.addEventListener('click', () => {
      setTimeout(() => {
        populateRoomStatusGrid();
        updateWeeklyStats();
      }, 100);
    });
  }

  window.actReservation = async function(id, action) {
    let note = '';
    if (action === 'reject') {
      const input = prompt('Optional: Add a rejection note (press OK to confirm, Cancel to abort):');
      if (input === null) return;
      note = input;
    }
    const data = await api.patch(API.reservations, { id, action, admin_note: note });
    if (data.success) { toast(data.message); loadReservations(); loadRooms(); populateRoomStatusGrid(); updateWeeklyStats(); }
    else toast(data.message, 'error');
  };

  window.deleteReservation = async function(id, code) {
    const ok = await confirmDialog(`Delete reservation "\${code}"?`);
    if (!ok) return;
    const data = await api.del(API.reservations, { id });
    if (data.success) { toast(data.message, 'warning'); loadReservations(); populateRoomStatusGrid(); updateWeeklyStats(); }
    else toast(data.message, 'error');
  }; 

  loadUsers();
  loadRooms();
  loadEquipment();
  loadReservations();
  populateRoomStatusGrid();
  updateWeeklyStats();
})();

/* PROFILE + CHANGE PASSWORD */
(function initProfile() {
  if (!document.getElementById('tab-profile')) return;

  async function loadProfile() {
    const data = await api.get(API.profile);
    if (!data.success) return;
    const u = data.user;
    const s = (id, v) => { const el = document.getElementById(id); if (el) el.value = v || ''; };
    s('profileFullName', u.full_name);
    s('profileEmail',    u.email);
    s('profileUsername', u.username);
    s('profileRole',     u.role);
    const created = document.getElementById('profileCreated');
    if (created) created.textContent = fmtDate(u.created_at);
    const av = document.getElementById('profileAvatarDisplay');
    if (av) av.textContent = u.full_name.split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase();
  }

  async function loadRecentActivities(limit = 10) {
    const data = await api.get(API.profile + '?view=activities&limit=' + limit);
    if (!data.success) return;
    
    const activities = data.activities || [];
    const listEl = document.getElementById('profileActivityList');
    if (!listEl) return;
EOT;

$content = preg_replace('#/\* RESERVATION APPROVAL \*/.*?if \(!activities\.length\) \{#s', $new_block . "\n\n    if (!activities.length) {", $content);

file_put_contents($file, $content);
echo "Fixed";
?>