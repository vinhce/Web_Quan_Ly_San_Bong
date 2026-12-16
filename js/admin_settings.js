async function loadAdminSettings() {
  if (!isOwnerAdmin()) return;
  const db = window.SanBongApp?.SanBongDB;
  if (!db) return;

  let cfg = db.getSystemConfig ? db.getSystemConfig() : {
    depositRate: 30,
    hotline: '0352 313 548',
    openHours: '05:30 - 22:30 hàng ngày (kể cả Lễ, Tết)',
    holdMinutes: 10,
    shortHoldMinutes: 5,
    shortHoldBeforeHours: 2,
    graceMinutes: 5,
    releaseBufferMinutes: 2,
    matchmakingEnabled: true,
    matchmakingRequireApproval: false,
    refundFullHours: 24,
    refundPartialHours: 4,
    autoCancelEnabled: true,
    reminderEnabled: false,
    reminderHoursBefore: 2,
    customerNotifyEnabled: false,
    customerNotifyWebhook: '',
    bookingConfirmTemplate: '',
    reminderTemplate: '',
    telegramNotifyEnabled: false,
    telegramBotTokenConfigured: false,
    telegramChatId: '',
    telegramEvents: {}
  };

  let bank = {};
  try {
    bank = JSON.parse(localStorage.getItem('sb_bank_v1') || '{}');
  } catch (e) {}

  const r = await adminFetchJson('../api/admin.php?action=settings');
  if (r.ok && r.data) {
    const sRoot = r.data;
    const s = (sRoot.settings && typeof sRoot.settings === 'object') ? sRoot.settings : sRoot;
    const bInfo = (sRoot.bankInfo && typeof sRoot.bankInfo === 'object') ? sRoot.bankInfo : sRoot;
    const autoRaw = s.autoCancelEnabled ?? s.auto_cancel_enabled;
    const boolVal = (val, def = false) => (val === undefined || val === null) ? def : (val === true || Number(val) === 1 || (typeof val === 'string' && val.trim().toLowerCase() === 'true'));
    const evObj = (s.telegramEvents && typeof s.telegramEvents === 'object') ? s.telegramEvents : {};
    const tokenConfigured = boolVal(s.telegramBotTokenConfigured, false) || Boolean(s.telegramBotToken && String(s.telegramBotToken).trim() !== '' && String(s.telegramBotToken).trim() !== '0');

    const clampInt = (val, min, max, fallback) => {
      if (val === undefined || val === null || val === '') return fallback;
      const num = Number(val);
      return Number.isNaN(num) ? fallback : Math.max(min, Math.min(max, Math.trunc(num)));
    };
    const loadedHoldMinutes = clampInt(s.holdMinutes ?? s.hold_minutes ?? cfg.holdMinutes, 1, 120, 10);
    const loadedShortHoldMinutes = Math.min(
      loadedHoldMinutes,
      clampInt(s.shortHoldMinutes ?? s.short_hold_minutes ?? cfg.shortHoldMinutes, 1, 60, 5)
    );

    cfg = {
      depositRate: Number(s.depositRate ?? s.deposit_rate ?? cfg.depositRate ?? 30),
      hotline: s.hotline || cfg.hotline || '0352 313 548',
      openHours: s.openHours || s.open_hours || cfg.openHours || '05:30 - 22:30 hàng ngày (kể cả Lễ, Tết)',
      holdMinutes: loadedHoldMinutes,
      shortHoldMinutes: loadedShortHoldMinutes,
      shortHoldBeforeHours: clampInt(s.shortHoldBeforeHours ?? s.short_hold_before_hours ?? cfg.shortHoldBeforeHours, 1, 24, 2),
      graceMinutes: clampInt(s.graceMinutes ?? s.grace_minutes ?? cfg.graceMinutes, 1, 30, 5),
      releaseBufferMinutes: clampInt(s.releaseBufferMinutes ?? s.release_buffer_minutes ?? cfg.releaseBufferMinutes, 0, 30, 2),
      matchmakingEnabled: boolVal(s.matchmakingEnabled ?? s.matchmaking_enabled, true),
      matchmakingRequireApproval: boolVal(s.matchmakingRequireApproval ?? s.matchmaking_require_approval, false),
      refundFullHours: Math.max(1, Math.min(168, Number(s.refundFullHours ?? s.refund_full_hours ?? cfg.refundFullHours ?? 24))),
      refundPartialHours: Math.max(0, Math.min(48, Number(s.refundPartialHours ?? s.refund_partial_hours ?? cfg.refundPartialHours ?? 4))),
      managerRefundLimitVnd: Math.max(0, Number(s.managerRefundLimitVnd ?? s.manager_refund_limit_vnd ?? cfg.managerRefundLimitVnd ?? 500000)),
      autoCancelEnabled: boolVal(autoRaw, cfg.autoCancelEnabled !== false),
      reminderEnabled: boolVal(s.reminderEnabled ?? s.reminder_enabled, false),
      reminderHoursBefore: Math.max(1, Math.min(24, Number(s.reminderHoursBefore ?? s.reminder_hours_before ?? 2))),
      customerNotifyEnabled: boolVal(s.customerNotifyEnabled ?? s.customer_notify_enabled, false),
      customerNotifyWebhook: String(s.customerNotifyWebhook ?? s.customer_notify_webhook ?? ''),
      bookingConfirmTemplate: String(s.bookingConfirmTemplate ?? s.booking_confirm_template ?? ''),
      reminderTemplate: String(s.reminderTemplate ?? s.reminder_template ?? ''),
      telegramNotifyEnabled: boolVal(s.telegramNotifyEnabled ?? s.telegram_notify_enabled, false),
      telegramBotTokenConfigured: tokenConfigured,
      telegramChatId: String(s.telegramChatId ?? s.telegram_chat_id ?? ''),
      telegramEvents: evObj
    };
    const acc = bInfo.accountNo || bInfo.accountNumber || bInfo.account_no || bank.accountNo || bank.accountNumber || '0123456789';
    const accName = (bInfo.accountName || bInfo.account_holder || bank.accountName || 'CONG TY CP SAN BONG PRO').toUpperCase();
    bank = {
      bankName: bInfo.bankName || bInfo.bank_name || bank.bankName || 'Vietcombank',
      bankCode: (bInfo.bankCode || bInfo.bank_code || bank.bankCode || 'VCB').toUpperCase(),
      accountNo: acc,
      accountNumber: acc,
      accountName: accName
    };
    window._loadedAdminBankInfo = {
      bankName: bank.bankName,
      bankCode: bank.bankCode,
      accountNo: String(acc || '').replace(/\s+/g, ''),
      accountName: bank.accountName
    };
    window._loadedAdminSettings = Object.assign({}, cfg, {
      telegramEvents: Object.assign({}, cfg.telegramEvents || {})
    });
    const safeCfgForStorage = Object.assign({}, cfg);
    delete safeCfgForStorage.telegramBotToken;
    try {
      localStorage.setItem('sb_system_config', JSON.stringify(safeCfgForStorage));
      localStorage.setItem('sb_bank_v1', JSON.stringify(bank));
    } catch (e) {}
  } else if (!window._loadedAdminSettings) {
    window._loadedAdminSettings = Object.assign({}, cfg, {
      telegramEvents: Object.assign({}, cfg.telegramEvents || {})
    });
  }

  const isBoolTrue = (val) => val === true || Number(val) === 1 || (typeof val === 'string' && val.trim().toLowerCase() === 'true');
  const setVal = (id, v) => { const el = document.getElementById(id); if (el) el.value = v; };
  const setChk = (id, v) => { const el = document.getElementById(id); if (el) el.checked = isBoolTrue(v); };

  setVal('cfg-deposit-rate', cfg.depositRate || 30);
  setVal('cfg-bank-name', bank.bankName || 'Vietcombank');
  setVal('cfg-bank-code', bank.bankCode || 'VCB');
  setVal('cfg-bank-acc', bank.accountNo || bank.accountNumber || '0123456789');
  setVal('cfg-bank-holder', bank.accountName || 'CONG TY CP SAN BONG PRO');
  setVal('cfg-hotline', cfg.hotline || '0352 313 548');
  setVal('cfg-open-hours', cfg.openHours || '05:30 - 22:30 hàng ngày (kể cả Lễ, Tết)');
  setVal('cfg-hold-minutes', cfg.holdMinutes ?? 10);
  setVal('cfg-short-hold-minutes', cfg.shortHoldMinutes ?? 5);
  setVal('cfg-short-hold-before-hours', cfg.shortHoldBeforeHours ?? 2);
  setVal('cfg-grace-minutes', cfg.graceMinutes ?? 5);
  setVal('cfg-release-buffer-minutes', cfg.releaseBufferMinutes ?? 2);
  setVal('cfg-refund-full-hours', cfg.refundFullHours ?? 24);
  setVal('cfg-refund-partial-hours', cfg.refundPartialHours ?? 4);
  setVal('cfg-manager-refund-limit', cfg.managerRefundLimitVnd ?? 500000);
  setChk('cfg-auto-cancel-enabled', cfg.autoCancelEnabled !== false);

  setChk('cfg-matchmaking-enabled', cfg.matchmakingEnabled !== false);
  setChk('cfg-matchmaking-require-approval', isBoolTrue(cfg.matchmakingRequireApproval));

  setChk('cfg-reminder-enabled', isBoolTrue(cfg.reminderEnabled));
  setVal('cfg-reminder-hours-before', cfg.reminderHoursBefore ?? 2);
  setChk('cfg-customer-notify-enabled', isBoolTrue(cfg.customerNotifyEnabled));
  setVal('cfg-customer-notify-webhook', cfg.customerNotifyWebhook || '');
  setVal('cfg-booking-confirm-template', cfg.bookingConfirmTemplate || '');
  setVal('cfg-reminder-template', cfg.reminderTemplate || '');

  setChk('cfg-tg-notify-enabled', isBoolTrue(cfg.telegramNotifyEnabled));
  setVal('cfg-tg-chat-id', cfg.telegramChatId || '');
  // Bảo mật: không điền token thật hoặc '********' vào input token
  setVal('cfg-tg-bot-token', '');
  setChk('cfg-tg-clear-token', false);

  const tokenBadge = document.getElementById('tg-token-status-badge');
  if (tokenBadge) {
    if (cfg.telegramBotTokenConfigured) {
      tokenBadge.className = 'px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-700';
      tokenBadge.textContent = '✓ Đã cấu hình Token';
    } else {
      tokenBadge.className = 'px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-600';
      tokenBadge.textContent = 'Chưa cấu hình Token';
    }
  }

  const tgEventsList = ['new_booking', 'cancel', 'shift_diff', 'unmatched_tx', 'low_stock', 'matchmaking', 'review'];
  const evMap = cfg.telegramEvents || {};
  tgEventsList.forEach(ev => {
    const val = evMap[ev] !== undefined ? isBoolTrue(evMap[ev]) : false;
    const elExact = document.getElementById(`cfg-tg-ev-${ev}`);
    if (elExact) elExact.checked = val;
    const elKebab = document.getElementById(`cfg-tg-ev-${ev.replace(/_/g, '-')}`);
    if (elKebab && elKebab !== elExact) elKebab.checked = val;
  });

  const isAdmin = isOwnerAdmin();
  const notice = document.getElementById('settings-role-notice');
  if (notice) {
    if (isAdmin) notice.classList.add('hidden');
    else notice.classList.remove('hidden');
  }

  const formFields = document.querySelectorAll('#admin-system-settings-form input, #admin-system-settings-form select, #admin-system-settings-form textarea');
  formFields.forEach(f => {
    f.disabled = !isAdmin;
  });

  const saveBtn = document.querySelector('#admin-system-settings-form button[type="submit"]');
  if (saveBtn) {
    saveBtn.disabled = !isAdmin;
    if (!isAdmin) {
      saveBtn.className = 'btn-base bg-slate-200 text-slate-400 text-xs font-bold px-5 cursor-not-allowed';
      saveBtn.title = 'Chỉ Chủ sân (Admin) mới có quyền lưu cấu hình hệ thống & VietQR';
    } else {
      saveBtn.className = 'btn-base btn-primary text-xs font-bold px-5 cursor-pointer';
      saveBtn.title = '';
    }
  }
}

async function saveAdminSettings(e) {
  if (e && e.preventDefault) e.preventDefault();
  if (!isOwnerAdmin()) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast('Chỉ Chủ sân mới có quyền thay đổi cài đặt hệ thống!', 'error');
    return;
  }

  // Chỉ gửi các trường có phần tử DOM hiện diện để tránh ghi đè rỗng cấu hình DB không hiển thị trên Tab 10
  const prevSettings = (window._loadedAdminSettings && typeof window._loadedAdminSettings === 'object')
    ? window._loadedAdminSettings
    : {};
  const getEl = (id) => document.getElementById(id);
  const depositRate = Math.max(10, Math.min(100, parseInt(getEl('cfg-deposit-rate')?.value || '30', 10) || 30));
  const bankName = (getEl('cfg-bank-name')?.value || 'Vietcombank').trim();
  const bankCode = (getEl('cfg-bank-code')?.value || 'VCB').trim().toUpperCase();
  const accountNo = (getEl('cfg-bank-acc')?.value || '0123456789').trim();
  const accountName = (getEl('cfg-bank-holder')?.value || 'CONG TY CP SAN BONG PRO').trim().toUpperCase();
  const readClampedInt = (id, min, max, fallback) => {
    const raw = getEl(id)?.value;
    const parsed = parseInt(raw === undefined || raw === null || raw === '' ? String(fallback) : raw, 10);
    return Math.max(min, Math.min(max, Number.isNaN(parsed) ? fallback : parsed));
  };
  const holdMinutes = readClampedInt('cfg-hold-minutes', 1, 120, 10);
  const shortHoldMinutes = Math.min(holdMinutes, readClampedInt('cfg-short-hold-minutes', 1, 60, 5));
  const shortHoldBeforeHours = readClampedInt('cfg-short-hold-before-hours', 1, 24, 2);
  const graceMinutes = readClampedInt('cfg-grace-minutes', 1, 30, 5);
  const releaseBufferMinutes = readClampedInt('cfg-release-buffer-minutes', 0, 30, 2);

  const payload = {
    depositRate,
    holdMinutes,
    shortHoldMinutes,
    shortHoldBeforeHours,
    graceMinutes,
    releaseBufferMinutes,
    hold_minutes: holdMinutes,
    short_hold_minutes: shortHoldMinutes,
    short_hold_before_hours: shortHoldBeforeHours,
    grace_minutes: graceMinutes,
    release_buffer_minutes: releaseBufferMinutes,
    bankName,
    bankCode,
    accountNo,
    accountNumber: accountNo,
    accountName
  };

  const updatedCfg = {
    depositRate,
    holdMinutes,
    shortHoldMinutes,
    shortHoldBeforeHours,
    graceMinutes,
    releaseBufferMinutes
  };

  const hotlineEl = getEl('cfg-hotline');
  if (hotlineEl !== null) {
    payload.hotline = (hotlineEl.value || '0352 313 548').trim();
    updatedCfg.hotline = payload.hotline;
  }
  const openHoursEl = getEl('cfg-open-hours');
  if (openHoursEl !== null) {
    payload.openHours = (openHoursEl.value || '05:30 - 22:30 hàng ngày (kể cả Lễ, Tết)').trim();
    updatedCfg.openHours = payload.openHours;
  }
  const mmEnabledEl = getEl('cfg-matchmaking-enabled');
  if (mmEnabledEl !== null) {
    payload.matchmakingEnabled = Boolean(mmEnabledEl.checked);
    updatedCfg.matchmakingEnabled = payload.matchmakingEnabled;
  }
  const mmApprovalEl = getEl('cfg-matchmaking-require-approval');
  if (mmApprovalEl !== null) {
    payload.matchmakingRequireApproval = Boolean(mmApprovalEl.checked);
    updatedCfg.matchmakingRequireApproval = payload.matchmakingRequireApproval;
  }

  const refundFullEl = getEl('cfg-refund-full-hours');
  const refundPartialEl = getEl('cfg-refund-partial-hours');
  const effectiveRefundFull = refundFullEl !== null
    ? Math.max(1, Math.min(168, parseInt(refundFullEl.value || '24', 10) || 24))
    : Number(prevSettings.refundFullHours ?? 24);
  const rawPartialVal = refundPartialEl !== null ? parseInt(refundPartialEl.value || '4', 10) : Number(prevSettings.refundPartialHours ?? 4);
  const effectiveRefundPartial = refundPartialEl !== null
    ? Math.max(0, Math.min(48, isNaN(rawPartialVal) ? 4 : rawPartialVal))
    : Number(prevSettings.refundPartialHours ?? 4);

  if ((refundFullEl !== null || refundPartialEl !== null) && effectiveRefundPartial >= effectiveRefundFull) {
    if (window.SanBongApp?.showToast) {
      window.SanBongApp.showToast('Mốc sát giờ không hoàn cọc phải nhỏ hơn mốc hoàn 100% cọc!', 'warning', 3500);
    }
    return;
  }
  if (refundFullEl !== null) {
    payload.refundFullHours = effectiveRefundFull;
    payload.refund_full_hours = effectiveRefundFull;
    updatedCfg.refundFullHours = effectiveRefundFull;
  }
  if (refundPartialEl !== null) {
    payload.refundPartialHours = effectiveRefundPartial;
    payload.refund_partial_hours = effectiveRefundPartial;
    updatedCfg.refundPartialHours = effectiveRefundPartial;
  }

  const managerRefundLimitEl = getEl('cfg-manager-refund-limit');
  if (managerRefundLimitEl !== null) {
    const parsedLimit = parseInt(managerRefundLimitEl.value || '500000', 10);
    payload.managerRefundLimitVnd = Math.max(0, Math.min(100000000, isNaN(parsedLimit) ? 0 : parsedLimit));
    updatedCfg.managerRefundLimitVnd = payload.managerRefundLimitVnd;
  }
  const autoCancelEl = getEl('cfg-auto-cancel-enabled');
  if (autoCancelEl !== null) {
    payload.autoCancelEnabled = Boolean(autoCancelEl.checked);
    payload.auto_cancel_enabled = payload.autoCancelEnabled ? 1 : 0;
    updatedCfg.autoCancelEnabled = payload.autoCancelEnabled;
  }
  const reminderEnabledEl = getEl('cfg-reminder-enabled');
  if (reminderEnabledEl !== null) {
    payload.reminderEnabled = Boolean(reminderEnabledEl.checked);
    updatedCfg.reminderEnabled = payload.reminderEnabled;
  }
  const reminderHoursEl = getEl('cfg-reminder-hours-before');
  if (reminderHoursEl !== null) {
    payload.reminderHoursBefore = Math.max(1, Math.min(24, parseInt(reminderHoursEl.value || '2', 10) || 2));
    updatedCfg.reminderHoursBefore = payload.reminderHoursBefore;
  }
  const custNotifyEnabledEl = getEl('cfg-customer-notify-enabled');
  if (custNotifyEnabledEl !== null) {
    payload.customerNotifyEnabled = Boolean(custNotifyEnabledEl.checked);
    updatedCfg.customerNotifyEnabled = payload.customerNotifyEnabled;
  }
  const custNotifyWebhookEl = getEl('cfg-customer-notify-webhook');
  if (custNotifyWebhookEl !== null) {
    payload.customerNotifyWebhook = (custNotifyWebhookEl.value || '').trim();
    updatedCfg.customerNotifyWebhook = payload.customerNotifyWebhook;
  }
  const confirmTemplateEl = getEl('cfg-booking-confirm-template');
  if (confirmTemplateEl !== null) {
    payload.bookingConfirmTemplate = (confirmTemplateEl.value || '').trim();
    updatedCfg.bookingConfirmTemplate = payload.bookingConfirmTemplate;
  }
  const reminderTemplateEl = getEl('cfg-reminder-template');
  if (reminderTemplateEl !== null) {
    payload.reminderTemplate = (reminderTemplateEl.value || '').trim();
    updatedCfg.reminderTemplate = payload.reminderTemplate;
  }
  const tgNotifyEl = getEl('cfg-tg-notify-enabled');
  if (tgNotifyEl !== null) {
    payload.telegramNotifyEnabled = Boolean(tgNotifyEl.checked);
    updatedCfg.telegramNotifyEnabled = payload.telegramNotifyEnabled;
  }
  const tgChatIdEl = getEl('cfg-tg-chat-id');
  if (tgChatIdEl !== null) {
    payload.telegramChatId = (tgChatIdEl.value || '').trim();
    updatedCfg.telegramChatId = payload.telegramChatId;
  }
  const clearTgTokenEl = getEl('cfg-tg-clear-token');
  const clearTelegramBotToken = clearTgTokenEl !== null ? Boolean(clearTgTokenEl.checked) : false;
  if (clearTgTokenEl !== null) {
    payload.clearTelegramBotToken = clearTelegramBotToken;
  }
  const tgBotTokenEl = getEl('cfg-tg-bot-token');
  const rawNewToken = tgBotTokenEl !== null ? (tgBotTokenEl.value || '').trim() : '';
  if (tgBotTokenEl !== null && !clearTelegramBotToken && rawNewToken && !/^\*+$/.test(rawNewToken)) {
    payload.telegramBotToken = rawNewToken;
  }

  const telegramEvents = {};
  ['new_booking', 'cancel', 'shift_diff', 'unmatched_tx', 'low_stock', 'matchmaking', 'review'].forEach(ev => {
    const el = getEl(`cfg-tg-ev-${ev}`) || getEl(`cfg-tg-ev-${ev.replace(/_/g, '-')}`);
    if (el !== null) {
      telegramEvents[ev] = Boolean(el.checked);
    }
  });
  if (Object.keys(telegramEvents).length > 0) {
    payload.telegramEvents = telegramEvents;
    updatedCfg.telegramEvents = Object.assign({}, prevSettings.telegramEvents || {}, telegramEvents);
  }

  const prevBank = window._loadedAdminBankInfo || {};
  const bankChanged = Boolean(prevBank.accountNo) && (
    bankName !== (prevBank.bankName || '') ||
    bankCode !== (prevBank.bankCode || '') ||
    accountNo.replace(/\s+/g, '') !== (prevBank.accountNo || '') ||
    accountName !== (prevBank.accountName || '')
  );
  if (bankChanged) {
    const pwd = await adminPrompt({
      title: 'Xác thực đổi tài khoản ngân hàng',
      message: 'Bạn đang thay đổi thông tin tài khoản VietQR nhận cọc. Vui lòng nhập lại mật khẩu Admin để xác nhận:',
      defaultValue: '',
      placeholder: 'Nhập mật khẩu Admin...',
      inputType: 'password'
    });
    if (pwd === null || !pwd.trim()) {
      if (window.SanBongApp?.showToast) window.SanBongApp.showToast('Đã hủy lưu vì chưa xác nhận mật khẩu.', 'warning', 3000);
      return;
    }
    payload.confirm_password = pwd.trim();
  }

  const r = await adminFetchJson('../api/admin.php?action=settings', {
    method: 'POST',
    body: JSON.stringify(payload)
  });

  if (!r || !r.ok || !r.json || r.json.success !== true) {
    if (r?.ref_code === 'ERR_UNSAFE_WEBHOOK_URL') {
      const whEl = document.getElementById('cfg-customer-notify-webhook');
      if (whEl) whEl.focus();
      if (window.SanBongApp?.showToast) {
        window.SanBongApp.showToast(r.message || 'URL Webhook không hợp lệ hoặc bị chặn bảo mật SSRF!', 'error', 5000);
      }
      return;
    }
    if (window.SanBongApp?.showToast) {
      window.SanBongApp.showToast(r?.message || 'Không thể lưu cài đặt hệ thống lên máy chủ!', 'error', 4000);
    }
    return;
  }

  const cfg = Object.assign({}, prevSettings, updatedCfg, {
    telegramEvents: Object.assign({}, prevSettings.telegramEvents || {}, updatedCfg.telegramEvents || {})
  });
  delete cfg.telegramBotToken;
  window._loadedAdminSettings = Object.assign({}, cfg, {
    telegramEvents: Object.assign({}, cfg.telegramEvents || {})
  });
  const bank = { bankName, bankCode, accountNo, accountNumber: accountNo, accountName };
  window._loadedAdminBankInfo = {
    bankName,
    bankCode,
    accountNo: accountNo.replace(/\s+/g, ''),
    accountName
  };

  try {
    localStorage.setItem('sb_system_config', JSON.stringify(cfg));
    localStorage.setItem('sb_bank_v1', JSON.stringify(bank));
  } catch (err) {
    console.error('Lỗi lưu cài đặt:', err);
  }

  await loadAdminSettings();
  window.dispatchEvent(new CustomEvent('sb-data-synced', { detail: { bankInfo: bank, settings: cfg } }));

  if (r?.json?.has_changed === false || r?.json?.hasChanged === false) {
    if (window.SanBongApp?.showToast) {
      window.SanBongApp.showToast('Không có thay đổi để lưu (cài đặt giữ nguyên).', 'info', 3000);
    }
  } else if (window.SanBongApp?.showToast) {
    window.SanBongApp.showToast('✓ Đã lưu cài đặt hệ thống, chính sách cọc, thông báo & cấu hình VietQR thành công!', 'success', 3500);
  }
}

async function testTelegramConnection() {
  if (!isOwnerAdmin()) return;
  const btn = document.getElementById('btn-test-telegram');
  const orig = btn ? btn.innerHTML : '';
  if (btn) {
    btn.disabled = true;
    btn.innerHTML = '⏳ Đang gửi thử...';
  }
  try {
    const r = await adminFetchJson('../api/admin.php?action=test_telegram', {
      method: 'POST',
      body: JSON.stringify({})
    });
    if (!r.ok) {
      if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Gửi tin thử Telegram thất bại!', 'error', 4500);
      return;
    }
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || '✓ Đã gửi tin nhắn thử tới Telegram Chủ sân!', 'success', 4000);
    await loadNotificationLogs();
  } finally {
    if (btn) {
      btn.disabled = false;
      btn.innerHTML = orig;
    }
  }
}
window.testTelegramConnection = testTelegramConnection;


async function loadNotificationLogs() {
  if (!isManagerOrAdmin()) return;
  const tbody = document.getElementById('admin-notif-logs-tbody');
  if (!tbody) return;

  const channel = document.getElementById('notif-filter-channel')?.value || 'all';
  const status = document.getElementById('notif-filter-status')?.value || 'all';
  const search = (document.getElementById('notif-filter-search')?.value || '').trim();

  const qs = new URLSearchParams({ action: 'notification_logs', channel, status, search });
  const r = await adminFetchJson(`../api/admin.php?${qs.toString()}`);
  if (!r.ok) {
    tbody.innerHTML = `<tr><td colspan="6" class="py-5 text-center text-red-500 font-semibold">${escapeSearchHTML(r.message || 'Không thể tải nhật ký thông báo.')}</td></tr>`;
    return;
  }

  const summary = r.data?.summary || {};
  const sentEl = document.getElementById('notif-sent-count');
  const failEl = document.getElementById('notif-failed-count');
  if (sentEl) sentEl.textContent = `${Number(summary.sent || 0)} Đã gửi`;
  if (failEl) failEl.textContent = `${Number(summary.failed || 0)} Thất bại`;

  const logs = Array.isArray(r.data?.logs) ? r.data.logs : [];
  if (logs.length === 0) {
    tbody.innerHTML = '<tr><td colspan="6" class="py-6 text-center text-[#94A3B8]">Chưa có nhật ký gửi thông báo nào.</td></tr>';
    return;
  }

  const stBadge = {
    sent: '<span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-700 font-bold text-[10px]">Đã gửi</span>',
    failed: '<span class="px-2 py-0.5 rounded bg-rose-100 text-rose-700 font-bold text-[10px]">Thất bại</span>',
    pending: '<span class="px-2 py-0.5 rounded bg-amber-100 text-amber-800 font-bold text-[10px]">Đang chờ</span>'
  };

  tbody.innerHTML = logs.map(n => {
    const ch = String(n.channel || 'system').toUpperCase();
    return `<tr class="hover:bg-slate-50/70">
      <td class="py-2.5 px-3 font-mono text-[11px] text-[#475569] whitespace-nowrap">${escapeSearchHTML(n.created_at || '')}</td>
      <td class="py-2.5 px-3">
        <span class="px-2 py-0.5 rounded bg-slate-100 text-[#0F172A] font-bold text-[10px]">${escapeSearchHTML(ch)}</span>
        <div class="text-[10px] text-[#64748B] mt-0.5 font-mono">${escapeSearchHTML(n.event_type || '')}</div>
      </td>
      <td class="py-2.5 px-3">
        <div class="font-mono font-bold text-[#0F172A]">${n.booking_code ? '#' + escapeSearchHTML(n.booking_code) : '—'}</div>
        <div class="text-[11px] text-[#64748B]">${escapeSearchHTML(n.recipient || '—')}</div>
      </td>
      <td class="py-2.5 px-3 max-w-[280px]">
        <div class="font-bold text-[#0F172A]">${escapeSearchHTML(n.title || '')}</div>
        <div class="text-[11px] text-[#475569] line-clamp-2">${escapeSearchHTML(n.message || '')}</div>
      </td>
      <td class="py-2.5 px-3">${stBadge[n.status] || escapeSearchHTML(n.status || '')}</td>
      <td class="py-2.5 px-3 text-[11px] text-[#64748B] max-w-[180px] truncate" title="${escapeSearchHTML(n.response_note || '')}">${escapeSearchHTML(n.response_note || '—')}</td>
    </tr>`;
  }).join('');
}
window.loadNotificationLogs = loadNotificationLogs;

async function loadBackupsList() {
  if (!isOwnerAdmin()) return;
  const tbody = document.getElementById('admin-backups-tbody');
  if (!tbody) return;

  const r = await adminFetchJson('../api/admin.php?action=list_backups');
  if (!r.ok || !Array.isArray(r.data)) {
    tbody.innerHTML = `<tr><td colspan="4" class="py-5 text-center text-red-500 font-semibold">${escapeSearchHTML(r.message || 'Không thể tải danh sách bản sao lưu.')}</td></tr>`;
    return;
  }

  if (r.data.length === 0) {
    tbody.innerHTML = '<tr><td colspan="4" class="py-6 text-center text-[#94A3B8]">Chưa có bản sao lưu CSDL nào. Hãy bấm "Tạo bản sao lưu ngay".</td></tr>';
    return;
  }

  tbody.innerHTML = r.data.map(b => {
    const fname = b.filename || '';
    const sizeLabel = b.size_kb ? `${Number(b.size_kb).toFixed(1)} KB` : `${Math.round(Number(b.size || 0) / 1024)} KB`;
    return `<tr class="hover:bg-slate-50">
      <td class="py-3 px-4 font-mono font-bold text-[#0F172A]">${escapeSearchHTML(fname)}</td>
      <td class="py-3 px-4 font-semibold text-[#475569]">${escapeSearchHTML(sizeLabel)}</td>
      <td class="py-3 px-4 font-mono text-[#64748B]">${escapeSearchHTML(b.created_at || '')}</td>
      <td class="py-3 px-4 text-right">
        <button type="button" onclick="downloadBackupFile('${escapeJsAttr(fname)}')" class="px-3 py-1 rounded-lg bg-[#0F172A] hover:bg-slate-800 text-white font-bold text-[11px] cursor-pointer">⬇️ Tải về</button>
      </td>
    </tr>`;
  }).join('');
}
window.loadBackupsList = loadBackupsList;

async function backupDatabaseNow() {
  if (!isOwnerAdmin()) return;
  const ok = await showAdminConfirm({
    title: '💾 Tạo bản sao lưu CSDL ngay',
    message: 'Hệ thống sẽ xuất toàn bộ dữ liệu hiện tại ra file sao lưu nén (.sql.gz / .sql) trên máy chủ. Tiếp tục?',
    confirmText: 'Sao lưu ngay',
    cancelText: 'Hủy'
  });
  if (!ok) return;

  const btn = document.getElementById('btn-backup-now');
  const orig = btn ? btn.innerHTML : '';
  if (btn) {
    btn.disabled = true;
    btn.innerHTML = '⏳ Đang sao lưu...';
  }
  try {
    const r = await adminFetchJson('../api/admin.php?action=backup_database_now', {
      method: 'POST',
      body: JSON.stringify({})
    });
    if (!r.ok) {
      if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Không thể tạo bản sao lưu CSDL!', 'error', 4000);
      return;
    }
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || '✓ Đã tạo bản sao lưu CSDL thành công!', 'success', 4000);
    await loadBackupsList();
    if (typeof loadAdminLogs === 'function') loadAdminLogs(1);
  } finally {
    if (btn) {
      btn.disabled = false;
      btn.innerHTML = orig;
    }
  }
}
window.backupDatabaseNow = backupDatabaseNow;

function downloadBackupFile(filename) {
  if (!isOwnerAdmin() || !filename) return;
  const a = document.createElement('a');
  a.href = `../api/admin.php?action=download_backup&file=${encodeURIComponent(filename)}`;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
}
window.downloadBackupFile = downloadBackupFile;

async function runAutoReleaseNow() {
  if (!isOwnerAdmin()) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast('Chỉ Chủ sân mới có quyền chạy quét nhả đơn quá hạn!', 'error');
    return;
  }

  const btn = document.getElementById('btn-run-auto-cancel-now');
  const origHtml = btn ? btn.innerHTML : '';
  if (btn) {
    btn.disabled = true;
    btn.innerHTML = '⏳ Đang quét đơn quá hạn...';
  }

  let releasedCount = 0;
  let serverMsg = '';
  let serverOk = false;

  const r = await adminFetchJson('../api/admin.php?action=run_auto_release', {
    method: 'POST',
    body: JSON.stringify({})
  });
  if (r.ok) {
    serverOk = true;
    releasedCount = Number(r.data?.released_count ?? r.data?.releasedCount ?? r.data?.released ?? r.json?.released_count ?? r.json?.released ?? 0);
    serverMsg = r.message || '';
  } else if (r.status > 0) {
    if (btn) {
      btn.disabled = false;
      btn.innerHTML = origHtml || '⚡ Quét nhả đơn quá hạn ngay';
    }
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Không thể chạy quét đơn quá hạn!', 'error', 4000);
    return;
  }

  const db = window.SanBongApp?.SanBongDB;
  if (!serverOk && db) {
    const cfg = db.getSystemConfig ? db.getSystemConfig() : { holdMinutes: 10 };
    const holdMs = Math.max(1, Number(cfg.holdMinutes || 10)) * 60 * 1000;
    const allBookings = db.getAllBookings();
    let changed = false;
    allBookings.forEach(b => {
      const pSt = String(b.paymentStatus || '');
      const st = String(b.status || '');
      if (st !== 'Đã hủy' && st !== 'Hoàn thành' && st !== 'Đang đá' && (pSt === 'Chờ duyệt cọc' || pSt === 'Chờ cọc 30%')) {
        const createdMs = b.createdAt ? Date.parse(String(b.createdAt).replace(' ', 'T')) : NaN;
        if (!isNaN(createdMs) && (Date.now() - createdMs) > holdMs) {
          b.status = 'Đã hủy';
          b.paymentStatus = 'Đã hủy';
          b.remainingAmount = 0;
          b.note = (b.note ? b.note + ' | ' : '') + `[Tự động nhả đơn quá ${cfg.holdMinutes || 10}p chưa cọc]`;
          releasedCount++;
          changed = true;
        }
      }
    });
    if (changed) {
      try { localStorage.setItem('sb_bookings_v1', JSON.stringify(allBookings)); } catch (err) {}
      if (typeof db.addAuditLog === 'function') {
        db.addAuditLog('ADMIN_RUN_AUTO_RELEASE', 'SYSTEM', 'Quét đơn quá hạn chưa cọc', `Đã tự động nhả ${releasedCount} đơn quá hạn`);
      }
    }
  }

  if (btn) {
    btn.disabled = false;
    btn.innerHTML = origHtml || '⚡ Quét nhả đơn quá hạn ngay';
  }

  refreshAllAdminViews();
  initQuickBookingForm();
  if (typeof loadAdminLogs === 'function') loadAdminLogs(1);

  if (window.SanBongApp?.showToast) {
    window.SanBongApp.showToast(
      serverMsg || (releasedCount > 0
        ? `⚡ Đã quét và giải phóng ${releasedCount} đơn giữ chỗ quá hạn chưa cọc!`
        : '✓ Hệ thống sạch: Không có đơn giữ chỗ quá hạn nào cần nhả.'),
      releasedCount > 0 ? 'success' : 'info',
      4000
    );
  }
}
window.runAutoReleaseNow = runAutoReleaseNow;

window.renderAdminCustomers = renderAdminCustomers;
window.renderAdminReports = renderAdminReports;
window.loadAdminSettings = loadAdminSettings;

async function saveManagerRefundLimit(e) {
  if (e && e.preventDefault) e.preventDefault();
  if (!isOwnerAdmin()) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast('Chỉ Chủ sân (Admin) mới có quyền cấu hình hạn mức hoàn cọc!', 'error');
    return;
  }
  const input = document.getElementById('cfg-manager-refund-limit');
  const limitVal = Math.max(0, parseInt(input?.value || '0', 10) || 0);
  const btn = document.getElementById('btn-save-refund-limit');
  if (btn) btn.disabled = true;

  const r = await adminFetchJson('../api/admin.php?action=settings', {
    method: 'POST',
    body: JSON.stringify({ managerRefundLimitVnd: limitVal })
  });
  if (btn) btn.disabled = false;
  if (!r.ok) {
    if (window.SanBongApp?.showToast) window.SanBongApp.showToast(r.message || 'Không thể lưu hạn mức hoàn cọc.', 'error');
    return;
  }
  if (window.SanBongApp?.showToast) {
    window.SanBongApp.showToast(
      r.has_changed === false
        ? 'Hạn mức hoàn cọc không thay đổi.'
        : `Đã cập nhật hạn mức Manager xác nhận hoàn cọc: ${limitVal.toLocaleString('vi-VN')}đ`,
      'success'
    );
  }
  if (typeof renderPendingRefunds === 'function') renderPendingRefunds();
}
window.saveManagerRefundLimit = saveManagerRefundLimit;
window.saveAdminSettings = saveAdminSettings;

