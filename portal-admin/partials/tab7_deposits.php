      <!-- TAB 7: THANH TOÁN & DUYỆT CỌC VIETQR (Frame 17) -->
      <!-- ========================================== -->
      <div id="tab-content-payments" class="space-y-4 hidden">
        <?php if (!empty($isManagerOrAdmin)): ?>
        <div class="ui-card p-4 flex items-center justify-between">
          <div>
            <h3 class="font-heading font-bold text-base text-[#0F172A]">Danh sách biên lai chuyển khoản VietQR chờ duyệt</h3>
            <p class="text-xs text-[#64748B]">Bấm "Duyệt cọc" để xác nhận giữ sân và phát hành mã QR check-in cho khách</p>
          </div>
          <span id="admin-payments-header-badge" class="px-3 py-1 rounded-full bg-[#FEF3C7] text-[#D97706] text-xs font-bold">2 Đang chờ</span>
        </div>

        <div class="ui-card overflow-hidden">
          <div class="overflow-x-auto">
            <table class="w-full text-left text-xs min-w-[640px]">
              <thead class="bg-[#F8FAFC] border-b border-[#E2E8F0] text-[#475569] font-bold">
                <tr>
                  <th class="py-3 px-4">Thời gian</th>
                  <th class="py-3 px-4">Mã đơn</th>
                  <th class="py-3 px-4">Khách hàng</th>
                  <th class="py-3 px-4">Số tiền cọc</th>
                  <th class="py-3 px-4">Giao dịch ngân hàng</th>
                  <th class="py-3 px-4">Ngân hàng</th>
                  <th class="py-3 px-4 text-right">Thao tác</th>
                </tr>
              </thead>
              <tbody id="admin-payments-tbody" class="divide-y divide-[#E2E8F0]">
                <!-- Rendered dynamically with 1-click Approve -->
              </tbody>
            </table>
          </div>
          <div id="bank-tx-pagination" class="flex flex-wrap items-center justify-between gap-2 text-xs text-[#64748B]"></div>
        </div>

        <!-- KHỐI 2: ĐỐI SOÁT WEBHOOK NGÂN HÀNG & HÀNG CHỜ GIAO DỊCH CHƯA KHỚP -->
        <div id="bank-reconcile-section" class="ui-card p-5 space-y-4 border border-slate-200">
          <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 border-b border-[#E2E8F0] pb-4">
            <div class="flex items-start gap-3">
              <div class="w-10 h-10 rounded-xl bg-indigo-50 border border-indigo-200 text-indigo-700 flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
              </div>
              <div>
                <div class="flex flex-wrap items-center gap-2">
                  <h3 class="font-heading font-bold text-base text-[#0F172A]">Đối Soát Webhook Ngân Hàng &amp; Hàng Chờ Giao Dịch Chưa Khớp</h3>
                  <span id="bank-pending-count-badge" class="px-2.5 py-0.5 rounded-full bg-red-100 text-red-700 text-[11px] font-bold">0 Cần xử lý</span>
                </div>
                <p class="text-xs text-[#64748B] mt-0.5">Tự động bắt giao dịch sai nội dung, chuyển thiếu hoặc chuyển thừa từ SePay để nhân sự gán tay vào đơn</p>
              </div>
            </div>

            <div class="flex flex-wrap items-center gap-1.5 text-xs">
              <button type="button" id="bank-filter-pending" onclick="loadBankTransactions('pending', 1)" class="px-3 py-1.5 rounded-lg font-bold bg-[#16A34A] text-white cursor-pointer">Tất cả chưa khớp / Lệch tiền</button>
              <button type="button" id="bank-filter-resolved" onclick="loadBankTransactions('resolved', 1)" class="px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-[#475569] hover:bg-slate-200 cursor-pointer">Đã đối soát</button>
              <button type="button" id="bank-filter-all" onclick="loadBankTransactions('all', 1)" class="px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-[#475569] hover:bg-slate-200 cursor-pointer">Tất cả giao dịch</button>
              <button type="button" onclick="exportBankTransactionsCsv()" class="px-3 py-1.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 font-bold cursor-pointer">Xuất CSV</button>
              <button type="button" onclick="loadBankTransactions()" class="px-3 py-1.5 rounded-lg bg-[#0F172A] hover:bg-slate-800 text-white font-bold cursor-pointer">Làm mới</button>
            </div>
          </div>

          <div class="flex flex-wrap items-center gap-2 text-xs">
            <input type="text" id="bank-tx-search" placeholder="Tìm mã đơn, nội dung CK, Ref..." oninput="clearTimeout(window._bankTxSearchTimer);window._bankTxSearchTimer=setTimeout(()=>loadBankTransactions(null,1),350)" class="input-field flex-1 min-w-[200px]">
            <input type="date" id="bank-tx-from" onchange="loadBankTransactions(null, 1)" class="input-field w-auto" aria-label="Từ ngày">
            <input type="date" id="bank-tx-to" onchange="loadBankTransactions(null, 1)" class="input-field w-auto" aria-label="Đến ngày">
          </div>

          <div class="overflow-x-auto border border-[#E2E8F0] rounded-xl">
            <table class="w-full text-center text-xs min-w-[780px]">
              <thead class="bg-[#F8FAFC] border-b border-[#E2E8F0] text-[#475569] font-bold">
                <tr>
                  <th class="py-3 px-4 text-center">Thời gian / Mã GD</th>
                  <th class="py-3 px-4 text-center">Nội dung chuyển khoản &amp; Mã nhận diện</th>
                  <th class="py-3 px-4 text-center">Số tiền nhận / Cần thu</th>
                  <th class="py-3 px-4 text-center">Trạng thái đối soát</th>
                  <th class="py-3 px-4 text-center">Thao tác</th>
                </tr>
              </thead>
              <tbody id="admin-bank-tx-tbody" class="divide-y divide-[#E2E8F0]">
                <tr>
                  <td colspan="5" class="py-8 px-4 text-center text-[#64748B]">
                    <div class="w-full flex flex-col items-center justify-center text-center">
                      Đang tải danh sách giao dịch ngân hàng...
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div id="bank-tx-pagination" class="flex flex-wrap items-center justify-between gap-2 text-xs text-[#64748B]"></div>
        </div>

        <!-- Modal Gán Giao Dịch Ngân Hàng Vào Đơn Đặt Sân -->
        <div id="reconcile-assign-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm items-center justify-center p-4 overflow-y-auto" onclick="if(event.target===this) closeReconcileAssignModal()">
          <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 w-full max-w-lg overflow-hidden my-auto">
            <div class="px-5 py-4 bg-[#0F172A] text-white flex items-center justify-between">
              <div class="flex items-center gap-2.5">
                <span class="w-8 h-8 rounded-lg bg-white/10 flex items-center justify-center text-indigo-400">
                  <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/></svg>
                </span>
                <div>
                  <h4 id="reconcile-assign-modal-title" class="font-heading font-extrabold text-sm">Gán Giao Dịch Ngân Hàng Vào Đơn Đặt Sân</h4>
                  <p class="text-[11px] text-slate-300">Khớp tay giao dịch sai nội dung / lệch tiền vào đúng mã đơn khách đặt</p>
                </div>
              </div>
              <button type="button" onclick="closeReconcileAssignModal()" class="w-8 h-8 rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white font-bold text-sm flex items-center justify-center cursor-pointer">✕</button>
            </div>

            <form onsubmit="submitReconcileAssign(event)" class="p-5 space-y-4 text-xs">
              <input type="hidden" id="rec-tx-id">
              <div id="rec-tx-info" class="p-3.5 rounded-xl bg-slate-50 border border-slate-200 space-y-1 text-xs text-[#334155]"></div>

              <div>
                <label for="rec-booking-code" class="block font-bold text-[#475569] mb-1">Mã đơn đặt sân cần gán *</label>
                <input type="text" id="rec-booking-code" list="rec-booking-datalist" required placeholder="Nhập hoặc chọn mã đơn đặt sân..." class="input-field w-full font-mono font-bold uppercase text-[#0F172A]">
                <datalist id="rec-booking-datalist"></datalist>
              </div>

              <div>
                <label class="block font-bold text-[#475569] mb-1">Trạng thái thanh toán sau khi khớp *</label>
                <select id="rec-target-status" class="input-field w-full font-semibold">
                  <option value="auto">Tự động theo số tiền đã nhận</option>
                  <option value="Đã cọc 30%">Xác nhận Đã cọc 30%</option>
                  <option value="Đã thanh toán 100%">Xác nhận Đã thanh toán 100%</option>
                </select>
              </div>

              <div>
                <label class="block font-bold text-[#475569] mb-1">Ghi chú đối soát</label>
                <input type="text" id="rec-assign-note" placeholder="VD: Khách chuyển nhầm nội dung, đã xác minh SĐT..." class="input-field w-full">
              </div>

              <div class="pt-3 border-t border-slate-200 flex items-center justify-end gap-2.5">
                <button type="button" onclick="closeReconcileAssignModal()" class="btn-sm btn-secondary cursor-pointer">Đóng</button>
                <button type="submit" class="btn-sm btn-primary font-bold cursor-pointer">Lưu &amp; Khớp đơn</button>
              </div>
            </form>
          </div>
        </div>
        <?php endif; ?>

        <!-- KHỐI 3: DANH SÁCH CHỜ HOÀN CỌC (Staff xem STK che | Manager duyệt < X | Admin toàn quyền) -->
        <div id="pending-refunds-section" class="ui-card p-4 sm:p-5 space-y-4 border border-amber-200">
          <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 border-b border-[#E2E8F0] pb-4">
            <div class="flex items-start gap-3">
              <div class="w-10 h-10 rounded-xl bg-amber-50 border border-amber-200 text-amber-700 flex items-center justify-center shrink-0 font-bold text-base">₫</div>
              <div>
                <div class="flex flex-wrap items-center gap-2">
                  <h3 class="font-heading font-bold text-base text-[#0F172A]">Danh Sách Chờ Hoàn Cọc</h3>
                  <span id="refund-pending-count-badge" class="px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[11px] font-bold">0 Chờ hoàn</span>
                  <span id="refund-overdue-count-badge" class="hidden px-2.5 py-0.5 rounded-full bg-red-100 text-red-700 text-[11px] font-bold">0 Quá 24h</span>
                </div>
                <p id="refund-role-hint" class="text-xs text-[#64748B] mt-0.5">Khách hủy đơn hợp lệ tạo yêu cầu hoàn; chủ sân chuyển khoản qua VietQR rồi bấm xác nhận Đã hoàn.</p>
              </div>
            </div>

            <div class="flex flex-wrap items-center gap-1.5 text-xs">
              <button type="button" id="refund-filter-pending" onclick="renderPendingRefunds('pending')" class="px-3 py-1.5 rounded-lg font-bold bg-[#16A34A] text-white cursor-pointer">Đang chờ hoàn</button>
              <button type="button" id="refund-filter-done" onclick="renderPendingRefunds('done')" class="px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-[#475569] hover:bg-slate-200 cursor-pointer">Đã hoàn</button>
              <button type="button" id="refund-filter-all" onclick="renderPendingRefunds('all')" class="px-3 py-1.5 rounded-lg font-semibold bg-slate-100 text-[#475569] hover:bg-slate-200 cursor-pointer">Tất cả</button>
              <button type="button" onclick="renderPendingRefunds()" class="px-3 py-1.5 rounded-lg bg-[#0F172A] hover:bg-slate-800 text-white font-bold cursor-pointer">Làm mới</button>
            </div>
          </div>

          <div class="overflow-x-auto border border-[#E2E8F0] rounded-xl">
            <table class="w-full text-left text-xs min-w-[760px]">
              <thead class="bg-[#F8FAFC] border-b border-[#E2E8F0] text-[#475569] font-bold">
                <tr>
                  <th class="py-3 px-3">Yêu cầu lúc</th>
                  <th class="py-3 px-3">Mã đơn &amp; Sân</th>
                  <th class="py-3 px-3">Khách hàng</th>
                  <th class="py-3 px-3 text-right">Số tiền hoàn</th>
                  <th class="py-3 px-3">Ngân hàng / STK</th>
                  <th class="py-3 px-3">Trạng thái</th>
                  <th class="py-3 px-3 text-right">Thao tác</th>
                </tr>
              </thead>
              <tbody id="admin-pending-refunds-tbody" class="divide-y divide-[#E2E8F0]">
                <tr>
                  <td colspan="7" class="py-8 px-4 text-center text-[#64748B]">Đang tải danh sách chờ hoàn cọc...</td>
                </tr>
              </tbody>
            </table>
          </div>
          <div id="bank-tx-pagination" class="flex flex-wrap items-center justify-between gap-2 text-xs text-[#64748B]"></div>
        </div>

        <!-- Modal Xem STK, VietQR & Xác nhận Đã hoàn cọc (Manager / Admin) -->
        <div id="refund-process-modal" role="dialog" aria-modal="true" aria-labelledby="refund-process-modal-title" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm items-center justify-center p-4 overflow-y-auto" onclick="if(event.target===this) closeRefundProcessModal()">
          <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 w-full max-w-lg overflow-hidden my-auto">
            <div class="px-5 py-4 bg-[#0F172A] text-white flex items-center justify-between gap-2">
              <div>
                <h4 id="refund-process-modal-title" class="font-heading font-extrabold text-sm">Chi tiết Hoàn cọc &amp; Mã VietQR</h4>
                <p id="refund-process-subtitle" class="text-[11px] text-slate-300 font-mono">---</p>
              </div>
              <button type="button" onclick="closeRefundProcessModal()" class="w-8 h-8 rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white font-bold text-sm flex items-center justify-center cursor-pointer" aria-label="Đóng">✕</button>
            </div>
            <form id="form-confirm-refund" onsubmit="submitConfirmRefund(event)" class="p-5 space-y-4 text-xs">
              <input type="hidden" id="refund-proc-code">
              <div id="refund-proc-vietqr-wrap" class="hidden p-3.5 rounded-xl bg-slate-50 border border-slate-200 text-center space-y-2">
                <div class="text-[11px] font-bold text-[#15803D]">Quét VietQR để chuyển khoản hoàn cọc</div>
                <img id="refund-proc-vietqr-img" src="" alt="VietQR Hoàn cọc" class="w-44 h-44 mx-auto object-contain rounded-lg border border-slate-200 bg-white">
                <div id="refund-proc-memo-note" class="text-[11px] font-mono font-bold text-[#0F172A]">HOAN COC ---</div>
              </div>
              <div id="refund-proc-info" class="p-3.5 rounded-xl bg-amber-50 border border-amber-200 space-y-1.5 text-xs text-[#0F172A]"></div>
              <div id="refund-proc-limit-warn" class="hidden p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 font-semibold"></div>
              <div id="refund-proc-ref-wrap">
                <label for="refund-proc-transfer-ref" class="block font-bold text-[#475569] mb-1">Mã giao dịch chuyển khoản / Số phiếu chi *</label>
                <input type="text" id="refund-proc-transfer-ref" required maxlength="100" placeholder="VD: FT26344998877 hoặc PC-001" class="input-field w-full font-mono font-bold text-[#0F172A]">
              </div>
              <div class="pt-3 border-t border-slate-200 flex items-center justify-end gap-2.5">
                <button type="button" onclick="closeRefundProcessModal()" class="btn-sm btn-secondary cursor-pointer">Đóng</button>
                <button type="submit" id="btn-confirm-refund-submit" class="btn-sm btn-primary font-bold cursor-pointer">✓ Xác nhận Đã hoàn</button>
              </div>
            </form>
          </div>
        </div>

        <!-- Modal Admin Sửa thông tin nhận hoàn cọc -->
        <div id="refund-edit-modal" role="dialog" aria-modal="true" aria-labelledby="refund-edit-modal-title" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm items-center justify-center p-4 overflow-y-auto" onclick="if(event.target===this) closeRefundEditModal()">
          <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 w-full max-w-md overflow-hidden my-auto">
            <div class="px-5 py-4 bg-[#0F172A] text-white flex items-center justify-between gap-2">
              <h4 id="refund-edit-modal-title" class="font-heading font-extrabold text-sm">Sửa thông tin nhận hoàn cọc (Admin)</h4>
              <button type="button" onclick="closeRefundEditModal()" class="w-8 h-8 rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white font-bold text-sm flex items-center justify-center cursor-pointer" aria-label="Đóng">✕</button>
            </div>
            <form onsubmit="submitEditRefundRequest(event)" class="p-5 space-y-3 text-xs">
              <input type="hidden" id="refund-edit-code">
              <div>
                <label class="block font-bold text-[#475569] mb-1">Phương thức nhận hoàn</label>
                <select id="refund-edit-method" onchange="toggleRefundEditMethod()" class="input-field w-full font-semibold">
                  <option value="bank">Chuyển khoản ngân hàng</option>
                  <option value="cash">Tiền mặt tại quầy</option>
                </select>
              </div>
              <div id="refund-edit-bank-fields" class="space-y-3">
                <div>
                  <label for="refund-edit-bank" class="block font-bold text-[#475569] mb-1">Ngân hàng *</label>
                  <input type="text" id="refund-edit-bank" maxlength="80" placeholder="VD: MBBank, Vietcombank..." class="input-field w-full font-semibold">
                </div>
                <div>
                  <label for="refund-edit-acc-no" class="block font-bold text-[#475569] mb-1">Số tài khoản mới (6–20 số) *</label>
                  <input type="text" id="refund-edit-acc-no" inputmode="numeric" maxlength="20" placeholder="Nhập đầy đủ số tài khoản..." class="input-field w-full font-mono font-bold">
                </div>
                <div>
                  <label for="refund-edit-acc-name" class="block font-bold text-[#475569] mb-1">Tên chủ tài khoản *</label>
                  <input type="text" id="refund-edit-acc-name" maxlength="100" placeholder="VD: NGUYEN VAN A" class="input-field w-full font-semibold uppercase">
                </div>
              </div>
              <div class="pt-3 border-t border-slate-200 flex items-center justify-end gap-2.5">
                <button type="button" onclick="closeRefundEditModal()" class="btn-sm btn-secondary cursor-pointer">Đóng</button>
                <button type="submit" class="btn-sm btn-primary font-bold cursor-pointer">Lưu thông tin hoàn</button>
              </div>
            </form>
          </div>
        </div>
      </div>

      <!-- ========================================== -->