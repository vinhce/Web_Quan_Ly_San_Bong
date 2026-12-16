
document.addEventListener('DOMContentLoaded', async () => {
  const urlParams = new URLSearchParams(window.location.search);
  const pitchId = urlParams.get('pitchId') || urlParams.get('id') || 'P5-A';

  let pitch = null;
  if (window.SanBongApp?.SanBongAPI) {
    try {
      const pitches = await window.SanBongApp.SanBongAPI.getPitches();
      pitch = pitches.find(p => p.id === pitchId) || pitches[0];
    } catch (e) {
      pitch = window.SanBongApp?.SanBongDB?.getPitchById(pitchId);
    }
  } else {
    pitch = window.SanBongApp?.SanBongDB?.getPitchById(pitchId);
  }

  if (!pitch && window.SanBongApp?.SanBongDB) {
    const all = window.SanBongApp.SanBongDB.getPitches();
    pitch = all[0];
  }

  if (!pitch) return;

  document.title = `${pitch.name} – Chi Tiết Sân Tiêu Chuẩn FIFA | Sân Bóng Pro`;
  const activeType = ['5', '7', '11'].includes(String(urlParams.get('type') || ''))
    ? String(urlParams.get('type'))
    : (['5', '7', '11'].includes(String(pitch.type || '')) ? String(pitch.type) : '');
  const renderBc = window.SanBongUI?.renderBreadcrumb || window.SanBongApp?.renderBreadcrumb;
  if (typeof renderBc === 'function') {
    renderBc([
      { label: 'Trang chủ', url: '/' },
      { label: 'Danh sách sân', url: activeType ? `/fields?type=${encodeURIComponent(activeType)}` : '/fields' },
      { label: pitch.name, url: null, id: 'breadcrumb-pitch-name' }
    ]);
  } else {
    const breadcrumbName = document.getElementById('breadcrumb-pitch-name');
    if (breadcrumbName) breadcrumbName.textContent = pitch.name;
  }

  const svgContainer = document.getElementById('detail-pitch-svg');
  if (svgContainer && window.SanBongApp) {
    svgContainer.innerHTML = window.SanBongApp.renderPitchSVG(pitch.variant || 'standard', 'w-full h-full');
  }

  const titleEl = document.getElementById('detail-pitch-title');
  if (titleEl) titleEl.textContent = pitch.name;

  const descEl = document.getElementById('detail-pitch-desc');
  if (descEl) descEl.textContent = pitch.description || pitch.grass;

  const typeBadge = document.getElementById('detail-type-badge');
  if (typeBadge) typeBadge.textContent = pitch.typeName;

  const statusPillContainer = document.getElementById('detail-status-pill');
  if (statusPillContainer && window.SanBongApp) {
    statusPillContainer.innerHTML = window.SanBongApp.statusPill(pitch.status);
  }

  const priceBaseEl = document.getElementById('detail-price-base');
  if (priceBaseEl && window.SanBongApp) {
    priceBaseEl.textContent = `${window.SanBongApp.formatVND(pitch.basePrice)}/ca 2h`;
  }

  const pricePeakEl = document.getElementById('detail-price-peak');
  if (pricePeakEl && window.SanBongApp) {
    if (!pitch.peakPrice || Number(pitch.peakPrice) === Number(pitch.basePrice)) {
      pricePeakEl.textContent = 'Không phụ thu cao điểm & cuối tuần';
    } else {
      pricePeakEl.textContent = `${window.SanBongApp.formatVND(pitch.peakPrice)}/ca 2h`;
    }
  }

  const specSize = document.getElementById('detail-spec-size');
  if (specSize) specSize.textContent = pitch.size;

  const specGrass = document.getElementById('detail-spec-grass');
  if (specGrass) specGrass.textContent = pitch.grass;

  const primaryBookBtn = document.getElementById('detail-primary-book-btn');
  if (primaryBookBtn) {
    if (pitch.status === 'Bảo trì') {
      primaryBookBtn.classList.remove('btn-primary');
      primaryBookBtn.classList.add('btn-disabled');
      primaryBookBtn.textContent = 'Sân đang bảo dưỡng cỏ';
      primaryBookBtn.removeAttribute('href');
      primaryBookBtn.setAttribute('disabled', 'true');
    } else {
      const bookingPath = `booking?pitchId=${encodeURIComponent(pitch.id)}${activeType ? '&type=' + encodeURIComponent(activeType) : ''}`;
      primaryBookBtn.href = window.SanBongApp?.getRelativePath ? window.SanBongApp.getRelativePath(bookingPath) : `/${bookingPath}`;
    }
  }

  const esc = (s) => (window.SanBongApp?.escapeHTML ? window.SanBongApp.escapeHTML(s) : String(s ?? '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m])));

  const amenitiesList = document.getElementById('detail-amenities-list');
  if (amenitiesList) {
    const amenities = pitch.amenities || [
      'Đèn LED 400W chống chói',
      'Bãi đỗ ô tô & xe máy an ninh',
      'Nước suối miễn phí',
      'Phòng tắm nóng lạnh riêng',
      'Wifi tốc độ cao',
      'Trọng tài theo yêu cầu'
    ];
    amenitiesList.innerHTML = amenities.map(a => {
      const displayAmenity = /^Trọng tài theo yêu cầu$/i.test(String(a).trim())
        ? 'Thuê trọng tài theo yêu cầu (150k/trận · Miễn phí gói 3 tháng)'
        : a;
      return `
      <div class="flex items-center gap-2.5 p-3 rounded-xl bg-[#F8FAFC] border border-[#E2E8F0]">
        <div class="w-6 h-6 rounded-full bg-[#DCFCE7] text-[#16A34A] flex items-center justify-center shrink-0 text-xs font-bold">✓</div>
        <span class="font-medium text-[#0F172A]">${esc(displayAmenity)}</span>
      </div>
    `;
    }).join('');
  }

  const today = window.SanBongApp?.getLocalTodayISO ? window.SanBongApp.getLocalTodayISO() : new Date().toISOString().split('T')[0];
  const defaultDate = window.SanBongApp?.getDefaultBookingDateISO
    ? window.SanBongApp.getDefaultBookingDateISO(window.SanBongApp?.SanBongDB?.getTimeSlots?.())
    : today;
  const scheduleDateInput = document.getElementById('detail-schedule-date');
  const widgetDateInput = document.getElementById('widget-date');
  const widgetSlotSelect = document.getElementById('widget-slot');

  if (scheduleDateInput) {
    scheduleDateInput.value = defaultDate;
    scheduleDateInput.min = today;
  }
  if (widgetDateInput) {
    widgetDateInput.value = defaultDate;
    widgetDateInput.min = today;
  }

  const syncDetailHoldLabels = () => {
    const sysCfg = window.SanBongApp?.SanBongDB?.getSystemConfig ? window.SanBongApp.SanBongDB.getSystemConfig() : null;
    const holdMins = Math.max(1, Math.min(120, Number(sysCfg?.holdMinutes) || 10));
    const badgeEl = document.getElementById('detail-hold-badge');
    if (badgeEl) badgeEl.textContent = `Giữ chỗ ${holdMins}p`;
    const heroHoldEl = document.getElementById('detail-hero-hold-text');
    if (heroHoldEl) heroHoldEl.textContent = `✓ Giữ chỗ ${holdMins} phút khi chờ QR`;
  };
  syncDetailHoldLabels();
  window.addEventListener('sb-data-synced', syncDetailHoldLabels);

  const isDetailTruthy = (val) => (
    window.SanBongApp?.isTruthyFlag
      ? window.SanBongApp.isTruthyFlag(val)
      : (val === true || Number(val) === 1 || (typeof val === 'string' && val.trim().toLowerCase() === 'true'))
  );

  const formatDetailHoldMMSS = (msLeft) => {
    const sec = Math.max(0, Math.ceil((Number(msLeft) || 0) / 1000));
    const mm = String(Math.floor(sec / 60)).padStart(2, '0');
    const ss = String(sec % 60).padStart(2, '0');
    return `${mm}:${ss}`;
  };

  const computeDetailBookedSig = (entry) => {
    if (!entry || typeof entry !== 'object') return '';
    const list = Array.isArray(entry.bookedList) ? entry.bookedList : [];
    const stableBooked = list.map(b => {
      if (!b || typeof b !== 'object') return String(b || '');
      return {
        pitchId: b.pitchId ?? b.pitch_id ?? '',
        slotId: b.slotId ?? b.slot_id ?? '',
        slotTime: b.slotTime ?? b.slot_time ?? '',
        status: b.status ?? '',
        paymentStatus: b.paymentStatus ?? b.payment_status ?? '',
        slotState: b.slotState ?? '',
        isDeposited: Boolean(b.isDeposited),
        isOwner: Boolean(b.isOwner ?? b.isMine),
        expiresAt: b.expiresAt ?? b.expires_at ?? null,
        code: b.code ?? ''
      };
    });
    return JSON.stringify({
      b: stableBooked,
      m: Array.isArray(entry.maintenanceWindows) ? entry.maintenanceWindows : []
    });
  };

  const computeDetailHoldDeadlineMs = (slot, entry, fetchedAtMs) => {
    if (slot && slot.holdSecondsLeft !== null && slot.holdSecondsLeft !== undefined && !isNaN(Number(slot.holdSecondsLeft))) {
      const baseMs = Number(fetchedAtMs) > 0 ? Number(fetchedAtMs) : Date.now();
      return baseMs + Math.max(0, Number(slot.holdSecondsLeft)) * 1000;
    }
    if (slot && slot.expiresAt) {
      const raw = slot.expiresAt;
      const parsed = typeof raw === 'number'
        ? (raw < 1e12 ? raw * 1000 : raw)
        : Date.parse(String(raw).includes('T') ? String(raw) : String(raw).replace(' ', 'T'));
      if (!isNaN(parsed)) {
        return parsed - (Number(entry?.serverOffsetMs) || 0);
      }
    }
    return 0;
  };

  const bookedCacheByDate = {};
  const bookedFetchedAtByDate = {};
  const bookedSigByDate = {};
  let selectedDetailSlotId = '';
  let latestRenderToken = 0;
  let detailHoldCountdownTimer = null;
  let detailHoldExpiryDebounce = null;
  let detailHoldExpiryFollowup = null;
  let activeDetailDate = defaultDate;

  const scheduleDetailExpiryRefresh = () => {
    const runRefresh = () => {
      if (activeDetailDate) renderSlotsForDate(activeDetailDate, true);
    };
    if (detailHoldExpiryDebounce) clearTimeout(detailHoldExpiryDebounce);
    detailHoldExpiryDebounce = setTimeout(() => {
      detailHoldExpiryDebounce = null;
      runRefresh();
    }, 600);
    if (detailHoldExpiryFollowup) clearTimeout(detailHoldExpiryFollowup);
    detailHoldExpiryFollowup = setTimeout(() => {
      detailHoldExpiryFollowup = null;
      runRefresh();
    }, 5000);
  };

  const tickDetailHoldCountdowns = () => {
    if (document.hidden || document.visibilityState === 'hidden') return;
    const grid = document.getElementById('detail-slots-grid');
    if (!grid) return;
    const els = grid.querySelectorAll('[data-hold-deadline-ms]');
    if (!els || els.length === 0) {
      if (detailHoldCountdownTimer) {
        clearInterval(detailHoldCountdownTimer);
        detailHoldCountdownTimer = null;
      }
      return;
    }
    const nowMs = Date.now();
    let hitZero = false;
    els.forEach(el => {
      const dl = Number(el.getAttribute('data-hold-deadline-ms') || 0);
      if (!dl) return;
      const prefix = el.getAttribute('data-hold-prefix') || '';
      const leftMs = dl - nowMs;
      el.textContent = prefix + formatDetailHoldMMSS(leftMs);
      if (leftMs <= 0 && !el.dataset.expiredTriggered) {
        el.dataset.expiredTriggered = '1';
        hitZero = true;
      }
    });
    if (hitZero) scheduleDetailExpiryRefresh();
  };

  const syncDetailHoldCountdownTicker = () => {
    const grid = document.getElementById('detail-slots-grid');
    const els = grid ? grid.querySelectorAll('[data-hold-deadline-ms]') : [];
    if (!els || els.length === 0) {
      if (detailHoldCountdownTimer) {
        clearInterval(detailHoldCountdownTimer);
        detailHoldCountdownTimer = null;
      }
      return;
    }
    if (!detailHoldCountdownTimer) {
      detailHoldCountdownTimer = setInterval(tickDetailHoldCountdowns, 1000);
    }
  };

  window.goToDetailHoldCheckout = function(code) {
    const cleanCode = String(code || '').trim();
    const target = cleanCode ? `checkout?code=${encodeURIComponent(cleanCode)}` : 'checkout';
    const url = window.SanBongApp?.getRelativePath ? window.SanBongApp.getRelativePath(target) : ('/' + target);
    window.location.href = url;
  };

  window.handleDetailOtherHoldClick = function(btnEl) {
    let leftMs = 0;
    if (btnEl && typeof btnEl.querySelector === 'function') {
      const span = btnEl.querySelector('[data-hold-deadline-ms]');
      const dl = Number(span?.getAttribute('data-hold-deadline-ms') || 0);
      if (dl > 0) leftMs = dl - Date.now();
    }
    const mmss = formatDetailHoldMMSS(leftMs);
    if (window.SanBongApp?.showToast) {
      window.SanBongApp.showToast(`Đang có người giữ chỗ, còn ${mmss}. Thử lại sau hoặc chọn giờ khác.`, 'warning', 3500);
    }
  };

  function applySlotsRender(selectedDate, serverInfo) {
    const slotsGrid = document.getElementById('detail-slots-grid');
    if (!slotsGrid || !window.SanBongApp?.SanBongDB) return;

    const rawSlots = window.SanBongApp.SanBongDB.getSlots(pitch.id, selectedDate);
    const bookedRaw = Array.isArray(serverInfo?.bookedList)
      ? serverInfo.bookedList
      : (Array.isArray(serverInfo?.bookedIds) ? serverInfo.bookedIds : []);
    const maintWins = Array.isArray(serverInfo?.maintenanceWindows) ? serverInfo.maintenanceWindows : [];
    const fetchedAtMs = bookedFetchedAtByDate[selectedDate] || Date.now();

    const curUser = window.SanBongApp?.SanBongDB?.getUser ? window.SanBongApp.SanBongDB.getUser() : null;
    const userPhoneClean = curUser ? String(curUser.phone || curUser.username || '').replace(/[^0-9]/g, '') : '';
    const activeHoldCode = (() => {
      try { return String(sessionStorage.getItem('sb_active_hold_code') || '').trim().toUpperCase(); } catch (e) { return ''; }
    })();
    const myLocalCodes = (() => {
      try {
        const list = JSON.parse(localStorage.getItem('sb_bookings_v1') || '[]');
        return Array.isArray(list) ? list.map(b => b.code) : [];
      } catch (e) { return []; }
    })();

    const slotsWithStatus = rawSlots.map(s => {
      const isPastSlot = window.SanBongApp?.isSlotPast
        ? window.SanBongApp.isSlotPast(s, selectedDate)
        : false;
      if (isPastSlot && s.status !== 'Đang đá') {
        return { ...s, status: 'Đã qua' };
      }
      if (s.status === 'Bảo trì') return s;
      const sStart = String(s.start || s.startTime || (s.time ? s.time.split('-')[0] : '') || '').trim();
      const sEnd = String(s.end || s.endTime || (s.time ? s.time.split('-')[1] : '') || '').trim();
      const hitMaint = maintWins.find(mw => {
        const mwStart = String(mw.start_time || '').slice(0, 5);
        const mwEnd = String(mw.end_time || '').slice(0, 5);
        return (!mwStart && !mwEnd) || (sStart < mwEnd && sEnd > mwStart);
      });
      if (hitMaint) {
        return { ...s, status: 'Bảo trì', maintenanceReason: hitMaint.reason || 'Bảo trì định kỳ' };
      }
      const foundSrv = bookedRaw.find(b => {
        if (!b) return false;
        if (typeof b !== 'object') return String(b) === String(s.id);
        if (String(b.slotId || b.slot_id || '') === String(s.id) || String(b.slotTime || b.slot_time || '') === String(s.time)) {
          return true;
        }
        const bStart = String(b.startTime || b.start_time || (b.slotTime || b.slot_time || '').split('-')[0] || '').trim();
        const bEnd = String(b.endTime || b.end_time || (b.slotTime || b.slot_time || '').split('-')[1] || '').trim();
        return Boolean(sStart && sEnd && bStart && bEnd && sStart < bEnd && sEnd > bStart);
      });
      if (foundSrv) {
        const srvObj = typeof foundSrv === 'object' ? foundSrv : { slotId: String(foundSrv) };
        const bPayStatus = srvObj.paymentStatus || srvObj.payment_status || '';
        const bStatus = srvObj.status || '';
        const bSlotState = String(srvObj.slotState || '').trim().toLowerCase();
        const isDeposited = bSlotState === 'confirmed' ||
          isDetailTruthy(srvObj.isDeposited) ||
          bPayStatus.includes('Đã cọc') ||
          ['Đã cọc 30%', 'Đã cọc 60%', 'Đã cọc', 'Đã thanh toán đủ', 'Đã thanh toán 100%', 'Còn thiếu phần phát sinh'].includes(bPayStatus) ||
          ['Đang đá', 'completed', 'Hoàn thành', 'Đã đá - chưa tất toán'].includes(bStatus);
        const bookingCode = srvObj.code ? String(srvObj.code).trim() : '';
        let isOwner = isDetailTruthy(srvObj.isOwner) || isDetailTruthy(srvObj.isMine);
        if (!isOwner && activeHoldCode && bookingCode && activeHoldCode === bookingCode.toUpperCase()) isOwner = true;
        if (!isOwner && userPhoneClean && srvObj.phone && String(srvObj.phone).replace(/[^0-9]/g, '') === userPhoneClean) isOwner = true;
        if (!isOwner && bookingCode && myLocalCodes.includes(bookingCode) && curUser) isOwner = true;
        return {
          ...s,
          status: bStatus === 'Đang đá' ? 'Đang đá' : 'Đã đặt',
          slotState: bSlotState || (isDeposited ? 'confirmed' : 'held'),
          isDeposited,
          isOwner,
          bookingCode,
          expiresAt: srvObj.expiresAt ?? srvObj.expires_at ?? null,
          holdSecondsLeft: (srvObj.holdSecondsLeft !== undefined && srvObj.holdSecondsLeft !== null)
            ? Math.max(0, Number(srvObj.holdSecondsLeft))
            : null
        };
      }
      return s;
    });

    const curSelObj = slotsWithStatus.find(s => s.id === selectedDetailSlotId);
    if (!curSelObj || curSelObj.status !== 'Trống') {
      selectedDetailSlotId = '';
    }

    slotsGrid.innerHTML = slotsWithStatus.map(s => {
      const isPast = s.status === 'Đã qua';
      const isMaint = s.status === 'Bảo trì';
      const isPlaying = s.status === 'Đang đá';
      const isBooked = s.status === 'Đã đặt' || s.status === 'Khóa' || s.status === 'Đã xác nhận' || s.status === 'Giữ chỗ';
      const isDeposited = Boolean(s.isDeposited);
      const isOwner = Boolean(s.isOwner);
      const isSelected = !isPast && !isMaint && !isPlaying && !isBooked && s.id === selectedDetailSlotId;
      const holdDeadlineMs = (isBooked && !isDeposited) ? computeDetailHoldDeadlineMs(s, serverInfo, fetchedAtMs) : 0;
      const holdCountdownText = holdDeadlineMs > 0 ? formatDetailHoldMMSS(holdDeadlineMs - Date.now()) : '';

      const calc = window.SanBongApp.SanBongDB.calculatePrice(pitch.id, selectedDate, s.id, [], '', 1);
      const displayPrice = calc ? calc.netPitchPrice : (s.isPeak ? pitch.peakPrice : pitch.basePrice);

      let chipCls = 'bg-white border border-[#16A34A] text-[#0F172A] hover:bg-[#DCFCE7]/30 cursor-pointer';
      let statusBadge = '<span class="text-[11px] text-[#16A34A] font-semibold">Còn trống</span>';
      let clickAttr = `data-slot-id="${esc(s.id)}" onclick="selectSlotFromGrid(this.getAttribute('data-slot-id'))"`;
      let isSoftDisabled = false;
      let chipTitle = 'Nhấn để chọn khung giờ này';

      if (isPast) {
        chipCls = 'bg-slate-100 border border-slate-200 text-slate-400 opacity-65 cursor-not-allowed';
        statusBadge = '<span class="text-[11px] font-bold text-slate-400">🕒 Đã qua</span>';
        clickAttr = `onclick="window.SanBongApp?.showToast ? window.SanBongApp.showToast('Khung giờ này đã qua, vui lòng chọn khung giờ khác.', 'warning', 3000) : null"`;
        isSoftDisabled = true;
        chipTitle = 'Khung giờ này đã qua';
      } else if (isMaint) {
        chipCls = 'hatch-slate border border-[#CBD5E1] text-[#475569] cursor-not-allowed';
        statusBadge = '<span class="text-[11px] font-bold text-[#475569]">🛠️ Bảo trì</span>';
        clickAttr = `onclick="window.SanBongApp?.showToast ? window.SanBongApp.showToast('Sân đang bảo trì trong khung giờ này.', 'warning', 3000) : null"`;
        isSoftDisabled = true;
        chipTitle = esc(s.maintenanceReason || 'Sân đang bảo trì trong khung giờ này');
      } else if (isPlaying) {
        chipCls = 'bg-[#DBEAFE] border border-[#2563EB] text-[#2563EB] cursor-not-allowed';
        statusBadge = '<span class="text-[11px] font-bold">Đang đá</span>';
        clickAttr = `onclick="window.SanBongApp?.showToast ? window.SanBongApp.showToast('Khung giờ này đang diễn ra.', 'warning', 3000) : null"`;
        isSoftDisabled = true;
        chipTitle = 'Sân đang có trận đấu diễn ra';
      } else if (isBooked && isDeposited) {
        if (isOwner) {
          chipCls = 'bg-[#DCFCE7]/85 border-2 border-[#16A34A] text-[#15803D] cursor-default shadow-xs';
          statusBadge = '<span class="text-[11px] font-extrabold text-[#15803D] flex items-center justify-center gap-1 leading-tight"><span>✓</span><span>Đã cọc (của bạn)</span></span>';
          clickAttr = `onclick="window.SanBongApp?.showToast ? window.SanBongApp.showToast('Bạn đã đặt cọc thành công khung giờ này!', 'success', 3000) : null"`;
          chipTitle = 'Bạn đã đặt cọc thành công khung giờ này';
        } else {
          chipCls = 'bg-slate-200 border border-slate-300 text-slate-600 cursor-not-allowed';
          statusBadge = '<span class="text-[11px] font-bold text-slate-600 flex items-center justify-center gap-1 leading-tight"><span>🔒</span><span>Đã cọc</span></span>';
          clickAttr = `onclick="window.SanBongApp?.showToast ? window.SanBongApp.showToast('Khung giờ này đã có người đặt cọc.', 'error', 3000) : null"`;
          isSoftDisabled = true;
          chipTitle = 'Khung giờ này đã có người đặt cọc';
        }
      } else if (isSelected) {
        chipCls = 'bg-[#16A34A] text-white border border-[#16A34A] shadow-md cursor-pointer';
        statusBadge = '<span class="text-[11px] text-white font-bold">✓ Đang chọn</span>';
        chipTitle = 'Khung giờ bạn đang chọn';
      } else if (isBooked) {
        if (isOwner) {
          chipCls = 'border-2 border-[#D97706] bg-[#FEF3C7] text-[#92400E] hover:bg-[#FDE68A]/70 cursor-pointer shadow-2xs';
          const countdownHtml = holdDeadlineMs > 0
            ? ` · <span class="font-mono" data-hold-deadline-ms="${holdDeadlineMs}" data-hold-prefix="còn ">còn ${holdCountdownText}</span>`
            : '';
          statusBadge = `<span class="text-[11px] font-extrabold text-[#92400E] block leading-tight">⏳ Giữ chỗ của bạn${countdownHtml}</span><span class="mt-1 inline-flex items-center justify-center px-2 py-0.5 rounded-md bg-[#D97706] text-white text-[10px] font-bold">Thanh toán cọc →</span>`;
          clickAttr = `data-booking-code="${esc(s.bookingCode || '')}" onclick="goToDetailHoldCheckout(this.getAttribute('data-booking-code'))"`;
          chipTitle = 'Bạn đang giữ chỗ khung giờ này. Nhấn để tiếp tục thanh toán cọc!';
        } else {
          chipCls = 'bg-[#FEF3C7]/60 border border-[#F59E0B] text-[#B45309] cursor-not-allowed';
          const sublineHtml = holdDeadlineMs > 0
            ? `<span class="text-[10px] font-mono font-bold text-[#B45309] block mt-0.5 leading-tight" data-hold-deadline-ms="${holdDeadlineMs}" data-hold-prefix="còn ">còn ${holdCountdownText}</span>`
            : '';
          statusBadge = `<span class="text-[11px] font-bold text-[#B45309] block leading-tight">⏳ Đang giữ chỗ</span>${sublineHtml}`;
          clickAttr = `onclick="handleDetailOtherHoldClick(this)"`;
          isSoftDisabled = true;
          chipTitle = 'Khung giờ đang có người giữ chỗ chờ thanh toán cọc';
        }
      }

      const timeStrikeCls = (isBooked && isDeposited && !isOwner) ? 'line-through' : '';
      const priceLineCls = isSelected ? 'text-emerald-100' : (isPast || (isBooked && isDeposited && !isOwner) ? 'text-slate-400' : (isBooked && !isDeposited ? 'text-[#B45309]' : 'text-[#15803D]'));

      return `
        <button type="button" ${clickAttr} ${isSoftDisabled ? 'aria-disabled="true"' : ''} class="slot-chip w-full min-h-[68px] p-2.5 sm:p-3 rounded-xl text-center flex flex-col justify-between break-words transition-all ${chipCls}" title="${chipTitle}">
          <div class="font-extrabold text-xs sm:text-sm leading-tight ${timeStrikeCls}">${esc(s.time)}</div>
          <div class="text-[11px] font-bold ${priceLineCls}">${window.SanBongApp.formatVND(displayPrice)}</div>
          <div class="mt-0.5">${statusBadge}</div>
        </button>
      `;
    }).join('');
    syncDetailHoldCountdownTicker();

    if (widgetSlotSelect) {
      const prevVal = selectedDetailSlotId || widgetSlotSelect.value;
      const getOptionStatusLabel = (s) => {
        if (s.status === 'Trống') return 'Còn trống';
        if (s.status === 'Đã qua') return 'Đã qua';
        if (s.status === 'Bảo trì') return 'Bảo trì';
        if (s.status === 'Đang đá') return 'Đang đá';
        if (s.isDeposited) return s.isOwner ? 'Đã cọc (của bạn)' : 'Đã cọc';
        return s.isOwner ? 'Giữ chỗ của bạn' : 'Đang giữ chỗ';
      };
      const optionsHtml = slotsWithStatus.map(s => {
        const isDis = s.status !== 'Trống';
        const calc = window.SanBongApp.SanBongDB.calculatePrice(pitch.id, selectedDate, s.id, [], '', 1);
        const displayPrice = calc ? calc.netPitchPrice : (s.isPeak ? pitch.peakPrice : pitch.basePrice);
        return `<option value="${esc(s.id)}" ${isDis ? 'disabled' : ''}>
          ${esc(s.time)} · ${esc(getOptionStatusLabel(s))} (${window.SanBongApp.formatVND(displayPrice)})
        </option>`;
      }).join('');
      const hasAnyEnabled = slotsWithStatus.some(s => s.status === 'Trống');
      widgetSlotSelect.innerHTML = hasAnyEnabled
        ? optionsHtml
        : `<option value="" disabled selected>Hết khung giờ trống trong ngày</option>${optionsHtml}`;
      if (prevVal && [...widgetSlotSelect.options].some(o => o.value === prevVal && !o.disabled)) {
        widgetSlotSelect.value = prevVal;
      } else {
        const firstEnabled = [...widgetSlotSelect.options].find(o => !o.disabled);
        if (firstEnabled) {
          widgetSlotSelect.value = firstEnabled.value;
        } else {
          widgetSlotSelect.value = '';
        }
      }
      const widgetSubmitBtnEl = document.getElementById('widget-submit-btn');
      if (widgetSubmitBtnEl) {
        widgetSubmitBtnEl.disabled = !hasAnyEnabled;
        widgetSubmitBtnEl.classList.toggle('opacity-50', !hasAnyEnabled);
        widgetSubmitBtnEl.classList.toggle('cursor-not-allowed', !hasAnyEnabled);
      }
      updateWidgetPrice();
    }
  }

  async function renderSlotsForDate(selectedDate, forceRefresh = false) {
    activeDetailDate = selectedDate;
    const token = ++latestRenderToken;
    if (!forceRefresh) {
      applySlotsRender(selectedDate, bookedCacheByDate[selectedDate] || null);
      if (bookedCacheByDate[selectedDate]) return;
    }

    try {
      let info = null;
      if (window.SanBongApp?.SanBongAPI?.fetchBookedSlots) {
        info = await window.SanBongApp.SanBongAPI.fetchBookedSlots(pitch.id, selectedDate, forceRefresh);
      } else {
        const url = window.SanBongApp?.getRelativePath
          ? window.SanBongApp.getRelativePath(`api/bookings.php?action=booked_slots&pitch_id=${encodeURIComponent(pitch.id)}&date=${encodeURIComponent(selectedDate)}`)
          : `/api/bookings.php?action=booked_slots&pitch_id=${encodeURIComponent(pitch.id)}&date=${encodeURIComponent(selectedDate)}`;
        const res = await fetch(url, { cache: 'no-store', credentials: 'same-origin' });
        const json = await res.json();
        if (res.ok && json?.success) {
          const list = Array.isArray(json.data) ? json.data : [];
          const serverNow = json.serverNow || null;
          const parsedFromIso = serverNow ? Math.floor(Date.parse(String(serverNow)) / 1000) : 0;
          const serverNowTs = Number(json.serverNowTs || 0) || (Number.isFinite(parsedFromIso) && parsedFromIso > 0 ? parsedFromIso : 0);
          const serverOffsetMs = serverNowTs ? (serverNowTs * 1000 - Date.now()) : 0;
          info = {
            bookedList: list,
            bookedIds: list,
            maintenanceWindows: Array.isArray(json.maintenanceWindows) ? json.maintenanceWindows : [],
            serverNow,
            serverNowTs,
            serverOffsetMs
          };
        }
      }
      if (info) {
        const nextSig = computeDetailBookedSig(info);
        const changed = bookedSigByDate[selectedDate] !== nextSig;
        bookedSigByDate[selectedDate] = nextSig;
        bookedCacheByDate[selectedDate] = info;
        bookedFetchedAtByDate[selectedDate] = Date.now();
        if (token === latestRenderToken && (!forceRefresh || changed)) {
          applySlotsRender(selectedDate, bookedCacheByDate[selectedDate]);
        }
      }
    } catch (err) {
      console.warn('Không thể tải khung giờ đã đặt của sân:', err.message);
    }
  }

  function updateWidgetPrice() {
    if (!widgetSlotSelect || !window.SanBongApp?.SanBongDB) return;
    const slotId = widgetSlotSelect.value;
    const selDate = widgetDateInput ? widgetDateInput.value : today;
    const calc = window.SanBongApp.SanBongDB.calculatePrice(pitch.id, selDate, slotId, [], '', 1);
    const slots = window.SanBongApp.SanBongDB.getTimeSlots();
    const slot = slots.find(s => s.id === slotId) || slots[0];
    const price = calc ? calc.netPitchPrice : (slot?.isPeak ? pitch.peakPrice : pitch.basePrice);
    const deposit = calc ? calc.depositAmount : Math.round(price * 0.3);
    const remain = calc ? calc.remainingAmount : (price - deposit);

    const estPrice = document.getElementById('widget-est-price');
    const estDep = document.getElementById('widget-est-deposit');
    const estRem = document.getElementById('widget-est-remain');

    if (estPrice) estPrice.textContent = window.SanBongApp.formatVND(price);
    if (estDep) estDep.textContent = window.SanBongApp.formatVND(deposit);
    if (estRem) estRem.textContent = window.SanBongApp.formatVND(remain);
  }

  window.selectSlotFromGrid = function(slotId) {
    selectedDetailSlotId = String(slotId || '');
    applySlotsRender(activeDetailDate, bookedCacheByDate[activeDetailDate] || null);
    if (widgetSlotSelect) {
      widgetSlotSelect.value = selectedDetailSlotId;
      updateWidgetPrice();
      widgetSlotSelect.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
  };

  if (scheduleDateInput) {
    scheduleDateInput.addEventListener('change', (e) => {
      selectedDetailSlotId = '';
      if (widgetDateInput) widgetDateInput.value = e.target.value;
      renderSlotsForDate(e.target.value);
    });
  }

  if (widgetDateInput) {
    widgetDateInput.addEventListener('change', (e) => {
      selectedDetailSlotId = '';
      if (scheduleDateInput) scheduleDateInput.value = e.target.value;
      renderSlotsForDate(e.target.value);
    });
  }

  if (widgetSlotSelect) {
    widgetSlotSelect.addEventListener('change', () => {
      selectedDetailSlotId = widgetSlotSelect.value || '';
      applySlotsRender(activeDetailDate, bookedCacheByDate[activeDetailDate] || null);
      updateWidgetPrice();
    });
  }

  const widgetSubmitBtn = document.getElementById('widget-submit-btn');
  if (widgetSubmitBtn) {
    widgetSubmitBtn.addEventListener('click', () => {
      const d = widgetDateInput ? widgetDateInput.value : today;
      const s = widgetSlotSelect ? widgetSlotSelect.value : '';
      const bookingPath = `booking?pitchId=${encodeURIComponent(pitch.id)}&date=${encodeURIComponent(d)}&slotId=${encodeURIComponent(s)}`;
      window.location.href = window.SanBongApp?.getRelativePath ? window.SanBongApp.getRelativePath(bookingPath) : `/${bookingPath}`;
    });
  }

  renderSlotsForDate(defaultDate);
  loadFieldReviews(pitch.id);

  if (!window._fieldDetailAutoPollTimer) {
    let lastDetailVisSyncAt = 0;
    window._fieldDetailAutoPollTimer = setInterval(() => {
      if (document.hidden || document.visibilityState !== 'visible') return;
      if (activeDetailDate) renderSlotsForDate(activeDetailDate, true);
    }, 20000);

    document.addEventListener('visibilitychange', () => {
      if (document.hidden || document.visibilityState !== 'visible') return;
      tickDetailHoldCountdowns();
      const now = Date.now();
      if (now - lastDetailVisSyncAt < 5000) return;
      lastDetailVisSyncAt = now;
      if (activeDetailDate) renderSlotsForDate(activeDetailDate, true);
    });
  }
});

async function loadFieldReviews(pitchId) {
  const avgEl = document.getElementById('field-avg-rating');
  const countEl = document.getElementById('field-total-reviews');
  const listEl = document.getElementById('field-reviews-list');
  if (!listEl) return;

  const esc = (s) => (window.SanBongHelpers ? window.SanBongHelpers.escapeHTML(s) : String(s || ''));
  const getRel = (p) => (window.SanBongHelpers ? window.SanBongHelpers.getRelativePath(p) : '/' + p);

  try {
    const res = await fetch(getRel('api/reviews.php?pitch_id=' + encodeURIComponent(pitchId)));
    const json = await res.json();
    if (!json.success || !json.data) throw new Error('Lỗi tải đánh giá');

    const { reviews, stats } = json.data;
    const revTotal = Number(stats.total_reviews || 0);
    if (avgEl) avgEl.textContent = revTotal > 0 ? `★ ${Number(stats.avg_rating || 0).toFixed(1)}` : '★ —';
    if (countEl) countEl.textContent = revTotal > 0 ? `(${revTotal} lượt đánh giá thực tế)` : '(Chưa có đánh giá nào)';
    const heroRatingEl = document.getElementById('detail-hero-rating');
    if (heroRatingEl) {
      if (revTotal > 0) {
        heroRatingEl.className = 'flex items-center gap-1 text-xs font-bold text-[#0F172A] bg-amber-50 px-2.5 py-1 rounded-full border border-amber-200';
        heroRatingEl.innerHTML = `<span class="text-[#F59E0B]">★</span> ${Number(stats.avg_rating || 0).toFixed(1)} (${revTotal} lượt đánh giá)`;
      } else {
        heroRatingEl.className = 'flex items-center gap-1 text-xs font-bold text-[#64748B] bg-slate-50 px-2.5 py-1 rounded-full border border-slate-200';
        heroRatingEl.textContent = 'Chưa có đánh giá';
      }
    }

    if (!reviews || reviews.length === 0) {
      listEl.innerHTML = `<div class="p-4 rounded-xl bg-[#F8FAFC] border border-dashed border-[#CBD5E1] text-xs text-[#64748B] text-center">Chưa có đánh giá nào cho sân này. Hãy là đội bóng đầu tiên để lại nhận xét sau trận đấu!</div>`;
      return;
    }

    listEl.innerHTML = reviews.map(r => {
      const stars = '★'.repeat(r.rating || 5) + '☆'.repeat(5 - (r.rating || 5));
      return `
        <div class="p-4 rounded-xl bg-[#F8FAFC] border border-[#E2E8F0] space-y-2">
          <div class="flex items-center justify-between">
            <div>
              <span class="font-bold text-xs text-[#0F172A]">${esc(r.customer_name)}</span>
              <span class="text-[11px] text-[#94A3B8] ml-2">${esc((r.created_at || '').slice(0, 10))}</span>
            </div>
            <span class="text-xs text-[#F59E0B] tracking-widest">${stars}</span>
          </div>
          <p class="text-xs text-[#475569] leading-relaxed">${esc(r.comment || 'Khách hài lòng với chất lượng sân.')}</p>
          ${r.staff_reply ? `
            <div class="mt-2 p-2.5 rounded-lg bg-green-50 border border-green-100 text-xs text-green-800">
              <strong class="font-bold">Phản hồi từ Sân Bóng Pro:</strong> ${esc(r.staff_reply)}
            </div>
          ` : ''}
        </div>
      `;
    }).join('');
  } catch (err) {
    if (avgEl) avgEl.textContent = '★ —';
    if (countEl) countEl.textContent = '(Tạm thời chưa tải được đánh giá)';
    const heroRatingEl = document.getElementById('detail-hero-rating');
    if (heroRatingEl) {
      heroRatingEl.className = 'flex items-center gap-1 text-xs font-bold text-[#64748B] bg-slate-50 px-2.5 py-1 rounded-full border border-slate-200';
      heroRatingEl.textContent = 'Chưa có đánh giá';
    }
    listEl.innerHTML = `<div class="text-xs text-[#64748B] py-4 text-center">Tạm thời chưa tải được nhận xét. Vui lòng thử lại sau.</div>`;
  }
}
