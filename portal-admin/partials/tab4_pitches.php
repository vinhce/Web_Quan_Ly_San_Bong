      <!-- TAB 4: QUẢN LÝ 26 SÂN & BẬT TẮT BẢO TRÌ (Frame 14) -->
      <!-- ========================================== -->
      <div id="tab-content-pitches" class="space-y-4 hidden">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
          <div>
            <h3 class="font-heading font-bold text-base text-[#0F172A]">Danh sách sân bóng trực thuộc hệ thống</h3>
            <span class="text-xs text-[#64748B]">Bật công tắc bảo trì sẽ ngay lập tức khóa sân trên trang đặt của khách · Thiết lập giá riêng từng sân</span>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <div class="flex flex-wrap items-center gap-1.5 bg-white p-1 rounded-xl border border-[#E2E8F0]">
              <button type="button" id="pitch-filter-all" onclick="filterAdminPitches('all')" class="px-3 py-1.5 rounded-lg text-xs font-bold bg-[#16A34A] text-white cursor-pointer">Tất cả</button>
              <button type="button" id="pitch-filter-active" onclick="filterAdminPitches('Hoạt động')" class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-slate-100 text-[#475569] hover:bg-slate-200 cursor-pointer">Hoạt động</button>
              <button type="button" id="pitch-filter-maint" onclick="filterAdminPitches('Bảo trì')" class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-slate-100 text-[#475569] hover:bg-slate-200 cursor-pointer">Bảo trì</button>
              <button type="button" id="pitch-filter-hidden" onclick="filterAdminPitches('Ẩn')" class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-slate-100 text-[#475569] hover:bg-slate-200 cursor-pointer">Đã ẩn</button>
            </div>
            <?php if (!isset($isManagerOrAdmin) || $isManagerOrAdmin): ?>
            <button type="button" id="btn-add-pitch" onclick="openPitchModal()" class="btn-sm btn-primary font-bold flex items-center gap-1.5 cursor-pointer">
              + Thêm sân bóng mới
            </button>
            <?php endif; ?>
          </div>
        </div>

        <div id="pitch-maint-affected-panel" class="hidden ui-card p-4 border border-amber-200 bg-amber-50/70 space-y-3">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h4 class="font-heading font-bold text-sm text-amber-900">⚠️ Đơn đặt sân bị ảnh hưởng bởi lịch bảo trì</h4>
              <p class="text-[11px] text-amber-800">Chọn Đổi sân cùng loại, Dời lịch bảo lưu cọc hoặc Hoàn 100% cho từng đơn.</p>
            </div>
            <button type="button" onclick="loadMaintenanceAffectedBookings()" class="px-2.5 py-1 rounded-lg bg-amber-200 hover:bg-amber-300 text-amber-950 text-xs font-bold cursor-pointer">Làm mới</button>
          </div>
          <div class="overflow-x-auto bg-white rounded-xl border border-amber-200">
            <table class="w-full text-left text-xs min-w-[680px]">
              <thead class="bg-amber-50/80 border-b border-amber-200 text-amber-950 font-bold">
                <tr>
                  <th class="py-2.5 px-3">Mã đơn</th>
                  <th class="py-2.5 px-3">Khách hàng</th>
                  <th class="py-2.5 px-3">Sân &amp; Thời gian</th>
                  <th class="py-2.5 px-3">Thanh toán</th>
                  <th class="py-2.5 px-3">Lý do</th>
                  <th class="py-2.5 px-3 text-right">Xử lý</th>
                </tr>
              </thead>
              <tbody id="pitch-maint-affected-tbody" class="divide-y divide-slate-100"></tbody>
            </table>
          </div>
        </div>

        <div id="admin-pitches-list" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
          <!-- Rendered by JS with real-time Maintenance toggle -->
        </div>

        <!-- Modal Thêm / Sửa thông tin & giá riêng từng sân -->
        <div id="pitch-edit-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm items-center justify-center p-4" onclick="if(event.target===this) closePitchModal()">
          <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 w-full max-w-xl overflow-hidden my-auto">
            <div class="px-5 py-4 bg-[#0F172A] text-white flex items-center justify-between">
              <div class="flex items-center gap-2.5">
                <span class="w-8 h-8 rounded-lg bg-white/10 flex items-center justify-center text-emerald-400">
                  <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/></svg>
                </span>
                <div>
                  <h4 id="pitch-modal-title" class="font-heading font-extrabold text-sm">Thêm / Sửa thông tin &amp; Giá riêng từng sân</h4>
                  <p class="text-[11px] text-slate-300">Cấu hình thông số mặt cỏ, kích thước và đơn giá theo khung giờ riêng</p>
                </div>
              </div>
              <button type="button" onclick="closePitchModal()" class="w-8 h-8 rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white font-bold text-sm flex items-center justify-center cursor-pointer">✕</button>
            </div>

            <form id="pitch-edit-form" onsubmit="savePitchForm(event)" class="p-5 space-y-4 text-xs">
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label class="block font-bold text-[#475569] mb-1">Mã sân *</label>
                  <input type="text" id="pitch-form-id" required placeholder="VD: P5-G, P7-I..." class="input-field w-full font-mono font-bold uppercase">
                </div>
                <div>
                  <label class="block font-bold text-[#475569] mb-1">Tên sân hiển thị *</label>
                  <input type="text" id="pitch-form-name" required placeholder="VD: Sân 5-G (Khán đài B)" class="input-field w-full font-semibold">
                </div>
              </div>

              <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label class="block font-bold text-[#475569] mb-1">Loại sân *</label>
                  <select id="pitch-form-type" class="input-field w-full font-bold">
                    <option value="5">Sân 5 người</option>
                    <option value="7">Sân 7 người</option>
                    <option value="11">Sân 11 người</option>
                  </select>
                </div>
                <div>
                  <label class="block font-bold text-[#475569] mb-1">Kích thước tiêu chuẩn</label>
                  <input type="text" id="pitch-form-size" placeholder="VD: 20m x 40m" class="input-field w-full font-semibold">
                </div>
                <div>
                  <label class="block font-bold text-[#475569] mb-1">Trạng thái vận hành *</label>
                  <select id="pitch-form-status" class="input-field w-full font-bold">
                    <option value="Hoạt động">Hoạt động</option>
                    <option value="Bảo trì">Bảo trì</option>
                    <option value="Ẩn">Ẩn</option>
                  </select>
                </div>
              </div>

              <div>
                <label class="block font-bold text-[#475569] mb-1">Chất lượng mặt cỏ &amp; Đèn chiếu sáng</label>
                <input type="text" id="pitch-form-grass" placeholder="VD: Cỏ nhân tạo FIFA Quality · Đèn LED 400W" class="input-field w-full font-semibold">
              </div>

              <div class="p-3.5 rounded-xl bg-emerald-50/70 border border-emerald-200 space-y-2.5">
                <div class="font-bold text-[#0F172A] text-xs flex flex-wrap items-center justify-between gap-2">
                  <span>Đơn giá cố định cho sân này (VNĐ / ca 2 tiếng)</span>
                  <span class="text-[11px] font-normal text-[#64748B]">Đồng giá mọi khung giờ &amp; cuối tuần</span>
                </div>
                <div>
                  <label class="block font-bold text-[#475569] mb-1">Giá cố định / ca 2 tiếng *</label>
                  <input type="number" id="pitch-form-base-price" min="50000" step="10000" required placeholder="350000" oninput="const pEl=document.getElementById('pitch-form-peak-price');const wEl=document.getElementById('pitch-form-weekend-price');if(pEl)pEl.value=this.value;if(wEl)wEl.value=this.value;" class="input-field w-full font-bold text-[#0F172A] bg-white">
                  <input type="hidden" id="pitch-form-peak-price" value="350000">
                  <input type="hidden" id="pitch-form-weekend-price" value="350000">
                </div>
              </div>

              <div class="pt-3 border-t border-slate-200 flex items-center justify-end gap-2.5">
                <button type="button" onclick="closePitchModal()" class="btn-sm btn-secondary cursor-pointer">Hủy</button>
                <button type="submit" class="btn-sm btn-primary font-bold cursor-pointer">Lưu thông tin sân</button>
              </div>
            </form>
          </div>
        </div>

        <!-- Modal xử lý đơn bị ảnh hưởng bảo trì (3 lựa chọn) -->
        <div id="pitch-maint-resolve-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm items-center justify-center p-4 overflow-y-auto" onclick="if(event.target===this) closePitchMaintResolveModal()">
          <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 w-full max-w-lg overflow-hidden my-auto">
            <div class="px-5 py-4 bg-[#0F172A] text-white flex items-center justify-between">
              <div>
                <h4 class="font-heading font-extrabold text-sm">Xử lý đơn bị ảnh hưởng bảo trì</h4>
                <p id="pmr-subtitle" class="text-[11px] text-slate-300 font-mono">---</p>
              </div>
              <button type="button" onclick="closePitchMaintResolveModal()" class="w-8 h-8 rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white font-bold text-sm flex items-center justify-center cursor-pointer">✕</button>
            </div>
            <form onsubmit="submitPitchMaintResolve(event)" class="p-5 space-y-4 text-xs">
              <input type="hidden" id="pmr-code">
              <div id="pmr-booking-info" class="p-3 rounded-xl bg-amber-50 border border-amber-200 text-amber-950 space-y-1"></div>
              <div>
                <label class="block font-bold text-[#475569] mb-1">Chọn phương án xử lý *</label>
                <select id="pmr-action" onchange="togglePitchMaintResolveFields()" class="input-field w-full font-bold">
                  <option value="transfer">1. Đổi sang sân khác cùng loại (còn trống)</option>
                  <option value="reschedule">2. Dời lịch sang ngày/giờ khác (bảo lưu cọc)</option>
                  <option value="refund">3. Hủy &amp; Hoàn 100% tiền đã thanh toán</option>
                </select>
              </div>
              <div id="pmr-transfer-fields" class="space-y-2.5">
                <div>
                  <label class="block font-bold text-[#475569] mb-1">Sân đích cùng loại *</label>
                  <select id="pmr-target-pitch" class="input-field w-full font-semibold"></select>
                </div>
                <label class="flex items-center gap-2 text-xs text-[#334155]">
                  <input type="checkbox" id="pmr-adjust-price" class="rounded">
                  <span>Cập nhật lại giá theo sân mới (bỏ chọn nếu giữ nguyên giá cũ)</span>
                </label>
              </div>
              <div id="pmr-reschedule-fields" class="hidden space-y-2.5">
                <div>
                  <label for="pmr-reschedule-pitch" class="block font-bold text-[#475569] mb-1">Sân áp dụng khi dời lịch *</label>
                  <select id="pmr-reschedule-pitch" class="input-field w-full font-semibold"></select>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                  <div>
                    <label class="block font-bold text-[#475569] mb-1">Ngày mới *</label>
                    <input type="date" id="pmr-new-date" class="input-field w-full font-semibold">
                  </div>
                  <div>
                    <label class="block font-bold text-[#475569] mb-1">Khung giờ mới *</label>
                    <select id="pmr-new-slot" class="input-field w-full font-semibold">
                      <option value="S01">05:30 - 07:30</option>
                      <option value="S02">07:30 - 09:30</option>
                      <option value="S03">09:30 - 11:30</option>
                      <option value="S04">14:30 - 16:30</option>
                      <option value="S05">16:30 - 18:30</option>
                      <option value="S06">18:30 - 20:30</option>
                      <option value="S07">20:30 - 22:30</option>
                    </select>
                  </div>
                </div>
              </div>
              <div id="pmr-refund-fields" class="hidden p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-800">
                Đơn sẽ được hủy với chính sách <b>Sân bảo trì (Hoàn 100%)</b> và đưa vào hàng đợi Chờ hoàn cọc ở Tab 7.
              </div>
              <div>
                <label class="block font-bold text-[#475569] mb-1">Ghi chú / Lý do</label>
                <input type="text" id="pmr-reason" value="Xử lý do sân bảo trì" maxlength="150" class="input-field w-full">
              </div>
              <div class="pt-3 border-t border-slate-200 flex items-center justify-end gap-2.5">
                <button type="button" onclick="closePitchMaintResolveModal()" class="btn-sm btn-secondary cursor-pointer">Đóng</button>
                <button type="submit" class="btn-sm btn-primary font-bold cursor-pointer">Xác nhận xử lý</button>
              </div>
            </form>
          </div>
        </div>
      </div>

      <!-- ========================================== -->