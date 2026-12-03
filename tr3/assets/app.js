(() => {
  const cfg = window.__TR_CONFIG__ || {};
  const API_BASE = String(cfg.apiBase || '').trim();
  const apiUrl = () => API_BASE ? new URL(API_BASE, location.href) : new URL(location.href);
  let UI_LANG = cfg.lang || 'ru';
  let UI_LOCALE = cfg.locale || (UI_LANG === 'vi' ? 'vi-VN' : (UI_LANG === 'en' ? 'en-US' : 'ru-RU'));
  let STR = cfg.str || {};
  const I18N_ALL = cfg.i18n_all || {};
  window.UI_LANG = UI_LANG;
  window.UI_LOCALE = UI_LOCALE;
  window.STR = STR;
  const t = (key) => (STR && Object.prototype.hasOwnProperty.call(STR, key)) ? STR[key] : String(key);
  // Display translation never replaces Poster labels used in booking payloads.
  const displayTableLabel = (label) => /^room$/i.test(String(label || '').trim()) ? t('room') : String(label || '');
  const fmtVars = (str, vars) => String(str || '').replace(/\{(\w+)\}/g, (_, k) => (vars && vars[k] != null) ? String(vars[k]) : '');
  const SOON_BOOK_HOURS = Number(cfg.soonBookingHours != null ? cfg.soonBookingHours : 2) || 2;
  const SOON_BOOK_MIN = Math.max(0, Math.round(SOON_BOOK_HOURS * 60));
  const setLangCookie = (l) => { try { document.cookie = 'links_lang=' + encodeURIComponent(l) + '; path=/; samesite=lax; max-age=' + (365*24*3600); } catch (_) {} };
  const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  let animateI18n = false;

  const swapText = (el, next) => {
    if (!el) return;
    if (reduced || !animateI18n) { el.textContent = String(next ?? ''); return; }
    if (el.dataset.i18nBusy === '1') return;
    const current = (el.textContent || '').trim();
    const target = String(next ?? '').trim();
    if (current === target) return;

    el.dataset.i18nBusy = '1';
    const cs = window.getComputedStyle(el);
    const isInline = cs.display.startsWith('inline');
    const prevDisplay = el.style.display;
    const prevOverflow = el.style.overflow;
    const prevAlign = el.style.alignItems;

    el.classList.add('i18n-xfade');
    el.style.display = isInline ? 'inline-grid' : 'grid';
    el.style.alignItems = 'start';
    el.style.overflow = 'hidden';

    const oldSpan = document.createElement('span');
    oldSpan.className = 'i18n-layer i18n-layer--old';
    oldSpan.textContent = current;

    const newSpan = document.createElement('span');
    newSpan.className = 'i18n-layer i18n-layer--new';
    newSpan.textContent = target;

    el.replaceChildren(oldSpan, newSpan);
    el.getBoundingClientRect();
    requestAnimationFrame(() => {
      if (!document.body.contains(el)) return;
      el.classList.add('is-animating');
    });

    window.setTimeout(() => {
      el.classList.remove('is-animating');
      el.classList.remove('i18n-xfade');
      el.style.display = prevDisplay;
      el.style.overflow = prevOverflow;
      el.style.alignItems = prevAlign;
      el.textContent = target;
      delete el.dataset.i18nBusy;
    }, 280);
  };
  const applyI18n = () => {
    document.documentElement.lang = UI_LANG;
    document.title = t('page_title');
    document.querySelectorAll('[data-i18n]').forEach((el) => {
      if (!(el instanceof HTMLElement)) return;
      const key = String(el.getAttribute('data-i18n') || '').trim();
      if (!key || el.id === 'resDateBtn') return;
      swapText(el, t(key));
    });
    ['aria-label', 'placeholder'].forEach(attribute => {
      document.querySelectorAll('[data-i18n-' + attribute + ']').forEach(el => {
        const key = el.getAttribute('data-i18n-' + attribute);
        if (key) el.setAttribute(attribute, t(key));
      });
    });
    const duration = document.getElementById('reqDuration');
    if (duration) Array.from(duration.options).forEach(option => {
      const hours = Number(option.value) / 60;
      if (Number.isFinite(hours)) option.textContent = new Intl.NumberFormat(UI_LOCALE).format(hours) + ' ' + t('h_short');
    });
    const startIso = document.getElementById('reqStartIso');
    if (typeof setEndTimeLabel === 'function') setEndTimeLabel(startIso ? startIso.value : '', duration ? duration.value : 0);
    const resDateBtn = document.getElementById('resDateBtn');
    const resDate = document.getElementById('resDate');
    if (resDateBtn) {
      if (resDate && String(resDate.value || '').trim() && typeof fmtCashDate === 'function') resDateBtn.textContent = fmtCashDate(resDate.value);
      else resDateBtn.textContent = t('pick_date');
    }
  };
  const switchLang = (l) => {
    const supported = ['ru','en','vi'];
    if (!supported.includes(l)) return;
    setLangCookie(l);
    UI_LANG = l;
    UI_LOCALE = (l === 'ru') ? 'ru-RU' : (l === 'vi' ? 'vi-VN' : 'en-US');
    STR = I18N_ALL[l] || {};
    window.UI_LANG = UI_LANG;
    window.UI_LOCALE = UI_LOCALE;
    window.STR = STR;
    try {
      if (typeof preorderMenu !== 'undefined') preorderMenu = null;
      if (typeof preorderMenuLoading !== 'undefined') preorderMenuLoading = false;
      if (typeof preorderBody !== 'undefined' && preorderBody) preorderBody.innerHTML = '';
    } catch (_) {}
    animateI18n = true;
    applyI18n();
    window.setTimeout(() => { animateI18n = false; }, 350);
    if (typeof setStatus === 'function') setStatus(selectedTableId, selectedTableLabel);
    if (typeof renderSelectedTable === 'function') renderSelectedTable();
    if (typeof updatePreorderUi === 'function') updatePreorderUi();
    if (typeof renderPreorderBox === 'function') renderPreorderBox();

  };
  (() => {
    const details = document.querySelector('.lang-menu');
    const links = Array.from(document.querySelectorAll('.lang-panel a[data-lang]'));
    if (!links.length) return;
    for (const a of links) {
      a.addEventListener('click', (e) => {
        if (a.classList.contains('active')) return;
        e.preventDefault();
        const l = String(a.getAttribute('data-lang') || '').trim().toLowerCase();
        if (details) details.open = false;
        if (l) switchLang(l);
        for (const x of links) x.classList.remove('active');
        a.classList.add('active');
        const href = a.getAttribute('href') || '';
        try { window.history.replaceState({}, '', href); } catch (_) {}
      });
    }
  })();
  const root = document.documentElement;
    const mapShell = document.querySelector('.map-shell');
    const mapZoomVal = document.getElementById('mapZoomVal');
    const mapZoomMinus = document.getElementById('mapZoomMinus');
    const mapZoomPlus = document.getElementById('mapZoomPlus');
    const mapZoomRange = document.getElementById('mapZoomRange');
    const mapZoomBox = document.getElementById('mapZoomBox');
    let zoomWasManual = false;
    (() => {
      if (!mapShell) return;
      const BASE_W = 820;
      const BASE_H = 620;
      const BASE_BADGE = 25;
      const clamp = (v, a, b) => Math.max(a, Math.min(b, v));
      let raf = 0;
      const apply = () => {
        raf = 0;
        const w = mapZoomBox ? (mapZoomBox.clientWidth || mapShell.clientWidth || BASE_W) : (mapShell.clientWidth || BASE_W);
        const h = mapZoomBox ? (mapZoomBox.clientHeight || mapShell.clientHeight || BASE_H) : (mapShell.clientHeight || BASE_H);
        const fit = Math.min(w / BASE_W, h / BASE_H);
        const scale = clamp(Math.min(1, fit), 0.6, 1);
        const px = Math.round(BASE_BADGE * scale);
        mapShell.style.setProperty('--badge-size', `${px}px`);
      };
      apply();
      window.addEventListener('resize', () => {
        if (!raf) raf = requestAnimationFrame(apply);
      }, { passive: true });
    })();

    (() => {
      if (!mapShell || reduced) return;
      let rect = mapShell.getBoundingClientRect();
      const clamp = (v, min, max) => Math.max(min, Math.min(max, v));

      let x = rect.width * 0.62;
      let y = rect.height * 0.28;
      let targetX = x;
      let targetY = y;
      let baseX = x;
      let baseY = y;

      let lastMoveTs = performance.now();
      let idle = false;
      let autoT = 0;
      let autoPhi = 0;
      let prevTs = performance.now();
      let lastPaintTs = 0;
      const FRAME_MS = 33;
      let rafId = 0;
      let paused = false;
      let prevMx = null;
      let prevMy = null;

      const setTargetFromClient = (clientX, clientY) => {
        rect = mapShell.getBoundingClientRect();
        targetX = clamp(clientX - rect.left, 0, rect.width);
        targetY = clamp(clientY - rect.top, 0, rect.height);
        baseX = targetX;
        baseY = targetY;
        lastMoveTs = performance.now();
      };

      mapShell.addEventListener('pointermove', (e) => setTargetFromClient(e.clientX, e.clientY), { passive: true });
      mapShell.addEventListener('pointerdown', (e) => setTargetFromClient(e.clientX, e.clientY), { passive: true });
      mapShell.addEventListener('pointerleave', () => { lastMoveTs = 0; }, { passive: true });

      window.addEventListener('resize', () => {
        rect = mapShell.getBoundingClientRect();
        x = clamp(x, 0, rect.width);
        y = clamp(y, 0, rect.height);
        targetX = clamp(targetX, 0, rect.width);
        targetY = clamp(targetY, 0, rect.height);
        baseX = clamp(baseX, 0, rect.width);
        baseY = clamp(baseY, 0, rect.height);
      }, { passive: true });

      const stop = () => {
        if (paused) return;
        paused = true;
        mapShell.classList.add('is-paused');
        if (rafId) cancelAnimationFrame(rafId);
        rafId = 0;
      };

      const start = () => {
        if (!paused) return;
        paused = false;
        mapShell.classList.remove('is-paused');
        prevTs = performance.now();
        lastPaintTs = 0;
        rafId = requestAnimationFrame(tick);
      };

      document.addEventListener('visibilitychange', () => {
        if (document.hidden) stop();
        else start();
      }, { passive: true });

      const tick = (ts) => {
        if (paused) return;
        const dt = ts - prevTs;
        prevTs = ts;

        const idleDelay = 900;
        const idleNow = (ts - lastMoveTs) > idleDelay;

        if (lastPaintTs && (ts - lastPaintTs) < FRAME_MS) {
          rafId = requestAnimationFrame(tick);
          return;
        }
        lastPaintTs = ts;

        if (idleNow) {
          if (!idle) {
            idle = true;
            const ux = clamp((baseX / Math.max(1, rect.width)) * 2 - 1, -1, 1);
            const uy = clamp((baseY / Math.max(1, rect.height)) * 2 - 1, -1, 1);
            const t0 = Math.asin(ux);
            const phi0 = Math.asin(uy) - t0 * 0.73;
            autoT = Number.isFinite(t0) ? t0 : 0;
            autoPhi = Number.isFinite(phi0) ? phi0 : 0;
          }

          autoT += dt * 0.00045;
          x = ((Math.sin(autoT) + 1) / 2) * rect.width;
          y = ((Math.sin(autoT * 0.73 + autoPhi) + 1) / 2) * rect.height;
        } else {
          idle = false;
          x += (targetX - x) * 0.22;
          y += (targetY - y) * 0.22;
        }

        x = clamp(x, 0, rect.width);
        y = clamp(y, 0, rect.height);
        if (prevMx == null || Math.abs(x - prevMx) > 0.5) {
          prevMx = x;
          mapShell.style.setProperty('--mx', `${x}px`);
        }
        if (prevMy == null || Math.abs(y - prevMy) > 0.5) {
          prevMy = y;
          mapShell.style.setProperty('--my', `${y}px`);
        }
        rafId = requestAnimationFrame(tick);
      };

      mapShell.style.setProperty('--mx', `${x}px`);
      mapShell.style.setProperty('--my', `${y}px`);
      paused = document.hidden;
      if (paused) mapShell.classList.add('is-paused');
      rafId = requestAnimationFrame(tick);
    })();

    const applyMapZoom = (pct, keepAnchor) => {
      if (!mapShell) return;
      const raw = Math.round(Number(pct || 100) || 100);
      let p = Math.max(10, Math.min(100, raw));
      if (raw === 93) p = 100;
      const scale = p / 100;
      if (mapZoomVal) mapZoomVal.textContent = String(Math.round(p)) + '%';
      if (mapZoomRange) mapZoomRange.value = String(Math.round(p));

      let ax = 0, ay = 0;
      if (keepAnchor) {
        const old = Number(getComputedStyle(mapShell).getPropertyValue('--map-scale')) || 1;
        const rect = mapShell.getBoundingClientRect();
        ax = (mapShell.scrollLeft + rect.width / 2) / old;
        ay = (mapShell.scrollTop + rect.height / 2) / old;
      }

      mapShell.style.setProperty('--map-scale', String(scale));
      mapShell.style.setProperty('--inv-map-scale', String(1 / scale));

      if (keepAnchor) {
        const rect = mapShell.getBoundingClientRect();
        mapShell.scrollLeft = Math.max(0, ax * scale - rect.width / 2);
        mapShell.scrollTop = Math.max(0, ay * scale - rect.height / 2);
      }
    };

    const getInitialZoomPct = () => {
      if (!mapShell) return 100;
      if (!window.matchMedia || !window.matchMedia('(max-width: 640px)').matches) return 100;
      const baseW = 820;
      const baseH = 620;
      const boxW = mapZoomBox ? (mapZoomBox.clientWidth || baseW) : (mapShell.clientWidth || baseW);
      const boxH = mapZoomBox ? (mapZoomBox.clientHeight || baseH) : (mapShell.clientHeight || baseH);
      const cover = Math.max(boxW / baseW, boxH / baseH);
      return Math.max(10, Math.min(100, Math.round(cover * 100)));
    };
    applyMapZoom(getInitialZoomPct(), false);
    if (typeof window.addEventListener === 'function') {
      window.addEventListener('resize', () => {
        if (!zoomWasManual) applyMapZoom(getInitialZoomPct(), false);
      });
    }
    const getCurrentZoomPct = () => {
      if (!mapShell) return 100;
      const cur = Number(getComputedStyle(mapShell).getPropertyValue('--map-scale')) || 1;
      return Math.round(cur * 100);
    };
    if (mapZoomMinus) mapZoomMinus.addEventListener('click', () => { zoomWasManual = true; applyMapZoom(getCurrentZoomPct() - 5, true); });
    if (mapZoomPlus) mapZoomPlus.addEventListener('click', () => { zoomWasManual = true; applyMapZoom(Math.min(100, getCurrentZoomPct() + 5), true); });
    if (mapZoomRange) mapZoomRange.addEventListener('input', () => { zoomWasManual = true; applyMapZoom(mapZoomRange.value, true); });
    const defaultResDateLocal = String(cfg.defaultResDateLocal || "");
    const allowedTableNums = cfg.allowedTableNums ?? null;
    const tableCapsByNum = cfg.tableCapsByNum ?? null;
    const allowedSet = Array.isArray(allowedTableNums) ? new Set(allowedTableNums.map((x) => String(x))) : null;
    const tableSettingsByHall = (cfg.tableSettingsByHall && typeof cfg.tableSettingsByHall === 'object') ? cfg.tableSettingsByHall : {};
    const decorByHall = (cfg.decorByHall && typeof cfg.decorByHall === 'object') ? cfg.decorByHall : {};
    const hallSettingsByHall = (cfg.hallSettingsByHall && typeof cfg.hallSettingsByHall === 'object') ? cfg.hallSettingsByHall : {};

    const cinemaTabBtn = document.getElementById('cinemaTabBtn');
    const canvasMain = document.getElementById('mapCanvasMain');
    const canvasCinema = document.getElementById('mapCanvasCinema');
    const decorMain = document.getElementById('mapDecorMain');
    const decorCinema = document.getElementById('mapDecorCinema');
    const tablesMain = document.getElementById('mapTablesMain');
    const tablesCinema = document.getElementById('mapTablesCinema');
    let activeCanvas = 'main';
    let activeHallId = 2;
    let mainLayoutLoaded = false;
    let mainLayoutLoading = false;
    let cinemaLayoutLoaded = false;
    let cinemaLayoutLoading = false;
    let requestReload = null;
    let requestInvalidate = null;
    let requestBindTables = null;

    const syncCanvasToggleBusy = () => {
      if (!cinemaTabBtn) return;
      const busy = !!(isLoading || cinemaLayoutLoading || mainLayoutLoading);
      cinemaTabBtn.disabled = busy;
      cinemaTabBtn.setAttribute('aria-disabled', busy ? 'true' : 'false');
      cinemaTabBtn.classList.toggle('is-disabled', busy);
    };

    const getActiveTablesRoot = () => {
      if (activeCanvas === 'cinema') return tablesCinema || canvasCinema;
      return tablesMain || canvasMain;
    };
    const getTables = () => {
      const el = getActiveTablesRoot();
      return el ? Array.from(el.querySelectorAll('.table')) : [];
    };
    const getTableLabelText = (tEl) => {
      if (!tEl || !tEl.querySelector) return '';
      if (tEl.dataset && tEl.dataset.tableLabel) return String(tEl.dataset.tableLabel).trim();
      const el = tEl.querySelector('.num');
      return el ? String(el.textContent || '').trim() : '';
    };
    const applyAllowedToMain = () => {
      if (allowedSet === null || allowedSet.size <= 0) return;
      if (!tablesMain) return;
      Array.from(tablesMain.querySelectorAll('.table')).forEach((t) => {
        const n = String(t.dataset.table || '');
        if (n && !allowedSet.has(n)) t.classList.add('disabled');
      });
    };

    const eventBanner = document.getElementById('eventBanner');
    const normDay = (raw) => {
      const s = String(raw || '').slice(0, 10);
      return /^\d{4}-\d{2}-\d{2}$/.test(s) ? s : '';
    };
    const setEventBannerText = (text) => {
      if (!eventBanner) return;
      const t = String(text || '').trim();
      if (!t) {
        eventBanner.hidden = true;
        eventBanner.textContent = '';
        return;
      }
      eventBanner.textContent = t;
      eventBanner.hidden = false;
    };
    const eventsCache = new Map();
    let eventsActiveDay = '';
    let eventsCtrl = null;
    const loadEventsForDay = async (dayRaw) => {
      const day = normDay(dayRaw);
      if (!day) {
        eventsActiveDay = '';
        setEventBannerText('');
        return;
      }
      if (eventsActiveDay === day && eventBanner && !eventBanner.hidden && String(eventBanner.textContent || '').trim() !== '') return;
      eventsActiveDay = day;

      if (eventsCache.has(day)) {
        setEventBannerText(eventsCache.get(day));
        return;
      }

      setEventBannerText('');

      if (eventsCtrl && typeof eventsCtrl.abort === 'function') {
        try { eventsCtrl.abort(); } catch (_) {}
      }
      eventsCtrl = (typeof AbortController === 'function') ? new AbortController() : null;

      const url = apiUrl();
      url.searchParams.set('ajax', 'events_for_day');
      url.searchParams.set('day', day);

      const fallback = 'События на эту дату еще не запланировано.';
      try {
        const r = await fetch(url.toString(), { headers: { 'Accept': 'application/json' }, signal: eventsCtrl ? eventsCtrl.signal : undefined });
        const j = await r.json().catch(() => null);
        const txt = (r.ok && j && typeof j === 'object' && j.ok) ? String(j.text || '') : '';
        const finalText = txt.trim() || fallback;
        eventsCache.set(day, finalText);
        if (eventsActiveDay === day) setEventBannerText(finalText);
      } catch (e) {
        if (e && String(e.name || '') === 'AbortError') return;
        eventsCache.set(day, fallback);
        if (eventsActiveDay === day) setEventBannerText(fallback);
      }
    };

    const setBusyLabel = (dateStr) => {
      const busyDateLabel = document.getElementById('busyDateLabel');
      if (busyDateLabel) busyDateLabel.textContent = t('data_on');
      loadEventsForDay(dateStr).catch(() => null);
    };
    const setBusyLoader = (isOn) => {
      const busyDateLoader = document.getElementById('busyDateLoader');
      if (!busyDateLoader) return;
      busyDateLoader.hidden = !isOn;
      busyDateLoader.style.display = isOn ? 'inline-block' : 'none';
      const busyProgress = document.getElementById('busyProgress');
      if (busyProgress) {
        busyProgress.hidden = !isOn;
        busyProgress.style.display = isOn ? 'block' : 'none';
      }
    };

    const clearReservationsOnTables = () => {
      getTables().forEach((t) => {
        const el = t.querySelector('.res-time');
        if (el) el.remove();
      });
    };

    let lastReservationsByTable = {};
    let occupiedNowIds = new Set();
    let soonBookingIds = new Set();
    let soonBookingNextByTable = {};
    const applyReservationsItemsToTables = (items, dateStr, dtValue) => {
      const list = Array.isArray(items) ? items : [];
      const day = String(dateStr || '').slice(0, 10);
      if (!day) {
        getTables().forEach((t) => { delete t.dataset.resBusy; });
        return;
      }

      const dt = String(dtValue || '').trim();
      const selMin = (() => {
        const m = dt.match(/^\d{4}-\d{2}-\d{2}[ T](\d{2}):(\d{2})/);
        if (!m) return null;
        const hh = Number(m[1]);
        const mm = Number(m[2]);
        if (!isFinite(hh) || !isFinite(mm)) return null;
        return (hh * 60) + mm;
      })();
      const today = new Date();
      const todayStr = today.getFullYear() + '-' + String(today.getMonth() + 1).padStart(2, '0') + '-' + String(today.getDate()).padStart(2, '0');
      const isToday = day === todayStr;
      const nowMin = isToday ? (today.getHours() * 60 + today.getMinutes()) : null;
      const durMin = 120;

      const byTableEntries = {};
      list.forEach((it) => {
        if (!it || typeof it !== 'object') return;
        const tableId = String(it.table_id ?? '').trim();
        const s = String(it.date_start ?? '').trim();
        const e = String(it.date_end ?? '').trim();
        const name = String(it.guest_name ?? '').trim();
        const guests = String(it.guests_count ?? '').trim();
        if (!tableId || !s || !e) return;
        if (s.slice(0, 10) !== day) return;
        const sm = Number(s.slice(11, 13)) * 60 + Number(s.slice(14, 16));
        const em = Number(e.slice(11, 13)) * 60 + Number(e.slice(14, 16));
        if (!isFinite(sm) || !isFinite(em)) return;
        if (!byTableEntries[tableId]) byTableEntries[tableId] = [];
        byTableEntries[tableId].push({ sm, em, name, guests });
      });

      const byTable = {};
      Object.keys(byTableEntries).forEach((k) => {
        const arr = byTableEntries[k].slice().sort((a, b) => a.sm - b.sm);
        byTableEntries[k] = arr;
        const merged = [];
        arr.forEach(({ sm: s, em: e }) => {
          if (!merged.length) { merged.push([s, e]); return; }
          const last = merged[merged.length - 1];
          if (s <= last[1]) last[1] = Math.max(last[1], e);
          else merged.push([s, e]);
        });
        byTable[k] = merged;
      });

      const pad2 = (x) => String(x).padStart(2, '0');
      const fmt = (m) => pad2(Math.floor(m / 60)) + ':' + pad2(m % 60);
      const fmtGuest = (raw) => {
        const s = String(raw || '').replace(/\s+/g, ' ').trim();
        if (!s || s === '—') return '';
        return s.length > 14 ? (s.slice(0, 13) + '…') : s;
      };
      const fmtGuests = (raw) => {
        const s = String(raw || '').trim();
        if (!s || s === '—') return '';
        const n = Number(s);
        if (!Number.isFinite(n) || n <= 0) return '';
        return String(Math.floor(n));
      };

      lastReservationsByTable = byTable;

      soonBookingIds = new Set();
      soonBookingNextByTable = {};
      if (isToday && nowMin != null && SOON_BOOK_MIN > 0) {
        Object.keys(byTableEntries).forEach((n) => {
          const arr = byTableEntries[n] || [];
          const nextStarts = arr.map((r) => r.sm).filter((s) => s >= nowMin);
          if (!nextStarts.length) return;
          const nextStart = Math.min(...nextStarts);
          if ((nextStart - nowMin) <= SOON_BOOK_MIN) {
            soonBookingIds.add(String(n));
            soonBookingNextByTable[String(n)] = nextStart;
          }
        });
      }

      getTables().forEach((tableEl) => {
        const n = String(tableEl.dataset.posterTableId || '');
        const entries0 = Array.isArray(byTableEntries[n]) ? byTableEntries[n] : [];
        const entries = entries0;
        const ranges = Array.isArray(byTable[n]) ? byTable[n] : [];
        const selEnd = selMin != null ? (selMin + durMin) : null;
        const overlapsSel = (selMin != null && selEnd != null)
          ? ranges.some(([s, e]) => s < selEnd && e > selMin)
          : false;
        if (overlapsSel) tableEl.dataset.resBusy = '1';
        else delete tableEl.dataset.resBusy;
        const isOccNow = isToday && occupiedNowIds && occupiedNowIds.has(n);
        const isSoon = isToday && soonBookingIds && soonBookingIds.has(n);
        let txt = entries.length
          ? entries.slice(0, 2).map((r) => {
            const g = fmtGuest(r.name);
            const cnt = fmtGuests(r.guests);
            return fmt(r.sm) + '-' + fmt(r.em) + (g ? (' ' + g) : '') + (cnt ? (' (' + cnt + ')') : '');
          }).join(' · ')
          : '';
        if (isSoon) {
          const soon = t('busy_soon_booking') || 'Скоро бронь';
          txt = txt ? (soon + '\n' + txt) : soon;
        }
        let el = tableEl.querySelector('.res-time');
        if (!txt) {
          if (el) el.remove();
          return;
        }
        if (!el) {
          el = document.createElement('div');
          el.className = 'res-time';
        }
        el.textContent = txt;
        if (!tableEl.contains(el)) tableEl.appendChild(el);
      });
    };
    const resDate = document.getElementById('resDate');
    const resDateBtn = document.getElementById('resDateBtn');
    const resultText = document.getElementById('resultText');
    const selectedTableEl = document.getElementById('selectedTable');
    const statusLine = document.getElementById('statusLine');
    const stepGuests = document.getElementById('stepGuests');
    const stepCheck = document.getElementById('stepCheck');
    const capModal = document.getElementById('capModal');
    const capModalText = document.getElementById('capModalText');
    const capModalYes = document.getElementById('capModalYes');
    const capModalNo = document.getElementById('capModalNo');
    const capModalYesDefaultText = capModalYes ? String(capModalYes.textContent || '') : '';
    const capModalNoDefaultText = capModalNo ? String(capModalNo.textContent || '') : '';
    const reqModal = document.getElementById('reqModal');
    const reqModalCard = document.getElementById('reqModalCard');
    const reqForm = document.getElementById('reqForm');
    const reqLeft = document.getElementById('reqLeft');
    const reqName = document.getElementById('reqName');
    const reqPhone = document.getElementById('reqPhone');
    const reqComment = document.getElementById('reqComment');
    const reqCommentLabel = document.getElementById('reqCommentLabel');
    const reqPreorderLabel = document.getElementById('reqPreorderLabel');
    const reqPreorderBox = document.getElementById('reqPreorderBox');
    const reqModalTable = document.getElementById('reqModalTable');
    const reqGuests = document.getElementById('reqGuests');
    const reqGuestsMinus = document.getElementById('reqGuestsMinus');
    const reqGuestsPlus = document.getElementById('reqGuestsPlus');
    const reqStart = document.getElementById('reqStart');
    const reqDuration = document.getElementById('reqDuration');
    const reqEndTime = document.getElementById('reqEndTime');
    const reqTableNumInput = document.getElementById('reqTableNum');
    const reqPosterTableIdInput = document.getElementById('reqPosterTableId');
    const reqStartIsoInput = document.getElementById('reqStartIso');
    const reqHint = document.getElementById('reqHint');
    const preorderPanel = document.getElementById('preorderPanel');
    const preorderBody = document.getElementById('preorderBody');
    const reqSubmit = document.getElementById('reqSubmit');
    const reqToast = document.getElementById('reqToast');
    const msgrTgBtn = document.getElementById('msgrTgBtn');
    const msgrHint = document.getElementById('msgrHint');
    const msgrToast = document.getElementById('msgrToast');
    const formatTgUsername = (raw) => String(raw || '').replace(/^@+/, '').trim();
    const reqPreorderHidden = document.getElementById('reqPreorderHidden');
    const reqPreorderRuHidden = document.getElementById('reqPreorderRuHidden');
    const toastEl = document.getElementById('tableToast');
    const toastTitleEl = document.getElementById('toastTitle');
    const toastReasonEl = document.getElementById('toastReason');
    const dtpModal = document.getElementById('dtpModal');
    const dtpPrev = document.getElementById('dtpPrev');
    const dtpNext = document.getElementById('dtpNext');
    const dtpMonthLabel = document.getElementById('dtpMonthLabel');
    const dtpWeek = document.getElementById('dtpWeek');
    const dtpCalGrid = document.getElementById('dtpCalGrid');
    const dtpOk = document.getElementById('dtpOk');

    let last = null;
    let freeIds = new Set();
    let lastKey = '';
    let selectedTableId = '';
    let selectedTableLabel = '';
    let isLoading = false;
    let capConfirmResolve = null;
    let toastTimer = null;
    let toastHideTimer = null;
    let reqGuestsHintTimer = null;
    let dtpDates = [];
    let dtpTimes = [];
    let dtpSelDate = null;
    let dtpSelTime = null;
    let skipNextResDateAutoLoad = false;

    const phoneDigits = (raw) => String(raw || '').split('|')[0].replace(/\D+/g, '').slice(0, 15);
    const isPhoneValid = (raw) => {
      try {
        if (typeof libphonenumber === 'undefined') return /^[1-9]\d{8,14}$/.test(phoneDigits(raw));
        const parsed = libphonenumber.parsePhoneNumber(String(raw).split('|')[0].trim());
        return parsed && parsed.isValid();
      } catch (e) {
        return false;
      }
    };
    // The booking draft, not browser autofill or Telegram's profile, owns a restored phone.
    const reqEditPhone = document.getElementById('reqEditPhone');
    let lockedTelegramPhone = '';
    const phoneFieldValue = () => lockedTelegramPhone || String(reqPhone?.value || '');
    const setTelegramPhoneLock = (phone) => {
      lockedTelegramPhone = /^\+[1-9]\d{6,14}$/.test(phone) ? phone : '';
      if (reqPhone) {
        reqPhone.readOnly = !!lockedTelegramPhone;
        if (lockedTelegramPhone) reqPhone.value = lockedTelegramPhone;
      }
      if (reqEditPhone) reqEditPhone.hidden = !lockedTelegramPhone;
    };
    let applyPhoneMask = null;
    if (reqPhone) {
      applyPhoneMask = () => {
        const raw = phoneFieldValue().split('|')[0].trim();
        const explicitPlus = raw.startsWith('+');
        const digits = phoneDigits(raw);
        const base = (explicitPlus ? '+' : '') + digits;
        const un = (messengerLinked.telegram && linkedTg && linkedTg.user_id) ? formatTgUsername(linkedTg.username) : '';
        const suffix = (digits && un) ? (' | ' + un) : '';
        const next = base + suffix;
        if (reqPhone.value !== next) reqPhone.value = next;
        if (reqPhone.selectionStart != null && reqPhone.selectionEnd != null) {
          const maxPos = base.length;
          const minPos = explicitPlus ? 1 : 0;
          let pos = reqPhone.selectionStart;
          if (pos < minPos) pos = minPos;
          if (pos > maxPos) pos = maxPos;
          reqPhone.setSelectionRange(pos, pos);
        }
      };
      reqPhone.addEventListener('focus', () => {
        applyPhoneMask();
      });
      reqPhone.addEventListener('keydown', (e) => {
        if (e.key === 'Backspace' && String(reqPhone.value || '').startsWith('+') && (reqPhone.selectionStart || 0) <= 1 && (reqPhone.selectionEnd || 0) <= 1) {
          e.preventDefault();
        }
      });
      reqPhone.addEventListener('input', () => {
        applyPhoneMask();
        syncSubmitState();
      });
      if (reqEditPhone) reqEditPhone.addEventListener('click', () => {
        if (!lockedTelegramPhone) return;
        const phone = lockedTelegramPhone;
        setTelegramPhoneLock('');
        reqPhone.value = phone;
        applyPhoneMask();
        reqPhone.focus();
      });
    }
    if (reqGuests) {
      reqGuests.readOnly = true;
      reqGuests.addEventListener('keydown', (e) => {
        const k = String(e.key || '');
        if (k === 'Tab' || k.startsWith('Arrow') || k === 'Shift' || k === 'Escape') return;
        e.preventDefault();
      });
      reqGuests.addEventListener('paste', (e) => e.preventDefault());
      reqGuests.addEventListener('wheel', (e) => e.preventDefault(), { passive: false });
    }

    const pad2 = (n) => String(n).padStart(2, '0');
    const isoDate = (d) => d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate());
    const timeToMin = (hhmm) => {
      const m = String(hhmm || '').match(/^(\d{2}):(\d{2})$/);
      if (!m) return 0;
      return (Number(m[1]) * 60) + Number(m[2]);
    };

    const getLatestTimeLimit = (dateObj) => {
      const day = dateObj.getDay();
      const limitStr = (day >= 1 && day <= 4) 
        ? (window.__TR_CONFIG__.latestWorkday || '21:00') 
        : (window.__TR_CONFIG__.latestWeekend || '22:00');
      const [h, m] = limitStr.split(':').map(Number);
      return { h, m, min: h * 60 + m };
    };

    const getMinSelectableSlot = () => {
      const now = new Date();
      let base = new Date(now.getFullYear(), now.getMonth(), now.getDate(), now.getHours(), now.getMinutes(), 0, 0);
      const m = base.getMinutes();
      const add = (30 - (m % 30)) % 30;
      base.setMinutes(m + add, 0, 0);

      const limit = getLatestTimeLimit(base);

      if (base.getHours() < 10) {
        base.setHours(10, 0, 0, 0);
      } else if (base.getHours() > limit.h || (base.getHours() === limit.h && base.getMinutes() > limit.m)) {
        base.setDate(base.getDate() + 1);
        base.setHours(10, 0, 0, 0);
      }

      return { dateVal: isoDate(base), timeVal: pad2(base.getHours()) + ':' + pad2(base.getMinutes()) };
    };

    const clampToMinSlot = (dateVal, timeVal) => {
      const minSlot = getMinSelectableSlot();
      if (!dateVal) return minSlot;
      if (dateVal < minSlot.dateVal) return minSlot;
      if (dateVal === minSlot.dateVal && timeToMin(timeVal) < timeToMin(minSlot.timeVal)) return minSlot;
      return { dateVal, timeVal };
    };

    const fmtCashDate = (dtLocal) => {
      const raw = String(dtLocal || '').trim();
      const m = raw.match(/^(\d{4})-(\d{2})-(\d{2})/);
      if (!m) return t('pick_date');
      const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]), 12, 0, 0);
      return new Intl.DateTimeFormat(UI_LOCALE, { weekday: 'short', day: '2-digit', month: 'short' }).format(d);
    };

    const setDtpModal = (on) => {
      if (!dtpModal) return;
      if (on) {
        dtpModal.classList.add('on');
        dtpModal.setAttribute('aria-hidden', 'false');
      } else {
        dtpModal.classList.remove('on');
        dtpModal.setAttribute('aria-hidden', 'true');
      }
    };

    let dtpView = null;
    const weekStart = 1;
    const weekdayIndex = (d) => (d.getDay() - weekStart + 7) % 7;
    const formatMonth = (d) => new Intl.DateTimeFormat(UI_LOCALE, { month: 'long', year: 'numeric' }).format(d);

    const ensureWeekHeader = () => {
      if (!dtpWeek) return;
      if (dtpWeek.childElementCount) return;
      const monday = new Date(2020, 5, 1, 12, 0, 0);
      for (let i = 0; i < 7; i++) {
        const day = new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + i, 12, 0, 0);
        const el = document.createElement('div');
        el.className = 'cal-wd';
        el.textContent = new Intl.DateTimeFormat(UI_LOCALE, { weekday: 'short' }).format(day);
        dtpWeek.appendChild(el);
      }
    };

    const parseInputDate = () => {
      const raw = resDate ? String(resDate.value || '').trim() : '';
      const m = raw.match(/^(\d{4}-\d{2}-\d{2})/);
      const fallback = getMinSelectableSlot();
      const picked = clampToMinSlot(m ? m[1] : fallback.dateVal, fallback.timeVal);
      return picked.dateVal;
    };

    const renderCalendar = () => {
      if (!dtpCalGrid || !dtpMonthLabel) return;
      ensureWeekHeader();
      const minSlot = getMinSelectableSlot();
      if (!dtpSelDate) dtpSelDate = parseInputDate();
      const m = dtpSelDate.match(/^(\d{4})-(\d{2})-(\d{2})$/);
      const selDateObj = m ? new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])) : new Date();
      if (!dtpView) dtpView = new Date(selDateObj.getFullYear(), selDateObj.getMonth(), 1);

      dtpMonthLabel.textContent = formatMonth(dtpView);
      dtpCalGrid.innerHTML = '';

      const viewYear = dtpView.getFullYear();
      const viewMonth = dtpView.getMonth();
      const first = new Date(viewYear, viewMonth, 1);
      const firstIdx = weekdayIndex(first);
      const daysInMonth = new Date(viewYear, viewMonth + 1, 0).getDate();
      const prevDays = new Date(viewYear, viewMonth, 0).getDate();
      const today = new Date();
      const todayVal = isoDate(today);

      const addCell = (dateObj, inMonth) => {
        const dateVal = isoDate(dateObj);
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'cal-day';
        btn.textContent = String(dateObj.getDate());
        if (!inMonth) btn.classList.add('out');
        if (dateVal === todayVal) btn.classList.add('today');
        if (dateVal === dtpSelDate) btn.classList.add('sel');
        if (dateVal < minSlot.dateVal) btn.classList.add('dis');
        btn.addEventListener('click', () => {
          if (btn.classList.contains('dis')) return;
          dtpSelDate = dateVal;
          renderCalendar();
        });
        dtpCalGrid.appendChild(btn);
      };

      for (let i = 0; i < firstIdx; i++) {
        const d = new Date(viewYear, viewMonth - 1, prevDays - firstIdx + 1 + i);
        addCell(d, false);
      }
      for (let d = 1; d <= daysInMonth; d++) addCell(new Date(viewYear, viewMonth, d), true);
      const cells = dtpCalGrid.childElementCount;
      const rest = (7 - (cells % 7)) % 7;
      for (let i = 1; i <= rest; i++) addCell(new Date(viewYear, viewMonth + 1, i), false);
    };

    const syncDtpSelectionFromInput = () => {
      dtpSelDate = parseInputDate();
      const m = dtpSelDate.match(/^(\d{4})-(\d{2})-(\d{2})$/);
      if (m) dtpView = new Date(Number(m[1]), Number(m[2]) - 1, 1);
      renderCalendar();
    };

    const applyDtpToInput = () => {
      if (!resDate) return;
      const fallback = getMinSelectableSlot();
      const picked = clampToMinSlot(dtpSelDate || fallback.dateVal, fallback.timeVal);
      resDate.value = picked.dateVal;
      if (resDateBtn) resDateBtn.textContent = fmtCashDate(resDate.value);
      resDate.dispatchEvent(new Event('change', { bubbles: true }));
    };

    if (dtpPrev) dtpPrev.addEventListener('click', () => { if (!dtpView) syncDtpSelectionFromInput(); dtpView = new Date(dtpView.getFullYear(), dtpView.getMonth() - 1, 1); renderCalendar(); });
    if (dtpNext) dtpNext.addEventListener('click', () => { if (!dtpView) syncDtpSelectionFromInput(); dtpView = new Date(dtpView.getFullYear(), dtpView.getMonth() + 1, 1); renderCalendar(); });
    if (dtpOk) dtpOk.addEventListener('click', () => {
      skipNextResDateAutoLoad = true;
      applyDtpToInput();
      setDtpModal(false);
      loadFree(false).catch((e) => setOutput(t('err_prefix') + String(e && e.message ? e.message : e)));
    });
    document.querySelectorAll('[data-dtp-close]').forEach((x) => x.addEventListener('click', () => setDtpModal(false)));
    if (resDateBtn) {
      resDateBtn.addEventListener('click', () => {
        syncDtpSelectionFromInput();
        setDtpModal(true);
      });
    }

    const setModal = (el, on) => {
      if (!el) return;
      if (on) {
        el.classList.add('on');
        el.setAttribute('aria-hidden', 'false');
        if (el.id === 'reqModal' || el.id === 'mobilePreorderModal') {
          history.pushState({ modal: el.id }, '', '#modal-' + el.id);
        }
      } else {
        el.classList.remove('on');
        el.setAttribute('aria-hidden', 'true');
      }
    };

    const DRAFT_KEY = 'tr_booking_draft_v1';
    try { localStorage.removeItem(DRAFT_KEY); } catch (_) {}
    const loadDraft = () => {
      try {
        const raw = localStorage.getItem(DRAFT_KEY);
        if (!raw) return null;
        const d = JSON.parse(raw);
        if (!d || typeof d !== 'object') return null;
        const ts = Number(d.ts || 0) || 0;
        if (ts && (Date.now() - ts) > (7 * 86400 * 1000)) return null;
        return d;
      } catch (_) {
        return null;
      }
    };
    const saveDraft = () => {
      try {
        if (!reqName || !reqPhone || !reqComment || !reqGuests) return;
        const d = {
          ts: Date.now(),
          name: String(reqName.value || ''),
          phone: phoneFieldValue(),
          comment: String(reqComment.value || ''),
          guests: String(reqGuests.value || ''),
          preorder: (typeof preorderCounts === 'object' && preorderCounts) ? preorderCounts : {},
        };
        localStorage.setItem(DRAFT_KEY, JSON.stringify(d));
      } catch (_) {
      }
    };

    document.querySelectorAll('[data-modal-close]').forEach((x) => {
      x.addEventListener('click', () => {
        const id = String(x.getAttribute('data-modal-close') || '');
        if (!id) return;
        const el = document.getElementById(id);
        if (id === 'reqModal' || id === 'mobilePreorderModal') {
            if (id === 'reqModal') saveDraft();
            setModal(el, false);
            if (history.state && history.state.modal === id) history.back();
        } else {
            setModal(el, false);
        }
        
        if (id === 'capModal' && typeof capConfirmResolve === 'function') {
          capConfirmResolve(false);
          capConfirmResolve = null;
        }
      });
    });

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        const modals = [mobilePreorderModal, reqModal, capModal, dtpModal];
        for (const m of modals) {
          if (m && m.classList.contains('on')) {
            if (m.id === 'reqModal' || m.id === 'mobilePreorderModal') {
                if (m.id === 'reqModal') saveDraft();
                setModal(m, false);
                if (history.state && history.state.modal === m.id) history.back();
            } else {
                setModal(m, false);
            }
            if (m.id === 'capModal' && typeof capConfirmResolve === 'function') {
              capConfirmResolve(false);
              capConfirmResolve = null;
            }
            break;
          }
        }
      }
    });

    window.addEventListener('popstate', (e) => {
      if (mobilePreorderModal && mobilePreorderModal.classList.contains('on') && (!e.state || e.state.modal !== 'mobilePreorderModal')) {
        setModal(mobilePreorderModal, false);
        return;
      }
      if (reqModal && reqModal.classList.contains('on') && (!e.state || e.state.modal !== 'reqModal')) {
        saveDraft();
        reqModal.classList.remove('on');
        reqModal.setAttribute('aria-hidden', 'true');
      }
    });

    const confirmModal = (text) => new Promise((resolve) => {
      capConfirmResolve = resolve;
      if (capModalNo) {
        capModalNo.style.display = '';
        capModalNo.textContent = capModalNoDefaultText;
      }
      if (capModalYes) capModalYes.textContent = capModalYesDefaultText;
      if (capModalText) capModalText.textContent = String(text || '');
      setModal(capModal, true);
    });
    const confirmCapacity = (maxCap, guests) => confirmModal(fmtVars(t('confirm_capacity'), { max: maxCap, guests }));

    // Final review popup before a booking is submitted. Reuses capModal, so its
    // Yes/No + backdrop/Escape cancel wiring (via capConfirmResolve) all apply.
    // The TIME is deliberately enlarged/highlighted — guests often mis-pick it.
    const confirmBookingSummary = (info) => new Promise((resolve) => {
      capConfirmResolve = resolve;
      const bcEsc = (s) => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
      const d = parseIsoLocal(info.start);
      const dateStr = d
        ? new Intl.DateTimeFormat(UI_LOCALE, { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' }).format(d)
        : String(info.start || '');
      const timeStr = d
        ? (String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0'))
        : '';
      if (capModalNo)  { capModalNo.style.display = '';  capModalNo.textContent  = t('confirm_booking_edit'); }
      if (capModalYes) capModalYes.textContent = t('confirm_booking_yes');
      if (capModalText) {
        capModalText.innerHTML =
          '<div class="bc-summary">' +
            '<div class="bc-row"><span class="bc-label">' + bcEsc(t('tg_table'))  + '</span><span class="bc-val">' + bcEsc(info.table) + '</span></div>' +
            '<div class="bc-row"><span class="bc-label">' + bcEsc(t('tg_date'))   + '</span><span class="bc-val">' + bcEsc(dateStr) + '</span></div>' +
            '<div class="bc-row bc-row-time"><span class="bc-label">' + bcEsc(t('tg_time')) + '</span><span class="bc-val bc-time">' + bcEsc(timeStr) + '</span></div>' +
            '<div class="bc-row"><span class="bc-label">' + bcEsc(t('tg_guests')) + '</span><span class="bc-val">' + bcEsc(String(info.guests)) + '</span></div>' +
            '<div class="bc-row"><span class="bc-label">' + bcEsc(t('tg_name'))   + '</span><span class="bc-val">' + bcEsc(info.name) + '</span></div>' +
            '<div class="bc-row"><span class="bc-label">' + bcEsc(t('tg_phone'))  + '</span><span class="bc-val">' + bcEsc(info.phone) + '</span></div>' +
          '</div>' +
          '<div class="bc-note">' + bcEsc(t('confirm_booking_note')) + '</div>';
      }
      setModal(capModal, true);
    });

    const showSystemModal = (text) => {
      if (capModalNo) capModalNo.style.display = 'none';
      if (capModalYes) capModalYes.textContent = t('ok') || 'OK';
      if (capModalText) capModalText.textContent = String(text || '');
      capConfirmResolve = null;
      setModal(capModal, true);
    };

    if (capModalYes) {
      capModalYes.addEventListener('click', () => {
        setModal(capModal, false);
        if (typeof capConfirmResolve === 'function') capConfirmResolve(true);
        capConfirmResolve = null;
      });
    }
    if (capModalNo) {
      capModalNo.addEventListener('click', () => {
        setModal(capModal, false);
        if (typeof capConfirmResolve === 'function') capConfirmResolve(false);
        capConfirmResolve = null;
      });
    }

    let pendingBooking = null;
    let messengerLinked = { telegram: false, whatsapp: false, zalo: false };
    let linkedTg = null;
    let linkedWaPhone = null;

    try {
      const savedTgStr = localStorage.getItem('veranda_linked_tg');
      if (savedTgStr) {
        const parsed = JSON.parse(savedTgStr);
        if (parsed && parsed.user_id) {
          linkedTg = parsed;
          messengerLinked.telegram = true;
        }
      }
      const savedWa = localStorage.getItem('veranda_linked_wa');
      if (savedWa && isPhoneValid(savedWa)) {
        linkedWaPhone = savedWa;
        messengerLinked.whatsapp = true;
      }
    } catch(e) {}

    let submitBusy = false;
    let submitPrevText = '';
    let preorderMenu = null;
    let preorderMenuLoading = false;
    const setPreorderOpen = (on) => {
      if (!preorderPanel) return;
      if (on) {
        if (preorderPanel.hidden) preorderPanel.hidden = false;
        preorderPanel.classList.add('open');
        if (preorderBody && preorderBody.childElementCount === 0) preorderBody.textContent = t('menu_loading');
      } else {
        preorderPanel.classList.remove('open');
        setTimeout(() => {
          if (!preorderPanel.classList.contains('open')) preorderPanel.hidden = true;
        }, 190);
      }
    };
    const btnOpenMobilePreorder = document.getElementById('btnOpenMobilePreorder');
    const mobilePreorderModal = document.getElementById('mobilePreorderModal');
    const mobilePreorderBox = document.getElementById('mobilePreorderBox');
    const mobilePreorderMenuBody = document.getElementById('mobilePreorderMenuBody');
    const mobilePreorderTotal = document.getElementById('mobilePreorderTotal');

    const updatePreorderUi = () => {
      const guests = reqGuests ? (Number(reqGuests.value || 0) || 0) : 0;
      const on = guests > 5;
      const isMobile = !!(window.matchMedia && window.matchMedia('(max-width: 640px)').matches);
      if (reqModalCard) reqModalCard.classList.toggle('wide', on && !isMobile);
      if (reqPreorderLabel) {
        reqPreorderLabel.hidden = !on;
        reqPreorderLabel.style.display = on ? '' : 'none';
        if (on && !isMobile) reqPreorderLabel.classList.remove('full');
        else reqPreorderLabel.classList.add('full');
      }
      if (reqCommentLabel) {
        if (on && !isMobile) reqCommentLabel.classList.remove('full');
        else reqCommentLabel.classList.add('full');
      }
      if (btnOpenMobilePreorder) {
        if (on && isMobile) btnOpenMobilePreorder.removeAttribute('hidden');
        else btnOpenMobilePreorder.setAttribute('hidden', 'hidden');
      }
      setPreorderOpen(!isMobile && on);
      if (!on) {
        return;
      }
      loadPreorderMenu().catch(() => null);
    };

    let preorderCounts = {};
    const getPreorderPrice = (key) => {
      const k = String(key || '').trim();
      if (!k) return 0;
      const map = window.preorderPriceByKey && typeof window.preorderPriceByKey === 'object' ? window.preorderPriceByKey : {};
      const v = map[k];
      return v != null ? Number(v) || 0 : 0;
    };
    const getPreorderUiTitle = (key) => {
      const k = String(key || '').trim();
      if (!k) return '';
      const map = window.preorderUiTitleByKey && typeof window.preorderUiTitleByKey === 'object' ? window.preorderUiTitleByKey : {};
      const v = map[k];
      const vv = v != null ? String(v).trim() : '';
      return vv || k;
    };
    const normalizePreorder = (obj) => {
      const out = {};
      if (!obj || typeof obj !== 'object') return out;
      Object.keys(obj).forEach((k) => {
        const title = String(k || '').trim();
        if (!title) return;
        const n = Number(obj[k] || 0) || 0;
        if (n <= 0) return;
        out[title] = Math.min(99, Math.floor(n));
      });
      return out;
    };
    // Inverse of getPreorderText: \u00ab- \u0412\u043e\u0434\u0430 Aquafina x2 \u2014 30 000 \u20ab\u00bb \u2192 {\u0412\u043e\u0434\u0430 Aquafina: 2}.
    // Must stay in sync with its format: strip the \u00ab \u2014 <money> \u20ab\u00bb suffix BEFORE
    // reading the xN qty (the suffix follows it), and skip the non-bullet
    // \u00ab\u0421\u0443\u043c\u043c\u0430 \u043f\u0440\u0435\u0434\u0437\u0430\u043a\u0430\u0437\u0430: \u2026\u00bb footer \u2014 otherwise restored keys get the price glued
    // in (\u00ab\u0421\u0430\u043b\u0430\u0442 \u0433\u0440\u0435\u0447\u0435\u0441\u043a\u0438\u0439 \u2014 100 000 \u20ab\u00bb), price lookup fails and lines show 0 \u20ab.
    const parsePreorderTextToCounts = (text) => {
      const out = {};
      String(text || '').split('\n').forEach((raw) => {
        let line = String(raw || '').trim();
        if (!line) return;
        if (!/^[\-\*\u2022]/.test(line)) return;
        line = line.replace(/^[\-\*\u2022]\s*/, '').trim();
        // Money suffixes can be stacked after an earlier corrupted round-trip:
        // \u00ab\u0421\u0430\u043b\u0430\u0442 \u0433\u0440\u0435\u0447\u0435\u0441\u043a\u0438\u0439 \u2014 100 000 \u20ab \u2014 0 \u20ab\u00bb \u2192 \u00ab\u0421\u0430\u043b\u0430\u0442 \u0433\u0440\u0435\u0447\u0435\u0441\u043a\u0438\u0439\u00bb.
        line = line.replace(/(\s*[\u2014\u2013-]\s*[\d\s.,]+\u20ab)+\s*$/u, '').trim();
        if (!line || line.indexOf('\u20ab') !== -1) return;
        const m = line.match(/^(.+?)\s*x\s*(\d+)$/i);
        const title = m ? String(m[1]).trim() : line;
        const qty = m ? (Number(m[2]) || 1) : 1;
        if (!title) return;
        out[title] = (Number(out[title] || 0) || 0) + Math.max(1, qty);
      });
      return normalizePreorder(out);
    };
    const renderPreorderBox = () => {
      if (!reqPreorderBox) return;
      const counts = normalizePreorder(preorderCounts);
      const keys = Object.keys(counts).sort((a, b) => a.localeCompare(b, UI_LOCALE, { sensitivity: 'base' }));
      reqPreorderBox.innerHTML = '';
      if (mobilePreorderBox) mobilePreorderBox.innerHTML = '';

      const totalPrice = keys.reduce((acc, key) => {
        const price = (window.preorderPriceByKey && window.preorderPriceByKey[key]) ? Number(window.preorderPriceByKey[key]) : 0;
        return acc + (price * (Number(counts[key] || 0) || 0));
      }, 0);
      if (mobilePreorderTotal) mobilePreorderTotal.textContent = keys.length ? fmtPrice(totalPrice) : '';
      
      const renderToTarget = (targetBox, isMobile) => {
        if (!targetBox) return;
        if (!keys.length) {
          const empty = document.createElement('div');
          empty.className = 'preorder-empty';
          empty.textContent = t('preorder_required');
          targetBox.appendChild(empty);
          return;
        }
        keys.forEach((key) => {
          const row = document.createElement('div');
          row.className = 'preorder-line';
          row.setAttribute('data-preorder-title', key);
          const left = document.createElement('div');
          const tEl = document.createElement('div');
          tEl.className = 'preorder-title';
          tEl.textContent = getPreorderUiTitle(key);
          left.appendChild(tEl);
          const qty = document.createElement('div');
          qty.className = 'preorder-qty';
          qty.textContent = 'x' + String(counts[key]);
          const minus = document.createElement('button');
          minus.type = 'button';
          minus.className = 'preorder-minus';
          minus.setAttribute('data-preorder-minus', key);
          minus.textContent = '−';
          row.appendChild(left);
          row.appendChild(qty);
          row.appendChild(minus);
          targetBox.appendChild(row);
        });
        if (!isMobile) {
          const totalEl = document.createElement('div');
          totalEl.className = 'preorder-total';
          totalEl.textContent = t('preorder_amount').replace('{amount}', new Intl.NumberFormat(UI_LOCALE).format(Math.round(totalPrice)));
          targetBox.appendChild(totalEl);

          const guests = reqGuests ? (Number(reqGuests.value || 0) || 0) : 0;
          if (guests > 5) {
            const perGuest = Number(cfg.minPreorderPerGuest != null ? cfg.minPreorderPerGuest : 100000) || 100000;
            const minAmount = perGuest * guests;
            if (Math.round(totalPrice) < minAmount) {
              const warn = document.createElement('div');
              warn.className = 'preorder-warn';
              warn.textContent = t('increase_preorder');
              targetBox.appendChild(warn);
            }
          }
        }
      };

      renderToTarget(reqPreorderBox, false);
      renderToTarget(mobilePreorderBox, true);
    };
    const incPreorder = (key, uiTitle) => {
      const t0 = String(key || '').trim();
      if (!t0) return;
      const uiT = String(uiTitle || '').trim();
      if (uiT) window.preorderUiTitleByKey = Object.assign(window.preorderUiTitleByKey || {}, { [t0]: uiT });
      preorderCounts = normalizePreorder(preorderCounts);
      preorderCounts[t0] = Math.min(99, (Number(preorderCounts[t0] || 0) || 0) + 1);
      renderPreorderBox();
      saveDraft();
    };
    const decPreorder = (title) => {
      const t0 = String(title || '').trim();
      if (!t0) return;
      preorderCounts = normalizePreorder(preorderCounts);
      const next = (Number(preorderCounts[t0] || 0) || 0) - 1;
      if (next <= 0) delete preorderCounts[t0];
      else preorderCounts[t0] = next;
      renderPreorderBox();
      saveDraft();
    };
    const getPreorderText = (mode) => {
      const counts = normalizePreorder(preorderCounts);
      const keys = Object.keys(counts).sort((a, b) => a.localeCompare(b, UI_LOCALE, { sensitivity: 'base' }));
      const m = String(mode || 'ui');
      const fmtMoney = (n) => new Intl.NumberFormat(UI_LOCALE).format(Math.round(Number(n) || 0)) + ' ₫';
      let text = keys.map((k) => {
        const title = (m === 'ru') ? k : getPreorderUiTitle(k);
        const qty = Number(counts[k] || 0) || 0;
        const lineTotal = (getPreorderPrice(k) * qty);
        return '- ' + title + (qty > 1 ? (' x' + String(qty)) : '') + ' — ' + fmtMoney(lineTotal);
      }).join('\n');
      
      const totalPrice = Object.keys(counts).reduce((acc, key) => acc + (getPreorderPrice(key) * counts[key]), 0);
      if (totalPrice > 0 && text) {
        const amountStr = new Intl.NumberFormat(UI_LOCALE).format(Math.round(totalPrice));
        if (m === 'ru') {
          const ruAmount = (typeof window !== 'undefined' && window.I18N && window.I18N.ru && window.I18N.ru.preorder_amount) ? window.I18N.ru.preorder_amount : 'Сумма предзаказа: {amount} ₫';
          text += '\n\n' + ruAmount.replace('{amount}', amountStr);
        } else {
          text += '\n\n' + t('preorder_amount').replace('{amount}', amountStr);
        }
      }
      
      return text;
    };

    const fmtPrice = (n) => {
      const v = Number(n);
      if (!isFinite(v)) return '';
      return new Intl.NumberFormat(UI_LOCALE).format(Math.round(v)) + ' ₫';
    };
    const renderPreorderMenu = () => {
      if (!preorderBody && !mobilePreorderMenuBody) return;
      const groups = preorderMenu && typeof preorderMenu === 'object' && Array.isArray(preorderMenu.groups) ? preorderMenu.groups : [];
      if (!groups.length) {
        if (preorderBody) preorderBody.textContent = t('menu_unavailable');
        if (mobilePreorderMenuBody) mobilePreorderMenuBody.textContent = t('menu_unavailable');
        return;
      }
      
      const createMenuDOM = () => {
        const container = document.createElement('div');
        groups.forEach((g) => {
          const details = document.createElement('details');
          details.className = 'pre-group';
          details.open = false;
          const sum = document.createElement('summary');
          const tEl = document.createElement('span');
          tEl.textContent = String(g.title || '');
          const cnt = document.createElement('span');
          cnt.className = 'cnt';
          const itemsCount = (Array.isArray(g.categories) ? g.categories : []).reduce((acc, c) => acc + (Array.isArray(c.items) ? c.items.length : 0), 0);
          cnt.textContent = String(itemsCount);
          sum.appendChild(tEl);
          sum.appendChild(cnt);
          details.appendChild(sum);
          const cats = Array.isArray(g.categories) ? g.categories : [];
          cats.forEach((c) => {
            const catDetails = document.createElement('details');
            catDetails.className = 'pre-group';
            catDetails.open = false;
            const catSum = document.createElement('summary');
            const catTitle = document.createElement('span');
            catTitle.textContent = String(c.title || '');
            const catCnt = document.createElement('span');
            catCnt.className = 'cnt';
            const items = Array.isArray(c.items) ? c.items : [];
            catCnt.textContent = String(items.length);
            catSum.appendChild(catTitle);
            catSum.appendChild(catCnt);
            catDetails.appendChild(catSum);
            items.forEach((it) => {
              const uiTitle = String(it && it.title != null ? it.title : '').trim();
              const ruTitle = String(it && it.ru_title != null ? it.ru_title : '').trim() || uiTitle;
              if (ruTitle) {
                window.preorderPriceByKey = Object.assign(window.preorderPriceByKey || {}, { [ruTitle]: (it && it.price != null ? Number(it.price) : 0) || 0 });
                if (uiTitle) window.preorderUiTitleByKey = Object.assign(window.preorderUiTitleByKey || {}, { [ruTitle]: uiTitle });
              }
              const row = document.createElement('div');
              row.className = 'pre-item';
              row.setAttribute('data-pre-item', '1');
              row.setAttribute('data-title', uiTitle);
              row.setAttribute('data-ru-title', ruTitle);
              const left = document.createElement('div');
              const tt = document.createElement('div');
              tt.className = 't';
              tt.textContent = uiTitle;
              left.appendChild(tt);
              const desc = String(it.description || '').trim();
              if (desc) {
                const dd = document.createElement('div');
                dd.className = 'd';
                dd.textContent = desc;
                left.appendChild(dd);
              }
              const price = document.createElement('div');
              price.className = 'p';
              price.textContent = it.price != null ? fmtPrice(it.price) : '';
              row.appendChild(left);
              row.appendChild(price);
              catDetails.appendChild(row);
            });
            details.appendChild(catDetails);
          });
          container.appendChild(details);
        });
        return container;
      };

      if (preorderBody) {
        preorderBody.innerHTML = '';
        preorderBody.appendChild(createMenuDOM());
      }
      if (mobilePreorderMenuBody) {
        mobilePreorderMenuBody.innerHTML = '';
        mobilePreorderMenuBody.appendChild(createMenuDOM());
      }
    };
    const loadPreorderMenu = async () => {
      if (preorderMenuLoading || preorderMenu) return;
      if (!preorderBody) return;
      preorderMenuLoading = true;
      try {
        const url = apiUrl();
        url.searchParams.set('ajax', 'menu_preorder');
        url.searchParams.set('lang', UI_LANG);
        const timeoutMs = 12000;
        let res;
        if (typeof AbortController === 'function') {
          const ctrl = new AbortController();
          const tm = setTimeout(() => ctrl.abort(), timeoutMs);
          try {
            res = await fetch(url.toString(), { headers: { 'Accept': 'application/json' }, signal: ctrl.signal });
          } finally {
            clearTimeout(tm);
          }
        } else {
          res = await fetch(url.toString(), { headers: { 'Accept': 'application/json' } });
        }
        const j = await res.json().catch(() => null);
        if (!res.ok || !j || !j.ok) throw new Error('bad');
        preorderMenu = j;
        renderPreorderMenu();
      } catch (_) {
        if (preorderBody) preorderBody.textContent = t('menu_load_failed');
      } finally {
        preorderMenuLoading = false;
      }
    };

    if (preorderBody) {
      preorderBody.addEventListener('click', (e) => {
        const target = e.target && e.target.closest ? e.target.closest('[data-pre-item]') : null;
        if (!target) return;
        const ruTitle = String(target.getAttribute('data-ru-title') || '').trim();
        const uiTitle = String(target.getAttribute('data-title') || '').trim();
        if (!ruTitle) return;
        incPreorder(ruTitle, uiTitle);
      });
    }
    if (mobilePreorderMenuBody) {
      mobilePreorderMenuBody.addEventListener('click', (e) => {
        const target = e.target && e.target.closest ? e.target.closest('[data-pre-item]') : null;
        if (!target) return;
        const ruTitle = String(target.getAttribute('data-ru-title') || '').trim();
        const uiTitle = String(target.getAttribute('data-title') || '').trim();
        if (!ruTitle) return;
        incPreorder(ruTitle, uiTitle);
      });
    }

    if (btnOpenMobilePreorder) {
      btnOpenMobilePreorder.addEventListener('click', () => {
        setModal(mobilePreorderModal, true);
      });
    }

    if (mobilePreorderBox) {
      mobilePreorderBox.addEventListener('click', (e) => {
        const btn = e.target && e.target.closest ? e.target.closest('[data-preorder-minus]') : null;
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();
        const title = String(btn.getAttribute('data-preorder-minus') || '').trim();
        if (!title) return;
        decPreorder(title);
      });
    }
    const parseIsoLocal = (raw) => {
      const s = String(raw || '').trim();
      const m = s.match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/);
      if (!m) return null;
      return new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]), Number(m[4]), Number(m[5]), 0);
    };
    const setEndTimeLabel = (startIso, durationMin) => {
      if (!reqEndTime) return;
      const d0 = parseIsoLocal(startIso);
      const dur = Number(durationMin || 0) || 0;
      if (!d0 || !isFinite(d0.getTime()) || dur <= 0) {
        reqEndTime.textContent = t('booking_until_prefix') + ' —';
        return;
      }
      const end = new Date(d0.getTime() + dur * 60 * 1000);
      const hh = String(end.getHours()).padStart(2, '0');
      const mm = String(end.getMinutes()).padStart(2, '0');
      reqEndTime.textContent = t('booking_until_prefix') + ' ' + hh + ':' + mm;
    };
    const syncStartIsoAndEnd = () => {
      if (!pendingBooking || !pendingBooking.start || !reqStart || !reqStart.value) {
        if (reqStartIsoInput) reqStartIsoInput.value = '';
        setEndTimeLabel('', 0);
        return;
      }
      const dPart = String(pendingBooking.start).slice(0, 10);
      const tPart = String(reqStart.value);
      const startIso = `${dPart}T${tPart}:00`;
      if (reqStartIsoInput) reqStartIsoInput.value = startIso;
      const durMin = reqDuration ? (parseInt(String(reqDuration.value || ''), 10) || 0) : 0;
      setEndTimeLabel(startIso, durMin);
    };
    const fmtStartHuman = (raw) => {
      const d = parseIsoLocal(raw);
      if (!d) return '';
      const datePart = new Intl.DateTimeFormat(UI_LOCALE, { day: '2-digit', month: '2-digit', year: 'numeric' }).format(d);
      const timePart = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
      return datePart + ' ' + timePart;
    };
    let modalTableBusy = false;

    const logJs = async (msg, data = {}) => {
      try {
        let safeData = {};
        try { safeData = JSON.parse(JSON.stringify(data)); } catch(e) { safeData = { err: 'Unstringifyable data' }; }
        const url = apiUrl();
        url.searchParams.set('ajax', 'log_js');
        await fetch(url.toString(), {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ msg, data: safeData })
        });
      } catch (e) {}
    };

    const checkModalAvailability = () => {
      const busyTag = document.getElementById('reqModalBusy');
      if (!pendingBooking || !pendingBooking.tableLabel || !reqStart || !reqStart.value || !reqDuration) {
        modalTableBusy = true;
        if (busyTag) { busyTag.hidden = true; busyTag.textContent = ''; }
        syncSubmitState();
        return;
      }

      const tableLabel = String(pendingBooking.tableLabel);
      const posterTableId = String(pendingBooking.posterTableId || '');
      const current = getCurrentRequest();
      if (!current) {
        modalTableBusy = true;
        if (busyTag) { busyTag.hidden = true; busyTag.textContent = ''; }
        syncSubmitState();
        return;
      }
      
      const un = getUnavailableReason(posterTableId || tableLabel, current);
      
      logJs('checkModalAvailability: start', { tableLabel, posterTableId, current, un, modalTableBusy });
      if (un) {
        modalTableBusy = true;
        if (busyTag) {
          if (un.code === 'sitting') {
            busyTag.textContent = String(un.reason || '');
            busyTag.hidden = false;
          } else if (un.code === 'booking') {
            const d = String(un.detail || '').trim();
            busyTag.textContent = String(t('booking_tag') || 'Бронь') + (d ? (' ' + d) : '');
            busyTag.hidden = false;
          } else if (un.code === 'soon_booking') {
            const d = String(un.detail || '').trim();
            busyTag.textContent = String(t('busy_soon_booking') || 'Скоро бронь') + (d ? (' ' + d) : '');
            busyTag.hidden = false;
          } else {
            busyTag.hidden = true;
            busyTag.textContent = '';
          }
        }
      } else {
        modalTableBusy = false;
        if (busyTag) { busyTag.hidden = true; busyTag.textContent = ''; }
      }

      logJs('checkModalAvailability: end', { un, modalTableBusy });
      console.log('checkModalAvailability: un=', un, ' modalTableBusy=', modalTableBusy);
      syncSubmitState();
    };

      const getPhoneE164 = () => {
        if (lockedTelegramPhone) return lockedTelegramPhone;
        const raw = phoneFieldValue().split('|')[0].trim();
        // Never infer a country from the browser's locale or a local number.
        if (!raw.startsWith('+')) return '';
        const digits = phoneDigits(raw);
        return digits ? ('+' + digits) : '';
      };

      const syncSubmitState = () => {
        if (!reqSubmit) return;
        const linked = !!(messengerLinked.telegram || messengerLinked.whatsapp || messengerLinked.zalo);
        const nameOk = !!(reqName && String(reqName.value || '').trim());
        const phoneOk = !!(reqPhone && isPhoneValid(getPhoneE164()));
        const startOk = !!(reqStart && String(reqStart.value || '').trim());
        const guestsOk = !!(reqGuests && (Number(reqGuests.value || 0) || 0) > 0);
        const guests = reqGuests ? (Number(reqGuests.value || 0) || 0) : 0;
        const counts = normalizePreorder(preorderCounts);
        const hasPreorder = Object.keys(counts).some((k) => (Number(counts[k] || 0) || 0) > 0);
      const getTotalPreorderAmount = () => Object.keys(counts).reduce((acc, key) => acc + (getPreorderPrice(key) * counts[key]), 0);
      const totalAmount = getTotalPreorderAmount();
      const perGuest = Number(cfg.minPreorderPerGuest != null ? cfg.minPreorderPerGuest : 100000) || 100000;
      const minAmount = (guests > 5) ? (perGuest * guests) : 0;
      const preorderAmountOk = guests <= 5 || (totalAmount >= minAmount);
      const preorderOk = guests <= 5 || (hasPreorder && preorderAmountOk);
        if (reqPreorderLabel) reqPreorderLabel.hidden = guests <= 5;
        if (reqPreorderBox) reqPreorderBox.classList.toggle('preorder-missing', guests > 5 && !preorderOk);
        const canSubmit = linked && nameOk && phoneOk && startOk && guestsOk && preorderOk && !modalTableBusy;
        
        reqSubmit.classList.toggle('is-disabled', !canSubmit);
        reqSubmit.setAttribute('aria-disabled', canSubmit ? 'false' : 'true');
        reqSubmit.disabled = !!submitBusy;
      };
    const openRequestForm = ({ tableLabel, posterTableId, spotId, hallId, guests, start, name, phone, comment, preorder, keepFields, lockTelegramPhone = false }) => {
      if (reqHint) {
        reqHint.hidden = true;
        reqHint.textContent = '';
        reqHint.classList.remove('warn');
      }


      pendingBooking = { tableLabel: String(tableLabel || ''), posterTableId: String(posterTableId || ''), spotId: Number(spotId || 1) || 1, hallId: Number(hallId || activeHallId || 0) || (activeHallId || 0), guests: Number(guests || 0), start: String(start || '') };
      if (reqModalTable) {
        reqModalTable.textContent = displayTableLabel(tableLabel);
        if (/^room$/i.test(String(tableLabel || '').trim())) reqModalTable.setAttribute('data-i18n', 'room');
        else reqModalTable.removeAttribute('data-i18n');
      }
      if (reqTableNumInput) reqTableNumInput.value = String(tableLabel || '');
      if (reqPosterTableIdInput) reqPosterTableIdInput.value = String(posterTableId || '');
      if (reqGuests) {
        reqGuests.value = String(guests);
        updateReqGuestsHint().catch(() => null);
      }
      const reqModalDate = document.getElementById('reqModalDate');
      if (reqStart) {
        const iso = String(start || '').trim();
        reqStart.dataset.iso = iso;
        const d = new Date(iso);
        let selectedTime = '';
        if (!isNaN(d.getTime())) {
          if (reqModalDate) reqModalDate.textContent = d.toLocaleDateString(UI_LOCALE, {day: '2-digit', month: '2-digit', year: 'numeric'});
          const hh = String(d.getHours()).padStart(2, '0');
          const mm = String(d.getMinutes()).padStart(2, '0');
          selectedTime = `${hh}:${mm}`;
        } else {
          if (reqModalDate) reqModalDate.textContent = '';
        }
        
        reqStart.innerHTML = '';
        const now = new Date();
        const datePart = iso.slice(0, 10);
        const isToday = datePart === now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');
        const nowMin = now.getHours() * 60 + now.getMinutes();

        const mMatch = iso.match(/^(\d{4})-(\d{2})-(\d{2})/);
        const selDateObj = mMatch ? new Date(Number(mMatch[1]), Number(mMatch[2]) - 1, Number(mMatch[3])) : new Date();
        const limit = getLatestTimeLimit(selDateObj);
        const maxH = limit.h;
        const maxM = limit.m;

        let hasSelected = false;
        for (let h = 10; h <= 23; h++) {
          if (h > maxH) break;
          for (let m = 0; m < 60; m += 30) {
            if (h === maxH && m > maxM) continue;

            const slotMin = h * 60 + m;
            if (isToday && slotMin < nowMin) continue;

            const val = String(h).padStart(2, '0') + ':' + String(m).padStart(2, '0');
            const opt = document.createElement('option');
            opt.value = val;
            opt.textContent = val;
            if (val === selectedTime) {
              opt.selected = true;
              hasSelected = true;
            }
            reqStart.appendChild(opt);
          }
        }
        
        if (reqStart.options.length === 0) {
          const opt = document.createElement('option');
          opt.value = '';
          opt.textContent = t('no_time_available') || 'Нет времени';
          reqStart.appendChild(opt);
          reqStart.disabled = true;
          modalTableBusy = true;
          syncSubmitState();
        } else if (!hasSelected) {
          reqStart.options[0].selected = true;
          reqStart.disabled = false;
        } else {
          reqStart.disabled = false;
        }
      }
      syncStartIsoAndEnd();
      setTelegramPhoneLock('');
      if (!keepFields) {
        const d = loadDraft();
        if (reqName) reqName.value = d && typeof d.name === 'string' ? d.name : '';
        if (reqPhone) reqPhone.value = d && typeof d.phone === 'string' ? d.phone : '';
        if (reqComment) reqComment.value = d && typeof d.comment === 'string' ? d.comment : '';
        if (reqGuests) reqGuests.value = d && typeof d.guests === 'string' && String(d.guests || '').trim() ? String(d.guests) : String(guests);
        preorderCounts = d && typeof d.preorder === 'object' ? normalizePreorder(d.preorder) : {};
      } else {
        if (reqName) reqName.value = String(name || '');
        if (reqPhone) reqPhone.value = String(phone || '');
        if (lockTelegramPhone) setTelegramPhoneLock(String(phone || ''));
        if (reqComment) reqComment.value = String(comment || '');
        preorderCounts = parsePreorderTextToCounts(preorder);
      }
      if (pendingBooking && reqGuests) pendingBooking.guests = Number(reqGuests.value || pendingBooking.guests || 0) || pendingBooking.guests;
      updateReqGuestsHint().catch(() => null);
      
      syncSubmitState();
      updatePreorderUi();
      renderPreorderBox();
      if (!(messengerLinked.telegram || messengerLinked.whatsapp || messengerLinked.zalo)) {
        setMsgrHint(t('link_tg_hint'));
      } else {
        setMsgrHint('');
      }
      syncTgButtonState();
      syncWaButtonState();
      applyMessengerVisibility();
      checkModalAvailability();
      setModal(reqModal, true);
      if (reqName) reqName.focus();
    };

    let msgrBusy = false;
    const setMsgrHint = (msg) => {
      if (!msgrHint) return;
      const t = String(msg || '').trim();
      if (!t) { msgrHint.hidden = true; msgrHint.textContent = ''; return; }
      msgrHint.hidden = false;
      msgrHint.textContent = t;
    };

    const MSGR_COOLDOWN_SEC = 20;
    const msgrCooldownKey = (kind) => 'veranda_msgr_cd_' + String(kind || '');
    const loadCooldownEnd = (kind) => {
      try {
        const v = Number(localStorage.getItem(msgrCooldownKey(kind)) || 0);
        return isFinite(v) ? v : 0;
      } catch (_) {
        return 0;
      }
    };
    const cooldownEndsAt = {
      wa: loadCooldownEnd('wa'),
      tg: loadCooldownEnd('tg'),
    };
    const getCooldownRemaining = (kind) => {
      const end = Number(cooldownEndsAt[String(kind)] || 0);
      const diff = end - Date.now();
      if (!isFinite(diff) || diff <= 0) return 0;
      return Math.max(1, Math.ceil(diff / 1000));
    };
    const startCooldown = (kind) => {
      const end = Date.now() + (MSGR_COOLDOWN_SEC * 1000);
      cooldownEndsAt[String(kind)] = end;
      try { localStorage.setItem(msgrCooldownKey(kind), String(end)); } catch (_) {}
    };

    let msgrToastTimer = null;
    let msgrToastHideTimer = null;
    const showMsgrToast = (sec) => {
      if (!msgrToast) return;
      const s = Math.max(0, Number(sec || 0) || 0);
      const msg = fmtVars(t('msgr_cooldown_toast'), { sec: String(s) });
      msgrToast.textContent = msg;
      msgrToast.hidden = false;
      msgrToast.classList.add('on');
      if (msgrToastTimer) clearTimeout(msgrToastTimer);
      if (msgrToastHideTimer) clearTimeout(msgrToastHideTimer);
      msgrToastTimer = setTimeout(() => {
        msgrToast.classList.remove('on');
        msgrToastHideTimer = setTimeout(() => { msgrToast.hidden = true; }, 260);
      }, 2000);
    };

    let reqToastTimer = null;
    let reqToastHideTimer = null;
    let reqToastCooldownUntil = 0;
    const showReqToast = (msg) => {
      if (!reqToast) return;
      const text = String(msg || '').trim();
      if (!text) return;
      const now = Date.now();
      reqToastCooldownUntil = now + 2000;
      reqToast.textContent = text;
      reqToast.hidden = false;
      reqToast.classList.add('on');
      if (reqToastTimer) clearTimeout(reqToastTimer);
      if (reqToastHideTimer) clearTimeout(reqToastHideTimer);
      reqToastTimer = setTimeout(() => {
        reqToast.classList.remove('on');
        reqToastHideTimer = setTimeout(() => { reqToast.hidden = true; }, 260);
      }, 2000);
    };

    const warnPlaceholder = (el) => {
      if (!el || !el.classList) return;
      el.classList.remove('ph-warn');
      void el.offsetWidth;
      el.classList.add('ph-warn');
      setTimeout(() => { el.classList.remove('ph-warn'); }, 2100);
    };

    const warnMsgrHint = () => {
      if (!msgrHint || !msgrHint.classList) return;
      msgrHint.classList.remove('warn');
      void msgrHint.offsetWidth;
      msgrHint.classList.add('warn');
      setTimeout(() => { msgrHint.classList.remove('warn'); }, 2100);
    };

    const updateMsgrCountdownUi = () => {
      const nodes = document.querySelectorAll('[data-msgr-cd]');
      nodes.forEach((n) => {
        const kind = String(n.getAttribute('data-msgr-cd') || '').trim();
        const sec = getCooldownRemaining(kind);
        n.textContent = sec > 0 ? String(sec) : '';
      });
    };
    updateMsgrCountdownUi();
    setInterval(updateMsgrCountdownUi, 250);

    const syncWaButtonState = () => {
      const msgrWaBtn = document.getElementById('msgrWaBtn');
      if (!msgrWaBtn) return;
      const linked = !!(messengerLinked.whatsapp && linkedWaPhone);
      msgrWaBtn.classList.toggle('active', linked);
    };

    const applyMessengerVisibility = () => {
      const msgrWaBtn = document.getElementById('msgrWaBtn');
      const msgrActions = document.getElementById('msgrActions');
      const msgrTgIcon = document.getElementById('msgrTgIcon');
      const msgrWaIcon = document.getElementById('msgrWaIcon');

      const tgLinked = !!(messengerLinked.telegram && linkedTg && linkedTg.user_id);
      const waLinked = !!(messengerLinked.whatsapp && linkedWaPhone);

      const state = waLinked ? 'wa' : (tgLinked ? 'tg' : 'none');
      if (reqModal) {
        reqModal.classList.remove('msgr-state-wa', 'msgr-state-tg', 'msgr-state-none');
        reqModal.classList.add(state === 'wa' ? 'msgr-state-wa' : (state === 'tg' ? 'msgr-state-tg' : 'msgr-state-none'));
      }

      if (reqPhone) {
        if (state === 'wa') {
          reqPhone.disabled = true;
          if (linkedWaPhone) reqPhone.value = linkedWaPhone;
        } else {
          reqPhone.disabled = false;
        }
      }
      if (applyPhoneMask) applyPhoneMask();

      if (msgrActions) msgrActions.hidden = (state !== 'none');
      if (msgrTgIcon) msgrTgIcon.hidden = (state !== 'tg');
      if (msgrWaIcon) msgrWaIcon.hidden = (state !== 'wa');
      if (msgrWaBtn) msgrWaBtn.disabled = (state !== 'none');
      if (msgrTgBtn) msgrTgBtn.disabled = (state !== 'none');
    };

    const unlinkAllMessengers = (hintMsg) => {
      if (lockedTelegramPhone && reqPhone) reqPhone.value = lockedTelegramPhone;
      setTelegramPhoneLock('');
      messengerLinked.whatsapp = false;
      messengerLinked.telegram = false;
      messengerLinked.zalo = false;
      linkedWaPhone = null;
      linkedTg = null;
      try { localStorage.removeItem('veranda_linked_wa'); } catch (_) {}
      try { localStorage.removeItem('veranda_linked_tg'); } catch (_) {}
      setMsgrHint(hintMsg ? String(hintMsg) : '');
      syncWaButtonState();
      syncSubmitState();
      syncTgButtonState();
      applyMessengerVisibility();
    };

    const startWhatsAppFlow = async () => {
      const msgrWaBtn = document.getElementById('msgrWaBtn');
      if (!msgrWaBtn || msgrBusy) return;
      if (!pendingBooking) { setMsgrHint(t('hint_pick_table_first')); return; }

      const rem = getCooldownRemaining('wa');
      if (rem > 0) { showMsgrToast(rem); return; }

      const phone = getPhoneE164();
      if (!isPhoneValid(phone)) {
        if (reqPhone) { warnPlaceholder(reqPhone); reqPhone.focus(); }
        showSubmitHint();
        if (phone) showReqToast(t('phone_invalid') || 'Проверьте корректность номера телефона');
        return;
      }

      if (messengerLinked.whatsapp && linkedWaPhone) {
        const ok = await confirmModal(t('wa_unlink_confirm'));
        if (ok) unlinkAllMessengers(t('wa_unlinked'));
        return;
      }

      const tableLabel = String(pendingBooking.tableLabel || '');
      const posterTableId = String(pendingBooking.posterTableId || '');
      const spotId = Number(pendingBooking.spotId || 1) || 1;
      const hallId = Number(pendingBooking.hallId || activeHallId || 0) || (activeHallId || 0);
      const guests = reqGuests ? Number(reqGuests.value || pendingBooking.guests || 0) : Number(pendingBooking.guests || 0);
      const start = reqStart ? String(reqStart.dataset.iso || reqStart.value || pendingBooking.start || '').trim() : String(pendingBooking.start || '').trim();
      const name = reqName ? String(reqName.value || '').trim() : '';
      const comment = reqComment ? String(reqComment.value || '').trim() : '';
      const preorder = guests > 5 ? getPreorderText('ui') : '';
      const preorderRu = guests > 5 ? getPreorderText('ru') : '';
      const totalAmount = (() => {
        const counts = normalizePreorder(preorderCounts);
        return Object.keys(counts).reduce((acc, key) => acc + (getPreorderPrice(key) * counts[key]), 0);
      })();
      const resDt = resDate ? String(resDate.value || '').trim() : '';

      msgrBusy = true;
      msgrWaBtn.disabled = true;
      setMsgrHint(t('hint_opening_wa'));
      try {
        const url = apiUrl();
        url.searchParams.set('ajax', 'wa_state_create');
        const sourcePage = (location && location.pathname) ? location.pathname : '/tr3/';
        const res = await fetch(url.toString(), {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
          body: JSON.stringify({ table_num: tableLabel, poster_table_id: posterTableId, spot_id: spotId, hall_id: hallId, guests, start, name, phone, comment, preorder, preorder_ru: preorderRu, total_amount: totalAmount, lang: UI_LANG, res_date: resDt, source_page: sourcePage }),
        });
        const j = await res.json().catch(() => null);
        if (!res.ok || !j || !j.ok) throw new Error((j && j.error) ? j.error : t('err_generic'));
        setMsgrHint(t('hint_wa_check_link'));
        startCooldown('wa');
        showMsgrToast(MSGR_COOLDOWN_SEC);
      } catch (e) {
        setMsgrHint(String(e && e.message ? e.message : e));
      } finally {
        msgrBusy = false;
        msgrWaBtn.disabled = false;
      }
    };

    const msgrWaBtn = document.getElementById('msgrWaBtn');
    if (msgrWaBtn) {
      msgrWaBtn.addEventListener('click', startWhatsAppFlow);
      msgrWaBtn.addEventListener('mouseenter', () => { const r = getCooldownRemaining('wa'); if (r > 0) showMsgrToast(r); });
      msgrWaBtn.addEventListener('focus', () => { const r = getCooldownRemaining('wa'); if (r > 0) showMsgrToast(r); });
    }
    const msgrWaIcon = document.getElementById('msgrWaIcon');
    if (msgrWaIcon) msgrWaIcon.addEventListener('click', async () => {
      if (msgrBusy) return;
      const ok = await confirmModal(t('wa_unlink_confirm'));
      if (ok) unlinkAllMessengers(t('wa_unlinked'));
    });

    const syncTgButtonState = () => {
      if (!msgrTgBtn) return;
      const linked = !!(messengerLinked.telegram && linkedTg && linkedTg.user_id);
      msgrTgBtn.classList.toggle('tg-linked', linked);
      if (linked) {
        msgrTgBtn.title = t('tg_unlink_hover');
        msgrTgBtn.setAttribute('aria-label', t('tg_unlink_hover'));
      } else {
        msgrTgBtn.title = t('tg_link_hover');
        msgrTgBtn.setAttribute('aria-label', t('tg_link_hover'));
      }
      if (applyPhoneMask) applyPhoneMask();
    };

    const startTelegramFlow = async () => {
      if (!msgrTgBtn || msgrBusy) return;
      if (!pendingBooking) { setMsgrHint(t('hint_pick_table_first')); return; }
      if (messengerLinked.telegram && linkedTg && linkedTg.user_id) {
         setMsgrHint('');
         return;
      }

      const rem = getCooldownRemaining('tg');
      if (rem > 0) { showMsgrToast(rem); return; }
      
      const getTotalPreorderAmount = () => {
        const counts = normalizePreorder(preorderCounts);
        return Object.keys(counts).reduce((acc, key) => acc + (getPreorderPrice(key) * counts[key]), 0);
      };
      
      const tableLabel = String(pendingBooking.tableLabel || '');
      const posterTableId = String(pendingBooking.posterTableId || '');
      const spotId = Number(pendingBooking.spotId || 1) || 1;
      const hallId = Number(pendingBooking.hallId || activeHallId || 0) || (activeHallId || 0);
      const guests = reqGuests ? Number(reqGuests.value || pendingBooking.guests || 0) : Number(pendingBooking.guests || 0);
      const start = reqStart ? String(reqStart.dataset.iso || reqStart.value || pendingBooking.start || '').trim() : String(pendingBooking.start || '').trim();
      const name = reqName ? String(reqName.value || '').trim() : '';
      const phone = getPhoneE164();
      if (!isPhoneValid(phone)) {
        if (reqPhone) { warnPlaceholder(reqPhone); reqPhone.focus(); }
        showSubmitHint();
        if (phone) showReqToast(t('phone_invalid') || 'Проверьте корректность номера телефона');
        return;
      }
      const comment = reqComment ? String(reqComment.value || '').trim() : '';
      const preorder = guests > 5 ? getPreorderText('ui') : '';
      const preorderRu = guests > 5 ? getPreorderText('ru') : '';
      const totalAmount = getTotalPreorderAmount();
      const resDt = resDate ? String(resDate.value || '').trim() : '';
      const scrollY = Math.max(0, Math.floor(window.scrollY || 0));

      msgrBusy = true;
      msgrTgBtn.disabled = true;
      setMsgrHint(t('hint_opening_tg'));
      try {
        const url = apiUrl();
        url.searchParams.set('ajax', 'tg_state_create');
        const sourcePage = (location && location.pathname) ? location.pathname : '/tr3/';
        const res = await fetch(url.toString(), {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ table_label: tableLabel, poster_table_id: posterTableId, spot_id: spotId, hall_id: hallId, guests, start, name, phone, comment, preorder, preorder_ru: preorderRu, total_amount: totalAmount, lang: UI_LANG, res_date: resDt, scroll_y: scrollY, source_page: sourcePage }),
        });
        const j = await res.json().catch(() => null);
        if (!res.ok || !j || !j.ok) throw new Error((j && j.error) ? j.error : t('err_generic'));
        const botUrl = String(j.bot_url || '').trim();
        if (!botUrl) throw new Error(t('err_no_bot_link'));
        setMsgrHint(t('hint_tg_back'));
        startCooldown('tg');
        showMsgrToast(MSGR_COOLDOWN_SEC);
        setTimeout(() => { window.location.href = botUrl; }, 150);
      } catch (e) {
        setMsgrHint(String(e && e.message ? e.message : e));
      } finally {
        msgrBusy = false;
        msgrTgBtn.disabled = false;
      }
    };

    if (msgrTgBtn) {
      msgrTgBtn.addEventListener('mouseenter', () => { const r = getCooldownRemaining('tg'); if (r > 0) showMsgrToast(r); });
      msgrTgBtn.addEventListener('focus', () => { const r = getCooldownRemaining('tg'); if (r > 0) showMsgrToast(r); });
      msgrTgBtn.addEventListener('click', () => {
      if (messengerLinked.telegram && linkedTg && linkedTg.user_id) {
        confirmModal(t('tg_unlink_confirm')).then((ok) => { if (ok) unlinkAllMessengers(t('tg_unlinked')); });
        return;
      }
      startTelegramFlow().catch(() => null);
      });
    }
    const msgrTgIcon = document.getElementById('msgrTgIcon');
    if (msgrTgIcon) msgrTgIcon.addEventListener('click', async () => {
      if (msgrBusy) return;
      const ok = await confirmModal(t('tg_unlink_confirm'));
      if (ok) unlinkAllMessengers(t('tg_unlinked'));
    });

    async function updateReqGuestsHint() {
      if (!reqHint) return;
      const posterTableId = pendingBooking ? String(pendingBooking.posterTableId || '') : '';
      const guests = reqGuests ? Number(reqGuests.value || 0) : 0;


      if (!posterTableId || !isFinite(guests) || guests <= 0) {
        reqHint.hidden = true;
        reqHint.textContent = '';
        reqHint.classList.remove('warn');
        return;
      }
      try {
        const url = apiUrl();
        url.searchParams.set('ajax', 'cap_check');
        url.searchParams.set('poster_table_id', posterTableId);
        url.searchParams.set('guests', String(Math.floor(guests)));
        url.searchParams.set('hall_id', String(activeHallId));
        const res = await fetch(url.toString(), { headers: { 'Accept': 'application/json' } });
        const j = await res.json().catch(() => null);
        if (!res.ok || !j || !j.ok) throw new Error((j && j.error) ? j.error : t('err_generic'));
        if (j.status === 'warn' && j.message) {
          reqHint.innerHTML = '<span class="hint-text">' + esc(String(j.message)) + '</span>';
          reqHint.classList.add('warn');
          reqHint.hidden = false;
        } else {
          reqHint.hidden = true;
          reqHint.textContent = '';
          reqHint.classList.remove('warn');
        }
      } catch (_) {
        reqHint.hidden = true;
        reqHint.textContent = '';
        reqHint.classList.remove('warn');
      }
    }

    const bumpGuests = (delta) => {
      if (!reqGuests) return;
      const cur = Number(reqGuests.value || 0) || 0;
      let next = cur + Number(delta || 0);
      if (!isFinite(next) || next <= 0) next = 1;
      if (next > 99) next = 99;
      reqGuests.value = String(Math.floor(next));
      reqGuests.dispatchEvent(new Event('input', { bubbles: true }));
      reqGuests.dispatchEvent(new Event('change', { bubbles: true }));
      reqGuests.focus();
    };
    if (reqGuestsMinus) reqGuestsMinus.addEventListener('click', () => bumpGuests(-1));
    if (reqGuestsPlus) reqGuestsPlus.addEventListener('click', () => bumpGuests(1));

    if (reqGuests) {
      reqGuests.addEventListener('input', () => {
        if (pendingBooking) pendingBooking.guests = Number(reqGuests.value || 0) || pendingBooking.guests;
        updatePreorderUi();
        renderPreorderBox();
        saveDraft();
        if (reqGuestsHintTimer) clearTimeout(reqGuestsHintTimer);
        reqGuestsHintTimer = setTimeout(() => { updateReqGuestsHint().catch(() => null); }, 180);
      });
      reqGuests.addEventListener('change', () => { updateReqGuestsHint().catch(() => null); });
    }

    if (reqName) reqName.addEventListener('input', () => { saveDraft(); });
    if (reqPhone) reqPhone.addEventListener('input', () => { saveDraft(); });
    if (reqStart) {
      reqStart.addEventListener('change', () => {
        checkModalAvailability();
        saveDraft();
        syncStartIsoAndEnd();
      });
    }
    if (reqDuration) {
      reqDuration.addEventListener('change', () => {
        checkModalAvailability();
        saveDraft();
        syncStartIsoAndEnd();
      });
    }
    if (reqComment) reqComment.addEventListener('input', () => { saveDraft(); });
    if (reqPreorderBox) {
      reqPreorderBox.addEventListener('click', (e) => {
        const btn = e.target && e.target.closest ? e.target.closest('[data-preorder-minus]') : null;
        if (btn) {
          e.preventDefault();
          e.stopPropagation();
          const title = String(btn.getAttribute('data-preorder-minus') || '').trim();
          if (!title) return;
          decPreorder(title);
          return;
        }

        const guests = reqGuests ? (Number(reqGuests.value || 0) || 0) : 0;
        const isMobile = !!(window.matchMedia && window.matchMedia('(max-width: 640px)').matches);
        if (isMobile && guests > 5 && mobilePreorderModal) {
          setModal(mobilePreorderModal, true);
        }
      });
    }

    if (reqForm) {
      reqForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (Date.now() < reqToastCooldownUntil) return;

        logJs('submit click', { submitBusy, modalTableBusy }).catch(() => null);
        if (submitBusy) {
          logJs('submit prevented: submitBusy is true', {}).catch(() => null);
          return;
        }
        if (modalTableBusy) {
          logJs('submit prevented: modalTableBusy is true', {}).catch(() => null);
          return;
        }
        let name = '';
        let phone = '';
        let guests = 0;
        let start = '';
        let duration_m = 120;
        let comment = '';
        let preorder = '';
        let preorderRu = '';
        let tableLabel = '';

        const getTotalPreorderAmount = () => {
          const counts = normalizePreorder(preorderCounts);
          return Object.keys(counts).reduce((acc, key) => acc + (getPreorderPrice(key) * counts[key]), 0);
        };

        try {
          name = reqName ? String(reqName.value || '').trim() : '';
          phone = getPhoneE164();
          guests = reqGuests ? Number(reqGuests.value || 0) : 0;
          const linked = !!(messengerLinked.telegram || messengerLinked.whatsapp || messengerLinked.zalo);

          const invalidPhone = !!phone && !isPhoneValid(phone);
        const missingName = !name;
        const missingMsgr = !linked;
        const missingPhone = !phone || invalidPhone;

        if (missingName && reqName) warnPlaceholder(reqName);
        if (missingPhone && reqPhone) {
          warnPlaceholder(reqPhone);
          if (invalidPhone) {
            showReqToast(t('phone_invalid') || 'Проверьте корректность номера телефона');
          }
        }
        if (missingMsgr) { setMsgrHint(t('msgr_required')); warnMsgrHint(); }

        if (missingName || missingMsgr || missingPhone) {
          if (missingName && reqName) reqName.focus();
          else if (missingPhone && reqPhone) reqPhone.focus();
          syncSubmitState();
          return;
        }

          if (pendingBooking && pendingBooking.start && reqStart && reqStart.value) {
            const dPart = String(pendingBooking.start).slice(0, 10);
            const tPart = String(reqStart.value);
            start = `${dPart}T${tPart}:00`;
          }
          if (reqStartIsoInput) reqStartIsoInput.value = start;
          duration_m = reqDuration ? parseInt(reqDuration.value, 10) : 120;
          if (!isFinite(duration_m) || duration_m <= 0) duration_m = 120;
          comment = reqComment ? String(reqComment.value || '').trim() : '';
          logJs('submit trace 1', { name, phone, guests, start, duration_m }).catch(() => null);
          
          preorder = guests > 5 ? getPreorderText('ui') : '';
          preorderRu = guests > 5 ? getPreorderText('ru') : '';
          if (reqPreorderHidden) reqPreorderHidden.value = preorder;
          if (reqPreorderRuHidden) reqPreorderRuHidden.value = preorderRu;
          logJs('submit trace 2', { preorder, preorderRu }).catch(() => null);
          
          tableLabel = pendingBooking ? String(pendingBooking.tableLabel || '') : '';
          const missing = [];
          if (!tableLabel) missing.push(t('missing_table'));
          if (!start) missing.push(t('missing_start'));
          if (!isFinite(guests) || guests <= 0) missing.push(t('missing_guests'));
          const countsNow = normalizePreorder(preorderCounts);
          const hasPreorderNow = Object.keys(countsNow).some((k) => (Number(countsNow[k] || 0) || 0) > 0);
          if (guests > 5 && !hasPreorderNow) missing.push(t('missing_preorder'));
          const totalAmountNow = getTotalPreorderAmount();
          const perGuest = Number(cfg.minPreorderPerGuest != null ? cfg.minPreorderPerGuest : 100000) || 100000;
          const minAmountNow = (guests > 5) ? (perGuest * guests) : 0;
          if (guests > 5 && totalAmountNow < minAmountNow) {
            if (reqPreorderBox) reqPreorderBox.classList.add('preorder-missing');
            missing.push(t('increase_preorder'));
          }
          if (missing.length) {
            logJs('submit prevented: missing fields', { missing }).catch(() => null);
            if (!start && reqStart) reqStart.focus();
            else if (!isFinite(guests) || guests <= 0) { if (reqGuests) reqGuests.focus(); }
            syncSubmitState();
            return;
          }
          totalAmount = getTotalPreorderAmount();

          // Final review popup before anything is booked. The time is highlighted
          // because guests frequently pick the wrong slot. Nothing is sent until
          // they confirm here; "Изменить" just closes back to the open form.
          const bookingConfirmed = await confirmBookingSummary({ table: displayTableLabel(tableLabel), start, guests, name, phone });
          if (!bookingConfirmed) return;

          submitBusy = true;
          if (reqSubmit) {
            submitPrevText = String(reqSubmit.textContent || '');
            reqSubmit.textContent = t('sending');
            reqSubmit.disabled = true;
          }
        } catch (jsErr) {
          logJs('submit JS ERROR', { err: String(jsErr.message || jsErr) }).catch(() => null);
          return;
        }
        try {
          const posterTableId = pendingBooking ? String(pendingBooking.posterTableId || '') : '';
          const spotId = pendingBooking ? (Number(pendingBooking.spotId || 1) || 1) : 1;
          const hallId = pendingBooking ? (Number(pendingBooking.hallId || activeHallId || 0) || (activeHallId || 0)) : (activeHallId || 0);
          const url = apiUrl();
          url.searchParams.set('ajax', 'submit_booking');
          const res = await fetch(url.toString(), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ table_label: tableLabel, poster_table_id: posterTableId, spot_id: spotId, hall_id: hallId, guests, start, duration_m, name, phone, whatsapp_phone: messengerLinked.whatsapp ? linkedWaPhone : null, comment, preorder, preorder_ru: preorderRu, total_amount: totalAmount, lang: UI_LANG, tg: linkedTg }),
          });
          const j = await res.json().catch(() => null);
          if (!res.ok || !j || !j.ok) throw new Error((j && j.error) ? j.error : t('err_generic'));
          setModal(reqModal, false);
          if (history.state && history.state.modal === 'reqModal') history.back();
          try { localStorage.removeItem(DRAFT_KEY); } catch (_) {}
          preorderCounts = {};
          renderPreorderBox();
          if (reqName) reqName.value = '';
          if (reqPhone) reqPhone.value = '';
          if (reqComment) reqComment.value = '';
          if (reqGuests) reqGuests.value = '2';
          if (typeof updatePreorderUi === 'function') updatePreorderUi();
          if (typeof syncSubmitState === 'function') syncSubmitState();

          // Universal success confirmation. Every accepted booking now shows a
          // clear card (was preorder-only) so the guest gets explicit on-site
          // feedback that the booking went through; full details also arrive in
          // their messenger. Preorder note is appended when relevant.
          setOutput(fmtVars(t('submit_success'), { start: (fmtStartHuman(start) || start), table: displayTableLabel(tableLabel), guests: String(guests), name, phone }));
          const okModal = document.getElementById('preorderOkModal');
          const okBtn   = document.getElementById('preorderOkBtn');
          const okTitle = document.getElementById('preorderOkTitle');
          const okText  = document.getElementById('preorderOkText');
          if (okModal && okText) {
            if (okTitle) okTitle.textContent = t('booking_accepted_title');
            let okBody = t('booking_accepted_msg');
            if (preorder && guests > 5) okBody += ' ' + t('preorder_accepted_msg');
            okText.textContent = okBody;
            if (okBtn) okBtn.onclick = () => setModal(okModal, false);
            setModal(okModal, true);
          }
        } catch (err) {
          const errMsg = String(err && err.message ? err.message : err);
          setOutput({ ok: false, error: errMsg });
          if (reqHint) {
            reqHint.hidden = false;
            reqHint.classList.add('warn');
            reqHint.textContent = errMsg;
          } else setMsgrHint(errMsg);
        } finally {
          submitBusy = false;
          if (reqSubmit) {
            if (submitPrevText) reqSubmit.textContent = submitPrevText;
            reqSubmit.disabled = false;
          }
          syncSubmitState();
        }
      });
    }

    const esc = (s) => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    const fmtJson = (x) => {
      try { return JSON.stringify(x, null, 2); } catch (_) { return String(x); }
    };

    const parseSel = (dtRaw) => {
      const raw = String(dtRaw || '').trim();
      const m = raw.match(/^(\d{4}-\d{2}-\d{2})[ T](\d{2}):(\d{2})/);
      if (!m) return null;
      const hh = Number(m[2]);
      const mm = Number(m[3]);
      if (!isFinite(hh) || !isFinite(mm)) return null;
      const day = m[1];
      const selMin = (hh * 60) + mm;
      const now = new Date();
      const todayStr = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');
      return { day, selMin, isToday: day === todayStr };
    };

    const fmtMin = (m) => String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0');

    const positionToast = (target) => {
      if (!toastEl || !target) return;
      const r = target.getBoundingClientRect();
      const toastWidth = Math.min(340, window.innerWidth - 24);
      let x = Math.round(r.left + (r.width / 2));
      
      // Boundary checks
      const minX = 12 + (toastWidth / 2);
      const maxX = window.innerWidth - 12 - (toastWidth / 2);
      if (x < minX) x = minX;
      if (x > maxX) x = maxX;

      let y = Math.round(r.top);
      // If table is too close to top, show toast below the table
      if (y < 80) {
          y = Math.round(r.bottom) + 12;
          toastEl.dataset.position = 'bottom';
      } else {
          toastEl.dataset.position = 'top';
      }

      toastEl.style.left = String(x) + 'px';
      toastEl.style.top = String(y) + 'px';
    };

    const hideToast = () => {
      if (!toastEl) return;
      toastEl.classList.remove('on');
      if (toastTimer) { clearTimeout(toastTimer); toastTimer = null; }
    };

    const showToast = (target, reason, detail) => {
      if (!toastEl || !toastTitleEl || !toastReasonEl) return;
      if (toastHideTimer) { clearTimeout(toastHideTimer); toastHideTimer = null; }
      positionToast(target);
      toastTitleEl.textContent = t('table_unavailable') || 'Этот столик не доступен';
      toastReasonEl.innerHTML = (t('reason') || 'Причина: ') + '<b>' + esc(reason) + '</b>' + (detail ? (' · ' + esc(detail)) : '');
      toastEl.classList.add('on');
      if (toastTimer) clearTimeout(toastTimer);
      toastTimer = setTimeout(hideToast, 2200);
    };

    const showBusyToast = (target) => {
      if (!toastEl || !toastTitleEl || !toastReasonEl) return;
      if (toastHideTimer) { clearTimeout(toastHideTimer); toastHideTimer = null; }
      positionToast(target);
      toastTitleEl.textContent = t('table_busy_no_booking');
      toastReasonEl.textContent = '';
      toastEl.classList.add('on');
      toastEl.classList.remove('pulse');
      requestAnimationFrame(() => toastEl.classList.add('pulse'));
      if (toastTimer) clearTimeout(toastTimer);
      toastTimer = setTimeout(hideToast, 2000);
    };

    const getUnavailableReason = (tEl, current) => {
      const tableEl = (tEl && tEl.classList) ? tEl : (getTables().find((x) => String(x.dataset.posterTableId || '') === String(tEl || '')) || null);
      const tableId = tableEl ? String(tableEl.dataset.posterTableId || '') : String(tEl || '');
      if (!tableId) return null;
      if (tableEl && tableEl.classList.contains('disabled')) return { code: 'disabled', reason: t('reason_disabled') || 'отключено в настройках', detail: '' };
      if (!last || !current) return null;
      const ps = parseSel(current.dtRaw);
      const ranges = Array.isArray(lastReservationsByTable[String(tableId)]) ? lastReservationsByTable[String(tableId)] : [];
      if (ps && ranges.length) {
        const selEnd = ps.selMin + Math.floor(current.durationSec / 60);
        const overlaps = ranges.some(([s, e]) => s < selEnd && e > ps.selMin);
        if (overlaps) {
          const txt = ranges.slice(0, 2).map(([s, e]) => fmtMin(s) + '-' + fmtMin(e)).join(' · ');
          return { code: 'booking', reason: t('reason_booking') || 'есть бронь', detail: txt };
        }
        const nextStarts = ranges.map(([s]) => Number(s)).filter((s) => isFinite(s) && s >= ps.selMin);
        const nextStart = nextStarts.length ? Math.min(...nextStarts) : null;
        if (nextStart != null && isFinite(nextStart)) {
          const mustEndAt = nextStart - 60;
          if (selEnd > mustEndAt) {
            const pref = t('booking_until_prefix') || 'до';
            return { code: 'booking', reason: t('reason_booking') || 'есть бронь', detail: String(pref) + ' ' + fmtMin(nextStart) };
          }
        }
      }
      
      const isToday = ps ? ps.isToday : false;
      const now = new Date();
      const nowMin = now.getHours() * 60 + now.getMinutes();

      if (isToday && occupiedNowIds && occupiedNowIds.has(String(tableId))) {
        return { code: 'sitting', reason: t('table_busy_no_booking') || 'Тут сейчас сидят гости и мы не знаем, когда столик освободится', detail: '' };
      }
      if (isToday && soonBookingIds && soonBookingIds.has(String(tableId))) {
        const nextStart = soonBookingNextByTable ? Number(soonBookingNextByTable[String(tableId)]) : NaN;
        if (isFinite(nextStart) && (nextStart - nowMin) <= SOON_BOOK_MIN && ps && ps.selMin < nextStart) {
          const pref = t('at_prefix') || 'at';
          return { code: 'soon_booking', reason: t('reason_soon_booking') || 'скоро бронь', detail: String(pref) + ' ' + fmtMin(nextStart) };
        }
      }

      if (!freeIds.has(String(tableId))) {
        if (isToday) return { code: 'sitting', reason: t('reason_sitting') || 'гости сейчас сидят', detail: '' };
        return { code: 'time', reason: t('reason_time') || 'недоступен на это время', detail: '' };
      }
      return null;
    };

    const setOutput = (obj) => {
      if (!resultText) return;
      if (typeof obj === 'string') {
        resultText.value = obj;
        return;
      }
      resultText.value = fmtJson(obj);
    };

    const formatReservationsOnlyText = (items, meta) => {
      const list = Array.isArray(items) ? items : [];
      const lines = [];
      lines.push('Текущие брони (incomingOrders.getReservations)');
      if (meta && typeof meta === 'object') {
        if (meta.date_from || meta.date_to) {
          lines.push(`Интервал: ${String(meta.date_from || '')} — ${String(meta.date_to || '')}`);
        }
      }
      lines.push('');
      lines.push('Формат: ID стола | Имя стола | Статус | Имя | Старт брони | Конец брони | Кол-во человек');
      if (!list.length) {
        lines.push('—');
        return lines.join('\n');
      }
      list.slice(0, 120).forEach((it) => {
        const tableId = String(it.table_id ?? '—');
        const tableTitle = String(it.table_title ?? '—');
        const status = String(it.status ?? '—');
        const name = String(it.guest_name ?? '—');
        const start = String(it.date_start ?? '—');
        const end = String(it.date_end ?? '—');
        const guests = String(it.guests_count ?? '—');
        lines.push(`${tableId} | ${tableTitle} | ${status} | ${name} | ${start} | ${end} | ${guests}`);
      });
      if (list.length > 120) lines.push(`… ещё ${list.length - 120}`);
      return lines.join('\n');
    };

    const setStatus = (tableId, label) => {
      if (selectedTableEl) selectedTableEl.textContent = label ? displayTableLabel(label) : '—';
      if (!tableId) {
        if (statusLine) statusLine.textContent = '—';
        return;
      }
      if (isLoading) {
        if (statusLine) statusLine.textContent = t('checking');
        return;
      }
      if (!last) {
        if (statusLine) statusLine.textContent = t('press_ok');
        return;
      }
      const el = getTables().find((x) => String(x.dataset.posterTableId || '') === String(tableId)) || null;
      const isDisabled = !!(el && el.classList && el.classList.contains('disabled'));
      const isOccNow = !!(occupiedNowIds && occupiedNowIds.has(String(tableId)));
      const isFree = !isDisabled && !isOccNow && freeIds.has(String(tableId)) && !(soonBookingIds && soonBookingIds.has(String(tableId)));
      if (statusLine) statusLine.textContent = isFree ? t('status_free') : t('status_busy');
    };

    const applyAvailabilityStyles = () => {
      getTables().forEach((t) => {
        const n = String(t.dataset.posterTableId || '');
        t.classList.remove('free', 'busy', 'occupied-now');
        if (t.classList.contains('disabled')) return;
        if (!last) return;
        if (t.dataset.resBusy === '1') { t.classList.add('busy'); return; }
        if (soonBookingIds && soonBookingIds.has(n)) { t.classList.add('busy'); return; }
        if (occupiedNowIds && occupiedNowIds.has(n)) { t.classList.add('busy', 'occupied-now'); return; }
        if (freeIds.has(n)) t.classList.add('free');
        else t.classList.add('busy');
      });
    };

    const getCurrentRequest = () => {
      const dtRaw = resDate ? String(resDate.value || '').trim() : '';
      if (!dtRaw) return null;
      // dtRaw is YYYY-MM-DD
      const now = new Date();
      const todayStr = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');
      
      let timeStr = '12:00:00';
      if (dtRaw === todayStr) {
        timeStr = String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0') + ':00';
      }
      if (reqStart && reqStart.value) {
        const p = reqStart.value.split(':');
        if (p.length >= 2) timeStr = p[0] + ':' + p[1] + ':00';
      }
      
      const guests = reqGuests ? parseInt(reqGuests.value, 10) : 1;
      const durationSec = reqDuration ? parseInt(reqDuration.value, 10) * 60 : 7200;

      const dt = dtRaw + ' ' + timeStr;
      return { dt, guests: guests || 1, dtRaw: dtRaw + 'T' + timeStr.slice(0, 5), durationSec: durationSec, durationHours: durationSec / 3600 };
    };

    const invalidateLast = () => {
      last = null;
      freeIds = new Set();
      occupiedNowIds = new Set();
      soonBookingIds = new Set();
      soonBookingNextByTable = {};
      lastKey = '';
      applyAvailabilityStyles();
      clearReservationsOnTables();
      renderSelectedTable();
    };

    const renderSelectedTable = () => {
      setStatus(selectedTableId, selectedTableLabel);
      if (!selectedTableId) return;
      if (!last) {
        setOutput(t('press_ok'));
        return;
      }
      setOutput(formatReservationsOnlyText(last.reservations_items, last.reservations_request));
    };
  
    const bindTableEvents = () => {
      getTables().forEach((table) => {
        if (table.dataset.tr4Bound === '1') return;
        table.dataset.tr4Bound = '1';

        table.addEventListener('mouseenter', () => {
          const current = getCurrentRequest();
          const un = getUnavailableReason(table, current);
          if (un) showToast(table, un.reason, un.detail);
        });
        table.addEventListener('mouseleave', () => {
          if (toastHideTimer) clearTimeout(toastHideTimer);
          toastHideTimer = setTimeout(hideToast, 180);
        });

        table.addEventListener('click', async () => {
          const id = String(table.dataset.posterTableId || '');
          const label = String(table.dataset.tableLabel || getTableLabelText(table) || '').trim();
          const current = getCurrentRequest();

          const now = new Date();
          const todayLimit = getLatestTimeLimit(now);
          const nowMin = now.getHours() * 60 + now.getMinutes();
          if (current && current.dt === isoDate(now) && nowMin > todayLimit.min) {
              alert('Извините, мы скоро закрываемся, забронировать столик на сегодня уже нельзя, выберите другой день');
              return;
          }

          if (!current) {
            if (!resDate || !String(resDate.value || '').trim()) {
              setStatus(id, label);
              setOutput({ ok: false, error: t('select_date_time') });
              return;
            }
            setOutput({ ok: false, error: t('select_date_time') });
            return;
          }

          const preUn = getUnavailableReason(table, current);
          if (preUn) {
            selectedTableId = '';
            selectedTableLabel = '';
            showToast(table, preUn.reason, preUn.detail || '');
            return;
          }

          const key = current.dt + '|' + String(current.guests);
          if ((!last || lastKey !== key) && !isLoading) {
            try {
              await loadFree(true);
            } catch (e) {
              setOutput({ ok: false, error: String(e && e.message ? e.message : e) });
              return;
            }
          }

          const un = getUnavailableReason(table, current);
          if (un) {
            selectedTableId = '';
            selectedTableLabel = '';
            showToast(table, un.reason, un.detail || '');
            return;
          }

          if (table.classList.contains('disabled')) {
            selectedTableId = '';
            selectedTableLabel = '';
            showToast(table, t('reason_disabled') || 'отключено в настройках', '');
            return;
          }

          selectedTableId = id;
          selectedTableLabel = label || id;
          openRequestForm({ tableLabel: (label || id), posterTableId: id, spotId: 1, hallId: activeHallId, guests: current.guests, start: current.dtRaw });
        });
      });
    };
    requestBindTables = bindTableEvents;
    requestInvalidate = invalidateLast;
    bindTableEvents();

    const initDate = () => {
      if (!resDate) return;
      const minSlot = getMinSelectableSlot();
      resDate.min = minSlot.dateVal;
      resDate.value = minSlot.dateVal;
      if (resDateBtn) resDateBtn.textContent = fmtCashDate(resDate.value);
      setBusyLabel(String(resDate.value || '').slice(0, 10));
      clearReservationsOnTables();
    };

    const syncSteps = () => {
      const hasDate = !!(resDate && String(resDate.value || '').trim());
      if (stepGuests) stepGuests.hidden = !hasDate;
      if (stepCheck) stepCheck.hidden = !hasDate;
      if (!hasDate) invalidateLast();
    };

    const loadFree = async (silent) => {
      if (isLoading) return;
      const current = getCurrentRequest();
      if (!current) {
        if (!resDate || !String(resDate.value || '').trim()) setOutput({ ok: false, error: t('select_date_time') });
        else setOutput({ ok: false, error: t('select_date_time') });
        return;
      }

      const dt = current.dt;
      const guests = current.guests;
      const key = dt + '|' + String(guests);
      const dateStr = String(dt).slice(0, 10);

      isLoading = true;
      syncCanvasToggleBusy();
      if (statusLine) statusLine.textContent = t('checking');
      setBusyLabel(dateStr);
      setBusyLoader(true);

      const url = apiUrl();
      url.searchParams.set('ajax', 'free_tables');
      url.searchParams.set('date_reservation', dt);
      url.searchParams.set('duration', String(current.durationSec || 7200));
      url.searchParams.set('spot_id', '1');
      url.searchParams.set('hall_id', String(activeHallId || 2));
      url.searchParams.set('guests_count', String(guests));

      const fetchJson = async (u) => {
        const timeoutMs = 12000;
        if (typeof AbortController === 'function') {
          const ctrl = new AbortController();
          const tm = setTimeout(() => ctrl.abort(), timeoutMs);
          try {
            const r = await fetch(u, { headers: { 'Accept': 'application/json' }, signal: ctrl.signal });
            const j = await r.json().catch(() => null);
            return { res: r, json: j };
          } finally {
            clearTimeout(tm);
          }
        }
        const r = await fetch(u, { headers: { 'Accept': 'application/json' } });
        const j = await r.json().catch(() => null);
        return { res: r, json: j };
      };

      const loadReservations = async () => {
        const rUrl = apiUrl();
        rUrl.searchParams.set('ajax', 'reservations');
        const day = String(dt || '').slice(0, 10);
        rUrl.searchParams.set('date_reservation', (day ? (day + ' 00:00:00') : dt));
        rUrl.searchParams.set('duration', String(86400));
        rUrl.searchParams.set('spot_id', '1');
        rUrl.searchParams.set('hall_id', String(activeHallId || 2));
        const rX = await fetchJson(rUrl.toString());
        const rRes = rX.res;
        const rJ = rX.json;
        if (!rRes.ok || !rJ || !rJ.ok) return null;
        return rJ;
      };

      try {
        const x = await fetchJson(url.toString());
        const res = x.res;
        const j = x.json;
        if (!res.ok || !j || !j.ok) {
          last = null;
          freeIds = new Set();
          lastKey = '';
          applyAvailabilityStyles();
          setOutput(j && typeof j === 'object' ? fmtJson(j) : t('try_ok_again'));
          renderSelectedTable();
          return;
        }

        last = j;
        lastKey = key;
        freeIds = new Set(Array.isArray(j.free_table_ids) ? j.free_table_ids.map(String) : []);
        occupiedNowIds = new Set(Array.isArray(j.occupied_now_table_ids) ? j.occupied_now_table_ids.map(String) : []);
        applyAvailabilityStyles();
        const r = await loadReservations().catch(() => null);
        if (r) {
          last.reservations_request = r.request;
          last.reservations_items = r.reservations_items;
        } else {
          last.reservations_request = null;
          last.reservations_items = [];
        }
        clearReservationsOnTables();
        applyReservationsItemsToTables(last.reservations_items, dateStr, dt);
        applyAvailabilityStyles();
        if (!silent) setOutput(formatReservationsOnlyText(last.reservations_items, last.reservations_request));
        renderSelectedTable();
      } catch (_) {
        last = null;
        freeIds = new Set();
        lastKey = '';
        applyAvailabilityStyles();
        if (!silent) setOutput(t('try_ok_again'));
      } finally {
        isLoading = false;
        syncCanvasToggleBusy();
        setStatus(selectedTableId, selectedTableLabel);
        setBusyLoader(false);
      }
    };

    requestReload = (silent) => loadFree(!!silent);

    const applyCapsToActiveTables = () => {
      getTables().forEach((t) => {
        const capEl = t.querySelector('.cap');
        if (!capEl) return;
        if (String(t.dataset.bookable || '') !== '1') { capEl.textContent = ''; return; }
        const cap = t.dataset.cap != null && String(t.dataset.cap).trim() !== '' ? Number(t.dataset.cap) : null;
        capEl.textContent = (cap != null && isFinite(cap)) ? ('👥 ' + String(Math.max(0, Math.floor(cap)))) : '';
      });
    };

    const renderHallTables = (tablesEl, decorEl, hallId, rows) => {
      if (!tablesEl) return;
      const list = Array.isArray(rows) ? rows : [];
      tablesEl.innerHTML = '';
      if (decorEl) decorEl.innerHTML = '';

      const extractNum = (raw) => {
        const s = String(raw ?? '').trim();
        if (!s) return '';
        const m = s.match(/(\d+)/);
        return m ? String(m[1]) : '';
      };

      const hallKey = String(hallId);
      const settingsMap = (tableSettingsByHall && typeof tableSettingsByHall === 'object' && tableSettingsByHall[hallKey] && typeof tableSettingsByHall[hallKey] === 'object') ? tableSettingsByHall[hallKey] : {};
      const getSettings = (posterId) => {
        if (!settingsMap) return null;
        const k = String(posterId);
        return (settingsMap[k] && typeof settingsMap[k] === 'object') ? settingsMap[k] : (settingsMap[posterId] && typeof settingsMap[posterId] === 'object' ? settingsMap[posterId] : null);
      };
      let decorItems = (decorByHall && typeof decorByHall === 'object' && Array.isArray(decorByHall[hallKey])) ? decorByHall[hallKey] : [];
      if (!decorItems.length && hallId === 2) {
        decorItems = [
          { decor_type: 'grass-corner-1-7', x: 0, y: 0, w: 1, h: 0.48, z: 1, props_json: '{"mode":"canvas_bottom"}' },
          { decor_type: 'fountain', x: 0.62, y: 0.47, w: 0.12, h: 0.12, z: 2, props_json: '{"mode":"rel"}' },
          { decor_type: 'bar_row', x: 0.0, y: -0.02, w: 1.0, h: 0.09, z: 3, props_json: '{"mode":"rel"}' },
        ];
      }
      if (!settingsMap || (typeof settingsMap === 'object' && Object.keys(settingsMap).length === 0)) {
        showSystemModal(t('settings_unavailable'));
        return;
      }

      const items = list.map((r) => {
        const posterId = Number(r && r.table_id != null ? r.table_id : 0);
        const x = Number(r && r.table_x != null ? r.table_x : 0);
        const y = Number(r && r.table_y != null ? r.table_y : 0);
        const w = Number(r && r.table_width != null ? r.table_width : 0);
        const h = Number(r && r.table_height != null ? r.table_height : 0);
        const title = r && r.table_title != null ? r.table_title : '';
        const numRaw = r && r.table_num != null ? r.table_num : '';
        const fallbackNum = extractNum(title) || extractNum(numRaw);
        const s = (posterId && isFinite(posterId)) ? getSettings(posterId) : null;
        if (!s) return null;
        const schemeNum = s && s.scheme_num != null && String(s.scheme_num).trim() !== '' ? String(s.scheme_num).trim() : '';
        const label = s && s.display_name != null && String(s.display_name).trim() !== '' ? String(s.display_name).trim() : (schemeNum || String(numRaw || title || ('#' + String(posterId || ''))));
        const showOnCanvas = s && s.show_on_canvas != null ? !!Number(s.show_on_canvas) : true;
        const rawBookable = s && s.bookable != null ? !!Number(s.bookable) : false;
        const bookable = rawBookable;
        const cap = s && s.capacity != null ? Math.max(0, Number(s.capacity) || 0) : 0;
        return {
          posterId: isFinite(posterId) ? Math.floor(posterId) : 0,
          schemeNum,
          label,
          cap,
          bookable,
          showOnCanvas,
          shape: String(r && r.table_shape ? r.table_shape : ''),
          x: isFinite(x) ? x : 0,
          y: isFinite(y) ? y : 0,
          w: isFinite(w) ? w : 0,
          h: isFinite(h) ? h : 0,
        };
      }).filter((it) => it && it.posterId > 0);

      const visible = items.filter((it) => it.showOnCanvas);
      if (!visible.length) return;

      const canvasEl = tablesEl.closest ? tablesEl.closest('.map-canvas') : null;
      const MAP_W = canvasEl ? (canvasEl.clientWidth || 820) : 820;
      const MAP_H = canvasEl ? (canvasEl.clientHeight || 620) : 620;
      const PAD = 28;

      let minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
      visible.forEach((it) => {
        const x1 = it.x;
        const y1 = it.y;
        const x2 = it.x + Math.max(0, it.w);
        const y2 = it.y + Math.max(0, it.h);
        if (x1 < minX) minX = x1;
        if (y1 < minY) minY = y1;
        if (x2 > maxX) maxX = x2;
        if (y2 > maxY) maxY = y2;
      });
      if (!isFinite(minX) || !isFinite(minY) || !isFinite(maxX) || !isFinite(maxY)) return;
      const boxW = Math.max(1, maxX - minX);
      const boxH = Math.max(1, maxY - minY);
      const hallCfg = (hallSettingsByHall && typeof hallSettingsByHall === 'object') ? (hallSettingsByHall[hallKey] || hallSettingsByHall[String(hallId)] || null) : null;
      const rotate180 = !!(hallCfg && typeof hallCfg === 'object' && Number(hallCfg.rotate_180 || 0) === 1);
      const clamp = (v, a, b) => Math.max(a, Math.min(b, v));
      const rotBox = (wx, wy, ww, wh) => {
        const rx = (minX + minX + boxW) - (wx + ww);
        const ry = (minY + minY + boxH) - (wy + wh);
        return { x: rx, y: ry };
      };
      if (rotate180) {
        visible.forEach((it) => {
          const r = rotBox(it.x, it.y, Math.max(0, it.w), Math.max(0, it.h));
          it.x = r.x;
          it.y = r.y;
        });
      }
      const scale = Math.min((MAP_W - PAD * 2) / boxW, (MAP_H - PAD * 2) / boxH);
      const offX = PAD - (minX * scale);
      const offY = PAD - (minY * scale);

      const place = (el, wx, wy, ww, wh, z) => {
        const left = Math.round(wx * scale + offX);
        const top = Math.round(wy * scale + offY);
        const w = Math.max(1, Math.round(Math.max(0, ww) * scale));
        const h = Math.max(1, Math.round(Math.max(0, wh) * scale));
        el.style.left = left + 'px';
        el.style.top = top + 'px';
        el.style.width = w + 'px';
        el.style.height = h + 'px';
        if (z != null) el.style.zIndex = String(z);
      };

      const createDecorEl = (type) => {
        if (type === 'fountain') {
          const el = document.createElement('div');
          el.className = 'fountain';
          el.title = t('fountain_tooltip') || '';
          el.innerHTML = `
            <svg viewBox="0 0 64 64" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
              <defs>
                <linearGradient id="fWat" x1="0" y1="0" x2="0" y2="1">
                  <stop offset="0" stop-color="rgba(255,255,255,0.85)"/>
                  <stop offset="1" stop-color="rgba(90,180,255,0.10)"/>
                </linearGradient>
                <linearGradient id="fBowl" x1="0" y1="0" x2="0" y2="1">
                  <stop offset="0" stop-color="rgba(255,255,255,0.35)"/>
                  <stop offset="1" stop-color="rgba(0,0,0,0.35)"/>
                </linearGradient>
              </defs>
              <circle cx="32" cy="44" r="35" fill="rgba(35,110,180,0.20)" stroke="rgba(255,255,255,0.18)" stroke-width="1"/>
              <path d="M18 44c4-6 24-6 28 0" stroke="rgba(255,255,255,0.28)" stroke-width="2" stroke-linecap="round"/>
              <path d="M22 44c3-4 17-4 20 0" stroke="rgba(90,180,255,0.30)" stroke-width="2" stroke-linecap="round"/>
              <path class="water-fall" d="M32 18c0 10-6 12-6 20" stroke="url(#fWat)" stroke-width="3" stroke-linecap="round"/>
              <path class="water-fall" d="M32 18c0 10 6 12 6 20" stroke="url(#fWat)" stroke-width="3" stroke-linecap="round"/>
              <path class="water-fall-center" d="M32 14c0 10 0 14 0 24" stroke="rgba(255,255,255,0.78)" stroke-width="3" stroke-linecap="round"/>
              <circle cx="32" cy="14" r="3" fill="rgba(255,255,255,0.75)"/>
              <path d="M24 40h16c0 0 2 0 2 2s-2 2-2 2H24c0 0-2 0-2-2s2-2 2-2Z" fill="url(#fBowl)" stroke="rgba(255,255,255,0.16)" stroke-width="1"/>
            </svg>
            <div class="koi koi-1"></div>
            <div class="koi koi-2"></div>
          `;
          return el;
        }
        if (type === 'bar_row') {
          const el = document.createElement('div');
          el.className = 'bar-row';
          el.innerHTML = `
            <div class="station-wrap"><div class="side-station" data-i18n="stage">${esc(t('stage'))}</div></div>
            <div class="bar" data-i18n="bar">${esc(t('bar'))}</div>
            <div class="station-wrap cash"><div class="side-station" data-i18n="cashier">${esc(t('cashier'))}</div></div>
          `;
          return el;
        }
        const el = document.createElement('div');
        el.className = String(type || '');
        return el;
      };

      if (decorEl && decorItems.length) {
        decorItems.forEach((d) => {
          const typeRaw = String(d && d.decor_type ? d.decor_type : '').trim();
          const type = typeRaw.replace(/_/g, '-');
          if (!type) return;
          const propsRaw = String(d && d.props_json ? d.props_json : '').trim();
          let props = null;
          if (propsRaw) props = (() => { try { return JSON.parse(propsRaw); } catch (_) { return null; } })();
          const mode = props && typeof props === 'object' ? String(props.mode || '') : '';

          let wx = Number(d && d.x != null ? d.x : 0);
          let wy = Number(d && d.y != null ? d.y : 0);
          let ww = Number(d && d.w != null ? d.w : 0);
          let wh = Number(d && d.h != null ? d.h : 0);
          const forceGrassBottom = (hallId === 2 && type === 'grass-corner-1-7');
          const effMode = forceGrassBottom ? 'canvas_bottom' : mode;
          if (hallId === 2 && type === 'fountain') {
            const el = createDecorEl(type);
            el.id = 'fountainEl';
            decorEl.appendChild(el);
            return;
          }
          if (effMode === 'canvas_bottom') {
            if (forceGrassBottom) { wx = 0; wy = 0; ww = 1; wh = 0.581; }
            const left = Math.round((wx || 0) * MAP_W);
            const w = Math.round(Math.max(0, ww) * MAP_W);
            const h = Math.round(Math.max(0, wh) * MAP_H);
            const top = Math.round(MAP_H - h + ((wy || 0) * MAP_H));
            const el = createDecorEl(type);
            el.style.left = left + 'px';
            el.style.top = top + 'px';
            el.style.width = w + 'px';
            el.style.height = h + 'px';
            if (d && d.z != null) el.style.zIndex = String(d.z);
            decorEl.appendChild(el);
            return;
          }
          if (effMode === 'rel') {
            wx = minX + (wx * boxW);
            wy = minY + (wy * boxH);
            ww = ww * boxW;
            wh = wh * boxH;
          }
          if (type === 'fountain') {
            const size = Math.min(Math.max(1, ww), Math.max(1, wh));
            const cx = wx + ww / 2;
            const cy = wy + wh / 2;
            ww = size;
            wh = size;
            wx = cx - size / 2;
            wy = cy - size / 2;
          }
          if (rotate180) {
            const r = rotBox(wx, wy, ww, wh);
            wx = r.x;
            wy = r.y;
          }
          const el = createDecorEl(type);
          place(el, wx, wy, ww, wh, d && d.z != null ? Number(d.z) : null);
          decorEl.appendChild(el);
        });
      }

      const presentationItems = [];
      visible.forEach((it) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'table is-dyn' + (String(it.shape) === 'circle' ? ' is-circle' : '') + (it.bookable ? '' : ' disabled');
        b.dataset.bookable = it.bookable ? '1' : '0';
        b.dataset.schemeNum = String(it.schemeNum || '');
        b.dataset.cap = it.bookable ? String(it.cap || 0) : '';
        b.dataset.posterTableId = String(it.posterId);
        b.dataset.tableLabel = String(it.label || it.schemeNum || '').trim();
        const left = Math.round(it.x * scale + offX);
        const top = Math.round(it.y * scale + offY);
        const w = Math.max(34, Math.round(Math.max(0, it.w) * scale));
        const h = Math.max(28, Math.round(Math.max(0, it.h) * scale));
        b.style.left = left + 'px';
        b.style.top = top + 'px';
        b.style.width = w + 'px';
        b.style.height = h + 'px';
      b.style.setProperty('--tbl-min', String(Math.max(1, Math.round(Math.min(w, h)))) + 'px');
        const labelKey = /^room$/i.test(String(it.label || '').trim()) ? 'room' : '';
        const visibleLabel = labelKey ? t(labelKey) : it.label;
        const labelI18n = labelKey ? ' data-i18n="' + labelKey + '"' : '';
        b.innerHTML = it.bookable
          ? `<span class="table-badge"><span class="num"${labelI18n}>${esc(visibleLabel)}</span><span class="cap"></span></span>`
          : `<span class="table-badge is-center"><span class="num"${labelI18n}>${esc(visibleLabel)}</span></span>`;
        tablesEl.appendChild(b);
        presentationItems.push({ ...it, x: left, y: top, w, h, element: b });
      });

      try {
        if (window.TR3PlanPresentation) {
          window.TR3PlanPresentation.decorate({ hallId, tablesEl, decorEl, items: presentationItems, width: MAP_W, height: MAP_H, translate: t });
        }
      } catch (_) { /* Decoration must never prevent the booking UI from binding. */ }

      applyCapsToActiveTables();
      if (requestBindTables) requestBindTables();
      applyAvailabilityStyles();
    };

    const loadCinemaLayout = async () => {
      if (cinemaLayoutLoaded) return;
      if (!tablesCinema) return;
      try {
        cinemaLayoutLoading = true;
        syncCanvasToggleBusy();
        const url = apiUrl();
        url.searchParams.set('ajax', 'hall_tables');
        url.searchParams.set('spot_id', '1');
        url.searchParams.set('hall_id', '7');
        const res = await fetch(url.toString(), { headers: { 'Accept': 'application/json' } });
        const j = await res.json().catch(() => null);
        if (!res.ok || !j || !j.ok) throw new Error('tables_load_failed');
        renderHallTables(tablesCinema, decorCinema, 7, j.tables || []);
        cinemaLayoutLoaded = true;
      } catch (_) {
      } finally {
        cinemaLayoutLoading = false;
        syncCanvasToggleBusy();
      }
    };

    const loadMainLayout = async () => {
      if (mainLayoutLoaded) return;
      if (!tablesMain) return;
      try {
        mainLayoutLoading = true;
        syncCanvasToggleBusy();
        const url = apiUrl();
        url.searchParams.set('ajax', 'hall_tables');
        url.searchParams.set('spot_id', '1');
        url.searchParams.set('hall_id', '2');
        const res = await fetch(url.toString(), { headers: { 'Accept': 'application/json' } });
        const j = await res.json().catch(() => null);
        if (!res.ok || !j || !j.ok) throw new Error('tables_load_failed');
        renderHallTables(tablesMain, decorMain, 2, j.tables || []);
        mainLayoutLoaded = true;
      } catch (_) {
      } finally {
        mainLayoutLoading = false;
        syncCanvasToggleBusy();
      }
    };

    const setActiveCanvas = async (next) => {
      if (isLoading || cinemaLayoutLoading || mainLayoutLoading) return;
      const n = (next === 'cinema') ? 'cinema' : 'main';
      activeCanvas = n;
      activeHallId = n === 'cinema' ? 7 : 2;
      if (canvasMain) canvasMain.hidden = n !== 'main';
      if (canvasCinema) canvasCinema.hidden = n !== 'cinema';
      if (cinemaTabBtn) cinemaTabBtn.textContent = n === 'cinema' ? t('veranda_tables') : t('cinema_tables');
      selectedTableId = '';
      selectedTableLabel = '';
      if (n === 'cinema') await loadCinemaLayout();
      else await loadMainLayout();
      if (requestInvalidate) requestInvalidate();
      if (requestBindTables) requestBindTables();
      if (requestReload) requestReload(true);
    };

    if (cinemaTabBtn) {
      cinemaTabBtn.addEventListener('click', () => {
        if (isLoading || cinemaLayoutLoading || mainLayoutLoading) return;
        setActiveCanvas(activeCanvas === 'cinema' ? 'main' : 'cinema').catch(() => null);
      });
    }

    initDate();
    setTimeout(() => { loadMainLayout().then(() => loadFree(true)).catch(() => null); }, 0);
    const restoreFromTgState = async () => {
      const params = new URLSearchParams(location.search);
      const code = String(params.get('tg_state') || '').trim();
      if (!code) return;
      try {
        const url = apiUrl();
        url.searchParams.set('ajax', 'tg_state_get');
        url.searchParams.set('code', code);
        const res = await fetch(url.toString(), { headers: { 'Accept': 'application/json' } });
        const j = await res.json().catch(() => null);
        if (!res.ok || !j || !j.ok || !j.payload) throw new Error((j && j.error) ? j.error : t('err_generic'));
        const p = j.payload || {};
        const resDt = String(p.res_date || '').trim();
        if (resDate && resDt && /^\d{4}-\d{2}-\d{2}/.test(resDt)) {
          skipNextResDateAutoLoad = true;
          resDate.value = resDt.slice(0, 10);
          if (resDateBtn) resDateBtn.textContent = fmtCashDate(resDate.value);
          setBusyLabel(String(resDate.value || '').slice(0, 10));
          invalidateLast();
          setTimeout(() => { loadFree(true).catch(() => null); }, 0);
        }
        const tableLabel = String(p.table_label || p.table_num || '').trim();
        const posterTableIdRaw = String(p.poster_table_id || '').trim();
        const guests = Number(p.guests || 0) || 0;
        const start = String(p.start || '').trim();
        const name = String(p.name || '');
        const phone = String(p.phone || '');
        const comment = String(p.comment || '');
        const preorder = String(p.preorder || '');
        const preorderRu = String(p.preorder_ru || '');
        const tg = j.tg && typeof j.tg === 'object' ? j.tg : null;
        if (tableLabel && guests > 0 && start) {
          const fallbackEl = getTables().find((x) => (getTableLabelText(x) === tableLabel));
          const pid = posterTableIdRaw || String(fallbackEl && fallbackEl.dataset ? (fallbackEl.dataset.posterTableId || '') : '');
          selectedTableId = pid;
          selectedTableLabel = tableLabel;
          messengerLinked.whatsapp = false;
          linkedWaPhone = null;
          try { localStorage.removeItem('veranda_linked_wa'); } catch (_) {}
          messengerLinked.telegram = true;
          linkedTg = tg ? { user_id: Number(tg.user_id || 0) || 0, username: String(tg.username || ''), name: String(tg.name || '') } : null;
          
          if (linkedTg && linkedTg.user_id) {
            try { localStorage.setItem('veranda_linked_tg', JSON.stringify(linkedTg)); } catch(e) {}
          }
          
          if (!last || !freeIds || !freeIds.size) {
            await loadFree(true).catch(() => null);
          }

          openRequestForm({ tableLabel, posterTableId: pid, spotId: Number(p.spot_id || 1) || 1, hallId: Number(p.hall_id || activeHallId) || activeHallId, guests, start, name, phone, comment, preorder: preorderRu || preorder, keepFields: true, lockTelegramPhone: !!(linkedTg && linkedTg.user_id) });
          setMsgrHint('');
          syncSubmitState();
          updateReqGuestsHint().catch(() => null);
        }
        const scrollY = Math.max(0, Math.floor(Number(p.scroll_y || 0) || 0));
        if (scrollY > 0) setTimeout(() => { window.scrollTo(0, scrollY); }, 60);
      } catch (_) {
      } finally {
        const next = new URL(location.href);
        next.searchParams.delete('tg_state');
        history.replaceState(null, '', next.toString());
      }
    };
    const restoreFromWaState = async () => {
      const params = new URLSearchParams(location.search);
      const code = String(params.get('wa_state') || '').trim();
      if (!code) return;
      try {
        const url = apiUrl();
        url.searchParams.set('ajax', 'wa_state_get');
        url.searchParams.set('code', code);
        const res = await fetch(url.toString(), { headers: { 'Accept': 'application/json' } });
        const j = await res.json().catch(() => null);
        if (!res.ok || !j || !j.ok || !j.payload) throw new Error((j && j.error) ? j.error : t('err_generic'));
        const p = j.payload || {};
        const resDt = String(p.res_date || '').trim();
        if (resDate && resDt && /^\d{4}-\d{2}-\d{2}/.test(resDt)) {
          skipNextResDateAutoLoad = true;
          resDate.value = resDt.slice(0, 10);
          if (resDateBtn) resDateBtn.textContent = fmtCashDate(resDate.value);
          setBusyLabel(String(resDate.value || '').slice(0, 10));
          invalidateLast();
          setTimeout(() => { loadFree(true).catch(() => null); }, 0);
        }
        const tableLabel = String(p.table_label || p.table_num || '').trim();
        const posterTableIdRaw = String(p.poster_table_id || '').trim();
        const guests = Number(p.guests || 0) || 0;
        const start = String(p.start || '').trim();
        const name = String(p.name || '');
        const phone = String(p.phone || '');
        const comment = String(p.comment || '');
        const preorder = String(p.preorder || '');
        const preorderRu = String(p.preorder_ru || '');
        const waPhone = String(j.phone || p.whatsapp_phone || phone || '').trim();
        if (tableLabel && guests > 0 && start) {
          const fallbackEl = getTables().find((x) => (getTableLabelText(x) === tableLabel));
          const pid = posterTableIdRaw || String(fallbackEl && fallbackEl.dataset ? (fallbackEl.dataset.posterTableId || '') : '');
          selectedTableId = pid;
          selectedTableLabel = tableLabel;
          messengerLinked.telegram = false;
          linkedTg = null;
          try { localStorage.removeItem('veranda_linked_tg'); } catch (_) {}
          messengerLinked.whatsapp = true;
          linkedWaPhone = waPhone;
          if (linkedWaPhone) {
            try { localStorage.setItem('veranda_linked_wa', linkedWaPhone); } catch (_) {}
          }

          if (!last || !freeIds || !freeIds.size) {
            await loadFree(true).catch(() => null);
          }
          openRequestForm({ tableLabel, posterTableId: pid, spotId: Number(p.spot_id || 1) || 1, hallId: Number(p.hall_id || activeHallId) || activeHallId, guests, start, name, phone, comment, preorder: preorderRu || preorder, keepFields: true });
          setMsgrHint('');
          syncSubmitState();
          updateReqGuestsHint().catch(() => null);
        }
        const scrollY = Math.max(0, Math.floor(Number(p.scroll_y || 0) || 0));
        if (scrollY > 0) setTimeout(() => { window.scrollTo(0, scrollY); }, 60);
      } catch (_) {
      } finally {
        const next = new URL(location.href);
        next.searchParams.delete('wa_state');
        history.replaceState(null, '', next.toString());
      }
    };
    restoreFromWaState().catch(() => null);
    restoreFromTgState().catch(() => null);
    syncSteps();
    if (resDate) {
      resDate.addEventListener('input', () => { syncSteps(); invalidateLast(); setBusyLabel(String(resDate.value || '').slice(0, 10)); });
    }
    setOutput(t('press_ok_then_tables'));
})();
