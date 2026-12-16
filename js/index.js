
(function () {
  'use strict';

  let lastFeaturedSignature = '';
  let lastVouchersSignature = '';
  let lastPricingSignature = '';

  function initHomePage() {
    const app = window.SanBongApp;
    const db = window.SanBongDB || app?.SanBongDB;

    const heroBg = document.getElementById('hero-pitch-bg');
    if (heroBg && app?.renderPitchSVG) {
      const paintHeroBg = () => { heroBg.innerHTML = app.renderPitchSVG('hero', 'h-full'); };
      if (typeof setTimeout === 'function' && typeof window !== 'undefined' && Number(window.innerWidth) > 0 && window.innerWidth < 640) {
        setTimeout(paintHeroBg, 180);
      } else {
        paintHeroBg();
      }
    }

    const escapeHTML = (str) => (app?.escapeHTML ? app.escapeHTML(str) : String(str ?? '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m])));

    const searchDateInput = document.getElementById('search-date');
    const searchDateFormatted = document.getElementById('search-date-formatted');
    const updateSearchDateText = (val) => {
      if (!searchDateFormatted) return;
      if (!val) {
        searchDateFormatted.textContent = '--/--/----';
        return;
      }
      const parts = String(val).split('-');
      if (parts.length === 3) {
        searchDateFormatted.textContent = `${parts[2]}/${parts[1]}/${parts[0]}`;
      } else {
        searchDateFormatted.textContent = val;
      }
    };

    const today = app?.getLocalTodayISO ? app.getLocalTodayISO() : new Date().toISOString().split('T')[0];
    const defaultSearchDate = app?.getDefaultBookingDateISO
      ? app.getDefaultBookingDateISO(db?.getTimeSlots?.())
      : today;
    const syncSearchTimeOptions = () => {
      const timeSel = document.getElementById('search-time');
      if (!timeSel) return;
      const slots = db?.getTimeSlots ? db.getTimeSlots() : [];
      const curDate = (searchDateInput?.value || defaultSearchDate || today);
      const prevVal = timeSel.value || 'all';
      const slotOpts = slots.map(s => {
        const isPast = app?.isSlotPast ? app.isSlotPast(s, curDate) : false;
        return `<option value="${escapeHTML(s.id)}" ${isPast ? 'disabled' : ''}>${escapeHTML(s.time)}${isPast ? ' (Đã qua)' : ''}</option>`;
      }).join('');
      timeSel.innerHTML = `
        <option value="all">Tất cả (05:30 - 22:30)</option>
        ${slotOpts}
        <option value="morning">Buổi sáng (05:30 - 11:30)</option>
        <option value="afternoon">Buổi chiều (14:30 - 16:30)</option>
        <option value="peak">Khung chiều tối (16:30 - 20:30)</option>
        <option value="evening">Tối muộn (20:30 - 22:30)</option>
      `;
      if (prevVal && Array.from(timeSel.options || []).some(o => o.value === prevVal && !o.disabled)) {
        timeSel.value = prevVal;
      } else {
        timeSel.value = 'all';
      }
    };

    if (searchDateInput) {
      searchDateInput.min = today;
      if (!searchDateInput.value) {
        searchDateInput.value = defaultSearchDate;
      }
      updateSearchDateText(searchDateInput.value);
      syncSearchTimeOptions();
      searchDateInput.addEventListener('change', (e) => {
        updateSearchDateText(e.target.value);
        syncSearchTimeOptions();
      });
      searchDateInput.addEventListener('input', (e) => {
        updateSearchDateText(e.target.value);
        syncSearchTimeOptions();
      });
    } else {
      syncSearchTimeOptions();
    }

    const weatherBadge = document.getElementById('hero-weather-badge');
    if (weatherBadge) {
      const hideWeatherBadge = () => {
        weatherBadge.hidden = true;
        weatherBadge.classList.add('hidden');
      };
      const showWeatherBadge = () => {
        weatherBadge.hidden = false;
        weatherBadge.classList.remove('hidden');
      };
      if (app?.SanBongAPI?.fetchWeather) {
        app.SanBongAPI.fetchWeather()
          .then(weather => {
            if (!weather || typeof weather.temperature !== 'number' || !Number.isFinite(weather.temperature)) {
              hideWeatherBadge();
              return;
            }
            showWeatherBadge();
            weatherBadge.innerHTML = `
              <span>${escapeHTML(weather.icon || '🌤️')}</span>
              <span>Mỹ Đình: <b>${Math.round(weather.temperature)}°C</b> · ${escapeHTML(weather.condition || '')}</span>
            `;
          })
          .catch(() => {
            hideWeatherBadge();
          });
      } else {
        hideWeatherBadge();
      }
    }

    const renderVouchersAndPricing = () => {
      const currentPitches = (db?.getPitches && db.getPitches().length > 0)
        ? db.getPitches()
        : (window.SanBongData?.DEFAULT_PITCHES || []);
      renderHomePricingTable(currentPitches);

      const currentVouchers = (db?.getVouchers && db.getVouchers().length > 0)
        ? db.getVouchers()
        : (window.SanBongData?.DEFAULT_VOUCHERS || []);
      const vouchersContainer = document.getElementById('vouchers-list');
      if (vouchersContainer && app) {
        const activeVouchers = currentVouchers.filter(v => v.isActive !== false);
        const monthlyVoucher = activeVouchers.find(v => String(v.code || '').toUpperCase() === 'DATTHANG15');
        const regularVouchers = activeVouchers.filter(v => String(v.code || '').toUpperCase() !== 'DATTHANG15');
        const vSig = activeVouchers.map(v => `${v.code}:${v.minOrder}:${v.description || ''}`).join('|');
        if (vSig === lastVouchersSignature && vouchersContainer.childElementCount > 0) return;
        lastVouchersSignature = vSig;
        const pkg3m = db?.getPackagePromotion ? db.getPackagePromotion(12) : window.SanBongData?.PACKAGE_PROMOTIONS?.[12];
        const discountPct = pkg3m?.discountRate ? Math.round(pkg3m.discountRate * 100) : 15;
        const giftValueText = app.formatVND(pkg3m?.perMatchGiftValue || 390000);
        const minMonthlyHint = monthlyVoucher && Number(monthlyVoucher.minOrder) > 0
          ? `Tổng đơn từ ${app.formatVND(monthlyVoucher.minOrder)} (tiền sân + dịch vụ) · ` : 'Lịch 12 tuần · ';
        const monthlyCopyBtn = monthlyVoucher
          ? `<button type="button" data-voucher-code="${escapeHTML(monthlyVoucher.code)}" onclick="useVoucher(this.getAttribute('data-voucher-code'), true)" class="btn-sm btn-secondary !h-7 !px-2.5 text-[11px] font-bold hover:border-[#16A34A] hover:text-[#16A34A]">Dùng ngay</button>`
          : '';
        const packagePromoBanner = `
          <div class="col-span-full ui-card px-4 py-2.5 border-l-4 border-l-[#15803D] bg-gradient-to-r from-emerald-50/90 via-white to-white flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
            <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1 min-w-0">
              <span class="inline-block px-2 py-0.5 rounded-full bg-[#15803D] text-white text-[10px] font-extrabold uppercase tracking-wide shrink-0">GÓI 3 THÁNG · GIẢM ${discountPct}%</span>
              <span class="text-xs font-bold text-[#0F172A]">Tặng 2 thùng nước &amp; 1 trọng tài mỗi trận</span>
              <span class="text-[11px] text-[#475569]">(${escapeHTML(minMonthlyHint)}Quà ${escapeHTML(giftValueText)}/trận)</span>
            </div>
            <div class="flex flex-wrap items-center gap-2 shrink-0">
              ${monthlyCopyBtn}
              <a href="${window.SanBongApp?.getRelativePath ? window.SanBongApp.getRelativePath('booking?mode=monthly') : '/booking?mode=monthly'}" class="btn-sm btn-primary !h-7 !px-3 text-[11px] shrink-0 font-bold">Đặt gói →</a>
            </div>
          </div>`;

        const total = regularVouchers.length;
        const useSixCols = total >= 5 && total % 3 !== 0;
        const colsClass = total <= 1 ? 'grid-cols-1'
          : total === 2 ? 'grid-cols-1 sm:grid-cols-2'
          : total === 4 ? 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-4'
          : useSixCols ? 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-6'
          : 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-3';
        vouchersContainer.className = `grid ${colsClass} gap-3`;

        const spanAt = (idx) => {
          const smSpan = (total > 1 && total % 2 === 1 && idx === total - 1) ? 'sm:col-span-2 ' : '';
          if (total === 3) return idx === 2 ? 'sm:col-span-2 lg:col-span-1' : '';
          if (!useSixCols) return smSpan ? `${smSpan}lg:col-span-1` : '';
          const wideCount = total % 3 === 2 ? 2 : 4;
          return `${smSpan}${idx >= total - wideCount ? 'lg:col-span-3' : 'lg:col-span-2'}`.trim();
        };

        vouchersContainer.innerHTML = packagePromoBanner + regularVouchers.map((v, idx) => {
          const safeCode = escapeHTML(v.code);
          const isGreen = v.code === 'WELCOME10';
          const isPurple = v.code === 'VIPGOLD';
          const minLabel = Number(v.minOrder) > 0 ? `Tổng đơn từ ${app.formatVND(v.minOrder)} (tiền sân + dịch vụ)` : 'Áp dụng mọi tổng đơn (tiền sân + dịch vụ)';
          const borderClass = isPurple
            ? 'border-l-purple-600 bg-purple-50/30'
            : (isGreen ? 'border-l-[#15803D]' : 'border-l-[#B45309]');
          const badgeClass = isPurple
            ? 'bg-purple-100 text-purple-800'
            : (isGreen ? 'bg-[#DCFCE7] text-[#166534]' : 'bg-[#FEF3C7] text-[#92400E]');
          const btnHoverClass = isPurple
            ? 'hover:border-purple-600 hover:text-purple-700'
            : 'hover:border-[#15803D] hover:text-[#15803D]';

          return `
            <div class="ui-card p-3.5 border-l-4 ${borderClass} flex flex-col justify-between gap-2 ${spanAt(idx)}">
              <div class="flex items-center justify-between gap-2">
                <span class="inline-block font-mono font-extrabold text-[11px] px-2 py-0.5 rounded truncate ${badgeClass}">${safeCode}</span>
                <button type="button" data-voucher-code="${safeCode}" onclick="useVoucher(this.getAttribute('data-voucher-code'))" class="btn-sm btn-secondary !h-7 !px-2.5 text-[11px] shrink-0 font-bold ${btnHoverClass}">Dùng ngay</button>
              </div>
              <p class="text-xs font-semibold text-[#0F172A] leading-snug line-clamp-2">${escapeHTML(v.description)}</p>
              <div class="text-[11px] text-[#475569]">${minLabel}</div>
            </div>`;
        }).join('');
      }
    };

    const updateHomeHeroStats = (stats) => {
      if (!stats || typeof stats !== 'object') return;
      const pitchEl = document.getElementById('hero-stat-pitches');
      const matchEl = document.getElementById('hero-stat-matches');
      const matchLblEl = document.getElementById('hero-stat-matches-label');
      const rateWrap = document.getElementById('hero-stat-rating-wrap');
      const rateEl = document.getElementById('hero-stat-rating');
      const rateLblEl = document.getElementById('hero-stat-rating-label');

      if (pitchEl && Number(stats.pitchCount) > 0) {
        pitchEl.textContent = `${Number(stats.pitchCount)} sân`;
      }
      const descPitchEl = document.getElementById('hero-desc-pitch-count');
      if (descPitchEl && Number(stats.pitchCount) > 0) {
        descPitchEl.textContent = `${Number(stats.pitchCount)} sân`;
      }
      const allPitchesLbl = document.getElementById('home-all-pitches-label');
      if (allPitchesLbl && Number(stats.pitchCount) > 0) {
        allPitchesLbl.textContent = `Xem tất cả ${Number(stats.pitchCount)} sân`;
      }
      const matchesCnt = Number(stats.completedMatchesCount || 0);
      if (matchEl && matchesCnt > 0) {
        matchEl.textContent = `${matchesCnt.toLocaleString('vi-VN')} đơn`;
        if (matchLblEl) matchLblEl.textContent = 'Đặt sân trực tuyến đã xác nhận';
      }
      const pubRevCount = Number(stats.publishedReviewsCount || 0);
      if (rateWrap) {
        if (pubRevCount > 0 && Number(stats.avgRating) > 0) {
          rateWrap.classList.remove('hidden');
          rateWrap.classList.add('flex');
          if (rateEl) rateEl.textContent = `${Number(stats.avgRating).toFixed(1)}/5 ★`;
          if (rateLblEl) rateLblEl.textContent = `(${pubRevCount} đánh giá thực tế)`;
        } else {
          rateWrap.classList.add('hidden');
          rateWrap.classList.remove('flex');
        }
      }
    };

    try {
      const cachedStats = JSON.parse(localStorage.getItem('sb_public_stats_v1') || 'null');
      if (cachedStats) updateHomeHeroStats(cachedStats);
    } catch (e) {}

    const grid = document.getElementById('featured-pitches-grid');
    if (grid && app) {
      const localPitches = (db?.getPitches && db.getPitches().length > 0)
        ? db.getPitches()
        : (window.SanBongData?.DEFAULT_PITCHES || []);

      renderFeaturedGrid(grid, localPitches);

      const initPromise = app.SanBongAPI?.fetchInitialData
        ? app.SanBongAPI.fetchInitialData()
        : (app.SanBongAPI?.getPitches ? app.SanBongAPI.getPitches().then(p => ({ pitches: p })) : null);
      if (initPromise) {
        initPromise
          .then(initData => {
            const pitches = initData?.pitches;
            if (Array.isArray(pitches) && pitches.length > 0) {
              renderFeaturedGrid(grid, pitches);
              renderHomePricingTable(pitches);
            }
            if (initData?.publicStats) {
              updateHomeHeroStats(initData.publicStats);
            }
          })
          .catch(err => {
            console.warn('Revalidate pitches ngầm:', err.message);
          });
      }
    }

    const yieldMain = (typeof setTimeout === 'function') ? (fn) => setTimeout(fn, 0) : (fn) => fn();
    yieldMain(() => {
      renderVouchersAndPricing();
      loadHomeReviews();
    });
    loadHomeUpcomingBooking();

    if (!window._homeDataSyncedBound) {
      window._homeDataSyncedBound = true;
      window.addEventListener('sb-data-synced', () => {
        renderVouchersAndPricing();
        const syncedPitches = db?.getPitches ? db.getPitches() : [];
        if (grid && syncedPitches.length > 0) {
          renderFeaturedGrid(grid, syncedPitches);
        }
      });
      window.addEventListener('sb-auth-synced', () => loadHomeUpcomingBooking());
      window.addEventListener('sb-auth-unauthenticated', () => loadHomeUpcomingBooking());
    }

    const searchForm = document.getElementById('hero-search-form');
    if (searchForm) {
      searchForm.addEventListener('submit', (e) => {
        e.preventDefault();
        const d = document.getElementById('search-date')?.value || '';
        const t = document.getElementById('search-type')?.value || 'all';
        const tm = document.getElementById('search-time')?.value || 'all';
        const getRel = (p) => (app?.getRelativePath ? app.getRelativePath(p) : ('/' + String(p || '').replace(/^\/+/, '')));
        if (/^S\d+$/i.test(tm)) {
          const qp = [`date=${encodeURIComponent(d)}`, `slotId=${encodeURIComponent(tm)}`];
          if (t !== 'all') qp.push(`type=${encodeURIComponent(t)}`);
          window.location.href = getRel(`booking?${qp.join('&')}`);
          return;
        }
        window.location.href = getRel(`fields?date=${encodeURIComponent(d)}&type=${encodeURIComponent(t)}&time=${encodeURIComponent(tm)}`);
      });
    }
  }

  async function loadHomeUpcomingBooking() {
    const section = document.getElementById('home-upcoming-booking-section');
    const card = document.getElementById('home-upcoming-booking-card');
    const app = window.SanBongApp;
    const db = window.SanBongDB || app?.SanBongDB;
    if (!section || !card || !app) return;

    const hideSection = () => {
      section.classList.add('hidden');
      card.innerHTML = '';
    };

    try {
      if (app.authReady) await app.authReady;
    } catch (e) {}

    const user = db?.getUser ? db.getUser() : null;
    if (!user || user.role === 'guest' || (app.isTruthyFlag && app.isTruthyFlag(user.is_guest))) {
      hideSection();
      return;
    }

    try {
      const apiUrl = app.getRelativePath ? app.getRelativePath('api/bookings.php') : '/api/bookings.php';
      const res = await fetch(apiUrl, { credentials: 'same-origin', cache: 'no-store' });
      if (!res.ok) { hideSection(); return; }
      const json = await res.json().catch(() => null);
      const list = Array.isArray(json?.data) ? json.data : [];
      const todayISO = app.getLocalTodayISO ? app.getLocalTodayISO() : new Date().toISOString().split('T')[0];
      const activeStatuses = ['đã xác nhận', 'confirmed', 'chờ thanh toán', 'chờ duyệt cọc', 'giữ chỗ', 'pending', 'đang đá', 'playing'];
      const upcoming = list
        .filter(b => {
          const stLow = String(b.status || '').trim().toLowerCase();
          const bDate = String(b.date || b.booking_date || '').slice(0, 10);
          return activeStatuses.includes(stLow) && (!bDate || bDate >= todayISO);
        })
        .sort((a, b) => String(a.date || a.booking_date || '').localeCompare(String(b.date || b.booking_date || '')));

      if (upcoming.length === 0) {
        hideSection();
        return;
      }

      const b = upcoming[0];
      const esc = (s) => (app.escapeHTML ? app.escapeHTML(s) : String(s ?? ''));
      const bCode = String(b.code || '').trim();
      const pitchName = String(b.pitchName || b.pitch_name || b.pitchId || 'Sân bóng');
      const rawDate = String(b.date || b.booking_date || '').slice(0, 10);
      const dateVN = app.formatDateVN ? app.formatDateVN(rawDate) : rawDate.split('-').reverse().join('/');
      const slotTime = String(b.slotTime || b.slot_time || '');
      const stRaw = String(b.status || 'Đã xác nhận');
      const payRaw = String(b.paymentStatus || b.payment_status || '');
      const isPaidLabel = payRaw.includes('Đã cọc') || payRaw.includes('Đã thanh toán');
      const isUnpaid = !isPaidLabel && (['giữ chỗ', 'chờ thanh toán', 'chờ duyệt cọc', 'pending'].includes(stRaw.toLowerCase()) || payRaw.includes('Chờ') || Number(b.paidAmount ?? b.paid_amount ?? 0) <= 0);
      const chipCls = isUnpaid ? 'bg-[#FEF3C7] text-[#B45309]' : 'bg-[#DCFCE7] text-[#15803D]';
      const chipText = isUnpaid ? 'Chờ thanh toán' : 'Đã xác nhận';
      const ctaHref = isUnpaid
        ? (app.getRelativePath ? app.getRelativePath(`checkout?code=${encodeURIComponent(bCode)}`) : `/checkout?code=${encodeURIComponent(bCode)}`)
        : (app.getRelativePath ? app.getRelativePath(`success?code=${encodeURIComponent(bCode)}`) : `/success?code=${encodeURIComponent(bCode)}`);
      const ctaLabel = isUnpaid ? 'Thanh toán cọc' : 'Xem mã QR';

      card.innerHTML = `
        <div class="ui-card p-4 border-[#E2E8F0] space-y-3">
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
              <div class="font-heading font-extrabold text-sm text-[#0F172A] truncate">${esc(pitchName)}</div>
              <div class="text-xs text-[#475569] mt-0.5">${esc(dateVN)} · ${esc(slotTime)}</div>
            </div>
            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold whitespace-nowrap shrink-0 ${chipCls}">${esc(chipText)}</span>
          </div>
          <a href="${esc(ctaHref)}" class="w-full min-h-[44px] rounded-xl border border-[#E2E8F0] bg-[#F8FAFC] hover:bg-[#ECFDF3] text-[#0F172A] hover:text-[#15803D] font-bold text-xs flex items-center justify-center gap-1.5 transition-colors">
            <span>${esc(ctaLabel)}</span>
          </a>
        </div>`;
      section.classList.remove('hidden');
    } catch (e) {
      hideSection();
    }
  }

  function renderHomePricingTable(pitches) {
    const tbody = document.getElementById('home-pricing-tbody');
    const app = window.SanBongApp;
    if (!tbody || !app || !Array.isArray(pitches) || pitches.length === 0) return;

    const types = [
      { key: 5, label: 'Sân 5 người', size: '20m × 40m' },
      { key: 7, label: 'Sân 7 người', size: '30m × 50m' },
      { key: 11, label: 'Sân 11 người (Ghép)', size: '60m × 100m' }
    ];
    const esc = (s) => (app.escapeHTML ? app.escapeHTML(s) : String(s ?? ''));

    const rowsHtml = types.map(t => {
      const matched = pitches.filter(p => Number(p.type) === t.key && p.status !== 'Ẩn' && p.status !== 'Ngưng hoạt động');
      if (matched.length === 0) return '';
      const minBase = Math.min(...matched.map(p => Number(p.basePrice || 0)).filter(n => n > 0));
      const sizeText = matched[0].size || t.size;
      return `
        <tr>
          <td class="py-2.5 px-2 sm:py-3.5 sm:px-3.5 font-bold text-[#0F172A]">${esc(t.label)}<div class="sm:hidden text-[11px] font-normal text-[#475569] mt-0.5">${esc(sizeText)}</div></td>
          <td class="hidden sm:table-cell py-3.5 px-3.5 text-[#475569] whitespace-nowrap">${esc(sizeText)}</td>
          <td class="py-2.5 px-2 sm:py-3.5 sm:px-3.5 text-[#475569]"><span class="hidden sm:inline">05:30 - 11:30 &amp; 14:30 - 22:30</span><span class="sm:hidden block leading-snug">05:30 - 11:30<br>14:30 - 22:30</span></td>
          <td class="py-2.5 px-2 sm:py-3.5 sm:px-3.5 text-right sm:text-left font-bold text-[#15803D] whitespace-nowrap">${minBase ? esc(app.formatVND(minBase)) + '/ca 2h' : 'Liên hệ'}</td>
        </tr>
      `;
    }).filter(Boolean).join('');

    if (rowsHtml && rowsHtml !== lastPricingSignature) {
      lastPricingSignature = rowsHtml;
      tbody.innerHTML = rowsHtml;
    }
  }

  function renderReviewsFallback(container, isError) {
    const msg = isError
      ? 'Hiện chưa tải được đánh giá từ máy chủ. Bạn có thể thử lại hoặc xem tại trang Lịch sử.'
      : 'Chưa có đánh giá công bố nào. Hãy đặt sân và chia sẻ trải nghiệm của đội bạn sau trận đấu!';
    container.innerHTML = `
      <div class="sm:col-span-3 ui-card px-4 py-3 bg-slate-50/70 flex flex-col sm:flex-row items-center justify-between gap-2.5 text-xs">
        <div class="text-[#475569] text-center sm:text-left">${msg}</div>
        <div class="flex flex-wrap items-center justify-center gap-2 shrink-0">
          ${isError ? '<button type="button" id="home-reviews-retry-btn" class="btn-sm btn-secondary !h-7 !px-3 text-[11px] font-bold hover:border-[#16A34A] hover:text-[#16A34A]">Thử lại</button>' : ''}
          <a href="${window.SanBongApp?.getRelativePath ? window.SanBongApp.getRelativePath('history') : '/history'}" class="btn-sm btn-secondary !h-7 !px-3 text-[11px] font-bold hover:border-[#16A34A] hover:text-[#16A34A]">Đánh giá trận đã đá →</a>
        </div>
      </div>`;
    document.getElementById('home-reviews-retry-btn')?.addEventListener('click', () => {
      container.innerHTML = '<div class="sm:col-span-3 ui-card px-5 py-3.5 text-center text-xs text-[#64748B]">Đang tải đánh giá thực tế từ khách đặt sân...</div>';
      loadHomeReviews();
    });
  }

  async function loadHomeReviews() {
    const container = document.getElementById('home-reviews-grid');
    const app = window.SanBongApp;
    if (!container || !app) return;
    const esc = (s) => (app.escapeHTML ? app.escapeHTML(s) : String(s ?? ''));

    try {
      const res = await fetch(app.getRelativePath ? app.getRelativePath('api/reviews.php') : '/api/reviews.php');
      if (!res.ok) { renderReviewsFallback(container, true); return; }
      const json = await res.json();
      if (!json?.success) { renderReviewsFallback(container, true); return; }

      const reviews = Array.isArray(json.data?.reviews) ? json.data.reviews.slice(0, 3) : [];
      if (reviews.length === 0) {
        renderReviewsFallback(container, false);
        return;
      }

      container.innerHTML = reviews.map(r => {
        const rating = Math.max(1, Math.min(5, Number(r.rating || 5)));
        const stars = '★'.repeat(rating) + '☆'.repeat(5 - rating);
        return `
          <div class="ui-card p-4 flex flex-col justify-between">
            <div>
              <div class="flex items-center justify-between mb-2">
                <div class="text-[#B45309] text-xs" aria-label="Đánh giá ${rating} trên 5 sao">${stars}</div>
                <span class="text-[11px] font-semibold text-[#475569]">${esc(r.pitch_name || r.pitch_id || '')}</span>
              </div>
              <p class="text-xs text-[#475569] leading-relaxed">"${esc(r.comment || 'Chất lượng sân và dịch vụ tốt.')}"</p>
            </div>
            <div class="mt-3 pt-2 border-t border-[#F1F5F9] text-xs font-bold text-[#0F172A]">— ${esc(r.customer_name || 'Khách đặt sân')}</div>
          </div>
        `;
      }).join('');
    } catch (err) {
      console.warn('Không tải được đánh giá trang chủ:', err.message);
      renderReviewsFallback(container, true);
    }
  }

  function renderFeaturedGrid(grid, pitches) {
    const app = window.SanBongApp;
    if (!grid || !app) return;
    const esc = (s) => (app.escapeHTML ? app.escapeHTML(s) : String(s ?? ''));
    const allPitches = Array.isArray(pitches) ? pitches : [];
    const isTest = (p) => (
      app?.isTestPitch
        ? app.isTestPitch(p)
        : (/\[\s*TEST\s*\]/i.test(String(p?.name || '')) || /(?:^|[-_])(?:QAV\d*|TEST\d*)(?:$|[-_])/i.test(String(p?.id || '')))
    );
    const visibleCount = allPitches.filter(p => p.status !== 'Ẩn' && !isTest(p)).length;
    if (visibleCount > 0) {
      const heroPitchEl = document.getElementById('hero-stat-pitches');
      const allLblEl = document.getElementById('home-all-pitches-label');
      const descPitchEl = document.getElementById('hero-desc-pitch-count');
      if (heroPitchEl) heroPitchEl.textContent = `${visibleCount} sân`;
      if (allLblEl) allLblEl.textContent = `Xem tất cả ${visibleCount} sân`;
      if (descPitchEl) descPitchEl.textContent = `${visibleCount} sân`;
    }

    const isMaintFlag = (val) => (
      window.SanBongApp?.isTruthyFlag
        ? window.SanBongApp.isTruthyFlag(val)
        : (val === true || Number(val) === 1 || (typeof val === 'string' && val.trim().toLowerCase() === 'true'))
    );
    const featuredPitches = allPitches.filter(p => p.status !== 'Ẩn' && p.status !== 'Bảo trì' && !isMaintFlag(p.inMaintenance) && !isTest(p));
    if (featuredPitches.length === 0) {
      lastFeaturedSignature = 'EMPTY';
      grid._remainingPitches = [];
      grid.innerHTML = `<div class="w-full py-10 text-center text-sm text-[#475569]">Hiện chưa có sân đang mở đặt.</div>`;
      return;
    }

    const featuredSig = featuredPitches
      .map(p => `${p.id}:${p.name}:${p.status}:${p.basePrice}:${p.rating || 0}:${p.reviewCount || 0}:${p.todayFreeSlots ?? ''}:${p.todayHeldSlots ?? ''}:${p.todayConfirmedSlots ?? ''}`)
      .join('|');
    if (featuredSig === lastFeaturedSignature && grid.childElementCount > 0) {
      return;
    }
    lastFeaturedSignature = featuredSig;

    const allPastToday = app?.areAllSlotsPastToday
      ? app.areAllSlotsPastToday(window.SanBongApp?.SanBongDB?.getTimeSlots?.())
      : false;
    const renderPitchCardHtml = (p) => {
      const safeId = esc(p.id);
      const isMaint = p.status === 'Bảo trì' || isMaintFlag(p.inMaintenance);
      const hasTodayCounts = p.todayFreeSlots !== undefined && p.todayFreeSlots !== null;
      const freeSlots = hasTodayCounts ? Math.max(0, Number(p.todayFreeSlots) || 0) : null;
      const heldSlots = hasTodayCounts ? Math.max(0, Number(p.todayHeldSlots) || 0) : 0;
      let statusBadgeCls = 'bg-[#DCFCE7] text-[#166534]';
      let statusBadgeText = 'Còn khung giờ trống hôm nay';
      if (isMaint) {
        statusBadgeCls = 'bg-[#FEE2E2] text-[#B91C1C]';
        statusBadgeText = '🛠️ Bảo trì';
      } else if (allPastToday) {
        statusBadgeCls = 'bg-amber-100 text-amber-800';
        statusBadgeText = '🕒 Hết ca hôm nay · Mở đặt ngày mai';
      } else if (hasTodayCounts) {
        if (freeSlots > 0) {
          statusBadgeCls = 'bg-[#DCFCE7] text-[#166534]';
          statusBadgeText = heldSlots > 0
            ? `Còn ${freeSlots} ca trống hôm nay · ${heldSlots} đang giữ chỗ`
            : `Còn ${freeSlots} ca trống hôm nay`;
        } else if (heldSlots > 0) {
          statusBadgeCls = 'bg-[#FEF3C7] text-[#B45309] border border-[#F59E0B]/40';
          statusBadgeText = `⏳ Đang giữ chỗ (${heldSlots} ca)`;
        } else {
          statusBadgeCls = 'bg-slate-200 text-slate-700';
          statusBadgeText = '🔒 Đã cọc kín hôm nay';
        }
      }
      const ratingBadge = Number(p.reviewCount || 0) > 0
        ? `<span class="text-[11px] font-bold text-[#0F172A] flex items-center gap-1"><span class="text-[#B45309]" aria-hidden="true">★</span> ${Number(p.rating || 5).toFixed(1)} (${Number(p.reviewCount)})</span>`
        : '';
      return `
      <div class="ui-card overflow-hidden flex flex-col hover:shadow-lg transition-all border-[#E2E8F0] w-[calc(50%-6px)] min-w-[168px] sm:w-[calc(50%-12px)] lg:w-[calc(33.333%-16px)] shrink-0 snap-start">
        <!-- Pitch Graphic -->
        <button type="button" class="relative w-full text-left cursor-pointer block border-0 p-0 bg-transparent" data-pitch-id="${safeId}" onclick="openPitchDetail(this.getAttribute('data-pitch-id'))" aria-label="Xem chi tiết sân ${esc(p.name)}" title="Bấm xem chi tiết sân ${esc(p.name)}">
          ${app.renderPitchSVG(p.variant || 'standard', 'h-28 sm:h-48')}
          <div aria-hidden="true" class="absolute top-3 left-3 flex gap-1.5">
            <span class="px-3 py-1 rounded-full text-xs font-bold bg-white text-[#0F172A] shadow-sm">${esc(p.typeName)}</span>
          </div>
          <div aria-hidden="true" class="absolute bottom-3 left-3 right-3 flex">
            <span class="px-2.5 py-1 rounded-full text-[11px] sm:text-xs font-bold ${statusBadgeCls} shadow-sm leading-snug max-w-full truncate">
              ${esc(statusBadgeText)}
            </span>
          </div>
        </button>

        <div class="p-5 flex-1 flex flex-col justify-between">
          <div>
            <div class="flex items-center justify-between gap-2 mb-1.5">
              <h3 class="font-heading font-bold text-lg text-[#0F172A]">
                <button type="button" class="text-left bg-transparent border-0 p-0 font-bold text-inherit hover:text-[#15803D] transition-colors cursor-pointer" data-pitch-id="${safeId}" onclick="openPitchDetail(this.getAttribute('data-pitch-id'))">${esc(p.name)}</button>
              </h3>
              ${ratingBadge}
            </div>
            <p class="text-xs text-[#475569] mb-3 line-clamp-2">${esc(p.grass)}</p>
            <div class="flex flex-wrap gap-1.5 mb-4">
              ${(p.amenities || []).slice(0, 3).map(a => `<span class="px-2 py-0.5 rounded bg-[#F1F5F9] text-[11px] text-[#334155] font-medium">${esc(a)}</span>`).join('')}
            </div>
          </div>
          <div class="pt-3 border-t border-[#F1F5F9] flex flex-col gap-2.5">
            <div class="flex items-baseline justify-between gap-2">
              <span class="text-[11px] text-[#475569]">Giá từ</span>
              <div class="font-heading font-extrabold text-[#15803D] text-base sm:text-lg whitespace-nowrap">${app.formatVND(p.basePrice)}<span class="text-xs font-normal text-[#475569]">/trận</span></div>
            </div>
            <div class="flex items-center gap-2">
              <button type="button" data-pitch-id="${safeId}" onclick="openPitchDetail(this.getAttribute('data-pitch-id'))" class="btn-sm btn-secondary flex-1 whitespace-nowrap justify-center text-xs font-bold px-3 hover:border-[#15803D] hover:text-[#15803D] transition-colors">
                Chi tiết sân
              </button>
              ${isMaint ? `
                <span class="btn-sm btn-disabled flex-1 whitespace-nowrap justify-center text-xs font-bold px-3 opacity-60 cursor-not-allowed">Bảo trì</span>
              ` : `
                <a href="${app.getRelativePath ? app.getRelativePath(`booking?pitchId=${encodeURIComponent(p.id)}`) : `/booking?pitchId=${encodeURIComponent(p.id)}`}" aria-label="Đặt sân ngay - ${esc(p.name)}" class="btn-sm btn-primary flex-1 whitespace-nowrap justify-center text-xs font-bold px-3 shadow-sm hover:bg-[#166534] transition-colors">
                  Đặt sân ngay
                </a>
              `}
            </div>
          </div>
        </div>
      </div>
    `;
    };

    const INITIAL_CAROUSEL_COUNT = (typeof window !== 'undefined' && Number(window.innerWidth) > 0 && window.innerWidth < 640) ? 3 : 6;
    grid.innerHTML = featuredPitches.slice(0, INITIAL_CAROUSEL_COUNT).map(renderPitchCardHtml).join('');
    grid._remainingPitches = featuredPitches.slice(INITIAL_CAROUSEL_COUNT);
    grid._renderPitchCardHtml = renderPitchCardHtml;
    grid._hydrateRemainingPitches = () => {
      if (!grid._remainingPitches || grid._remainingPitches.length === 0) return;
      const chunk = grid._remainingPitches.splice(0, grid._remainingPitches.length);
      grid.insertAdjacentHTML('beforeend', chunk.map(grid._renderPitchCardHtml).join(''));
    };

    window.openPitchDetail = function(pitchId) {
      const db = window.SanBongApp?.SanBongDB || window.SanBongDB;
      const pitch = db?.getPitchById ? db.getPitchById(pitchId) : pitches.find(x => x.id === pitchId);
      if (!pitch) return;

      const modal = document.getElementById('pitch-detail-modal');
      const content = document.getElementById('modal-content');
      if (!modal || !content) return;

      const isMaint = pitch.status === 'Bảo trì' || isMaintFlag(pitch.inMaintenance);

      content.innerHTML = `
        <div class="flex items-start justify-between">
          <div>
            <div class="flex items-center gap-2 mb-1">
              <span class="px-2.5 py-0.5 rounded-full text-xs font-bold bg-[#DCFCE7] text-[#16A34A]">${esc(pitch.typeName)}</span>
              ${app.statusPill(pitch.status)}
            </div>
            <h2 class="font-heading font-extrabold text-2xl text-[#0F172A]">${esc(pitch.name)}</h2>
            <div class="text-xs text-[#64748B] mt-0.5">${esc(pitch.size)} · ${esc(pitch.description || pitch.grass)}</div>
          </div>
          <button type="button" aria-label="Đóng" onclick="closeModal()" class="w-8 h-8 rounded-full bg-slate-100 hover:bg-slate-200 flex items-center justify-center text-slate-600 font-bold transition-colors">✕</button>
        </div>

        <div class="rounded-xl overflow-hidden border border-[#E2E8F0]">
          ${app.renderPitchSVG(pitch.variant || 'standard', 'h-48')}
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div class="p-3.5 rounded-xl bg-[#F8FAFC] border border-[#E2E8F0]">
            <div class="text-xs text-[#64748B]">Mặt cỏ thi đấu</div>
            <div class="text-xs font-bold text-[#0F172A] mt-1">${esc(pitch.grass)}</div>
          </div>
          <div class="p-3.5 rounded-xl bg-[#F8FAFC] border border-[#E2E8F0]">
            <div class="text-xs text-[#64748B]">Bảng giá theo ca (2 tiếng)</div>
            <div class="text-xs font-bold text-[#16A34A] mt-1">
              ${!pitch.peakPrice || Number(pitch.peakPrice) === Number(pitch.basePrice)
                ? `Đồng giá mọi khung giờ (05:30-22:30): ${app.formatVND(pitch.basePrice)}/ca 2h<br><span class="text-[#64748B] font-medium">Không phụ thu giờ cao điểm &amp; cuối tuần</span>`
                : `Thường (05:30-16:30): ${app.formatVND(pitch.basePrice)}/ca 2h<br>Giờ cao điểm (16:30-20:30): ${app.formatVND(pitch.peakPrice)}/ca 2h`}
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
            <a href="${window.SanBongApp?.getRelativePath ? window.SanBongApp.getRelativePath(`booking?pitchId=${encodeURIComponent(pitch.id)}`) : `/booking?pitchId=${encodeURIComponent(pitch.id)}`}" class="btn-base btn-primary text-xs font-bold px-5">
              Tiến hành chọn giờ & Đặt sân ngay →
            </a>
          `}
        </div>
      `;

      modal.classList.remove('hidden');
      modal.classList.add('flex');
    };

    window.closeModal = function() {
      const modal = document.getElementById('pitch-detail-modal');
      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
      }
    };

    setupCarousel(grid);
  }

  function setupCarousel(grid) {
    if (!grid) return;
    let controlsRaf = 0;
    const updateCarouselControls = () => {
      const maxScroll = grid.scrollWidth - grid.clientWidth;
      const isAtStart = grid.scrollLeft <= 10;
      const isAtEnd = grid.scrollLeft >= maxScroll - 10;

      const prevBtn = document.getElementById('featured-prev-btn');
      const nextBtn = document.getElementById('featured-next-btn');
      const floatPrev = document.getElementById('featured-float-prev');
      const floatNext = document.getElementById('featured-float-next');

      if (prevBtn) prevBtn.disabled = isAtStart;
      if (nextBtn) nextBtn.disabled = isAtEnd;

      if (floatPrev) {
        floatPrev.disabled = isAtStart;
        if (isAtStart) {
          floatPrev.classList.add('opacity-0', 'pointer-events-none');
        } else {
          floatPrev.classList.remove('opacity-0', 'pointer-events-none');
        }
      }

      if (floatNext) {
        floatNext.disabled = isAtEnd;
        if (isAtEnd) {
          floatNext.classList.add('opacity-0', 'pointer-events-none');
        } else {
          floatNext.classList.remove('opacity-0', 'pointer-events-none');
        }
      }
    };
    const scheduleControlsUpdate = () => {
      if (controlsRaf) return;
      controlsRaf = requestAnimationFrame(() => {
        controlsRaf = 0;
        updateCarouselControls();
      });
    };

    const scrollCarousel = (direction) => {
      if (direction > 0 && typeof grid._hydrateRemainingPitches === 'function') {
        grid._hydrateRemainingPitches();
      }
      const card = grid.querySelector('.ui-card');
      const cardWidth = card ? card.offsetWidth + 24 : 360;
      const isDesktop = window.innerWidth >= 1024;
      const scrollDelta = isDesktop ? cardWidth * 3 : cardWidth;
      grid.scrollBy({ left: direction * scrollDelta, behavior: 'smooth' });
    };

    ['featured-prev-btn', 'featured-float-prev'].forEach(id => {
      const btn = document.getElementById(id);
      if (btn && !btn._bound) {
        btn._bound = true;
        btn.addEventListener('click', () => scrollCarousel(-1));
      }
    });

    ['featured-next-btn', 'featured-float-next'].forEach(id => {
      const btn = document.getElementById(id);
      if (btn && !btn._bound) {
        btn._bound = true;
        btn.addEventListener('click', () => scrollCarousel(1));
      }
    });

    if (!grid._carouselBound) {
      grid._carouselBound = true;
      grid.addEventListener('scroll', () => {
        if (grid.scrollLeft > 40 && typeof grid._hydrateRemainingPitches === 'function') {
          grid._hydrateRemainingPitches();
        }
        scheduleControlsUpdate();
      }, { passive: true });
      window.addEventListener('resize', scheduleControlsUpdate, { passive: true });
    }
    const totalCards = grid.childElementCount + (Array.isArray(grid._remainingPitches) ? grid._remainingPitches.length : 0);
    const initNextDisabled = totalCards <= 1;
    const initNextBtn = document.getElementById('featured-next-btn');
    const initFloatNext = document.getElementById('featured-float-next');
    if (initNextBtn) initNextBtn.disabled = initNextDisabled;
    if (initFloatNext) {
      initFloatNext.disabled = initNextDisabled;
      initFloatNext.classList.toggle('opacity-0', initNextDisabled);
      initFloatNext.classList.toggle('pointer-events-none', initNextDisabled);
    }
  }

  if (document.readyState === 'complete') {
    initHomePage();
  } else {
    document.addEventListener('DOMContentLoaded', initHomePage);
  }
})();

function useVoucher(code, isMonthly = false) {
  if (!code) return;
  try {
    const rawDraft = sessionStorage.getItem('sb_booking_draft');
    const draft = rawDraft ? JSON.parse(rawDraft) : {};
    draft.voucherCode = code;
    if (isMonthly || String(code).toUpperCase() === 'DATTHANG15') {
      draft.bookingMode = 'monthly';
    }
    sessionStorage.setItem('sb_booking_draft', JSON.stringify(draft));
  } catch (e) {}

  if (navigator?.clipboard?.writeText) {
    navigator.clipboard.writeText(code).catch(() => {});
  }

  const modeQuery = (isMonthly || String(code).toUpperCase() === 'DATTHANG15') ? '&mode=monthly' : '';
  const url = window.SanBongApp?.getRelativePath
    ? window.SanBongApp.getRelativePath(`booking?voucher=${encodeURIComponent(code)}${modeQuery}`)
    : `/booking?voucher=${encodeURIComponent(code)}${modeQuery}`;
  window.location.href = url;
}
window.useVoucher = useVoucher;
window.copyVoucher = useVoucher;
