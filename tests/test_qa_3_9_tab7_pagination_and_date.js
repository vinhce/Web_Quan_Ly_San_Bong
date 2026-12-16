const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const rootDir = path.resolve(__dirname, '..');
const tab7Php = fs.readFileSync(path.join(rootDir, 'portal-admin', 'partials', 'tab7_deposits.php'), 'utf8');
const adminPaymentsJs = fs.readFileSync(path.join(rootDir, 'js', 'admin_payments.js'), 'utf8');

// 1. tab7_deposits.php chỉ có đúng 1 thẻ id="bank-tx-pagination"
const idMatches = tab7Php.match(/id="bank-tx-pagination"/g) || [];
assert.strictEqual(idMatches.length, 1, `tab7_deposits.php phải có đúng 1 thẻ id="bank-tx-pagination", hiện có ${idMatches.length}`);

// 2. renderBankTransactions() render nút phân trang vào #bank-tx-pagination và xóa khi rỗng
{
  const tbody = { innerHTML: '' };
  const badge = { textContent: '', className: '' };
  const pagEl = { innerHTML: '' };
  const ctx = {
    window: {
      SanBongApp: {
        formatVND: (n) => Math.round(Number(n) || 0).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.') + 'đ',
      },
    },
    document: {
      getElementById: (id) => (
        id === 'admin-bank-tx-tbody' ? tbody :
        (id === 'bank-pending-count-badge' ? badge : (id === 'bank-tx-pagination' ? pagEl : null))
      ),
    },
    isManagerOrAdmin: () => true,
    isOwnerAdmin: () => true,
    escapeSearchHTML: (s) => String(s ?? '').replace(/[&<>"']/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m])),
    escapeJsAttr: (s) => String(s ?? ''),
    console,
  };
  vm.createContext(ctx);
  vm.runInContext(adminPaymentsJs, ctx);

  ctx.renderBankTransactions([
    {
      id: 1,
      reference_code: 'FT01',
      transaction_time: '2026-12-15 11:00:00',
      gateway: 'MBBank',
      content: 'ASFF111222',
      transfer_amount: 105000,
      expected_amount: 105000,
      match_status: 'matched',
    },
  ], 1, { page: 1, limit: 50, total: 73, totalPages: 2 });

  assert.ok(pagEl.innerHTML.includes('73'), `Phân trang phải hiển thị tổng 73 giao dịch, nhận được: ${pagEl.innerHTML}`);
  assert.ok(pagEl.innerHTML.includes('Trang 1/2'), 'Phân trang phải hiển thị Trang 1/2');
  assert.ok(pagEl.innerHTML.includes('← Trước') && pagEl.innerHTML.includes('Sau →'), 'Phân trang phải có nút Trước / Sau');
  assert.ok(pagEl.innerHTML.includes('loadBankTransactions(null, 2)'), 'Nút Sau phải gọi trang 2');

  ctx.renderBankTransactions([], 0, { page: 1, limit: 50, total: 0, totalPages: 1 });
  assert.strictEqual(pagEl.innerHTML, '', 'Khi không có giao dịch phải xóa trắng phân trang');
}

// 3. renderPendingRefunds() định dạng bookingDate qua formatBankDateTimeVN (DD/MM/YYYY)
(async () => {
  const els = {
    'admin-pending-refunds-tbody': { innerHTML: '' },
    'refund-pending-count-badge': { textContent: '' },
    'refund-overdue-count-badge': { textContent: '', classList: { toggle() {} } },
    'refund-role-hint': { textContent: '' },
  };
  const ctx = {
    window: {
      SanBongApp: {
        formatVND: (n) => Math.round(Number(n) || 0).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.') + 'đ',
      },
    },
    document: { getElementById: (id) => els[id] || null },
    isManagerOrAdmin: () => true,
    isOwnerAdmin: () => true,
    escapeSearchHTML: (s) => String(s ?? ''),
    escapeJsAttr: (s) => String(s ?? ''),
    adminFetchJson: async () => ({
      ok: true,
      data: [{
        code: 'ASFF701279',
        pitchName: 'Sân 5 - Sân A',
        bookingDate: '2026-12-15',
        customerName: 'Khách QA',
        phone: '0961742853',
        refundAmount: 105000,
        refundStatus: 'pending',
        refundBankName: 'MBBank',
        refundAccountMasked: '******3548',
        refundRequestedAt: '2026-12-15 09:30:00',
        hoursWaiting: 1,
        canConfirm: true,
      }],
      summary: { pendingCount: 1, pendingAmount: 105000, overdue24hCount: 0, managerRefundLimitVnd: 500000 },
    }),
    console,
  };
  vm.createContext(ctx);
  vm.runInContext(adminPaymentsJs, ctx);

  await ctx.renderPendingRefunds('pending');
  const html = els['admin-pending-refunds-tbody'].innerHTML;
  assert.ok(html.includes('15/12/2026'), `Bảng Chờ hoàn cọc phải hiển thị 15/12/2026, nhận được:\n${html}`);
  assert.ok(!html.includes('2026-12-15'), 'Bảng Chờ hoàn cọc không được còn YYYY-MM-DD');

  console.log('PASS: test_qa_3_9_tab7_pagination_and_date (all cases passed)');
})().catch((err) => {
  console.error(err);
  process.exit(1);
});
