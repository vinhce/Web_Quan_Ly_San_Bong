// Quản lý Ghép kèo (Matchmaking)
let adminMatchmakingCache = [];

function formatAdminDateVN(raw) {
  const s = String(raw || '').trim();
  if (!s) return '';
  const m = s.match(/^(\d{4})-(\d{2})-(\d{2})/);
  return m ? `${m[3]}/${m[2]}/${m[1]}` : s;
}

async function loadMatchmakingAdmin() {
  const tbody = document.getElementById('admin-matchmaking-tbody');
  if (!tbody) return;
  const status = document.getElementById('mm-admin-status-filter')?.value || 'all';
  const r = await adminFetchJson(`../api/admin.php?action=get_matchmaking_admin&status=${encodeURIComponent(status)}`);
  if (!r.ok || !Array.isArray(r.data)) {
    tbody.innerHTML = `<tr><td colspan="7" class="py-4 text-center text-red-500 font-semibold">${escapeSearchHTML(r.message || 'Không thể tải danh sách tin ghép kèo.')}</td></tr>`;
    return;
  }

  adminMatchmakingCache = r.data;
  if (r.data.length === 0) {
    tbody.innerHTML = '<tr><td colspan="7" class="py-6 text-center text-[#94A3B8]">Không có tin tìm đối / ghép kèo nào.</td></tr>';
    return;
  }

  const stMap = {
    open: '<span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-700 font-bold text-[10px]">Đang mở</span>',
    matched: '<span class="px-2 py-0.5 rounded bg-sky-100 text-sky-700 font-bold text-[10px]">Đã ghép kèo</span>',
    closed: '<span class="px-2 py-0.5 rounded bg-slate-100 text-slate-600 font-bold text-[10px]">Đã đóng</span>'
  };

  tbody.innerHTML = r.data.map(m => {
    const code = m.post_code || m.postCode || '';
    const codeAttr = escapeJsAttr(code);
    const st = m.status || 'open';
    let actions = '';
    if (st === 'open') {
      actions = `<div class="inline-flex items-center gap-1.5">
        <button type="button" onclick="moderateMatchmaking('${codeAttr}', 'close')" class="px-2.5 py-1 rounded bg-slate-700 hover:bg-slate-800 text-white font-bold text-[11px] cursor-pointer">🔒 Đóng kèo</button>
      </div>`;
    } else if (st === 'closed') {
      actions = `<button type="button" onclick="moderateMatchmaking('${codeAttr}', 'open')" class="px-2.5 py-1 rounded bg-sky-600 hover:bg-sky-700 text-white font-bold text-[11px] cursor-pointer">🔓 Mở lại</button>`;
    } else if (st === 'matched') {
      actions = `<div class="inline-flex items-center gap-1.5">
        <span class="text-[11px] text-[#64748B]">Đã khóa kèo</span>
        <button type="button" onclick="moderateMatchmaking('${codeAttr}', 'close')" class="px-2 py-1 rounded bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-300 font-bold text-[11px] cursor-pointer">🔒 Đóng kèo</button>
      </div>`;
    } else {
      actions = '<span class="text-[11px] text-[#64748B]">Đã khóa kèo</span>';
    }

    return `<tr class="hover:bg-slate-50/70">
      <td class="py-2.5 pr-3 font-mono font-bold text-[#0F172A]">${escapeSearchHTML(code)}</td>
      <td class="py-2.5 pr-3">
        <div class="font-bold text-[#0F172A]">${escapeSearchHTML(m.team_name || '')}</div>
        <div class="text-[11px] text-[#64748B]">Đội trưởng: ${escapeSearchHTML(m.contact_name || '')}</div>
      </td>
      <td class="py-2.5 pr-3 font-mono text-[#475569]">${escapeSearchHTML(m.contact_phone || '')}</td>
      <td class="py-2.5 pr-3">
        <div class="font-bold text-[#0F172A]">${escapeSearchHTML(formatAdminDateVN(m.match_date || ''))} · ${escapeSearchHTML(m.slot_time || '')}</div>
        <div class="text-[11px] text-[#64748B]">Sân ${escapeSearchHTML(String(m.pitch_type || ''))} người ${m.pitch_name ? '· ' + escapeSearchHTML(m.pitch_name) : ''}</div>
      </td>
      <td class="py-2.5 pr-3">
        <div class="font-semibold text-[#0F172A]">${escapeSearchHTML(m.skill_level || 'Giao hữu')}</div>
        <div class="text-[11px] text-[#64748B]">${escapeSearchHTML(m.bet_rule || '50-50')}</div>
        ${m.note ? `<div class="text-[10px] text-slate-400 italic max-w-[180px] truncate" title="${escapeSearchHTML(m.note)}">${escapeSearchHTML(m.note)}</div>` : ''}
      </td>
      <td class="py-2.5 pr-3">${stMap[st] || escapeSearchHTML(st)}</td>
      <td class="py-2.5 text-right">${actions}</td>
    </tr>`;
  }).join('');
}
window.loadMatchmakingAdmin = loadMatchmakingAdmin;

async function moderateMatchmaking(postCode, decision) {
  if (decision === 'close') {
    const ok = await showAdminConfirm({
      title: 'Đóng tin tìm đối',
      message: `Xác nhận đóng tin ghép kèo #${postCode}?`,
      confirmText: 'Đóng tin',
      cancelText: 'Quay lại',
      danger: false
    });
    if (!ok) return;
  }

  const r = await adminFetchJson('../api/admin.php?action=moderate_matchmaking', {
    method: 'POST',
    body: JSON.stringify({ post_code: postCode, decision })
  });
  if (!r.ok) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Không thể cập nhật tin tìm đối!', 'error', 4000);
    return;
  }
  if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || `✓ Đã cập nhật tin #${postCode}`, 'success', 3000);
  await loadMatchmakingAdmin();
}
window.moderateMatchmaking = moderateMatchmaking;
