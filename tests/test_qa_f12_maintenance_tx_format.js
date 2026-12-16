const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { execFileSync } = require('child_process');

const rootDir = path.resolve(__dirname, '..');
const helpersJs = fs.readFileSync(path.join(rootDir, 'js', 'helpers.js'), 'utf8');
const adminPaymentsJs = fs.readFileSync(path.join(rootDir, 'js', 'admin_payments.js'), 'utf8');
const phpBin = process.env.PHP_BINARY || 'C:\\laragon\\bin\\php\\php-8.1.10-Win32-vs16-x64\\php.exe';

// 1. formatVND luôn dùng dấu chấm (104.700đ)
{
  const ctx = {
    window: { location: { pathname: '/', search: '' } },
    document: { querySelector: () => null, getElementById: () => null, addEventListener: () => {} },
    sessionStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
    localStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
    URLSearchParams,
    console,
  };
  ctx.window.document = ctx.document;
  vm.createContext(ctx);
  vm.runInContext(helpersJs, ctx);
  assert.strictEqual(ctx.window.SanBongHelpers.formatVND(104700), '104.700đ');
  assert.strictEqual(ctx.window.SanBongHelpers.formatVND(15000), '15.000đ');
  assert.strictEqual(ctx.window.SanBongHelpers.formatVND(0), '0đ');
}

// 2. renderBankTransactions() với giao dịch bảo trì nhận đúng 104700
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
      id: 991,
      reference_code: 'FT991',
      transaction_time: '2026-12-15 10:00:00',
      gateway: 'MBBank',
      content: 'ASFF123456',
      detected_booking_code: 'ASFF123456',
      transfer_amount: 104700,
      expected_amount: 104700,
      discrepancy_amount: 104700,
      match_status: 'unmatched',
      mismatch_reason: 'Sân đang bảo trì (Sân Sân 5 - Sân A đang ở trạng thái Bảo trì) – Không xác nhận đơn, chuyển Chờ hoàn cọc 100% (104,700đ)',
    },
  ], 1, { page: 1, limit: 50, total: 1, totalPages: 1 });

  const html = tbody.innerHTML;
  assert.ok(html.includes('Chờ hoàn 100% do bảo trì'), 'Phải hiện nhãn "Chờ hoàn 100% do bảo trì"');
  assert.ok(!html.includes('Thừa:'), 'Không được hiện "Thừa: +104.700đ" cho giao dịch bảo trì');
  assert.ok(!html.includes('Thừa tiền'), 'Không được hiện badge "Thừa tiền" cho giao dịch bảo trì');
  assert.ok(!/Sân\s+Sân/i.test(html), 'Không được lặp "Sân Sân 5"');
  assert.ok(!html.includes('104,700đ'), 'Không được còn định dạng dấu phẩy "104,700đ"');
  assert.ok(html.includes('104.700đ'), 'Phải định dạng tiền 104.700đ');
}

// 3. Kiểm tra get_pitch_maintenance_detail() trong PHP không lặp "Sân Sân"
{
  const phpCode = `
    require 'api/services/booking_conflict_helper.php';
    class FakeMaintPDO extends PDO {
      public function __construct() {}
      public function prepare($q, $o = []) {
        return new class extends PDOStatement {
          public function execute($p = null): bool { return true; }
          public function fetch($m = PDO::FETCH_ASSOC, $co = 0, $off = 0) {
            return ['id' => 'P5-A', 'name' => 'Sân 5 - Sân A', 'status' => 'Bảo trì'];
          }
        };
      }
    }
    $det = get_pitch_maintenance_detail(new FakeMaintPDO(), 'P5-A', '2026-12-20');
    echo $det['reason'] ?? '';
  `;
  const reasonOut = execFileSync(phpBin, ['-r', phpCode], { cwd: rootDir, encoding: 'utf8' });
  assert.ok(reasonOut.includes('Sân 5 - Sân A'), 'Reason phải chứa tên sân');
  assert.ok(!/Sân\s+Sân/i.test(reasonOut), `Reason không được lặp "Sân Sân", nhận được: ${reasonOut}`);
}

// 4. Quét tĩnh toàn bộ api/*.php & api/services/*.php không còn number_format($x) 1 tham số
{
  const scanDirs = [path.join(rootDir, 'api'), path.join(rootDir, 'api', 'services')];
  const badHits = [];
  for (const dir of scanDirs) {
    for (const file of fs.readdirSync(dir)) {
      if (!file.endsWith('.php')) continue;
      const lines = fs.readFileSync(path.join(dir, file), 'utf8').split(/\r?\n/);
      lines.forEach((line, idx) => {
        if (/number_format\(/.test(line) && !/number_format\([\s\S]*,[\s\S]*,[\s\S]*\)/.test(line)) {
          badHits.push(`${file}:${idx + 1}: ${line.trim()}`);
        }
      });
    }
  }
  assert.strictEqual(badHits.length, 0, `Vẫn còn number_format 1 tham số:\n${badHits.join('\n')}`);
}

console.log('PASS: test_qa_f12_maintenance_tx_format (all cases passed)');
