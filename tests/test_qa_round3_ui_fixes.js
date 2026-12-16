const fs = require('fs');
const path = require('path');
const assert = require('assert');

const root = path.resolve(__dirname, '..');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

let passed = 0;
let failed = 0;
function test(name, fn) {
  try {
    fn();
    passed++;
    console.log(`  [PASS] ${name}`);
  } catch (err) {
    failed++;
    console.error(`  [FAIL] ${name} -> ${err.message}`);
  }
}

test('checkout.js computes unpaid remaining amount after subtracting deposit (not full total_price)', () => {
  const src = read('js/checkout.js');
  assert(!src.includes("const displayRemaining = (srvB && !isNaN(Number(srvB.remainingAmount ?? srvB.remaining_amount)))"), 'Should not copy raw unpaid remainingAmount directly');
  assert(src.includes('Math.max(displayDeposit, srvPaidAmt)') || src.includes('Math.max(0, displayTotal - Math.max(displayDeposit'), 'Must subtract at least displayDeposit from displayTotal');
});

test('field-detail.js, fields.js, and index.js use getRelativePath for /booking links (subfolder safe)', () => {
  const fd = read('js/field-detail.js');
  const fl = read('js/fields.js');
  const idx = read('js/index.js');
  assert(!fd.includes('href = `/booking?pitchId='), 'field-detail.js primaryBookBtn.href must use getRelativePath');
  assert(!fd.includes('location.href = `/booking?pitchId='), 'field-detail.js widgetSubmitBtn must use getRelativePath');
  assert(!fl.includes('=> `/booking?pitchId='), 'fields.js buildBookingHref must use getRelativePath');
  assert(!fl.includes('const bookingHref = `/booking?pitchId='), 'fields.js modal bookingHref must use getRelativePath');
  assert(!idx.includes('href="/booking?pitchId='), 'index.js modal booking link must use getRelativePath');
  assert(!idx.includes('href="/booking?mode=monthly"'), 'index.js monthly CTA link must use getRelativePath');
  assert(!idx.includes('href="/history"'), 'index.js review CTA link must use getRelativePath');
});

test('admin_pitches.js formats maintenance booking dates with formatDateVN instead of raw YYYY-MM-DD', () => {
  const src = read('js/admin_pitches.js');
  assert(!src.includes('${escapeSearchHTML(b.booking_date)}'), 'Banner should format b.booking_date with formatDateVN');
  assert(!src.includes('${escapeSearchHTML(b.bookingDate)}'), 'Table should format b.bookingDate with formatDateVN');
  assert(!src.includes('(${b.bookingDate} ${b.slotTime})'), 'Modal subtitle should format b.bookingDate with formatDateVN');
});

test('admin_settings.js passes inputType: "password" and admin_dialogs.js updates password label', () => {
  const src = read('js/admin_settings.js');
  const dlg = read('js/admin_dialogs.js');
  assert(src.includes("inputType: 'password'") || src.includes('inputType: "password"'), 'admin_settings.js must mask admin password prompt');
  assert(dlg.includes('Mật khẩu xác nhận'), 'admin_dialogs.js should label password prompts cleanly');
});

test('Tab 4 maintenance reschedule modal includes target pitch selector and sends new_pitch_id', () => {
  const html = read('portal-admin/partials/tab4_pitches.php');
  const js = read('js/admin_pitches.js');
  assert(html.includes('id="pmr-reschedule-pitch"'), 'tab4_pitches.php must render #pmr-reschedule-pitch');
  assert(js.includes("getElementById('pmr-reschedule-pitch')"), 'admin_pitches.js must populate and read #pmr-reschedule-pitch');
  assert(js.includes('new_pitch_id: newPitchId'), 'admin_pitches.js reschedule_booking must send new_pitch_id');
});

test('matchmaking.js join modal formats match_date with formatDateVN instead of raw YYYY-MM-DD', () => {
  const mm = read('js/matchmaking.js');
  assert(!mm.includes('<strong>Thời gian:</strong> ${esc(post.match_date)}'), 'matchmaking.js join modal must format post.match_date as DD/MM/YYYY');
});

console.log(`SUMMARY: passed=${passed} failed=${failed}`);
process.exit(failed > 0 ? 1 : 0);
