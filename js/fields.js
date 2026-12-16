
let currentPitches = [];
let selectedFilterDate = '';
let selectedFilterTimeBand = 'all';

const isFieldsTruthy = (val) => (
  window.SanBongApp?.isTruthyFlag
    ? window.SanBongApp.isTruthyFlag(val)
    : (val === true || Number(val) === 1 || (typeof val === 'string' && val.trim().toLowerCase() === 'true'))
);

async function refreshFieldsAvailability() {
  const app = window.SanBongApp;
  const getRel = app?.getRelativePath ? app.getRelativePath : (p => '/' + String(p || '').replace(/^\/+/, ''));
  try {
    const qs = new URLSearchParams();
    if (selectedFilterDate) {
      qs.set('available_on', selectedFilterDate);
      qs.set('time_band', selectedFilterTimeBand || 'all');
    }
    const url = getRel('api/pitches.php' + (qs.toString() ? `?${qs.toString()}` : ''));
    const res = await fetch(url, { cache: 'no-store' });
    const json = await res.json().catch(() => null);
    if (res.ok && json?.success && Array.isArray(json.data?.pitches)) {
      currentPitches = json.data.pitches;
      renderPitches();
      return true;
    }
  } catch (err) {
    console.warn('Revalidate availability fields lỗi:', err.message);
  }
  return false;
}

function initFieldsPage() {
  const app = window.SanBongApp;
  const db = window.SanBongDB || app?.SanBongDB;

  currentPitches = (db?.getPitches && db.getPitches().length > 0)
    ? db.getPitches()
    : (window.SanBongData?.DEFAULT_PITCHES || []);

  const urlParams = new URLSearchParams(window.location.search);
  const typeParam = urlParams.get('type');
  selectedFilterDate = (urlParams.get('date') || '').trim();
  const timeParam = (urlParams.get('time') || urlParams.get('time_band') || 'all').trim();
  selectedFilterTimeBand = ['all', 'morning', 'afternoon', 'peak', 'evening'].includes(timeParam) ? timeParam : 'all';

  const dateFilterEl = document.getElementById('fields-filter-date');
  const timeFilterEl = document.getElementById('fields-filter-time');
  const today = app?.getLocalTodayISO ? app.getLocalTodayISO() : new Date().toISOString().split('T')[0];
  if (dateFilterEl) {
    dateFilterEl.min = today;
    if (selectedFilterDate) dateFilterEl.value = selectedFilterDate;
  }
  if (timeFilterEl) {
    timeFilterEl.value = selectedFilterTimeBand;
  }

  if (typeParam && ['5', '7', '11'].includes(String(typeParam))) {
    const radio = document.querySelector('input[name="filter-type"][value="' + typeParam + '"]');
    if (radio) radio.checked = true;
  }

  renderPitches();
  setupEventListeners();

  if (!window._fieldsDataSyncedBound) {
    window._fieldsDataSyncedBound = true;
    window.addEventListener('sb-data-synced', () => {
      if (selectedFilterDate) {
        refreshFieldsAvailability();
      } else if (db?.getPitches) {
        currentPitches = db.getPitches();
        renderPitches();
      }
    });
  }

  if (selectedFilterDate) {
    refreshFieldsAvailability();
  } else if (app?.SanBongAPI?.getPitches) {
    app.SanBongAPI.getPitches()
      .then(pitches => {
        if (Array.isArray(pitches) && pitches.length > 0 && !selectedFilterDate) {
          currentPitches = pitches;
          renderPitches();
        }
      })
      .catch(err => {
        console.warn('Revalidate fields ngầm:', err.message);
      });
  }
}

if (document.readyState === 'complete') {
  initFieldsPage();
} else {
  document.addEventListener('DOMContentLoaded', initFieldsPage);
}

function syncFieldsBreadcrumb(typeVal) {
  const renderBc = window.SanBongUI?.renderBreadcrumb || window.SanBongApp?.renderBreadcrumb;
  if (typeof renderBc !== 'function') return;
  const cleanType = ['5', '7', '11'].includes(String(typeVal || '')) ? String(typeVal) : '';
  if (cleanType) {
    renderBc([
      { label: 'Trang chủ', url: '/' },
      { label: 'Danh sách sân', url: '/fields' },
      { label: `Sân ${cleanType} người`, url: null }
    ]);
  } else {
    renderBc([
      { label: 'Trang chủ', url: '/' },
      { label: 'Danh sách sân', url: null }
    ]);
  }
}

function syncFieldsTypeQuery(typeVal) {
  if (typeof window === 'undefined' || !window.history || typeof window.history.replaceState !== 'function') return;
  try {
    const url = new URL(window.location.href);
    if (['5', '7', '11'].includes(String(typeVal || ''))) {
      url.searchParams.set('type', String(typeVal));
    } else {
      url.searchParams.delete('type');
    }
    window.history.replaceState(null, '', url.pathname + url.search + url.hash);
  } catch (e) {}
}

function renderPitches() {
  const isTest = (p) => (
    window.SanBongApp?.isTestPitch
      ? window.SanBongApp.isTestPitch(p)
      : (/\[\s*TEST\s*\]/i.test(String(p?.name || '')) || /(?:^|[-_])(?:QAV\d*|TEST\d*)(?:$|[-_])/i.test(String(p?.id || '')))
  );
  const visibleBase = currentPitches.filter(p => p.status !== 'Ẩn' && !isTest(p));
  const setCountTxt = (id, label) => { const el = document.getElementById(id); if (el) el.textContent = label; };
  setCountTxt('filter-count-all', `Tất cả sân (${visibleBase.length} sân)`);
  setCountTxt('filter-count-5', `Sân 5 người (${visibleBase.filter(p => Number(p.type) === 5).length} sân)`);
  setCountTxt('filter-count-7', `Sân 7 người (${visibleBase.filter(p => Number(p.type) === 7).length} sân)`);
  setCountTxt('filter-count-11', `Sân 11 người (${visibleBase.filter(p => Number(p.type) === 11).length} sân)`);

  const typeVal = document.querySelector('input[name="filter-type"]:checked')?.value || 'all';
  syncFieldsBreadcrumb(typeVal);
  const activeOnly = document.getElementById('filter-active-only')?.checked;
  const maxPrice = Number(document.getElementById('price-range')?.value) || 1500000;
  const sortVal = document.getElementById('sort-select')?.value || 'default';

  let list = visibleBase.filter(p => {
    if (typeVal !== 'all' && String(p.type) !== String(typeVal)) return false;

    if (activeOnly && (p.status !== 'Hoạt động' || isFieldsTruthy(p.inMaintenance))) return false;
    if (p.basePrice > maxPrice) return false;
    if (selectedFilterDate && p.availableSlotCount !== undefined && Number(p.availableSlotCount) <= 0) return false;
    return true;
  });

  if (sortVal === 'price-asc') {
    list.sort((a, b) => a.basePrice - b.basePrice);
  } else if (sortVal === 'price-desc') {
    list.sort((a, b) => b.basePrice - a.basePrice);
  }

  const grid = document.getElementById('pitches-grid');
  const empty = document.getElementById('no-pitches-state');
  if (!grid) return;

  if (list.length === 0) {
    grid.innerHTML = '';
    if (empty) empty.classList.remove('hidden');
    return;
  } else {
    if (empty) empty.classList.add('hidden');
  }

  const app = window.SanBongApp;
  const esc = (s) => (app?.escapeHTML ? app.escapeHTML(s) : String(s ?? '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m])));
  const buildBookingHref = (pitchId, pitchType) => {
    const p = `booking?pitchId=${encodeURIComponent(pitchId)}${pitchType ? '&type=' + encodeURIComponent(pitchType) : ''}${selectedFilterDate ? '&date=' + encodeURIComponent(selectedFilterDate) : ''}`;
    return app?.getRelativePath ? app.getRelativePath(p) : `/${p}`;
  };

  grid.innerHTML = list.map(p => {
    const safeId = esc(p.id);
    const isMaint = p.status === 'Bảo trì' || isFieldsTruthy(p.inMaintenance);
    const ratingText = Number(p.reviewCount || 0) > 0
      ? `<span class="text-[#F59E0B]">★</span> ${Number(p.rating || 0).toFixed(1)} (${Number(p.reviewCount)})`
      : 'Chưa có đánh giá';
    const allPastToday = app?.areAllSlotsPastToday
      ? app.areAllSlotsPastToday(app?.SanBongDB?.getTimeSlots?.())
      : false;
    const hasTodayCounts = p.todayFreeSlots !== undefined && p.todayFreeSlots !== null;
    const freeSlots = hasTodayCounts ? Math.max(0, Number(p.todayFreeSlots) || 0) : null;
    const heldSlots = hasTodayCounts ? Math.max(0, Number(p.todayHeldSlots) || 0) : 0;
    let availBadgeCls = 'bg-[#DCFCE7] text-[#166534]';
    let availBadgeText = 'Sẵn sàng nhận lịch hôm nay';
    if (isMaint) {
      availBadgeCls = 'bg-[#FEE2E2] text-[#B91C1C]';
      availBadgeText = '🛠️ Bảo trì';
    } else if (selectedFilterDate && p.availableSlotCount !== undefined) {
      availBadgeCls = 'bg-[#DCFCE7] text-[#166534]';
      availBadgeText = `Còn ${Number(p.availableSlotCount)} ca trống (${window.SanBongApp?.formatDateVN ? window.SanBongApp.formatDateVN(selectedFilterDate) : selectedFilterDate})`;
    } else if (allPastToday) {
      availBadgeCls = 'bg-amber-100 text-amber-800';
      availBadgeText = '🕒 Hết ca hôm nay · Mở đặt ngày mai';
    } else if (hasTodayCounts) {
      if (freeSlots > 0) {
        availBadgeCls = 'bg-[#DCFCE7] text-[#166534]';
        availBadgeText = heldSlots > 0
          ? `Còn ${freeSlots} ca trống hôm nay · ${heldSlots} đang giữ chỗ`
          : `Còn ${freeSlots} ca trống hôm nay`;
      } else if (heldSlots > 0) {
        availBadgeCls = 'bg-[#FEF3C7] text-[#B45309] border border-[#F59E0B]/40';
        availBadgeText = `⏳ Đang giữ chỗ (${heldSlots} ca)`;
      } else {
        availBadgeCls = 'bg-slate-200 text-slate-700';
        availBadgeText = '🔒 Đã cọc kín hôm nay';
      }
    }
    return `
      <div class="ui-card overflow-hidden flex flex-col hover:shadow-lg transition-all border-[#E2E8F0]">
        <button type="button" class="relative w-full text-left cursor-pointer overflow-hidden block border-0 p-0 bg-transparent" data-pitch-id="${safeId}" onclick="openPitchDetail(this.getAttribute('data-pitch-id'))" aria-label="Xem chi tiết sân ${esc(p.name)}">
          ${app?.renderPitchSVG ? app.renderPitchSVG(p.variant || 'standard', 'h-48') : ''}
          <div class="absolute top-3 left-3 flex gap-1.5">
            <span class="px-3 py-1 rounded-full text-xs font-bold bg-white text-[#0F172A] shadow-sm">${esc(p.typeName)}</span>
            ${p.id === 'P11-ALL' ? '<span class="px-2.5 py-1 rounded-full text-xs font-bold bg-[#DBEAFE] text-[#2563EB] shadow-sm">Ghép 7-A + 7-B</span>' : ''}
          </div>
          <div class="absolute top-3 right-3">
            ${app?.statusPill ? app.statusPill(p.status) : `<span>${esc(p.status)}</span>`}
          </div>
          <div class="absolute bottom-3 left-3 right-3 flex">
            <span class="px-2.5 py-1 rounded-full text-[11px] sm:text-xs font-bold ${availBadgeCls} shadow-sm leading-snug max-w-full truncate">
              ${esc(availBadgeText)}
            </span>
          </div>
        </button>

        <div class="p-5 flex-1 flex flex-col justify-between space-y-4">
          <div>
            <div class="flex items-start justify-between gap-2.5 flex-wrap sm:flex-nowrap mb-1.5">
              <h3 class="font-heading font-bold text-lg text-[#0F172A] min-w-0 leading-snug">
                <button type="button" class="text-left bg-transparent border-0 p-0 font-bold text-inherit cursor-pointer hover:text-[#16A34A]" data-pitch-id="${safeId}" onclick="openPitchDetail(this.getAttribute('data-pitch-id'))">${esc(p.name)}</button>
              </h3>
              <div class="flex items-center gap-1 text-xs font-bold shrink-0 whitespace-nowrap mt-0.5 ${Number(p.reviewCount || 0) > 0 ? 'text-[#0F172A]' : 'text-[#64748B] font-medium'}">
                ${ratingText}
              </div>
            </div>
            <div class="text-xs text-[#64748B] mb-2">${esc(p.size)} · ${esc(p.grass)}</div>
            <div class="flex items-baseline gap-2 flex-wrap">
              <span class="text-base font-extrabold text-[#16A34A]">${app?.formatVND ? app.formatVND(p.basePrice) : esc(p.basePrice) + 'đ'}/ca 2h</span>
              <span class="text-xs text-[#64748B]">Đồng giá mọi khung giờ</span>
            </div>
          </div>

          <div class="pt-3 border-t border-[#F1F5F9] flex items-center gap-2">
            <button type="button" data-pitch-id="${safeId}" onclick="openPitchDetail(this.getAttribute('data-pitch-id'))" class="btn-base btn-secondary flex-1 !px-3 whitespace-nowrap justify-center text-xs font-bold">
              Chi tiết sân
            </button>
            ${isMaint ? `
              <button type="button" class="btn-base btn-disabled flex-1 !px-3 whitespace-nowrap justify-center text-xs font-bold opacity-50 cursor-not-allowed" disabled>
                Đang bảo trì
              </button>
            ` : `
              <a href="${buildBookingHref(p.id, p.type)}" class="btn-base btn-primary flex-1 !px-3 whitespace-nowrap justify-center text-xs font-bold text-center">
                Đặt sân này
              </a>
            `}
          </div>
        </div>
      </div>
    `;
  }).join('');
}

function setupEventListeners() {
  document.querySelectorAll('input[name="filter-type"]').forEach(r => {
    if (!r._bound) {
      r._bound = true;
      r.addEventListener('change', () => {
        syncFieldsTypeQuery(r.value);
        renderPitches();
      });
    }
  });
  const activeCheck = document.getElementById('filter-active-only');
  if (activeCheck && !activeCheck._bound) {
    activeCheck._bound = true;
    activeCheck.addEventListener('change', renderPitches);
  }
  const sortSel = document.getElementById('sort-select');
  if (sortSel && !sortSel._bound) {
    sortSel._bound = true;
    sortSel.addEventListener('change', renderPitches);
  }

  const dateFilterEl = document.getElementById('fields-filter-date');
  if (dateFilterEl && !dateFilterEl._bound) {
    dateFilterEl._bound = true;
    dateFilterEl.addEventListener('change', (e) => {
      selectedFilterDate = (e.target.value || '').trim();
      if (selectedFilterDate) {
        refreshFieldsAvailability();
      } else {
        const db = window.SanBongDB || window.SanBongApp?.SanBongDB;
        if (db?.getPitches) currentPitches = db.getPitches();
        renderPitches();
      }
    });
  }
  const timeFilterEl = document.getElementById('fields-filter-time');
  if (timeFilterEl && !timeFilterEl._bound) {
    timeFilterEl._bound = true;
    timeFilterEl.addEventListener('change', (e) => {
      selectedFilterTimeBand = e.target.value || 'all';
      if (!selectedFilterDate && dateFilterEl) {
        const todayISO = window.SanBongApp?.getLocalTodayISO ? window.SanBongApp.getLocalTodayISO() : new Date().toISOString().split('T')[0];
        selectedFilterDate = todayISO;
        dateFilterEl.value = todayISO;
      }
      if (selectedFilterDate) {
        refreshFieldsAvailability();
      } else {
        renderPitches();
      }
    });
  }

  const priceRange = document.getElementById('price-range');
  const priceLabel = document.getElementById('price-val-label');
  if (priceRange && priceLabel && !priceRange._bound) {
    priceRange._bound = true;
    priceRange.addEventListener('input', (e) => {
      priceLabel.textContent = (window.SanBongApp?.formatVND ? window.SanBongApp.formatVND(e.target.value) : e.target.value) + '/ca 2h';
      renderPitches();
    });
  }

  const resetBtn = document.getElementById('reset-filter-btn');
  if (resetBtn && !resetBtn._bound) {
    resetBtn._bound = true;
    resetBtn.addEventListener('click', () => {
      const defaultRadio = document.querySelector('input[name="filter-type"][value="all"]');
      if (defaultRadio) defaultRadio.checked = true;
      if (activeCheck) activeCheck.checked = true;
      if (priceRange) priceRange.value = 1500000;
      if (priceLabel) priceLabel.textContent = '1.500.000đ/ca 2h';
      if (sortSel) sortSel.value = 'default';
      selectedFilterDate = '';
      selectedFilterTimeBand = 'all';
      if (dateFilterEl) dateFilterEl.value = '';
      if (timeFilterEl) timeFilterEl.value = 'all';
      const db = window.SanBongDB || window.SanBongApp?.SanBongDB;
      if (db?.getPitches) currentPitches = db.getPitches();
      syncFieldsTypeQuery('all');
      renderPitches();
    });
  }
}

function openPitchDetail(pitchId) {
  const db = window.SanBongApp?.SanBongDB || window.SanBongDB;
  const pitch = db?.getPitchById ? db.getPitchById(pitchId) : currentPitches.find(x => x.id === pitchId);
  if (!pitch) return;

  const modal = document.getElementById('pitch-detail-modal');
  const content = document.getElementById('modal-content');
  if (!modal || !content) return;

  const app = window.SanBongApp;
  const esc = (s) => (app?.escapeHTML ? app.escapeHTML(s) : String(s ?? '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m])));
  const isMaint = pitch.status === 'Bảo trì' || isFieldsTruthy(pitch.inMaintenance);
  const rawBookingPath = `booking?pitchId=${encodeURIComponent(pitch.id)}${pitch.type ? '&type=' + encodeURIComponent(pitch.type) : ''}${selectedFilterDate ? '&date=' + encodeURIComponent(selectedFilterDate) : ''}`;
  const bookingHref = app?.getRelativePath ? app.getRelativePath(rawBookingPath) : `/${rawBookingPath}`;

  content.innerHTML = `
    <div class="flex items-start justify-between">
      <div>
        <div class="flex items-center gap-2 mb-1">
          <span class="px-2.5 py-0.5 rounded-full text-xs font-bold bg-[#DCFCE7] text-[#16A34A]">${esc(pitch.typeName)}</span>
          ${app?.statusPill ? app.statusPill(pitch.status) : `<span>${esc(pitch.status)}</span>`}
        </div>
        <h2 class="font-heading font-extrabold text-2xl text-[#0F172A]">${esc(pitch.name)}</h2>
        <div class="text-xs text-[#64748B] mt-0.5">${esc(pitch.size)} · ${esc(pitch.description || pitch.grass)}</div>
      </div>
      <button type="button" aria-label="Đóng" onclick="closeModal()" class="w-8 h-8 rounded-full bg-slate-100 hover:bg-slate-200 flex items-center justify-center text-slate-600 font-bold">✕</button>
    </div>

    <div class="rounded-xl overflow-hidden border border-[#E2E8F0]">
      ${app?.renderPitchSVG ? app.renderPitchSVG(pitch.variant || 'standard', 'h-48') : ''}
    </div>

    <div class="grid grid-cols-2 gap-4">
      <div class="p-3.5 rounded-xl bg-[#F8FAFC] border border-[#E2E8F0]">
        <div class="text-xs text-[#64748B]">Mặt cỏ thi đấu</div>
        <div class="text-xs font-bold text-[#0F172A] mt-1">${esc(pitch.grass)}</div>
      </div>
      <div class="p-3.5 rounded-xl bg-[#F8FAFC] border border-[#E2E8F0]">
        <div class="text-xs text-[#64748B]">Bảng giá theo ca (2 tiếng)</div>
        <div class="text-xs font-bold text-[#16A34A] mt-1">
          ${!pitch.peakPrice || Number(pitch.peakPrice) === Number(pitch.basePrice)
            ? `Đồng giá mọi khung giờ (05:30-22:30): ${app?.formatVND ? app.formatVND(pitch.basePrice) : esc(pitch.basePrice)}/ca 2h<br><span class="text-[#64748B] font-medium">Không phụ thu cao điểm &amp; cuối tuần</span>`
            : `Thường (05:30-16:30): ${app?.formatVND ? app.formatVND(pitch.basePrice) : esc(pitch.basePrice)}/ca 2h<br>Chiều tối (16:30-20:30): ${app?.formatVND ? app.formatVND(pitch.peakPrice) : esc(pitch.peakPrice)}/ca 2h`}
        </div>
      </div>
    </div>

    <div>
      <h3 class="font-heading font-bold text-sm text-[#0F172A] mb-2.5">Tiện ích tại sân</h3>
      <div class="grid grid-cols-2 gap-2 text-xs">
        ${(pitch.amenities || []).map(a => `
          <div class="p-2.5 rounded-lg bg-[#F8FAFC] border border-[#E2E8F0] flex items-center gap-2">
            <span class="w-4 h-4 rounded-full bg-[#DCFCE7] text-[#16A34A] flex items-center justify-center font-bold text-[10px]">✓</span>
            <span class="text-[#334155] font-medium">${esc(a)}</span>
          </div>
        `).join('')}
      </div>
    </div>

    <div class="pt-4 border-t border-[#E2E8F0] flex items-center justify-end gap-3">
      <button type="button" onclick="closeModal()" class="btn-base btn-secondary text-xs">Đóng</button>
      ${isMaint ? `
        <button type="button" class="btn-base btn-disabled text-xs opacity-50 cursor-not-allowed" disabled>Sân đang bảo dưỡng</button>
      ` : `
        <a href="${bookingHref}" class="btn-base btn-primary text-xs">
          Tiến hành chọn giờ & Đặt sân ngay
        </a>
      `}
    </div>
  `;

  modal.classList.remove('hidden');
  modal.classList.add('flex');
}

function closeModal() {
  const modal = document.getElementById('pitch-detail-modal');
  if (modal) {
    modal.classList.add('hidden');
    modal.classList.remove('flex');
  }
}
