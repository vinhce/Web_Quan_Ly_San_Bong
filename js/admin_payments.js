let cachedPendingDeposits = [];

async function renderAdminPayments() {
  if (!isManagerOrAdmin()) return;
  const tbody = document.getElementById('admin-payments-tbody');
  if (!tbody) return;

  let pendingList = [];
  let loadFailed = false;
  let loadErrorMsg = '';

  try {
    const r = await adminFetchJson('../api/admin.php?action=pending_deposits');
    if (r.ok && Array.isArray(r.data)) {
      pendingList = r.data.map(item => ({
        code: item.code,
        time: item.created_at_fmt || item.created_at || item.time || '',
        name: item.name || item.customer_name || item.customerName || 'Khách vãng lai',
        amt: Number(item.deposit_amount || item.amt || 0),
        bank: item.gateway || item.bank || 'VietQR',
        bankTxStatus: item.bank_tx_status || 'Chưa thấy tiền',
        txAmt: Number(item.transfer_amount || 0),
        paidAmt: Number(item.paid_amount || 0)
      }));
    } else if (!r.ok) {
      loadFailed = true;
      loadErrorMsg = r.message || 'Không thể tải danh sách biên lai chờ duyệt từ máy chủ.';
    }
  } catch (err) {
    loadFailed = true;
    loadErrorMsg = 'Không thể kết nối máy chủ để tải danh sách biên lai chờ duyệt.';
    console.warn('Cannot load pending_deposits from API:', err);
  }

  cachedPendingDeposits = pendingList;
  window.cachedPendingDeposits = pendingList;

  const count = pendingList.length;
  const badgeEl = document.getElementById('admin-payments-badge');
  const headerBadgeEl = document.getElementById('admin-payments-header-badge');
  if (badgeEl) {
    badgeEl.textContent = count;
    badgeEl.style.display = count > 0 ? 'inline-block' : 'none';
  }
  if (headerBadgeEl) {
    if (loadFailed) {
      headerBadgeEl.className = 'px-3 py-1 rounded-full bg-rose-100 text-rose-700 text-xs font-bold';
      headerBadgeEl.textContent = 'Lỗi tải dữ liệu';
    } else if (count === 0) {
      headerBadgeEl.className = 'px-3 py-1 rounded-full bg-emerald-100 text-emerald-700 text-xs font-bold';
      headerBadgeEl.textContent = '✓ Đã duyệt hết';
    } else {
      headerBadgeEl.className = 'px-3 py-1 rounded-full bg-[#FEF3C7] text-[#D97706] text-xs font-bold';
      headerBadgeEl.textContent = count + ' Đang chờ';
    }
  }

  if (loadFailed) {
    tbody.innerHTML = `
      <tr>
        <td colspan="7" class="py-10 text-center text-red-600 font-semibold">
          ${escapeSearchHTML(loadErrorMsg)}
        </td>
      </tr>
    `;
    return;
  }

  if (pendingList.length === 0) {
    tbody.innerHTML = `
      <tr>
        <td colspan="7" class="py-12 text-center text-[#64748B]">
          <div class="flex flex-col items-center justify-center gap-2">
            <span class="text-3xl">🎉</span>
            <span class="font-bold text-[#0F172A] text-sm">Không có biên lai nào chờ duyệt</span>
            <span class="text-xs text-[#94A3B8]">Tất cả giao dịch chuyển khoản VietQR đã được xử lý xong.</span>
          </div>
        </td>
      </tr>
    `;
    return;
  }

  tbody.innerHTML = pendingList.map((item, idx) => {
    const safeCodeAttr = escapeSearchHTML(item.code || '');
    const txStatus = item.bankTxStatus || 'Chưa thấy tiền';
    let txBadgeHtml = '';
    let actionButtonsHtml = '';

    if (txStatus === 'Đã nhận đủ') {
      txBadgeHtml = `<span class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-emerald-100 text-emerald-800">✓ Đã nhận đủ</span>`;
      actionButtonsHtml = `<button data-code="${safeCodeAttr}" onclick="approveDeposit(this.getAttribute('data-code'))" class="btn-sm btn-primary cursor-pointer font-bold">Duyệt cọc</button>`;
    } else if (txStatus === 'Nhận thiếu') {
      txBadgeHtml = `<span class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-amber-100 text-amber-800">⚠️ Nhận thiếu (${window.SanBongApp.formatVND(item.txAmt || item.paidAmt)})</span>`;
      actionButtonsHtml = `<button data-code="${safeCodeAttr}" onclick="approveDepositWithNote(this.getAttribute('data-code'), 'Nhận thiếu')" class="btn-sm btn-primary cursor-pointer font-bold">Duyệt cọc</button>`;
    } else if (txStatus === 'Nhận thừa') {
      txBadgeHtml = `<span class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-blue-100 text-blue-800">ℹ️ Nhận thừa (${window.SanBongApp.formatVND(item.txAmt || item.paidAmt)})</span>`;
      actionButtonsHtml = `<button data-code="${safeCodeAttr}" onclick="approveDepositWithNote(this.getAttribute('data-code'), 'Nhận thừa')" class="btn-sm btn-primary cursor-pointer font-bold">Duyệt cọc</button>`;
    } else {
      txBadgeHtml = `<span class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-slate-100 text-slate-700">⏳ Chưa thấy tiền</span>`;
      actionButtonsHtml = `
        <button data-code="${safeCodeAttr}" onclick="approveDepositManual(this.getAttribute('data-code'))" class="btn-sm btn-secondary cursor-pointer font-bold">Duyệt thủ công</button>
        <button data-code="${safeCodeAttr}" onclick="rejectDeposit(this.getAttribute('data-code'))" class="btn-sm btn-danger-outline cursor-pointer font-bold">Hủy đơn (chưa nhận tiền)</button>
      `;
    }

    return `
    <tr id="pay-row-${idx}" class="hover:bg-slate-50 transition-colors">
      <td class="py-3 px-4 text-[#64748B] whitespace-nowrap">${escapeSearchHTML(formatBankDateTimeVN(item.time || ''))}</td>
      <td class="py-3 px-4 font-mono font-bold text-[#0F172A]">${safeCodeAttr}</td>
      <td class="py-3 px-4 font-semibold">${escapeSearchHTML(item.name || item.customer_name || 'Khách vãng lai')}</td>
      <td class="py-3 px-4 font-extrabold text-[#16A34A]">${window.SanBongApp.formatVND(item.amt)}</td>
      <td class="py-3 px-4 whitespace-nowrap">${txBadgeHtml}</td>
      <td class="py-3 px-4">${escapeSearchHTML(item.bank || '')} (VietQR)</td>
      <td class="py-3 px-4 text-right space-x-2 whitespace-nowrap">
        ${actionButtonsHtml}
      </td>
    </tr>
  `;
  }).join('');
}
window.renderAdminPayments = renderAdminPayments;

async function approveDepositWithNote(code, txStatus) {
  const notePrompt = await adminPrompt(
    'Ghi chú duyệt cọc chênh lệch',
    `Đơn ${code} đang ở trạng thái "${txStatus}".\nBắt buộc nhập ghi chú xử lý chênh lệch để duyệt cọc:`,
    '',
    'Nhập ghi chú xử lý chênh lệch...'
  );
  if (notePrompt === null) return;
  if (!notePrompt.trim()) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast('Bắt buộc nhập ghi chú xử lý chênh lệch để tiếp tục!', 'warning');
    return;
  }
  await approveDeposit(code, notePrompt.trim());
}
window.approveDepositWithNote = approveDepositWithNote;

async function approveDepositManual(code) {
  const refPrompt = await adminPrompt(
    'Duyệt cọc thủ công',
    `Đơn ${code} chưa thấy giao dịch ngân hàng khớp tự động.\nNhập mã tham chiếu chuyển khoản hoặc ghi chú xác thực để duyệt thủ công:`,
    '',
    'Nhập mã tham chiếu hoặc ghi chú...'
  );
  if (refPrompt === null) return;
  if (!refPrompt.trim()) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast('Bắt buộc nhập mã tham chiếu hoặc ghi chú để duyệt thủ công!', 'warning');
    return;
  }
  await approveDeposit(code, refPrompt.trim(), refPrompt.trim());
}
window.approveDepositManual = approveDepositManual;

async function approveDeposit(code, note = '', referenceCode = '') {
  if (!isManagerOrAdmin()) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast('Chỉ Quản lý hoặc Chủ sân mới có quyền duyệt cọc VietQR!', 'error');
    return;
  }
  const btn = document.querySelector(`button[data-code="${code}"]`);
  if (btn) btn.disabled = true;

  try {
    const payload = { code: code, status: 'Đã cọc 30%' };
    if (note) payload.note = note;
    if (referenceCode) payload.reference_code = referenceCode;

    const r = await adminFetchJson('../api/admin.php?action=update_payment', {
      method: 'POST',
      body: JSON.stringify(payload)
    });
    if (!r.ok) {
      if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Không thể duyệt cọc VietQR!', 'error', 4000);
      return;
    }

    await renderAdminPayments();
    if (typeof loadBankTransactions === 'function') await loadBankTransactions();
    if (typeof renderOverviewKPIs === 'function') await renderOverviewKPIs(true);
    if (typeof renderTimelineGantt === 'function') renderTimelineGantt(true);
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast('✓ ĐÃ DUYỆT CỌC THÀNH CÔNG: Đơn ' + code + ' đã kích hoạt mã vé check-in!', 'success', 3500);
  } finally {
    if (btn) btn.disabled = false;
  }
}
window.approveDeposit = approveDeposit;

async function rejectDeposit(code) {
  if (!isManagerOrAdmin()) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast('Chỉ Quản lý hoặc Chủ sân mới có quyền từ chối duyệt cọc!', 'error');
    return;
  }

  const booking = (Array.isArray(cachedPendingDeposits) ? cachedPendingDeposits.find(p => p.code === code) : null)
    || (typeof window.findInPlayBookingSync === 'function' ? window.findInPlayBookingSync(code) : null);
  const custName = booking ? (booking.name || booking.customerName || code) : code;

  const confirmMsg =
    '• Đội bóng: ' + custName + ' (' + code + ')\n' +
    '• Lý do: Đơn chưa nhận được tiền giao dịch chuyển khoản VietQR.\n\n' +
    'HỆ THỐNG SẼ THỰC HIỆN:\n' +
    '1. Hủy đơn đặt sân chưa thanh toán này.\n' +
    '2. GIẢI PHÓNG & NHẢ SÂN TRỐNG NGAY LẬP TỨC để đón khách khác.\n\n' +
    'Bạn có chắc chắn muốn hủy đơn này?';

  const doReject = async () => {
    const r = await adminFetchJson('../api/admin.php?action=update_payment', {
      method: 'POST',
      body: JSON.stringify({ code: code, status: 'Đã hủy' })
    });
    if (!r.ok) {
      if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Không thể hủy đơn!', 'error', 4000);
      return;
    }

    await renderAdminPayments();
    if (typeof loadBankTransactions === 'function') await loadBankTransactions();
    if (typeof renderOverviewKPIs === 'function') await renderOverviewKPIs(true);
    if (typeof renderTimelineGantt === 'function') renderTimelineGantt(true);
    if (typeof initQuickBookingForm === 'function') initQuickBookingForm();
    if (window.SanBongApp?.showToast) {
      window.SanBongApp.showToast('⚡ ĐÃ HỦY ĐƠN: Đơn ' + code + ' đã bị hủy và giải phóng sân.', 'warning', 3500);
    }
  };

  if (window.SanBongApp?.showModal) {
    window.SanBongApp.showModal({
      title: '⚠️ Xác nhận hủy đơn chưa nhận tiền',
      message: confirmMsg,
      type: 'danger',
      confirmText: 'Hủy đơn & Giải phóng sân',
      cancelText: 'Giữ lại chờ',
      onConfirm: doReject
    });
  } else {
    const confirmed = await showAdminConfirm({
      title: '⚠️ Xác nhận hủy đơn chưa nhận tiền',
      message: confirmMsg,
      confirmText: 'Hủy đơn & Giải phóng sân',
      cancelText: 'Giữ lại chờ',
      danger: true
    });
    if (confirmed) await doReject();
  }
}
window.rejectDeposit = rejectDeposit;

function populateReconcileBookingDatalist(candidates) {
  const datalist = document.getElementById('rec-booking-datalist');
  if (!datalist) return;
  const list = Array.isArray(candidates) ? candidates : [];
  datalist.innerHTML = list.map(c => {
    const code = escapeSearchHTML(c.code || '');
    const name = escapeSearchHTML(c.customer_name || c.name || '');
    const pitch = escapeSearchHTML(c.pitch_name || '');
    const slot = escapeSearchHTML(c.slot_time || '');
    const expAmt = Number(c.expected_amount || c.deposit_amount || c.total_price || 0);
    const expStr = expAmt > 0 ? ` - ${window.SanBongApp?.formatVND ? window.SanBongApp.formatVND(expAmt) : expAmt + 'đ'}` : '';
    return `<option value="${code}">${name} (${pitch} ${slot})${expStr}</option>`;
  }).join('');
}

function updateBankFilterButtons(activeFilter) {
  const filters = ['pending', 'resolved', 'all'];
  filters.forEach(f => {
    const btn = document.getElementById(`bank-filter-${f}`);
    if (!btn) return;
    if (f === activeFilter) {
      btn.className = 'px-3 py-1.5 rounded-lg font-bold bg-[#16A34A] text-white cursor-pointer';
    } else {
      btn.className = 'px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-[#475569] hover:bg-slate-200 cursor-pointer';
    }
  });
}

function formatBankDateTimeVN(raw) {
  if (!raw) return '---';
  const s = String(raw).trim();
  const m = s.match(/^(\d{4})-(\d{2})-(\d{2})(?:[T\s](\d{2}):(\d{2}))?/);
  if (m) return `${m[3]}/${m[2]}/${m[1]}${m[4] ? ` ${m[4]}:${m[5]}` : ''}`;
  return s;
}

function buildBankTxQueryParams(filter, page) {
  const activeFilter = filter || window.currentBankTxFilter || 'pending';
  const activePage = Math.max(1, Number(page || window.currentBankTxPage || 1));
  const q = (document.getElementById('bank-tx-search')?.value || '').trim();
  const from = (document.getElementById('bank-tx-from')?.value || '').trim();
  const to = (document.getElementById('bank-tx-to')?.value || '').trim();
  const params = new URLSearchParams({
    action: 'bank_transactions',
    filter: activeFilter,
    page: String(activePage),
    limit: '50'
  });
  if (q) params.set('q', q);
  if (from) params.set('from', from);
  if (to) params.set('to', to);
  return { params, activeFilter, activePage };
}

function exportBankTransactionsCsv() {
  if (!isManagerOrAdmin()) return;
  const { params } = buildBankTxQueryParams(null, 1);
  params.set('export', 'csv');
  window.open(`../api/admin.php?${params.toString()}`, '_blank', 'noopener');
}
window.exportBankTransactionsCsv = exportBankTransactionsCsv;

async function loadBankTransactions(filter = null, page = null) {
  if (!isManagerOrAdmin()) return;
  const { params, activeFilter, activePage } = buildBankTxQueryParams(filter, page);
  window.currentBankTxFilter = activeFilter;
  window.currentBankTxPage = activePage;
  updateBankFilterButtons(activeFilter);

  const tbody = document.getElementById('admin-bank-tx-tbody');
  if (tbody) {
    tbody.innerHTML = '<tr><td colspan="5" class="py-6 px-4 text-center text-[#64748B]"><div class="w-full flex items-center justify-center text-center">Đang tải dữ liệu giao dịch từ ngân hàng...</div></td></tr>';
  }

  const r = await adminFetchJson(`../api/admin.php?${params.toString()}`);
  if (!r.ok || !r.data) {
    if (tbody) {
      tbody.innerHTML = `<tr><td colspan="5" class="py-6 px-4 text-center text-red-500 font-semibold"><div class="w-full flex items-center justify-center text-center">${escapeSearchHTML(r.message || 'Không thể tải danh sách giao dịch ngân hàng.')}</div></td></tr>`;
    }
    return;
  }

  const list = Array.isArray(r.data.transactions) ? r.data.transactions : [];
  window.cachedBankTransactions = list;
  window.cachedCandidateBookings = Array.isArray(r.data.candidate_bookings)
    ? r.data.candidate_bookings
    : (Array.isArray(r.data.candidateBookings) ? r.data.candidateBookings : []);
  populateReconcileBookingDatalist(window.cachedCandidateBookings);

  const badgeCount = Number(r.data.summary?.needActionCount ?? r.data.pending_count ?? r.data.pendingCount ?? 0);
  renderBankTransactions(list, badgeCount, r.data.pagination || null);
}
window.loadBankTransactions = loadBankTransactions;

function renderBankTransactions(list, pendingCount = 0, pagination = null) {
  const tbody = document.getElementById('admin-bank-tx-tbody');
  const badge = document.getElementById('bank-pending-count-badge');
  if (badge) {
    const count = Number(pendingCount || 0);
    badge.textContent = count > 0 ? `${count} Cần xử lý` : '✓ Đã khớp hết';
    badge.className = count > 0
      ? 'px-2.5 py-0.5 rounded-full bg-red-100 text-red-700 text-[11px] font-bold'
      : 'px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-700 text-[11px] font-bold';
  }

  if (!tbody) return;

  const pagEl = document.getElementById('bank-tx-pagination');
  if (!Array.isArray(list) || list.length === 0) {
    if (pagEl) pagEl.innerHTML = '';
    tbody.innerHTML = `
      <tr>
        <td colspan="5" class="py-10 px-4 text-center text-[#64748B]">
          <div class="w-full flex flex-col items-center justify-center text-center gap-2 mx-auto">
            <span class="text-2xl">✅</span>
            <span class="font-bold text-[#0F172A] text-xs text-center">Không có giao dịch ngân hàng nào cần xử lý ở bộ lọc này</span>
            <span class="text-[11px] text-[#94A3B8] text-center">Webhook SePay tự động ghi nhận và đối soát mọi chuyển khoản phát sinh.</span>
          </div>
        </td>
      </tr>
    `;
    return;
  }

  tbody.innerHTML = list.map(tx => {
    const txId = escapeSearchHTML(String(tx.id || ''));
    const bankRef = escapeSearchHTML(tx.reference_code || tx.reference_number || tx.code || '---');
    const timeStr = escapeSearchHTML(formatBankDateTimeVN(tx.transaction_time || tx.transaction_date || tx.created_at || ''));
    const bankName = escapeSearchHTML(tx.bank_name || tx.gateway || 'VietQR');
    const content = escapeSearchHTML(tx.content || tx.transaction_content || tx.description || '---');
    const rawMatchedCode = String(tx.matched_booking_code || tx.detected_booking_code || tx.booking_code || tx.detected_code || '').trim();
    const detectedCode = escapeSearchHTML(rawMatchedCode);
    const origCode = escapeSearchHTML(String(tx.original_booking_code || '').trim());
  const rawReasonNote = String(tx.resolved_note || tx.mismatch_reason || tx.note || '').trim();
    const reasonNote = rawReasonNote
      .replace(/\bSân\s+Sân\b/gi, 'Sân')
      .replace(/(\d{1,3}(?:,\d{3})+)(?=\s*đ)/g, (m) => m.replace(/,/g, '.'));
    const isMaintRefundTx = /bảo trì[\s\S]*hoàn\s*(?:cọc\s*)?100%|Chờ hoàn 100% do bảo trì/i.test(reasonNote);

    const amountIn = Number(tx.transfer_amount ?? tx.amount_in ?? tx.amountIn ?? tx.transferAmount ?? tx.amount ?? 0);
    const expectedAmt = Number(tx.expected_amount ?? tx.expectedAmount ?? 0);
    const rawDiff = tx.diff_amount ?? tx.discrepancy_amount;
    const diffAmt = (rawDiff !== undefined && rawDiff !== null && rawDiff !== '')
      ? Number(rawDiff)
      : (expectedAmt > 0 ? (amountIn - expectedAmt) : 0);

    const rawStatus = String(tx.status || '').toLowerCase();
    const matchSt = String(tx.match_status || tx.reconcile_status || rawStatus || 'unmatched').toLowerCase();
    const isResolved = (
      matchSt === 'matched' ||
      matchSt === 'resolved' ||
      matchSt === 'ignored' ||
      rawStatus === 'matched' ||
      rawStatus === 'resolved' ||
      rawStatus === 'ignored'
    );

    let statusBadge = '';
    if (matchSt === 'matched' || rawStatus === 'matched') {
      statusBadge = '<span class="px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-800 border border-emerald-200 text-[11px] font-bold whitespace-nowrap">✓ Đã khớp</span>';
    } else if (matchSt === 'resolved' || rawStatus === 'resolved') {
      statusBadge = '<span class="px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-800 border border-emerald-200 text-[11px] font-bold whitespace-nowrap">✓ Đã xử lý</span>';
    } else if (matchSt === 'ignored' || rawStatus === 'ignored') {
      statusBadge = '<span class="px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-600 border border-slate-200 text-[11px] font-bold whitespace-nowrap">⊘ Đã bỏ qua</span>';
    } else if (isMaintRefundTx) {
      statusBadge = '<span class="px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 border border-amber-200 text-[11px] font-bold whitespace-nowrap">⚠️ Chờ hoàn 100% do bảo trì</span>';
    } else if (matchSt === 'underpaid' || (expectedAmt > 0 && diffAmt < 0)) {
      statusBadge = '<span class="px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 border border-amber-200 text-[11px] font-bold whitespace-nowrap">⚠️ Thiếu tiền</span>';
    } else if (matchSt === 'overpaid' || (expectedAmt > 0 && diffAmt > 0)) {
      statusBadge = '<span class="px-2.5 py-0.5 rounded-full bg-blue-100 text-blue-800 border border-blue-200 text-[11px] font-bold whitespace-nowrap">ℹ️ Thừa tiền</span>';
    } else {
      statusBadge = '<span class="px-2.5 py-0.5 rounded-full bg-rose-100 text-rose-800 border border-rose-200 text-[11px] font-bold whitespace-nowrap">❌ Chưa khớp đơn</span>';
    }

    let diffText = '';
    if (isMaintRefundTx) {
      diffText = '<span class="text-amber-700 text-[11px] block font-bold">Chờ hoàn 100% do bảo trì</span>';
    } else if (expectedAmt > 0) {
      if (diffAmt === 0) {
        diffText = '<span class="text-emerald-600 text-[11px] block font-semibold">Khớp 100%</span>';
      } else if (diffAmt < 0) {
        diffText = `<span class="text-rose-600 text-[11px] block font-bold">Thiếu: ${window.SanBongApp.formatVND(Math.abs(diffAmt))}</span>`;
      } else {
        diffText = `<span class="text-blue-600 text-[11px] block font-bold">Thừa: +${window.SanBongApp.formatVND(diffAmt)}</span>`;
      }
    } else {
      diffText = '<span class="text-slate-400 text-[11px] block">Chưa liên kết đơn</span>';
    }

    let actions = '';
    if (!isResolved) {
      actions = `
        <div class="inline-flex items-center justify-center text-center gap-1.5 whitespace-nowrap">
          <button type="button" onclick="openReconcileAssignModal('${txId}')" class="px-2.5 py-1 rounded-lg text-[11px] font-bold bg-[#16A34A] hover:bg-[#15803D] text-white shadow-2xs cursor-pointer">Khớp đơn</button>
          <button type="button" onclick="resolveBankTransaction('${txId}', 'resolved')" class="px-2 py-1 rounded-lg text-[11px] font-semibold bg-slate-100 hover:bg-slate-200 text-[#0F172A] border border-slate-300 cursor-pointer" title="Đánh dấu đã xử lý ngoại lệ ngoài hệ thống">Đã xử lý</button>
          <button type="button" onclick="resolveBankTransaction('${txId}', 'ignored')" class="px-2 py-1 rounded-lg text-[11px] font-semibold bg-slate-100 hover:bg-slate-200 text-slate-500 cursor-pointer" title="Giao dịch chuyển nhầm / không thuộc sân bóng">Bỏ qua</button>
        </div>
      `;
    } else {
      actions = `
        <div class="inline-flex items-center justify-center text-center gap-1.5 whitespace-nowrap">
          <span class="text-[11px] text-slate-400">Hoàn tất</span>
        </div>
      `;
    }

    return `
      <tr class="hover:bg-slate-50 transition-colors">
        <td class="py-3 px-4 text-center whitespace-nowrap">
          <div class="flex flex-col items-center justify-center text-center">
            <div class="font-semibold text-[#0F172A]">${timeStr}</div>
            <div class="text-[11px] text-slate-500 font-mono">Ref: ${bankRef}</div>
            <div class="text-[10px] text-slate-400">${bankName}</div>
          </div>
        </td>
        <td class="py-3 px-4 text-center">
          <div class="max-w-xs mx-auto flex flex-col items-center justify-center text-center">
            <div class="font-mono text-xs text-[#0F172A] break-words">${content}</div>
            ${detectedCode ? `<div class="mt-1 flex justify-center"><span class="px-2 py-0.5 rounded bg-indigo-50 border border-indigo-200 text-indigo-800 text-[10px] font-bold font-mono">Mã nhận diện: ${detectedCode}</span></div>` : ''}
            ${(!tx.matched_booking_code && origCode && origCode !== detectedCode) ? `<div class="mt-1 flex justify-center"><span class="px-2 py-0.5 rounded bg-amber-50 border border-amber-200 text-amber-800 text-[10px] font-bold font-mono">Mã gốc: ${origCode}</span></div>` : ''}
            ${reasonNote ? `<div class="mt-1 text-[11px] text-slate-500 italic">Ghi chú: ${escapeSearchHTML(reasonNote)}</div>` : ''}
          </div>
        </td>
        <td class="py-3 px-4 text-center whitespace-nowrap">
          <div class="flex flex-col items-center justify-center text-center">
            <div class="font-extrabold text-[#16A34A] text-xs">+${window.SanBongApp.formatVND(amountIn)}</div>
            ${expectedAmt > 0 ? `<div class="text-[11px] text-slate-500">Cần thu: ${window.SanBongApp.formatVND(expectedAmt)}</div>` : ''}
            ${diffText}
          </div>
        </td>
        <td class="py-3 px-4 text-center whitespace-nowrap">
          <div class="flex items-center justify-center text-center">
            ${statusBadge}
          </div>
        </td>
        <td class="py-3 px-4 text-center">
          <div class="flex items-center justify-center text-center">
            ${actions}
          </div>
        </td>
      </tr>
    `;
  }).join('');

  if (pagEl && pagination) {
    const p = Math.max(1, Number(pagination.page || 1));
    const tp = Math.max(1, Number(pagination.totalPages || 1));
    const total = Math.max(0, Number(pagination.total ?? list.length));
    pagEl.innerHTML = `
      <span>Tổng <b>${total}</b> giao dịch · Trang ${p}/${tp}</span>
      <div class="flex items-center gap-1.5">
        <button type="button" ${p <= 1 ? 'disabled' : ''} onclick="loadBankTransactions(null, ${p - 1})" class="px-2.5 py-1 rounded border border-slate-200 bg-white disabled:opacity-40 cursor-pointer">← Trước</button>
        <button type="button" ${p >= tp ? 'disabled' : ''} onclick="loadBankTransactions(null, ${p + 1})" class="px-2.5 py-1 rounded border border-slate-200 bg-white disabled:opacity-40 cursor-pointer">Sau →</button>
      </div>
    `;
  } else if (pagEl) {
    pagEl.innerHTML = '';
  }
}

function openReconcileAssignModal(txId) {
  if (!isManagerOrAdmin()) return;
  const modal = document.getElementById('reconcile-assign-modal');
  if (!modal) return;

  const txList = window.cachedBankTransactions || [];
  const tx = txList.find(t => String(t.id) === String(txId));
  const idInput = document.getElementById('rec-tx-id');
  const infoBox = document.getElementById('rec-tx-info');
  const codeInput = document.getElementById('rec-booking-code');
  const statusSelect = document.getElementById('rec-target-status');
  const noteInput = document.getElementById('rec-assign-note');

  if (idInput) idInput.value = txId;

  let prefillCode = '';
  if (tx) {
    prefillCode = String(tx.matched_booking_code || tx.detected_booking_code || tx.booking_code || tx.detected_code || '').trim();
    const amountIn = Number(tx.transfer_amount ?? tx.amount_in ?? tx.transferAmount ?? tx.amount ?? 0);
    if (infoBox) {
      infoBox.innerHTML = `
        <div class="flex items-center justify-between">
          <span class="font-bold text-[#0F172A]">Giao dịch #${escapeSearchHTML(String(tx.id))}</span>
          <span class="font-extrabold text-[#16A34A]">+${window.SanBongApp.formatVND(amountIn)}</span>
        </div>
        <div class="text-[11px] text-slate-500">Ref: <b>${escapeSearchHTML(tx.reference_code || tx.code || '---')}</b> · ${escapeSearchHTML(formatBankDateTimeVN(tx.transaction_time || tx.transaction_date || tx.created_at || ''))}</div>
        <div class="text-[11px] font-mono bg-white p-1.5 rounded border border-slate-200 break-words mt-1">${escapeSearchHTML(tx.content || tx.description || '---')}</div>
      `;
    }
  } else if (infoBox) {
    infoBox.innerHTML = `<span class="text-slate-500 font-mono">ID Giao dịch: #${escapeSearchHTML(String(txId))}</span>`;
  }

  populateReconcileBookingDatalist(window.cachedCandidateBookings);

  if (codeInput) codeInput.value = prefillCode;
  if (statusSelect) statusSelect.value = 'auto';
  if (noteInput) noteInput.value = '';

  modal.classList.remove('hidden');
  modal.classList.add('flex');
  if (codeInput) setTimeout(() => codeInput.focus(), 100);
}
window.openReconcileAssignModal = openReconcileAssignModal;

function closeReconcileAssignModal() {
  const modal = document.getElementById('reconcile-assign-modal');
  if (modal) {
    modal.classList.add('hidden');
    modal.classList.remove('flex');
  }
}
window.closeReconcileAssignModal = closeReconcileAssignModal;

async function submitReconcileAssign(e) {
  if (e && e.preventDefault) e.preventDefault();
  if (!isManagerOrAdmin()) return;

  const txId = (document.getElementById('rec-tx-id')?.value || '').trim();
  const bookingCode = (document.getElementById('rec-booking-code')?.value || '').trim().toUpperCase();
  const targetStatus = document.getElementById('rec-target-status')?.value || 'auto';
  const note = (document.getElementById('rec-assign-note')?.value || '').trim();

  if (!txId || !bookingCode) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast('Vui lòng nhập mã đơn đặt sân cần gán!', 'warning');
    return;
  }

  const r = await adminFetchJson('../api/admin.php?action=bank_transactions', {
    method: 'POST',
    body: JSON.stringify({
      sub_action: 'assign_booking',
      tx_id: txId,
      id: txId,
      booking_code: bookingCode,
      target_payment_status: targetStatus,
      target_status: targetStatus,
      note: note
    })
  });
  if (!r.ok) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Lỗi khi gán giao dịch vào đơn!', 'error', 4000);
    return;
  }
  const serverMsg = r.message || '';

  closeReconcileAssignModal();
  await loadBankTransactions();
  renderAdminPayments();
  if (typeof renderOverviewKPIs === 'function') await renderOverviewKPIs(true);
  if (typeof renderTimelineGantt === 'function') renderTimelineGantt(true);
  if (isOwnerAdmin() && typeof loadAdminLogs === 'function') loadAdminLogs(1);

  if (window.SanBongApp?.showToast) {
    window.SanBongApp.showToast(serverMsg || `🔗 Đã gán giao dịch vào đơn #${bookingCode} và cập nhật trạng thái thanh toán!`, 'success', 3500);
  }
}
window.submitReconcileAssign = submitReconcileAssign;

async function resolveBankTransaction(txId, status = 'resolved') {
  if (!isManagerOrAdmin() || !txId) return;

  const targetResStatus = status === 'ignored' ? 'ignored' : 'resolved';
  const defaultNote = targetResStatus === 'ignored'
    ? 'Giao dịch không thuộc đơn đặt sân'
    : 'Đã kiểm tra & hoàn tất xử lý đối soát';
  const promptMsg = targetResStatus === 'ignored'
    ? 'Nhập ghi chú lý do bỏ qua giao dịch này (Bắt buộc):'
    : 'Nhập ghi chú xác nhận đã xử lý giao dịch này (Bắt buộc):';

  const rawNote = await showAdminPrompt({
    title: targetResStatus === 'ignored' ? 'Bỏ qua giao dịch ngân hàng' : 'Xác nhận đã xử lý giao dịch',
    message: promptMsg,
    defaultValue: defaultNote,
    placeholder: 'Nhập ghi chú xử lý...',
    confirmText: targetResStatus === 'ignored' ? 'Bỏ qua giao dịch' : 'Xác nhận đã xử lý',
    cancelText: 'Hủy',
    danger: targetResStatus === 'ignored'
  });
  if (rawNote === null) return;
  const note = String(rawNote).trim();
  if (!note) {
    if (window.SanBongApp?.showToast) {
      window.SanBongApp.showToast('Vui lòng nhập ghi chú xử lý không để trống!', 'warning', 3000);
    }
    return;
  }

  const r = await adminFetchJson('../api/admin.php?action=bank_transactions', {
    method: 'POST',
    body: JSON.stringify({
      sub_action: 'resolve',
      tx_id: txId,
      id: txId,
      resolution_status: targetResStatus,
      status: targetResStatus,
      note: note
    })
  });
  if (!r.ok) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Không thể cập nhật trạng thái giao dịch!', 'error', 4000);
    return;
  }
  const serverMsg = r.message || '';

  await loadBankTransactions();
  if (isOwnerAdmin() && typeof loadAdminLogs === 'function') loadAdminLogs(1);
  if (window.SanBongApp?.showToast) {
    window.SanBongApp.showToast(
      serverMsg || (targetResStatus === 'ignored'
        ? '⊘ Đã đánh dấu Bỏ qua giao dịch ngân hàng!'
        : '✓ Đã đánh dấu giao dịch ngân hàng là Đã xử lý!'),
      'success',
      3000
    );
  }
}
window.resolveBankTransaction = resolveBankTransaction;

let currentRefundFilter = 'pending';
let cachedPendingRefunds = [];

async function renderPendingRefunds(filter = null) {
  const tbody = document.getElementById('admin-pending-refunds-tbody');
  if (!tbody) return;

  if (filter) currentRefundFilter = filter;
  ['pending', 'done', 'all'].forEach(f => {
    const btn = document.getElementById(`refund-filter-${f}`);
    if (!btn) return;
    btn.className = (f === currentRefundFilter)
      ? 'px-3 py-1.5 rounded-lg font-bold bg-[#16A34A] text-white cursor-pointer'
      : 'px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-[#475569] hover:bg-slate-200 cursor-pointer';
  });

  let rows = [];
  let summary = { pendingCount: 0, pendingAmount: 0, overdue24hCount: 0, managerRefundLimitVnd: 500000, actorRole: 'staff' };
  let loadErr = '';

  try {
    const r = await adminFetchJson(`../api/admin.php?action=pending_refunds&status=${encodeURIComponent(currentRefundFilter)}`);
    if (r.ok && Array.isArray(r.data)) {
      rows = r.data;
      const srvSummary = (r.json && r.json.summary) || (r.data && r.data.summary) || r.summary;
      if (srvSummary && typeof srvSummary === 'object') {
        summary = Object.assign(summary, srvSummary);
      }
    } else if (!r.ok) {
      loadErr = r.message || 'Không thể tải danh sách chờ hoàn cọc.';
    }
  } catch (e) {
    loadErr = 'Lỗi kết nối khi tải danh sách chờ hoàn cọc.';
  }

  cachedPendingRefunds = rows;
  const fmt = window.SanBongApp?.formatVND || (n => Number(n || 0).toLocaleString('vi-VN') + 'đ');

  const countBadge = document.getElementById('refund-pending-count-badge');
  if (countBadge) {
    countBadge.textContent = `${summary.pendingCount} Chờ hoàn (${fmt(summary.pendingAmount)})`;
  }
  if (!isManagerOrAdmin()) {
    const navBadge = document.getElementById('admin-payments-badge');
    if (navBadge) {
      navBadge.textContent = summary.pendingCount > 0 ? summary.pendingCount : '';
      navBadge.style.display = summary.pendingCount > 0 ? 'inline-block' : 'none';
    }
  }
  const overdueBadge = document.getElementById('refund-overdue-count-badge');
  if (overdueBadge) {
    overdueBadge.classList.toggle('hidden', !(summary.overdue24hCount > 0));
    overdueBadge.textContent = `${summary.overdue24hCount} Quá 24h`;
  }
  const hintEl = document.getElementById('refund-role-hint');
  if (hintEl) {
    if (isOwnerAdmin()) {
      hintEl.textContent = `Chủ sân (Admin): Toàn quyền xem STK, VietQR, xác nhận Đã hoàn (mọi mức tiền), sửa hoặc hủy yêu cầu. Hạn mức Manager hiện tại: ${fmt(summary.managerRefundLimitVnd)}.`;
    } else if (isManagerOrAdmin()) {
      hintEl.textContent = `Quản lý (Manager): Xem STK đầy đủ & xác nhận Đã hoàn cho đơn dưới ${fmt(summary.managerRefundLimitVnd)}. Đơn từ ${fmt(summary.managerRefundLimitVnd)} trở lên cần Admin xác nhận.`;
    } else {
      hintEl.textContent = 'Nhân viên (Staff): Chỉ xem danh sách chờ hoàn (số tài khoản được che bảo mật), không có quyền xem STK đầy đủ hoặc bấm Đã hoàn.';
    }
  }

  if (loadErr) {
    tbody.innerHTML = `<tr><td colspan="7" class="py-8 text-center text-red-600 font-semibold">${escapeSearchHTML(loadErr)}</td></tr>`;
    return;
  }

  if (rows.length === 0) {
    tbody.innerHTML = `<tr><td colspan="7" class="py-10 text-center text-[#64748B]">Không có yêu cầu hoàn cọc nào ở mục này.</td></tr>`;
    return;
  }

  const isFlagTrue = (val) => val === true || Number(val) === 1 || (typeof val === 'string' && val.trim().toLowerCase() === 'true');
  tbody.innerHTML = rows.map(item => {
    const safeCode = escapeSearchHTML(item.code || '');
    const safeCodeJs = escapeJsAttr(item.code || '');
    const isPending = item.refundStatus === 'pending';
    const isCashRefund = isFlagTrue(item.isCashRefund);
    const isOverdue24h = isFlagTrue(item.isOverdue24h);
    const canConfirm = isFlagTrue(item.canConfirm);
    const canEditOrCancel = isFlagTrue(item.canEditOrCancel);
    const bankLine = isCashRefund
      ? `<span class="font-semibold text-emerald-700">💵 Tiền mặt tại quầy</span>`
      : `<div class="font-semibold text-[#0F172A]">${escapeSearchHTML(item.refundBankName || '---')}</div>
         <div class="font-mono text-[11px] text-[#475569]">${escapeSearchHTML(item.refundAccountMasked || '****')}${item.refundAccountName ? ' · ' + escapeSearchHTML(item.refundAccountName) : ''}</div>`;

    const waitBadge = isPending
      ? (isOverdue24h
          ? `<span class="inline-block mt-0.5 px-2 py-0.5 rounded bg-red-100 text-red-700 text-[10px] font-bold">Quá ${item.hoursWaiting}h (&gt;24h)</span>`
          : `<span class="inline-block mt-0.5 px-2 py-0.5 rounded bg-amber-50 text-amber-800 text-[10px] font-semibold">Chờ ${item.hoursWaiting}h</span>`)
      : `<span class="inline-block mt-0.5 px-2 py-0.5 rounded bg-emerald-50 text-emerald-700 text-[10px] font-semibold">Đã xong</span>`;

    const statusBadge = isPending
      ? `<span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-800 whitespace-nowrap">${escapeSearchHTML(item.paymentStatus || 'Chờ hoàn cọc')}</span>`
      : `<span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 text-emerald-800 whitespace-nowrap">${escapeSearchHTML(item.paymentStatus || 'Đã hoàn cọc')}</span>
         ${item.refundTransferRef ? `<div class="text-[10px] font-mono text-[#64748B] mt-0.5">GD: ${escapeSearchHTML(item.refundTransferRef)}</div>` : ''}`;

    let actionsHtml = '';
    if (!isManagerOrAdmin()) {
      actionsHtml = `<span class="text-[11px] text-[#64748B] italic">Chỉ xem</span>`;
    } else if (isPending) {
      if (canConfirm) {
        actionsHtml += `<button type="button" onclick="openRefundProcessModal('${safeCodeJs}')" class="btn-sm btn-primary font-bold cursor-pointer">Xem STK &amp; Đã hoàn</button> `;
      } else {
        actionsHtml += `<button type="button" onclick="openRefundProcessModal('${safeCodeJs}')" class="btn-sm btn-secondary font-semibold cursor-pointer">Xem STK (Cần Admin duyệt)</button> `;
      }
      if (canEditOrCancel) {
        actionsHtml += `<button type="button" onclick="openRefundEditModal('${safeCodeJs}')" class="btn-sm btn-secondary font-semibold cursor-pointer">Sửa</button> `;
        actionsHtml += `<button type="button" onclick="cancelRefundRequestAdmin('${safeCodeJs}')" class="btn-sm btn-danger-outline font-semibold cursor-pointer">Hủy YC</button>`;
      }
    } else {
      actionsHtml = `<button type="button" onclick="openRefundProcessModal('${safeCodeJs}')" class="btn-sm btn-secondary font-semibold cursor-pointer">Chi tiết</button>`;
    }

    return `
      <tr class="hover:bg-slate-50 transition-colors">
        <td class="py-3 px-3 whitespace-nowrap text-[#475569]">
          <div class="font-semibold">${escapeSearchHTML(formatBankDateTimeVN(item.refundRequestedAt || ''))}</div>
          ${waitBadge}
        </td>
        <td class="py-3 px-3">
          <div class="font-mono font-bold text-[#0F172A]">#${safeCode}</div>
          <div class="text-[11px] text-[#64748B]">${escapeSearchHTML(item.pitchName || '')} · ${escapeSearchHTML(formatBankDateTimeVN(item.bookingDate || ''))}</div>
        </td>
        <td class="py-3 px-3">
          <div class="font-semibold text-[#0F172A]">${escapeSearchHTML(item.customerName || '')}</div>
          <div class="text-[11px] font-mono text-[#64748B]">${escapeSearchHTML(item.phone || '')}</div>
        </td>
        <td class="py-3 px-3 text-right font-extrabold text-[#D97706] whitespace-nowrap">${fmt(item.refundAmount)}</td>
        <td class="py-3 px-3">${bankLine}</td>
        <td class="py-3 px-3">${statusBadge}</td>
        <td class="py-3 px-3 text-right whitespace-nowrap space-x-1">${actionsHtml}</td>
      </tr>
    `;
  }).join('');
}
window.renderPendingRefunds = renderPendingRefunds;

function closeRefundProcessModal() {
  const modal = document.getElementById('refund-process-modal');
  if (modal) {
    modal.classList.add('hidden');
    modal.classList.remove('flex');
  }
}
window.closeRefundProcessModal = closeRefundProcessModal;

async function openRefundProcessModal(code) {
  if (!isManagerOrAdmin()) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast('Staff không có quyền xem STK đầy đủ hoặc xác nhận hoàn cọc!', 'error');
    return;
  }
  const r = await adminFetchJson('../api/admin.php?action=refund_reveal_account', {
    method: 'POST',
    body: JSON.stringify({ code })
  });
  if (!r.ok || !r.data) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Không thể tải thông tin hoàn cọc.', 'error');
    return;
  }
  const isFlagTrue = (val) => val === true || Number(val) === 1 || (typeof val === 'string' && val.trim().toLowerCase() === 'true');
  const d = r.data;
  const isCashRefund = isFlagTrue(d.isCashRefund);
  const canConfirm = isFlagTrue(d.canConfirm);
  const overManagerLimit = isFlagTrue(d.overManagerLimit);
  const fmt = window.SanBongApp?.formatVND || (n => Number(n || 0).toLocaleString('vi-VN') + 'đ');
  document.getElementById('refund-proc-code').value = d.code || code;
  const subEl = document.getElementById('refund-process-subtitle');
  if (subEl) subEl.textContent = `Đơn #${d.code} · ${d.customerName || ''} (${d.phone || ''})`;

  const qrWrap = document.getElementById('refund-proc-vietqr-wrap');
  const qrImg = document.getElementById('refund-proc-vietqr-img');
  const memoEl = document.getElementById('refund-proc-memo-note');
  if (qrWrap && qrImg) {
    if (d.vietqrUrl && !isCashRefund) {
      qrImg.src = d.vietqrUrl;
      if (memoEl) memoEl.textContent = `Nội dung CK: ${d.transferContent || ('HOAN COC ' + d.code)}`;
      qrWrap.classList.remove('hidden');
    } else {
      qrWrap.classList.add('hidden');
      qrImg.removeAttribute('src');
    }
  }

  const infoEl = document.getElementById('refund-proc-info');
  if (infoEl) {
    infoEl.innerHTML = isCashRefund
      ? `<div>• Số tiền hoàn: <strong class="text-[#DC2626] text-sm">${fmt(d.refundAmount)}</strong></div>
         <div>• Phương thức: <strong>Nhận lại tiền mặt tại quầy</strong></div>`
      : `<div>• Số tiền hoàn: <strong class="text-[#DC2626] text-sm">${fmt(d.refundAmount)}</strong></div>
         <div>• Ngân hàng: <strong>${escapeSearchHTML(d.refundBankName || '')}</strong></div>
         <div>• Số tài khoản: <strong class="font-mono text-sm text-[#0F172A]">${escapeSearchHTML(d.refundAccountNo || '')}</strong></div>
         <div>• Chủ tài khoản: <strong>${escapeSearchHTML(d.refundAccountName || '')}</strong></div>
         <div>• Nội dung CK: <strong class="font-mono">${escapeSearchHTML(d.transferContent || ('HOAN COC ' + d.code))}</strong></div>`;
  }

  const isPending = d.refundStatus === 'pending';
  const warnEl = document.getElementById('refund-proc-limit-warn');
  const refWrap = document.getElementById('refund-proc-ref-wrap');
  const refInput = document.getElementById('refund-proc-transfer-ref');
  const submitBtn = document.getElementById('btn-confirm-refund-submit');

  if (warnEl) {
    if (isPending && !canConfirm && overManagerLimit) {
      warnEl.textContent = `⚠️ Đơn hoàn ${fmt(d.refundAmount)} đạt/vượt hạn mức Quản lý (${fmt(d.managerRefundLimitVnd)}). Chỉ Chủ sân (Admin) mới được bấm Xác nhận Đã hoàn.`;
      warnEl.classList.remove('hidden');
    } else {
      warnEl.classList.add('hidden');
    }
  }
  if (refWrap) refWrap.classList.toggle('hidden', !isPending || !canConfirm);
  if (refInput) refInput.value = '';
  if (submitBtn) submitBtn.classList.toggle('hidden', !isPending || !canConfirm);

  const modal = document.getElementById('refund-process-modal');
  if (modal) {
    modal.classList.remove('hidden');
    modal.classList.add('flex');
  }
}
window.openRefundProcessModal = openRefundProcessModal;

async function submitConfirmRefund(e) {
  if (e && e.preventDefault) e.preventDefault();
  const code = (document.getElementById('refund-proc-code')?.value || '').trim();
  const ref = (document.getElementById('refund-proc-transfer-ref')?.value || '').trim();
  const btn = document.getElementById('btn-confirm-refund-submit');
  if (!code || !ref) return;
  if (btn) btn.disabled = true;

  const r = await adminFetchJson('../api/admin.php?action=confirm_refund', {
    method: 'POST',
    body: JSON.stringify({ code, refund_transfer_ref: ref })
  });
  if (btn) btn.disabled = false;
  if (!r.ok) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Không thể xác nhận hoàn cọc!', 'error', 4000);
    return;
  }
  closeRefundProcessModal();
  if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || '✓ Đã xác nhận hoàn cọc!', 'success', 3500);
  await renderPendingRefunds();
  if (isOwnerAdmin() && typeof loadAdminLogs === 'function') loadAdminLogs(1);
}
window.submitConfirmRefund = submitConfirmRefund;

function closeRefundEditModal() {
  const modal = document.getElementById('refund-edit-modal');
  if (modal) {
    modal.classList.add('hidden');
    modal.classList.remove('flex');
  }
}
window.closeRefundEditModal = closeRefundEditModal;

function toggleRefundEditMethod() {
  const isCash = (document.getElementById('refund-edit-method')?.value === 'cash');
  const wrap = document.getElementById('refund-edit-bank-fields');
  if (wrap) wrap.classList.toggle('hidden', isCash);
}
window.toggleRefundEditMethod = toggleRefundEditMethod;

function openRefundEditModal(code) {
  if (!isOwnerAdmin()) return;
  const row = cachedPendingRefunds.find(x => x.code === code);
  document.getElementById('refund-edit-code').value = code;
  const methodEl = document.getElementById('refund-edit-method');
  const isFlagTrue = (val) => val === true || Number(val) === 1 || (typeof val === 'string' && val.trim().toLowerCase() === 'true');
  const isCashRef = row ? isFlagTrue(row.isCashRefund) : false;
  if (methodEl) methodEl.value = isCashRef ? 'cash' : 'bank';
  document.getElementById('refund-edit-bank').value = (row && !isCashRef) ? (row.refundBankName || '') : '';
  document.getElementById('refund-edit-acc-no').value = '';
  document.getElementById('refund-edit-acc-name').value = (row && !isCashRef) ? (row.refundAccountName || '') : '';
  toggleRefundEditMethod();
  const modal = document.getElementById('refund-edit-modal');
  if (modal) {
    modal.classList.remove('hidden');
    modal.classList.add('flex');
  }
}
window.openRefundEditModal = openRefundEditModal;

async function submitEditRefundRequest(e) {
  if (e && e.preventDefault) e.preventDefault();
  const code = (document.getElementById('refund-edit-code')?.value || '').trim();
  const method = document.getElementById('refund-edit-method')?.value || 'bank';
  const payload = { code, refund_method: method };
  if (method === 'cash') {
    payload.refund_bank_name = 'Tiền mặt tại quầy';
  } else {
    payload.refund_bank_name = (document.getElementById('refund-edit-bank')?.value || '').trim();
    payload.refund_account_no = (document.getElementById('refund-edit-acc-no')?.value || '').replace(/\s+/g, '').trim();
    payload.refund_account_name = (document.getElementById('refund-edit-acc-name')?.value || '').trim();
  }
  const r = await adminFetchJson('../api/admin.php?action=update_refund_request', {
    method: 'POST',
    body: JSON.stringify(payload)
  });
  if (!r.ok) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Không thể cập nhật thông tin hoàn cọc.', 'error');
    return;
  }
  closeRefundEditModal();
  if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Đã cập nhật thông tin hoàn cọc.', 'success');
  await renderPendingRefunds();
}
window.submitEditRefundRequest = submitEditRefundRequest;

async function cancelRefundRequestAdmin(code) {
  if (!isOwnerAdmin()) return;
  const reason = await adminPrompt(
    'Hủy yêu cầu hoàn cọc (Admin)',
    `Nhập lý do hủy yêu cầu hoàn cọc cho đơn #${code} (tối thiểu 5 ký tự):`,
    '',
    'VD: Khách đổi sang bảo lưu lịch đá...'
  );
  if (reason === null) return;
  const cleanReason = String(reason).trim();
  if (cleanReason.length < 5) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast('Lý do hủy phải có ít nhất 5 ký tự.', 'warning');
    return;
  }
  const r = await adminFetchJson('../api/admin.php?action=cancel_refund_request', {
    method: 'POST',
    body: JSON.stringify({ code, reason: cleanReason })
  });
  if (!r.ok) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Không thể hủy yêu cầu hoàn cọc.', 'error');
    return;
  }
  if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Đã hủy yêu cầu hoàn cọc.', 'success');
  await renderPendingRefunds();
}
window.cancelRefundRequestAdmin = cancelRefundRequestAdmin;
