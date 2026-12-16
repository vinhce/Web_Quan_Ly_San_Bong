'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const apiCode = fs.readFileSync(path.join(root, 'js/api.js'), 'utf8');
const indexCode = fs.readFileSync(path.join(root, 'js/index.js'), 'utf8');

let passed = 0;
let failed = 0;

function check(name, ok, detail = '') {
  if (ok) {
    passed++;
    console.log(`  [PASS] ${name}${detail ? ` (${detail})` : ''}`);
  } else {
    failed++;
    console.log(`  [FAIL] ${name}${detail ? ` - ${detail}` : ''}`);
  }
}

function loadApi(fetchImpl) {
  const sandbox = {
    console,
    Date,
    Math,
    JSON,
    Promise,
    Set,
    Map,
    AbortController: global.AbortController,
    setTimeout,
    clearTimeout,
    fetch: fetchImpl,
    encodeURIComponent,
    window: { SanBongApp: { SanBongDB: {} } }
  };
  sandbox.window.window = sandbox.window;
  vm.createContext(sandbox);
  vm.runInContext(apiCode, sandbox);
  return sandbox.window.SanBongApp.SanBongAPI;
}

function makeFakeElement(id) {
  const classes = new Set();
  return {
    id,
    hidden: false,
    innerHTML: '<span>Đang tải thời tiết Mỹ Đình...</span>',
    textContent: '',
    value: '',
    min: '',
    childElementCount: 0,
    style: {},
    classList: {
      add: (...c) => c.forEach(x => classes.add(x)),
      remove: (...c) => c.forEach(x => classes.delete(x)),
      contains: (c) => classes.has(c),
      toggle: (c, force) => (force === undefined ? (classes.has(c) ? classes.delete(c) : classes.add(c)) : (force ? classes.add(c) : classes.delete(c)))
    },
    addEventListener: () => {}
  };
}

async function runHomeInit(weatherPromiseFactory) {
  const badge = makeFakeElement('hero-weather-badge');
  const doc = {
    readyState: 'complete',
    getElementById: (id) => (id === 'hero-weather-badge' ? badge : null),
    querySelector: () => null,
    querySelectorAll: () => [],
    addEventListener: () => {}
  };
  const sandbox = {
    console,
    Date,
    Math,
    JSON,
    Promise,
    document: doc,
    window: {
      document: doc,
      addEventListener: () => {},
      SanBongApp: {
        escapeHTML: (s) => String(s ?? ''),
        formatVND: (n) => `${n}đ`,
        getLocalTodayISO: () => '2026-12-16',
        getDefaultBookingDateISO: () => '2026-12-16',
        SanBongAPI: {
          fetchWeather: weatherPromiseFactory
        }
      },
      SanBongDB: { getPitches: () => [], getVouchers: () => [], getTimeSlots: () => [] }
    }
  };
  vm.createContext(sandbox);
  vm.runInContext(indexCode, sandbox);
  await new Promise(r => setTimeout(r, 20));
  return badge;
}

(async () => {
  // 1. fetchWeather trả null khi fetch lỗi / HTTP 500 / thiếu data / timeout
  const apiReject = loadApi(() => Promise.reject(new Error('Network fail')));
  const r1 = await apiReject.fetchWeather();
  check('fetchWeather trả null khi fetch reject (không trả 26°C giả)', r1 === null, JSON.stringify(r1));

  const api500 = loadApi(() => Promise.resolve({ ok: false, status: 500, json: async () => ({}) }));
  const r2 = await api500.fetchWeather();
  check('fetchWeather trả null khi HTTP 500', r2 === null, JSON.stringify(r2));

  const apiBadJson = loadApi(() => Promise.resolve({ ok: true, status: 200, json: async () => ({}) }));
  const r3 = await apiBadJson.fetchWeather();
  check('fetchWeather trả null khi thiếu current_weather', r3 === null, JSON.stringify(r3));

  const apiTimeout = loadApi((_url, opts) => new Promise((_resolve, reject) => {
    if (opts && opts.signal) {
      opts.signal.addEventListener('abort', () => reject(Object.assign(new Error('Aborted'), { name: 'AbortError' })));
    }
  }));
  apiTimeout._weatherTimeoutMs = 30;
  const r4 = await apiTimeout.fetchWeather();
  check('fetchWeather tự abort và trả null khi quá timeout', r4 === null, JSON.stringify(r4));

  const apiOk = loadApi(() => Promise.resolve({
    ok: true,
    status: 200,
    json: async () => ({ current_weather: { temperature: 22.4, windspeed: 3, weathercode: 1, time: '2026-12-16T10:00' } })
  }));
  const r5 = await apiOk.fetchWeather();
  check('fetchWeather trả dữ liệu thật khi Open-Meteo OK', r5 && r5.temperature === 22, JSON.stringify(r5));

  // 2. index.js ẩn badge khi lỗi hoặc null, hiện badge khi có dữ liệu
  const badgeErr = await runHomeInit(() => Promise.reject(new Error('fail')));
  check('Trang chủ ẩn #hero-weather-badge khi fetchWeather reject', badgeErr.hidden === true && badgeErr.classList.contains('hidden'));

  const badgeNull = await runHomeInit(() => Promise.resolve(null));
  check('Trang chủ ẩn #hero-weather-badge khi fetchWeather trả null', badgeNull.hidden === true && badgeNull.classList.contains('hidden'));

  const badgeOk = await runHomeInit(() => Promise.resolve({ icon: '☀️', temperature: 23, condition: 'Trời đẹp, khô ráo' }));
  check('Trang chủ hiển thị #hero-weather-badge với nhiệt độ thật', badgeOk.hidden === false && !badgeOk.classList.contains('hidden') && badgeOk.innerHTML.includes('23°C'), badgeOk.innerHTML);

  console.log(`SUMMARY: passed=${passed} failed=${failed}`);
  process.exit(failed > 0 ? 1 : 0);
})();
