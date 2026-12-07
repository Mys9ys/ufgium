let busyDepth = 0;
let busyShowTimer = null;

function paintBusy(on) {
  const el = $('busy');
  if (!el) return;
  el.classList.toggle('hide', !on);
  el.hidden = !on;
  el.setAttribute('aria-hidden', on ? 'false' : 'true');
  document.body.classList.toggle('is-busy', on);
}

function busyBegin(silent) {
  if (silent) return;
  busyDepth += 1;
  if (busyDepth === 1) {
    // Чуть позже, чтобы мгновенные ответы не мигали.
    busyShowTimer = setTimeout(() => {
      if (busyDepth > 0) paintBusy(true);
    }, 140);
  }
}

function busyEnd(silent) {
  if (silent) return;
  busyDepth = Math.max(0, busyDepth - 1);
  if (busyDepth === 0) {
    if (busyShowTimer) {
      clearTimeout(busyShowTimer);
      busyShowTimer = null;
    }
    paintBusy(false);
  }
}

let accountUser = null;
let setupOpen = false;

const api = (r, body, method = 'POST') => {
  // Фоновый poll state — без прелоадера; клики (POST) — с монетками.
  const silent = method === 'GET';
  busyBegin(silent);
  const opts = {
    method,
    headers: { 'Content-Type': 'application/json' },
    credentials: 'same-origin',
  };
  if (method !== 'GET') opts.body = JSON.stringify(body || {});
  let url = `/api/${r}`;
  if (method === 'GET') {
    const q = new URLSearchParams();
    if (body && typeof body === 'object') {
      Object.entries(body).forEach(([k, v]) => {
        if (v !== undefined && v !== null && v !== '') q.set(k, String(v));
      });
    }
    const qs = q.toString();
    if (qs) url += `?${qs}`;
  }
  return fetch(url, opts).then(async (res) => {
    const text = await res.text();
    let data;
    try {
      data = JSON.parse(text);
    } catch {
      const err = new Error('Сервер вернул не JSON. Обнови страницу и попробуй ещё раз.');
      err.status = res.status;
      throw err;
    }
    if (!res.ok) {
      const err = new Error(data.error || 'Ошибка');
      err.status = res.status;
      throw err;
    }
    return data;
  }).finally(() => {
    busyEnd(silent);
  });
};

const store = {
  get() {
    try { return JSON.parse(localStorage.getItem('ufgium') || 'null'); } catch { return null; }
  },
  set(s) {
    localStorage.setItem('ufgium', JSON.stringify({
      player_id: s.me.id,
      secret: s.me.secret,
      code: s.session?.code || null,
      name: s.me?.name || null,
    }));
    if (s.me?.name) {
      try { localStorage.setItem('ufgium-name', s.me.name); } catch (_) { /* ignore */ }
    }
  },
  clear() { localStorage.removeItem('ufgium'); },
  lastName() {
    try { return localStorage.getItem('ufgium-name') || ''; } catch { return ''; }
  },
};

let state = null;
let timer = null;
let clockTimer = null;
let selectedCard = null;
let pendingBetSlot = null;
let pendingBetAmount = 1;
let settleDismissed = false;
let scanStream = null;
let scanLoop = 0;
let pendingJoinCode = null;
let ledgerTab = 'all';
let communiqueCache = null;
let communiqueShownFor = null;
let communiqueLoading = false;
/** Уже показанные предупреждения таймера: `${round}:${phase}:3m` / `:1m`. */
const phaseWarnShown = new Set();
let phaseToastTimer = null;

const $ = (id) => document.getElementById(id);
const showErr = (m) => { $('err').textContent = m || ''; };

function joinUrl(code) {
  const u = new URL(location.href);
  u.search = '';
  u.hash = '';
  u.searchParams.set('join', String(code || '').toUpperCase());
  return u.toString();
}

function parseJoinFromText(text) {
  const raw = String(text || '').trim();
  try {
    const u = new URL(raw);
    const fromQuery = u.searchParams.get('join') || u.searchParams.get('code');
    if (fromQuery) return fromQuery.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 6);
  } catch (_) { /* plain code */ }
  const m = raw.toUpperCase().match(/\b([A-Z0-9]{6})\b/);
  return m ? m[1] : '';
}

function isLoopbackHost() {
  const h = location.hostname;
  return h === '127.0.0.1' || h === 'localhost' || h === '::1';
}

async function copyText(text) {
  if (navigator.clipboard?.writeText) {
    await navigator.clipboard.writeText(text);
    return;
  }
  const ta = document.createElement('textarea');
  ta.value = text;
  document.body.appendChild(ta);
  ta.select();
  document.execCommand('copy');
  ta.remove();
}

function closeInviteModal() {
  stopScan();
  $('invite-modal').classList.add('hide');
  $('qr-show-pane').classList.add('hide');
  $('qr-scan-pane').classList.add('hide');
  $('qr-scan-err').textContent = '';
  const file = $('qr-file');
  if (file) file.value = '';
}

function stopScan() {
  scanLoop += 1;
  if (scanStream) {
    scanStream.getTracks().forEach((t) => t.stop());
    scanStream = null;
  }
  const video = $('qr-video');
  if (video) {
    video.pause();
    video.srcObject = null;
  }
}

async function openQrShow(code) {
  closeInviteModal();
  $('invite-modal-title').textContent = 'QR комнаты';
  $('qr-show-pane').classList.remove('hide');
  $('invite-modal').classList.remove('hide');
  $('qr-code-label').textContent = code;
  $('qr-host-hint').textContent = isLoopbackHost()
    ? 'Сейчас адрес localhost — телефоны друзей по QR не зайдут. Открой игру по IP в Wi‑Fi (или ufgium.loc) и снова покажи QR.'
    : 'Друзья должны быть в той же сети / открывать тот же хост.';
  const url = joinUrl(code);
  const canvas = $('qr-canvas');
  if (typeof QRCode === 'undefined' || !QRCode.toCanvas) {
    throw new Error('Библиотека QR не загрузилась');
  }
  await QRCode.toCanvas(canvas, url, {
    width: 240,
    margin: 2,
    color: { dark: '#1a1408', light: '#ffffff' },
  });
}

async function openQrScan() {
  closeInviteModal();
  $('invite-modal-title').textContent = 'Сканер QR';
  $('qr-scan-pane').classList.remove('hide');
  $('invite-modal').classList.remove('hide');
  $('qr-scan-err').textContent = '';
  const video = $('qr-video');
  const myLoop = ++scanLoop;
  try {
    scanStream = await navigator.mediaDevices.getUserMedia({
      audio: false,
      video: { facingMode: { ideal: 'environment' } },
    });
    video.srcObject = scanStream;
    await video.play();
    tickScan(myLoop);
  } catch (err) {
    $('qr-scan-err').textContent = 'Камера недоступна — загрузи фото QR ниже. ' + (err.message || '');
  }
}

function tickScan(loopId) {
  if (loopId !== scanLoop) return;
  const video = $('qr-video');
  const canvas = $('qr-scan-canvas');
  if (!video || video.readyState < 2) {
    requestAnimationFrame(() => tickScan(loopId));
    return;
  }
  const w = video.videoWidth;
  const h = video.videoHeight;
  if (!w || !h) {
    requestAnimationFrame(() => tickScan(loopId));
    return;
  }
  canvas.width = w;
  canvas.height = h;
  const ctx = canvas.getContext('2d', { willReadFrequently: true });
  ctx.drawImage(video, 0, 0, w, h);
  const imageData = ctx.getImageData(0, 0, w, h);
  let code = '';
  if (typeof jsQR === 'function') {
    const result = jsQR(imageData.data, w, h, { inversionAttempts: 'dontInvert' });
    if (result?.data) code = parseJoinFromText(result.data);
  }
  if (code) {
    stopScan();
    closeInviteModal();
    onJoinCodeFound(code);
    return;
  }
  requestAnimationFrame(() => tickScan(loopId));
}

async function decodeQrFromFile(file) {
  if (!file) return;
  const bmp = await createImageBitmap(file);
  const canvas = $('qr-scan-canvas');
  canvas.width = bmp.width;
  canvas.height = bmp.height;
  const ctx = canvas.getContext('2d', { willReadFrequently: true });
  ctx.drawImage(bmp, 0, 0);
  const imageData = ctx.getImageData(0, 0, canvas.width, canvas.height);
  if (typeof jsQR !== 'function') throw new Error('Сканер QR не загрузился');
  const result = jsQR(imageData.data, canvas.width, canvas.height);
  const code = result?.data ? parseJoinFromText(result.data) : '';
  if (!code) throw new Error('QR не распознан');
  closeInviteModal();
  onJoinCodeFound(code);
}

function onJoinCodeFound(code) {
  pendingJoinCode = code;
  $('join-code').value = code;
  if ($('join-code-host')) $('join-code-host').value = code;
  showGateMode('guest');
  showErr(`Код ${code} — введи ник и жми «За стол».`);
  $('name-guest')?.focus();
}

async function doJoin(code) {
  const c = String(code || $('join-code').value || pendingJoinCode || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 6);
  if (!c) throw new Error('Нет кода комнаты');
  const name = tableName();
  if (!name) throw new Error('Как тебя звать сегодня?');
  // join умеет и первого захода, и возврат в уже идущую катку по тому же нику
  state = await api('session/join', {
    code: c,
    name,
    drink_tag: 'steklyshki',
  });
  store.set(state);
  pendingJoinCode = null;
  if (location.search.includes('join=') || location.search.includes('code=')) {
    history.replaceState({}, '', location.pathname);
  }
  showErr('');
  render();
}

function paintHubResume() {
  const box = $('hub-resume');
  const actions = $('hub-actions');
  if (!box) return;
  const auth = store.get();
  const show = !state && !!auth?.player_id && !!auth?.secret;
  box.classList.toggle('hide', !show);
  box.hidden = !show;
  if (actions) actions.classList.toggle('has-resume', show);
  if (!show) return;
  $('resume-code').textContent = auth.code || '————';
  $('resume-hint').textContent = auth.name
    ? `${auth.name} · жми кнопку — без повторного ника`
    : 'Сессия сохранена на устройстве';
}

function openSetup(mode) {
  setupOpen = true;
  showGateMode(mode === 'guest' ? 'guest' : 'host');
  render();
  if (mode === 'join') {
    $('join-code-host')?.focus();
  }
}

function closeSetup() {
  setupOpen = false;
  pendingJoinCode = null;
  if ($('join-code')) $('join-code').value = '';
  if ($('join-code-host')) $('join-code-host').value = '';
  history.replaceState({}, '', location.pathname);
  showGateMode('host');
  render();
}

function claimSeatFromParams(params) {
  const pid = Number(params.get('claim') || params.get('player_id') || 0);
  const secret = params.get('k') || params.get('secret') || '';
  const code = (params.get('join') || params.get('code') || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 6);
  const name = params.get('name') || '';
  if (!pid || !secret) return false;
  localStorage.setItem('ufgium', JSON.stringify({
    player_id: pid,
    secret,
    code: code || null,
    name: name || null,
  }));
  if (name) {
    try { localStorage.setItem('ufgium-name', name); } catch (_) { /* ignore */ }
  }
  return true;
}

function forceStartScreen() {
  store.clear();
  state = null;
  pendingJoinCode = null;
  setupOpen = false;
  closeInviteModal();
  showErr('');
  render();
}

function showGateMode(mode) {
  const host = $('gate-host');
  const guest = $('gate-guest');
  if (!host || !guest) return;
  const isGuest = mode === 'guest';
  host.classList.toggle('hide', isGuest);
  guest.classList.toggle('hide', !isGuest);
  if (isGuest && pendingJoinCode) {
    $('join-code').value = pendingJoinCode;
    $('guest-code-show').textContent = pendingJoinCode;
    $('name-guest')?.focus();
  }
}

function tableName() {
  const fromAccount = (accountUser?.display_name || '').trim();
  if ($('gate-guest') && !$('gate-guest').classList.contains('hide')) {
    return ($('name-guest')?.value || store.lastName() || fromAccount || '').trim();
  }
  return ($('name')?.value || store.lastName() || fromAccount || '').trim();
}

function seatPoint(i, n) {
  const aspect = 1.35;
  const peri = 2 * (aspect + 1);
  let d = ((i + 0.5) / n) * peri;
  let x;
  let y;
  if (d < aspect) {
    x = d / aspect;
    y = 0;
  } else if (d < aspect + 1) {
    x = 1;
    y = (d - aspect) / 1;
  } else if (d < aspect + 1 + aspect) {
    x = 1 - (d - aspect - 1) / aspect;
    y = 1;
  } else {
    x = 0;
    y = 1 - (d - aspect - 1 - aspect);
  }
  return { x, y };
}

function renderKit(me, _players, playing) {
  const coins = $('bar-coins');
  const blank = $('bar-blank');
  if (coins) {
    coins.innerHTML = playing ? barCoin(me.balance) : '';
  }
  if (blank) {
    const n = (me.vouchers || []).filter((v) => v.status === 'blank').length;
    blank.classList.toggle('hide', !playing || n < 1);
    blank.innerHTML = n ? `<b class="blank-n">${n}</b>` : '';
    blank.title = n > 1 ? `Векселя: ${n}` : 'Вексель';
  }
  const dot = $('side-dot');
  if (dot) {
    const side = me.token_ready ? me.side : 'mystery';
    dot.className = `side-dot ${side || 'mystery'}`;
    dot.classList.toggle('hide', !playing);
  }
  const teamMark = $('rail-team-id');
  if (teamMark) {
    const tid = Number(me?.team_id) || 0;
    const show = playing && tid > 0;
    teamMark.classList.toggle('hide', !show);
    teamMark.hidden = !show;
    teamMark.setAttribute('aria-hidden', show ? 'false' : 'true');
    teamMark.textContent = show ? String(tid) : '—';
    teamMark.title = show ? `Команда ${tid}` : 'Команда';
  }
}

function paintPlayRail(session, round) {
  const rail = $('play-rail');
  if (!rail) return;
  const show = session?.status === 'playing' || session?.status === 'redeem' || session?.status === 'finished';
  rail.hidden = !show;
  const badge = $('rail-round');
  if (!badge) return;
  if (round?.number) {
    badge.textContent = String(round.number);
    const maxR = round.max_rounds || session?.max_rounds || '';
    badge.title = maxR ? `Тур ${round.number}/${maxR}` : `Тур ${round.number}`;
  } else {
    badge.textContent = '—';
    badge.title = 'Тур';
  }
}

function setRailNavOn(id) {
  document.querySelectorAll('.rail-btn').forEach((b) => b.classList.toggle('on', b.id === id));
}

function seatPlateCard() {
  return $('seat-plate')?.closest('.table-card') || null;
}

function placeSeatPlateOverHead() {
  const head = $('table-head');
  const plate = $('seat-plate');
  if (!head || !plate) return;
  plate.style.top = `${head.offsetTop}px`;
  plate.style.left = `${head.offsetLeft}px`;
  plate.style.width = `${head.offsetWidth}px`;
  plate.style.height = `${Math.max(head.offsetHeight, 1)}px`;
}

function hideSeatPlate() {
  const card = seatPlateCard();
  const plate = $('seat-plate');
  if (!card || !plate) return;
  card.classList.remove('plate-on');
  plate.setAttribute('aria-hidden', 'true');
}

function showSeatPlate(p, me) {
  const card = seatPlateCard();
  const plate = $('seat-plate');
  if (!card || !plate || !p) return;
  const num = p.token_ready ? p.token : '?';
  const name = `${p.name || 'Игрок'}${p.id === me.id ? ' · ты' : ''}`;
  const bio = p.bio || (p.is_bot ? '' : 'игрок за столом');
  const gold = Number.isFinite(Number(p.balance)) ? Number(p.balance) : 0;
  $('seat-plate-num').textContent = String(num);
  $('seat-plate-name').textContent = name;
  $('seat-plate-bio').textContent = bio || '—';
  $('seat-plate-gold').textContent = `монеты ${gold}`;
  $('seat-plate-num').className = `seat-plate-num ${p.token_ready ? p.side : 'mystery'}`;
  placeSeatPlateOverHead();
  plate.setAttribute('aria-hidden', 'false');
  card.classList.add('plate-on');
}

function playerBySeatId(id) {
  return (state?.players || []).find((x) => String(x.id) === String(id));
}

function renderSeats(players, me) {
  const ring = $('seat-ring');
  if (!ring) return;
  const rows = players || [];
  const spot = state?.bot_spotlight;
  const spotId = spot?.player_id != null ? String(spot.player_id) : '';
  const spotPhase = spot?.phase || '';
  ring.innerHTML = rows.map((p, i) => {
    const { x, y } = seatPoint(i, rows.length);
    const num = p.token_ready ? p.token : '?';
    const side = p.token_ready ? p.side : 'mystery';
    const isSpot = spotId && String(p.id) === spotId;
    const spotCls = isSpot
      ? (spotPhase === 'thinking' ? ' is-turn is-thinking' : ' is-turn is-acted')
      : '';
    const bubble = isSpot && spotPhase === 'thinking'
      ? '<i class="seat-think" aria-hidden="true"><span></span><span></span><span></span></i>'
      : '';
    return `<span class="seat ${side}${p.id === me.id ? ' me' : ''}${spotCls}" style="left:${(x * 100).toFixed(2)}%;top:${(y * 100).toFixed(2)}%" tabindex="0" data-seat-id="${p.id}">${num}${bubble}</span>`;
  }).join('');
  if (ring.dataset.plateBound !== '1') {
    ring.dataset.plateBound = '1';
    ring.addEventListener('pointerover', (e) => {
      const seat = e.target.closest('.seat');
      if (!seat || !ring.contains(seat)) return;
      const p = playerBySeatId(seat.dataset.seatId);
      const self = state?.me || me;
      if (p) showSeatPlate(p, self);
    });
    ring.addEventListener('pointerout', (e) => {
      const to = e.relatedTarget;
      if (to && ring.contains(to) && to.closest?.('.seat')) return;
      hideSeatPlate();
    });
    ring.addEventListener('focusin', (e) => {
      const seat = e.target.closest('.seat');
      if (!seat) return;
      const p = playerBySeatId(seat.dataset.seatId);
      if (p && state?.me) showSeatPlate(p, state.me);
    });
    ring.addEventListener('focusout', (e) => {
      if (ring.contains(e.relatedTarget)) return;
      hideSeatPlate();
    });
  }
}

function authBody(extra = {}) {
  const a = store.get();
  return { ...extra, player_id: a.player_id, secret: a.secret };
}

async function refresh() {
  const a = store.get();
  if (!a) return;
  state = await api('state', a, 'GET');
  render();
}

function sideLabel(s) { return s === 'white' ? 'белые' : 'красные'; }

function drinkLabel(d) {
  if (d === 'blue') return 'Синие';
  if (d === 'steklyshki') return 'Стеклышки';
  return '—';
}

const RANK_SHOT_SVG = `<svg class="shot" viewBox="0 0 32 32" aria-hidden="true">
  <path class="bowl" d="M6.2 5.2h19.6L23.2 16.4c-.5 2.7-3.1 4.5-7.2 4.5s-6.7-1.8-7.2-4.5L6.2 5.2z"/>
  <path class="pour" d="M9.2 10.2h13.6l-1.2 5.1c-.35 1.7-2.2 2.9-5.6 2.9s-5.25-1.2-5.6-2.9l-1.2-5.1z"/>
  <rect class="stem" x="14.5" y="20.6" width="3" height="3.8" rx=".3"/>
  <ellipse class="foot" cx="16" cy="25.6" rx="6.4" ry="1.6"/>
</svg>`;

function rankMarksCell(p) {
  const side = p.token_ready ? (p.side || 'mystery') : 'mystery';
  const sideRu = side === 'white' ? 'Белые' : (side === 'red' ? 'Красные' : 'Метка скрыта');
  const drink = p.drink_tag === 'blue' ? 'blue' : 'steklyshki';
  const drinkRu = drink === 'blue' ? 'Синие' : 'Стеклышки';
  return `<span class="rank-marks">`
    + `<span class="side-dot ${side}" title="${esc(sideRu)}" aria-label="${esc(sideRu)}"></span>`
    + `<span class="rank-shot ${drink}" title="${esc(drinkRu)}" aria-label="${esc(drinkRu)}">${RANK_SHOT_SVG}</span>`
    + `</span>`;
}

/** Команды стола + оси: Белые/Красные, Синие/Стеклышки. Главное — траты. */
function renderTeamRanks(players, teams) {
  const squadsEl = $('rank-squads');
  const sidesEl = $('rank-sides');
  const drinksEl = $('rank-drinks');
  if (!sidesEl || !drinksEl) return;

  if (squadsEl) {
    const byId = new Map((players || []).map((p) => [p.id, p]));
    const list = [...(teams || [])].sort((a, b) => {
      if (a.status === 'active' && b.status !== 'active') return -1;
      if (b.status === 'active' && a.status !== 'active') return 1;
      return (Number(b.spend) || 0) - (Number(a.spend) || 0);
    });
    squadsEl.innerHTML = list.map((t) => {
      const members = t.members || [];
      let gold = Number(t.balance) || 0;
      let debt = Number(t.debt) || 0;
      if (!gold && !debt) {
        for (const m of members) {
          const p = byId.get(m.id) || m;
          gold += Number(p.balance) || 0;
          debt += Number(p.debt ?? m.debt) || 0;
        }
      }
      const status = t.status === 'active' ? '●' : '○';
      const statusRu = t.status === 'active' ? 'собрана' : 'набор';
      const chips = members.map((m) => {
        const p = byId.get(m.id) || m;
        const side = p.side || ((Number(p.token) % 2 === 0) ? 'white' : 'red');
        const num = p.token_ready === false ? '?' : (p.token ?? m.token ?? '?');
        const tip = `№${num} ${p.name || m.name}${t.captain_id === m.id ? ' · капитан' : ''} · ${(Number(p.balance) || 0)} мон. · долг ${(Number(p.debt ?? m.debt) || 0)}`;
        return `<span class="rank-mem ${side}" title="${esc(tip)}">${num}</span>`;
      }).join('') || '<span class="muted">—</span>';
      return `<tr>
        <td>${status} ${esc(t.name)} <span class="muted">· ${statusRu}</span></td>
        <td><div class="rank-mem-row">${chips}</div></td>
        <td><b>${Number(t.spend) || 0}</b></td>
        <td>${gold}</td>
        <td>${debt}</td>
      </tr>`;
    }).join('') || '<tr><td colspan="5" class="muted">Пока нет команд — откроется правилом набора</td></tr>';
  }

  const agg = (keyFn, labelFn, order) => {
    const map = new Map();
    for (const p of players || []) {
      const key = keyFn(p);
      if (!key) continue;
      if (!map.has(key)) {
        map.set(key, { key, label: labelFn(key), n: 0, spend: 0, gold: 0, debt: 0, top: 0, volume: 0 });
      }
      const row = map.get(key);
      row.n += 1;
      row.spend += Number(p.spend) || 0;
      row.gold += Number(p.balance) || 0;
      row.debt += Number(p.debt) || 0;
      row.top += Number(p.points_top) || 0;
      row.volume += Number(p.points_volume) || 0;
    }
    const rows = order
      ? order.map((k) => map.get(k)).filter(Boolean)
      : [...map.values()].sort((a, b) => b.spend - a.spend);
    return rows.map((r) => `
      <tr>
        <td>${esc(r.label)}</td>
        <td>${r.n}</td>
        <td><b>${r.spend}</b></td>
        <td>${r.gold}</td>
        <td>${r.debt}</td>
        <td>${r.top} / ${r.volume}</td>
      </tr>`).join('') || '<tr><td colspan="6" class="muted">Пока пусто</td></tr>';
  };

  sidesEl.innerHTML = agg(
    (p) => (p.token_ready ? p.side : null),
    (k) => (k === 'white' ? 'Белые' : 'Красные'),
    ['white', 'red']
  );
  drinksEl.innerHTML = agg(
    (p) => p.drink_tag || null,
    drinkLabel,
    ['blue', 'steklyshki']
  );
}

let rulesTab = 'base';
let lastRulesCount = 0;
let lastRulesList = [];
let lastRulesByRound = {};

function rulesSeenKey(code) {
  return `ufgium-rules-seen:${String(code || '').toUpperCase()}`;
}

function getSeenRuleIds(code) {
  try {
    const raw = JSON.parse(localStorage.getItem(rulesSeenKey(code)) || '[]');
    return new Set(Array.isArray(raw) ? raw : []);
  } catch {
    return new Set();
  }
}

function markRulesSeen(code, rules) {
  const ids = (rules || []).map((r) => r.id).filter(Boolean);
  try {
    localStorage.setItem(rulesSeenKey(code), JSON.stringify(ids));
  } catch (_) { /* ignore */ }
  paintRulesAlert(code, rules);
}

function paintRulesAlert(code, rules) {
  const alert = $('rules-alert');
  if (!alert) return;
  const cards = rules || [];
  const seen = getSeenRuleIds(code);
  const unseen = cards.some((r) => r.id && !seen.has(r.id));
  alert.classList.toggle('hide', !unseen);
  alert.hidden = !unseen;
  alert.setAttribute('aria-hidden', unseen ? 'false' : 'true');
  const title = unseen ? 'Новые правила!' : 'Правила';
  const label = unseen ? 'Правила игры — есть новые' : 'Правила игры';
  ['rules-open', 'rail-rules'].forEach((id) => {
    const btn = $(id);
    if (!btn) return;
    btn.title = title;
    btn.setAttribute('aria-label', label);
  });
}

function groupRulesByRound(rules) {
  const by = {};
  (rules || []).forEach((r) => {
    const n = Number(r.from_round) || 0;
    if (!by[n]) by[n] = [];
    by[n].push(r);
  });
  return by;
}

function newestRulesRound(byRound) {
  const keys = Object.keys(byRound).map(Number).filter((n) => n > 0).sort((a, b) => b - a);
  return keys[0] || null;
}

function renderRulesCards(rules) {
  const box = $('rules-cards');
  const tabs = $('rules-tabs');
  if (!box || !tabs) return;
  const cards = rules || [];
  lastRulesCount = cards.length;
  lastRulesList = cards;
  lastRulesByRound = groupRulesByRound(cards);

  // Свежий тур слева (4, потом 3…), стандартные — в конце.
  const rounds = Object.keys(lastRulesByRound).map(Number).filter((n) => n > 0).sort((a, b) => b - a);
  const hasRounds = rounds.length > 0;

  tabs.innerHTML = rounds.map((n) => {
    const cnt = lastRulesByRound[n].length;
    return `<button type="button" class="rules-tab" role="tab" data-rules-tab="r${n}">`
      + `Тур ${n}<span class="tab-badge">${cnt}</span></button>`;
  }).join('')
    + `<button type="button" class="rules-tab" role="tab" data-rules-tab="base">Стандартные</button>`;

  tabs.classList.toggle('hide', false);

  // Если текущий таб пропал — на самый свежий тур или базу.
  const valid = new Set([...rounds.map((n) => `r${n}`), 'base']);
  if (!valid.has(rulesTab)) {
    const newest = newestRulesRound(lastRulesByRound);
    rulesTab = newest ? `r${newest}` : 'base';
  }

  paintRulesTabs();
  paintRulesAlert(state?.session?.code, cards);
}

function paintRulesTabs() {
  const isBase = rulesTab === 'base';
  const roundMatch = /^r(\d+)$/.exec(rulesTab || '');
  const roundNum = roundMatch ? Number(roundMatch[1]) : null;
  const list = roundNum != null ? (lastRulesByRound[roundNum] || []) : [];

  document.querySelectorAll('#rules-tabs .rules-tab').forEach((b) => {
    const on = b.dataset.rulesTab === rulesTab;
    b.classList.toggle('on', on);
    b.setAttribute('aria-selected', on ? 'true' : 'false');
  });

  $('pane-rules-rounds')?.classList.toggle('hide', isBase);
  $('pane-rules-base')?.classList.toggle('hide', !isBase);

  const hint = $('rules-round-hint');
  if (hint && roundNum != null) {
    hint.textContent = `Карточки ${roundNum}-го тура. Новое сильнее старого.`;
  }

  const box = $('rules-cards');
  if (box && !isBase) {
    box.innerHTML = list.length
      ? list.map((r) =>
        `<div class="rule-card"><b>${esc(r.title)}</b><p class="muted">${esc(r.body || '')}</p></div>`
      ).join('')
      : '<p class="muted">В этом туре карточек нет.</p>';
  }
}

function formatClock(sec) {
  const s = Math.max(0, Math.floor(Number(sec) || 0));
  const m = Math.floor(s / 60);
  const r = s % 60;
  return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`;
}

function parseEndsAt(endsAt) {
  if (!endsAt) return null;
  // MySQL DATETIME без TZ — считаем локальным временем браузера / сервера.
  const t = Date.parse(String(endsAt).replace(' ', 'T'));
  return Number.isFinite(t) ? t : null;
}

function showPhaseToast(msg) {
  const el = $('phase-toast');
  if (!el) return;
  el.textContent = msg;
  el.classList.remove('hide');
  el.hidden = false;
  if (phaseToastTimer) clearTimeout(phaseToastTimer);
  phaseToastTimer = setTimeout(() => {
    el.classList.add('hide');
    el.hidden = true;
  }, 6000);
}

function paintPhaseBar(round, me, session) {
  const label = $('phase-label');
  const clock = $('phase-clock');
  const extend = $('phase-extend');
  const playing = session?.status === 'playing';
  const timed = round
    && (round.phase === 'lay' || round.phase === 'bet' || round.phase === 'settle')
    && round.ends_at;
  if (label) {
    const text = round?.phase_label
      || (round?.phase === 'lay' ? 'Выкладка карт'
        : round?.phase === 'bet' ? 'Сделки / ставки'
          : round?.phase === 'settle' ? 'Итог тура' : '');
    label.textContent = text;
    label.classList.toggle('hide', !text || !playing);
  }
  if (clock) {
    if (timed && playing) {
      const endMs = parseEndsAt(round.ends_at);
      const left = endMs != null ? Math.max(0, Math.round((endMs - Date.now()) / 1000)) : (round.seconds_left ?? 0);
      clock.textContent = formatClock(left);
      clock.classList.toggle('urgent', left > 0 && left <= 60);
      clock.classList.toggle('warn', left > 60 && left <= 180);
      clock.classList.remove('hide');
      maybePhaseWarnings(round, left);
    } else {
      clock.textContent = '—:—';
      clock.classList.add('hide');
      clock.classList.remove('urgent', 'warn');
    }
  }
  if (extend) {
    const show = !!(me?.is_host && playing && timed);
    extend.classList.toggle('hide', !show);
    extend.hidden = !show;
  }
}

function maybePhaseWarnings(round, leftSec) {
  if (!round || (round.phase !== 'lay' && round.phase !== 'bet' && round.phase !== 'settle')) return;
  const keyBase = `${round.number}:${round.phase}`;
  const label = round.phase_label
    || (round.phase === 'lay' ? 'выкладки' : round.phase === 'bet' ? 'ставок' : 'итога');
  // Все этапы ≥5 мин — предупреждения на 3 мин и на 1 мин.
  if (leftSec <= 180 && leftSec > 60) {
    const k = `${keyBase}:3m`;
    if (!phaseWarnShown.has(k)) {
      phaseWarnShown.add(k);
      showPhaseToast(`Осталось 3 минуты до конца этапа «${label}»`);
    }
  }
  if (leftSec <= 60 && leftSec > 0) {
    const k = `${keyBase}:1m`;
    if (!phaseWarnShown.has(k)) {
      phaseWarnShown.add(k);
      showPhaseToast(`Осталась 1 минута до конца этапа «${label}»`);
    }
  }
}

function tickPhaseClock() {
  if (!state?.round || state.session?.status !== 'playing') return;
  paintPhaseBar(state.round, state.me, state.session);
}

function openRules() {
  const newest = newestRulesRound(lastRulesByRound);
  rulesTab = newest ? `r${newest}` : 'base';
  paintRulesTabs();
  if (state?.session?.code) {
    markRulesSeen(state.session.code, lastRulesList);
  }
  $('rules-modal')?.classList.remove('hide');
}

function closeRules() {
  $('rules-modal')?.classList.add('hide');
}

let rankTab = 'people';

function paintRankTabs() {
  const show = rankTab === 'teams' ? 'teams' : 'people';
  rankTab = show;
  document.querySelectorAll('#rank-tabs .rules-tab').forEach((b) => {
    const on = b.dataset.rankTab === show;
    b.classList.toggle('on', on);
    b.setAttribute('aria-selected', on ? 'true' : 'false');
  });
  const people = $('pane-rank-people');
  const teams = $('pane-rank-teams');
  if (people) {
    people.classList.toggle('hide', show !== 'people');
    people.hidden = show !== 'people';
  }
  if (teams) {
    teams.classList.toggle('hide', show !== 'teams');
    teams.hidden = show !== 'teams';
  }
}

function openRank() {
  paintRankTabs();
  $('rank-modal')?.classList.remove('hide');
}

function closeRank() {
  $('rank-modal')?.classList.add('hide');
}

function fmtRub(n) {
  return `${Number(n || 0).toLocaleString('ru-RU')} ₽`;
}

function paintCommunique(report) {
  const body = $('communique-body');
  const lead = $('communique-lead');
  if (!body || !report) return;
  const m = report.meta || {};
  const b = report.bank || {};
  const s = report.spending || {};
  const h = report.highlights || {};
  if (lead) {
    lead.textContent = `Катка ${m.code || ''} · ${m.rounds_played || '?'} туров · колода ${m.pack_id || '—'}. Ниже — банк, долги, команды и траты.`;
  }
  const hit = (label, val) => (val ? `<div>${label}: <b>${esc(val)}</b></div>` : '');
  const hits = [
    hit('Самый активный игрок', h.most_active_player
      ? `№${h.most_active_player.token} ${h.most_active_player.name} · ${h.most_active_player.spend} зол.`
      : ''),
    hit('Самая активная команда', h.most_active_team
      ? `${h.most_active_team.name} · ${h.most_active_team.spend} зол.`
      : ''),
    hit('Сторона', h.most_active_side
      ? `${h.most_active_side.label} · ${h.most_active_side.spend} зол.`
      : ''),
    hit('Департамент', h.most_active_clan
      ? `${h.most_active_clan.label} · ${h.most_active_clan.spend} зол.`
      : ''),
  ].filter(Boolean).join('');

  const sideRows = (report.sides || []).map((row) =>
    `<tr><td>${esc(row.label)}</td><td>${row.players}</td><td>${row.spend}</td><td>${row.balance}</td>`
    + `<td>${row.debt}</td><td class="communique-rub">${fmtRub(row.debt_rub)}</td><td>${row.points}</td></tr>`
  ).join('');
  const clanRows = (report.clans || []).map((row) =>
    `<tr><td>${esc(row.label)}</td><td>${row.players}</td><td>${row.spend}</td><td>${row.balance}</td>`
    + `<td>${row.debt}</td><td class="communique-rub">${fmtRub(row.debt_rub)}</td><td>${row.points}</td></tr>`
  ).join('');
  const teamRows = (report.teams || []).map((t) => {
    const comp = (t.members || []).map((x) => `№${x.token} ${x.name}`).join(', ');
    return `<tr><td>${esc(t.name)}<div class="muted" style="font-size:11px">${esc(t.status)}</div></td>`
      + `<td>${esc(comp)}</td><td>${t.spend}</td><td>${t.balance}</td>`
      + `<td>${t.debt}</td><td class="communique-rub">${fmtRub(t.debt_rub)}</td><td>${t.points}</td></tr>`;
  }).join('');
  const playerRows = (report.players || []).slice(0, 16).map((p) => {
    const clan = p.drink === 'blue' ? 'Синие' : 'Стеклышки';
    const side = p.side === 'white' ? 'Бел' : 'Крас';
    return `<tr><td>${p.rank}</td><td>${p.token}</td><td>${esc(p.name)}${p.is_bot ? ' · бот' : ''}</td>`
      + `<td>${side}</td><td>${clan}</td><td>${p.spend}</td><td>${p.balance}</td>`
      + `<td>${p.debt}</td><td class="communique-rub">${fmtRub(p.debt_rub)}</td><td>${p.points}</td></tr>`;
  }).join('');

  const d = b.deposits || {};
  body.innerHTML = `
    <div class="communique-hits">${hits || '<div class="muted">Пока без хитов</div>'}</div>
    <section class="communique-sec">
      <h3>Банк</h3>
      <ul>
        <li>Занято по векселям (net): <b>${b.loaned_net ?? 0}</b> зол. (${b.loaned_ops ?? 0} оп.)</li>
        <li>Долг непогашенный: <b>${b.outstanding_debt ?? 0}</b> зол. ≈ <span class="communique-rub">${fmtRub(b.outstanding_rub)}</span></li>
        <li class="muted">${esc(b.note_rub || '')}</li>
        <li>Векселя у банка: куплено ${b.vouchers_bought_bank?.count ?? 0} / продано ${b.vouchers_sold_bank?.count ?? 0}</li>
        <li>Векселя с рук (P2P): ${b.vouchers_bought_p2p?.count ?? 0} шт. · ${b.vouchers_bought_p2p?.amount ?? 0} зол.</li>
        <li>Вклады 5→6: ${d.units ?? 0} ед. (${d.gold_in ?? 0} зол. внутрь, выплат ${d.gold_out ?? 0})</li>
      </ul>
    </section>
    <section class="communique-sec">
      <h3>Траты</h3>
      <ul>
        <li>Ставки (net): <b>${s.bets_net ?? 0}</b> зол.</li>
        <li>Векселя у банка: ${s.vouchers_bank ?? 0} · P2P: ${s.vouchers_p2p ?? 0}</li>
        <li>Карты: банк ${s.cards_bank ?? 0} · руки ${s.cards_p2p ?? 0}</li>
        <li>Взносы команд: ${s.team_fees ?? 0} · выплаты с куч: ${s.payouts_to_owners ?? 0}</li>
      </ul>
    </section>
    <section class="communique-sec">
      <h3>Белые / Красные</h3>
      <table class="communique-table"><thead><tr>
        <th>Сторона</th><th>Игр.</th><th>Траты</th><th>Монеты</th><th>Долг</th><th>₽</th><th>Баллы</th>
      </tr></thead><tbody>${sideRows}</tbody></table>
    </section>
    <section class="communique-sec">
      <h3>Синие / Стеклышки</h3>
      <table class="communique-table"><thead><tr>
        <th>Клан</th><th>Игр.</th><th>Траты</th><th>Монеты</th><th>Долг</th><th>₽</th><th>Баллы</th>
      </tr></thead><tbody>${clanRows}</tbody></table>
    </section>
    <section class="communique-sec">
      <h3>Команды (до 3)</h3>
      <table class="communique-table"><thead><tr>
        <th>Команда</th><th>Состав</th><th>Траты</th><th>Монеты</th><th>Долг</th><th>₽</th><th>Баллы</th>
      </tr></thead><tbody>${teamRows || '<tr><td colspan="7" class="muted">Нет команд</td></tr>'}</tbody></table>
    </section>
    <section class="communique-sec">
      <h3>Личный топ</h3>
      <table class="communique-table"><thead><tr>
        <th>#</th><th>№</th><th>Имя</th><th>Ст.</th><th>Клан</th><th>Траты</th><th>Монеты</th><th>Долг</th><th>₽</th><th>Баллы</th>
      </tr></thead><tbody>${playerRows}</tbody></table>
    </section>`;
}

function downloadText(filename, text, mime) {
  const blob = new Blob([text], { type: mime || 'text/plain;charset=utf-8' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  setTimeout(() => {
    URL.revokeObjectURL(a.href);
    a.remove();
  }, 500);
}

async function loadCommunique(force = false) {
  if (!state?.me) return null;
  const code = state.session?.code || '';
  if (!force && communiqueCache && communiqueShownFor === code) {
    return communiqueCache;
  }
  const data = await api('session/communique', authBody());
  communiqueCache = data;
  communiqueShownFor = code;
  return data;
}

async function openCommunique(force = false) {
  try {
    showErr('');
    const data = await loadCommunique(force);
    paintCommunique(data.communique);
    $('communique-modal')?.classList.remove('hide');
  } catch (err) {
    showErr(err.message || 'Не удалось собрать коммюнике');
  }
}

function closeCommunique() {
  $('communique-modal')?.classList.add('hide');
}

async function maybeShowCommunique() {
  if (!state?.session || state.session.status !== 'redeem') return;
  const code = state.session.code || '';
  if (communiqueLoading) return;
  if (sessionStorage.getItem(`ufgium-communique-seen-${code}`) === '1') return;
  communiqueLoading = true;
  try {
    await openCommunique(false);
    try { sessionStorage.setItem(`ufgium-communique-seen-${code}`, '1'); } catch (_) { /* ignore */ }
  } finally {
    communiqueLoading = false;
  }
}

function openTeamModal() {
  paintTeamModal();
  $('team-modal')?.classList.remove('hide');
}

function closeTeamModal() {
  $('team-modal')?.classList.add('hide');
}

function openNotice(title, text) {
  const t = $('notice-title');
  const b = $('notice-text');
  if (t) t.textContent = title || 'Нельзя';
  if (b) b.textContent = text || '';
  $('notice-modal')?.classList.remove('hide');
}

function closeNotice() {
  $('notice-modal')?.classList.add('hide');
}

/** После пополнения снова принять приглашение в эту команду. */
let pendingAcceptTeamId = null;

function blankVoucherCount(me) {
  return (me?.vouchers || []).filter((v) => v.status === 'blank').length;
}

function paintDepositsBlock(me, show) {
  const box = $('econ-deposits');
  const list = $('deposit-list');
  if (!box || !list) return;
  const units = Number(me?.deposited) || 0;
  const active = show && units > 0;
  box.classList.toggle('hide', !active);
  if (!active) {
    list.innerHTML = '';
    return;
  }
  const inAmt = 5 * units;
  const outAmt = 6 * units;
  list.innerHTML = `<div class="deposit-item">`
    + `<span class="deposit-item-blank" aria-hidden="true"></span>`
    + `<span class="deposit-item-body">`
    + `<span class="deposit-item-name">Вклад в банке${units > 1 ? ` · ${units}` : ''}</span>`
    + `<span class="muted" style="font-size:12px">положено ${inAmt} · в конце катки вернётся ${outAmt}</span>`
    + `</span>`
    + `</div>`;
}

function paintRedeemBlock(me, show) {
  const box = $('econ-redeem');
  const list = $('redeem-list');
  const empty = $('redeem-empty');
  if (!box || !list) return;
  box.classList.toggle('hide', !show);
  const used = (me?.vouchers || []).filter((v) => v.status === 'used' && Number(v.loaned_amount) > 0);
  const bal = Number(me?.balance) || 0;
  if (empty) empty.classList.toggle('hide', used.length > 0);
  list.innerHTML = used.map((v) => {
    const need = Number(v.loaned_amount) || 0;
    const can = bal >= need;
    return `<button type="button" class="redeem-voucher${can ? '' : ' is-spent'}" data-redeem-voucher="${v.id}" ${can ? '' : 'disabled'} title="${can ? `Погасить ${need}` : `Нужно ${need} монет`}">`
      + `<span class="redeem-voucher-blank" aria-hidden="true"></span>`
      + `<span class="redeem-voucher-body">`
      + `<span class="redeem-voucher-name">Вексель</span>`
      + `<span class="redeem-voucher-debt">${barCoin(need)}</span>`
      + `</span>`
      + `<span class="redeem-voucher-act">${can ? 'Погасить' : 'Мало монет'}</span>`
      + `</button>`;
  }).join('');
}

function openTopUpForTeam(teamId) {
  pendingAcceptTeamId = teamId;
  const me = state?.me;
  const flags = state?.flags;
  const bal = Number(me?.balance) || 0;
  const blanks = blankVoucherCount(me);
  const loanOk = !!(flags?.loan_bank) && blanks > 0 && !me?.loans_this_round;
  const text = $('topup-text');
  if (text) {
    text.textContent = loanOk
      ? `Чтобы войти, нужна 1 монетка (спишется при завершении набора). У тебя ${bal}. Можно занять по векселю.`
      : blanks > 0 && !flags?.loan_bank
        ? `Нужна 1 монетка. У тебя ${bal}. Займ по векселю сейчас закрыт правилом — заработай монету (ставки, продажа) и нажми «Войти» снова.`
        : blanks === 0 && bal < 1
          ? `Нужна 1 монетка. У тебя ${bal} и нет векселя. Заработай монету или дождись возможности купить вексель.`
          : `Нужна 1 монетка. У тебя ${bal}. Займи по векселю или заработай — потом снова «Войти».`;
  }
  const loanBtn = $('topup-loan');
  const vouchBtn = $('topup-voucher');
  loanBtn?.classList.toggle('hide', !loanOk);
  // Купить вексель при 0 монет бесполезно; показываем только если есть ≥1 и нет векселя
  vouchBtn?.classList.toggle('hide', !(blanks === 0 && bal >= 1 && flags?.loan_bank !== false));
  $('topup-modal')?.classList.remove('hide');
}

function closeTopUp() {
  $('topup-modal')?.classList.add('hide');
}

async function tryAcceptPendingTeam() {
  if (!pendingAcceptTeamId) return;
  if ((Number(state?.me?.balance) || 0) < 1) return;
  const tid = pendingAcceptTeamId;
  pendingAcceptTeamId = null;
  state = await api('team/accept', authBody({ team_id: tid }));
  render();
}

function myTeam(me, teams) {
  if (!me?.team_id) return null;
  return (teams || []).find((t) => t.id === me.team_id) || null;
}

/** Кого зовём, когда набор уже из двоих — сначала выбрать кого выкинуть. */
let pendingTeamInviteId = null;

function paintTeamModal() {
  if (!$('team-modal') || !state) return;
  const { me, players, teams, flags } = state;
  if (!flags?.teams) return;

  const team = myTeam(me, teams);
  const isCaptain = !!(team && team.captain_id === me.id);
  const createPane = $('team-create-pane');
  const roster = $('team-roster');
  const freeLabel = $('team-free-label');
  const grid = $('team-free-grid');
  const hint = $('team-modal-hint');
  const title = $('team-modal-title');
  const finalizePane = $('team-finalize-pane');
  const replacePane = $('team-replace-pane');

  createPane?.classList.toggle('hide', !!me.team_id);
  const bal = Number(me.balance) || 0;
  const createBtn = $('team-create-btn');
  if (createBtn) {
    createBtn.classList.remove('is-struck');
    createBtn.disabled = false;
    createBtn.title = '';
  }
  const costEl = $('team-create-cost');
  if (costEl) {
    costEl.textContent = me.team_id
      ? ''
      : 'Набор бесплатный. Максимум трое. Завершить можно и вдвоём / в одиночку — 2 монетки с капитана, по 1 с участников.';
  }
  if (title) {
    title.textContent = team
      ? (team.status === 'active' ? `Команда «${team.name}»` : `Набор · «${team.name}»`)
      : 'Создать команду';
  }
  if (hint) {
    hint.textContent = me.team_id
      ? (isCaptain
        ? (team.status === 'forming'
          ? 'Плюс — пригласить (до 2). Крестик — выкинуть. Полный набор — плюс спросит, кого заменить. Завершить можно в любой момент за 2 монетки.'
          : 'Команда собрана.')
        : 'Ты уже в команде. Капитан набирает остальных.')
      : 'Укажи имя и начни набор — можно одному или добрать до троих.';
  }

  // members = все с team_id (капитан + принявшие)
  const nonCap = (team?.members || []).filter((m) => m.id !== team?.captain_id);
  const acceptedCount = nonCap.length;
  const rosterFull = isCaptain && team?.status === 'forming' && acceptedCount >= 2;

  if (roster) {
    if (team) {
      roster.classList.remove('hide');
      const members = team.members || [];
      roster.innerHTML = members.map((m) => {
        const full = (players || []).find((p) => p.id === m.id) || m;
        const side = full.side || ((Number(full.token) % 2 === 0) ? 'white' : 'red');
        const cap = team.captain_id === m.id;
        const gold = Number(full.balance);
        const broke = !cap && team.status === 'forming' && Number.isFinite(gold) && gold < 1;
        const kick = isCaptain && team.status === 'forming' && !cap
          ? `<button type="button" class="team-roster-kick" data-team-kick="${m.id}" title="Выкинуть" aria-label="Выкинуть">×</button>`
          : '';
        return `<div class="team-roster-chip${broke ? ' is-broke' : ''}" title="${esc(full.name || m.name)}${broke ? ' · нет 1 монетки на взнос' : ''}">`
          + `<span class="token ${side}">${full.token ?? '?'}</span>`
          + `<div class="team-roster-meta"><strong>${esc(full.name || m.name)}</strong>`
          + `<span>${cap ? 'капитан' : (broke ? 'нет 1 монетки' : 'участник')}</span></div>`
          + kick
          + `</div>`;
      }).join('');
    } else {
      roster.classList.add('hide');
      roster.innerHTML = '';
    }
  }

  if (replacePane) {
    const showReplace = !!(pendingTeamInviteId && rosterFull);
    replacePane.classList.toggle('hide', !showReplace);
    if (showReplace) {
      const target = (players || []).find((p) => p.id === pendingTeamInviteId);
      const h = $('team-replace-hint');
      if (h) {
        h.textContent = target
          ? `Взять №${target.token} ${target.name} — кого выкинуть?`
          : 'Кого выкинуть ради нового?';
      }
      const row = $('team-replace-row');
      if (row) {
        row.innerHTML = nonCap.map((m) => {
          const full = (players || []).find((p) => p.id === m.id) || m;
          const side = full.side || ((Number(full.token) % 2 === 0) ? 'white' : 'red');
          return `<button type="button" class="team-replace-chip" data-team-replace="${m.id}" title="${esc(full.name)}">`
            + `<span class="token ${side}">${full.token ?? '?'}</span>`
            + `<span>выкинуть</span></button>`;
        }).join('')
          + `<button type="button" class="ghost" data-team-replace-cancel="1">Отмена</button>`;
      }
    }
  }

  if (finalizePane) {
    const ready = !!(isCaptain && team?.status === 'forming');
    finalizePane.classList.toggle('hide', !ready);
    const finBtn = $('team-finalize-btn');
    const finCost = $('team-finalize-cost');
    if (finBtn) {
      const broke = bal < 2;
      finBtn.classList.toggle('is-struck', broke);
      finBtn.disabled = broke;
      finBtn.title = broke ? 'Нужно 2 монетки у капитана' : '';
    }
    if (finCost) {
      const sizeHint = acceptedCount === 0
        ? 'сейчас один (капитан)'
        : (acceptedCount === 1 ? 'сейчас двое' : 'сейчас трое');
      finCost.textContent = ready
        ? (bal >= 2
          ? `У тебя ${bal} · ${sizeHint}. Спишется 2 с тебя`
            + (acceptedCount > 0 ? `, по 1 с каждого участника (${acceptedCount}).` : '.')
          : `У тебя ${bal} · нужно 2 монетки. Займи по векселю.`)
        : '';
    }
  }

  const outById = new Map();
  for (const o of me.team_invites_out || []) {
    if (o.player_id) outById.set(o.player_id, o.status);
    else {
      const match = (players || []).find((p) => p.token === o.token && p.name === o.name);
      if (match) outById.set(match.id, o.status);
    }
  }

  const free = (players || []).filter((p) => p.id !== me.id && !p.team_id);
  freeLabel?.classList.toggle('hide', !me.team_id);
  if (freeLabel && me.team_id) {
    freeLabel.textContent = isCaptain
      ? (rosterFull
        ? `Свободные · ${free.length} · плюс = заменить кого-то`
        : `Свободные · ${free.length} · плюс = пригласить`)
      : `Свободные · ${free.length}`;
  }

  if (!grid) return;
  if (!free.length) {
    grid.innerHTML = '<div class="muted">Свободных игроков нет — все уже в командах.</div>';
    return;
  }

  grid.innerHTML = free.map((p) => {
    const side = p.token_ready ? (p.side || 'mystery') : 'mystery';
    const num = p.token_ready ? p.token : '?';
    const status = outById.get(p.id);
    const role = p.bot_archetype || (p.is_bot ? 'бот' : 'игрок');
    const canInvite = !!me.team_id && isCaptain && team?.status === 'forming'
      && status !== 'accepted' && status !== 'pending';
    const statusRu = { pending: 'ждёт', accepted: 'принял', declined: 'отказал' };
    const statusHtml = status
      ? `<div class="team-pick-status ${status}">${statusRu[status] || status}</div>`
      : `<div class="team-pick-status"></div>`;
    const plusOn = pendingTeamInviteId === p.id ? ' on' : '';
    const plus = (me.team_id && isCaptain && team?.status === 'forming')
      ? `<button type="button" class="team-pick-plus${plusOn}" data-team-invite="${p.id}" ${canInvite ? '' : 'disabled'} title="${rosterFull ? 'Заменить кого-то' : 'Пригласить'}" aria-label="Пригласить №${num}">+</button>`
      : '';
    const bio = p.bio ? esc(p.bio) : '';
    return `<div class="team-pick" data-team-pick="${p.id}">`
      + `<div class="team-pick-avatar-wrap">`
      + `<button type="button" class="team-pick-info" data-team-info="${p.id}" aria-label="Кто это">i</button>`
      + `<div class="team-pick-balloon"><strong>№${num} ${esc(p.name)}</strong>`
      + `<span>${esc(role)}${bio ? ' · ' + bio : ''}</span></div>`
      + `<span class="team-pick-avatar ${side}">${num}</span>`
      + plus
      + `</div>`
      + statusHtml
      + `</div>`;
  }).join('');
}

const PACK_NAMES = {
  'ink-yard': 'Чернильный Ярд',
  'blue-dossier': 'Синее досье',
  'balcony-tales': 'Балконные сказки',
};

const PACK_FAN = {
  'ink-yard': ['16', '02', '01'],
  'blue-dossier': ['01', '02', '04'],
  'balcony-tales': ['04', '01', '02'],
};

function paintPackFan() {
  const fan = $('pack-fan');
  const pack = $('pack');
  if (!fan || !pack) return;
  const cards = PACK_FAN[pack.value] || PACK_FAN['ink-yard'];
  const html = cards.map((n) => `<img src="/assets/packs/${esc(pack.value)}/${n}.jpg" alt="">`).join('');
  fan.innerHTML = html;
  const peek = $('pack-peek-cards');
  if (peek) peek.innerHTML = html;
  const name = $('pack-peek-name');
  if (name) name.textContent = PACK_NAMES[pack.value] || '';
}

function togglePackPeek() {
  const peek = $('pack-peek');
  const fan = $('pack-fan');
  if (!peek || !fan) return;
  const open = peek.hidden;
  peek.hidden = !open;
  fan.classList.toggle('open', open);
  fan.setAttribute('aria-expanded', open ? 'true' : 'false');
}

function closePackPeek() {
  const peek = $('pack-peek');
  if (!peek || peek.hidden) return;
  peek.hidden = true;
  $('pack-fan')?.classList.remove('open');
  $('pack-fan')?.setAttribute('aria-expanded', 'false');
}

function esc(s) {
  return String(s ?? '').replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
  }[c]));
}

const LOUPE = '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><circle cx="10" cy="10" r="6.2" fill="none" stroke="currentColor" stroke-width="2"/><path d="M14.8 14.8L20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>';

function cardArt(c, overlayHtml = '') {
  if (!c?.image) return overlayHtml ? `<div class="art no-img">${overlayHtml}</div>` : '';
  return `<div class="art"><img src="${esc(c.image)}" alt="" loading="lazy">${overlayHtml}</div>`;
}

function isMyTeamMate(teamId) {
  const mine = Number(state?.me?.team_id) || 0;
  return mine > 0 && Number(teamId) === mine;
}

function ownerMark(slot) {
  const token = slot?.owner_token;
  if (!token) return '<span class="card-owner mystery" title="Пока не видно, чья карта">?</span>';
  const side = token % 2 === 0 ? 'white' : 'red';
  const name = slot.owner_name ? ` ${esc(slot.owner_name)}` : '';
  const mate = isMyTeamMate(slot.owner_team_id);
  const pip = mate ? '<i class="team-pip" aria-hidden="true">★</i>' : '';
  return `<span class="card-owner ${side}${mate ? ' is-mate' : ''}" title="№${token}${name}${mate ? ' · ★' : ''}">${token}${pip}</span>`;
}

function loupeButton(src) {
  if (!src) return '';
  return `<button type="button" class="card-loupe" data-zoom="${esc(src)}" aria-label="Открыть карту">${LOUPE}</button>`;
}

function openCardZoom(src, from) {
  const frame = $('card-zoom-frame');
  if (!src || !frame) return;
  frame.querySelectorAll('.card-owner, .bet-layer').forEach((n) => n.remove());
  $('card-zoom-img').src = src;
  const card = from?.closest?.('.stand-card, .slot, .art');
  const owner = card?.querySelector('.card-owner');
  const bets = card?.querySelector('.bet-layer');
  if (owner) frame.appendChild(owner.cloneNode(true));
  if (bets) frame.appendChild(bets.cloneNode(true));
  $('card-modal').classList.remove('hide');
}

function closeCardZoom() {
  $('card-modal')?.classList.add('hide');
  $('card-zoom-frame')?.querySelectorAll('.card-owner, .bet-layer').forEach((n) => n.remove());
  if ($('card-zoom-img')) $('card-zoom-img').removeAttribute('src');
}

const LEDGER_TABS = [
  { id: 'all', label: 'Все' },
  { id: 'bank', label: 'Банк' },
  { id: 'voucher', label: 'Векселя' },
  { id: 'bets', label: 'Ставки' },
  { id: 'team', label: 'Команды' },
  { id: 'p2p', label: 'Между собой' },
];

const LEDGER_TAB_TYPES = {
  bank: ['loan_bank', 'buy_card_bank', 'deposit_bank', 'deposit_payout'],
  voucher: [
    'buy_voucher_bank', 'sell_voucher_bank', 'loan_bank', 'redeem_voucher',
    'list_voucher_auction', 'buy_voucher_auction', 'buy_voucher_p2p', 'cancel_voucher_auction',
  ],
  bets: ['bet', 'bet_cancel', 'payout'],
  team: ['team_draft', 'team_fee'],
  p2p: [
    'buy_card_p2p', 'buy_card_auction', 'list_card_auction', 'cancel_card_auction',
    'loan_p2p', 'repay_p2p',
  ],
};

function ledgerKind(type) {
  if (LEDGER_TAB_TYPES.voucher.includes(type) && type !== 'loan_bank') return 'voucher';
  if (type === 'loan_bank') return 'bank';
  if (LEDGER_TAB_TYPES.bank.includes(type)) return 'bank';
  if (LEDGER_TAB_TYPES.bets.includes(type)) return 'bets';
  if (LEDGER_TAB_TYPES.team.includes(type)) return 'team';
  if (LEDGER_TAB_TYPES.p2p.includes(type)) return 'p2p';
  return 'other';
}

function ledgerTime(raw) {
  const s = String(raw || '');
  const m = s.match(/(\d{2}):(\d{2})(?::\d{2})?$/);
  return m ? `${m[1]}:${m[2]}` : s.slice(11, 16) || '';
}

function ledgerCoins(n) {
  const a = Math.abs(Number(n) || 0);
  if (a === 0) return '0';
  const mod10 = a % 10;
  const mod100 = a % 100;
  let word = 'монеток';
  if (mod100 < 11 || mod100 > 14) {
    if (mod10 === 1) word = 'монетку';
    else if (mod10 >= 2 && mod10 <= 4) word = 'монетки';
  }
  return `${a} ${word}`;
}

function ledgerAction(t, players) {
  const type = String(t.type || '');
  const amt = Number(t.amount) || 0;
  const meta = String(t.meta || '');
  const coins = ledgerCoins(amt);
  switch (type) {
    case 'bet': {
      const slot = (meta.match(/slot\s+(\d+)/i) || [])[1];
      return slot ? `поставил ${coins} на слот ${slot}` : `поставил ${coins}`;
    }
    case 'bet_cancel':
      return `снял ставку ${coins}`;
    case 'loan_bank':
      return `взял в банке ${coins} по векселю`;
    case 'buy_voucher_bank':
      return `купил вексель за ${coins}`;
    case 'sell_voucher_bank':
      return `продал вексель в банк · ${coins}`;
    case 'redeem_voucher':
      return `погасил вексель на ${coins}`;
    case 'buy_card_bank':
      return `купил карту в банке за ${coins}`;
    case 'buy_card_p2p': {
      const from = (meta.match(/from\s+(\d+)/i) || [])[1];
      const seller = (players || []).find((x) => Number(x.id) === Number(from));
      const sellerLabel = seller
        ? `№${seller.token} ${seller.name}`
        : (from ? `игрока #${from}` : 'игрока');
      return `купил карту у ${sellerLabel} за ${coins}`;
    }
    case 'list_card_auction':
      return `выставил карту на аукцион · ${coins}`;
    case 'buy_card_auction': {
      const from = (meta.match(/from\s+(\d+)/i) || [])[1];
      const seller = (players || []).find((x) => Number(x.id) === Number(from));
      const sellerLabel = seller
        ? `№${seller.token} ${seller.name}`
        : (from ? `игрока #${from}` : 'игрока');
      const when = (meta.match(/listed_T(\d+)\s+bought_T(\d+)/i) || []);
      const turn = when[1] && when[2] ? ` · Т${when[1]}→Т${when[2]}` : '';
      return `купил карту с аукциона у ${sellerLabel} за ${coins}${turn}`;
    }
    case 'cancel_card_auction':
      return 'забрал карту с аукциона';
    case 'list_voucher_auction':
      return `выставил вексель на аукцион · ${coins}`;
    case 'buy_voucher_auction':
    case 'buy_voucher_p2p': {
      const from = (meta.match(/from\s+(\d+)/i) || [])[1];
      const seller = (players || []).find((x) => Number(x.id) === Number(from));
      const sellerLabel = seller
        ? `№${seller.token} ${seller.name}`
        : (from ? `игрока #${from}` : 'игрока');
      const when = (meta.match(/listed_T(\d+)\s+bought_T(\d+)/i) || []);
      const turn = when[1] && when[2] ? ` · Т${when[1]}→Т${when[2]}` : '';
      return `купил вексель с аукциона у ${sellerLabel} за ${coins}${turn}`;
    }
    case 'cancel_voucher_auction':
      return 'забрал вексель с аукциона';
    case 'loan_p2p': {
      const to = (meta.match(/to\s+(\d+)/i) || [])[1];
      const debtor = (players || []).find((x) => Number(x.id) === Number(to));
      const label = debtor ? `№${debtor.token} ${debtor.name}` : (to ? `игроку #${to}` : 'игроку');
      return `дал в долг ${coins} → ${label}`;
    }
    case 'repay_p2p': {
      const to = (meta.match(/to\s+(\d+)/i) || [])[1];
      const lender = (players || []).find((x) => Number(x.id) === Number(to));
      const label = lender ? `№${lender.token} ${lender.name}` : (to ? `игроку #${to}` : 'кредитору');
      return `вернул долг ${coins} → ${label}`;
    }
    case 'deposit_bank':
      return `положил вклад ${coins}`;
    case 'deposit_payout':
      return `получил вклад обратно · ${coins}`;
    case 'team_draft':
      return meta ? `открыл набор «${meta}»` : 'открыл набор команды';
    case 'team_fee':
      if (/капитан/i.test(meta)) {
        const name = meta.replace(/^капитан\s*·\s*/i, '').trim();
        return name ? `оплатил капитанский взнос ${coins} · «${name}»` : `оплатил капитанский взнос ${coins}`;
      }
      return `оплатил взнос в команду ${coins}`;
    case 'payout': {
      const slot = (meta.match(/slot\s+(\d+)/i) || [])[1];
      return slot ? `забрал банк ${coins} со слота ${slot}` : `забрал банк ${coins}`;
    }
    default:
      return meta ? `${type} · ${coins}${meta ? ` · ${meta}` : ''}` : `${type} · ${coins}`;
  }
}

function renderLedger(ledger, players) {
  const tabsEl = $('ledger-tabs');
  const listEl = $('ledger');
  if (!listEl) return;

  const rows = (ledger || []).map((t) => ({
    ...t,
    token: t.player_token != null ? Number(t.player_token) : null,
    name: t.player_name || '',
    kind: ledgerKind(t.type),
  }));

  if (tabsEl) {
    const counts = { all: rows.length };
    LEDGER_TABS.forEach((tab) => {
      if (tab.id === 'all') return;
      counts[tab.id] = rows.filter((r) => {
        if (tab.id === 'voucher') return LEDGER_TAB_TYPES.voucher.includes(r.type);
        if (tab.id === 'bank') return LEDGER_TAB_TYPES.bank.includes(r.type);
        return r.kind === tab.id;
      }).length;
    });
    tabsEl.innerHTML = LEDGER_TABS.map((tab) => {
      const n = counts[tab.id] ?? 0;
      const on = ledgerTab === tab.id ? ' on' : '';
      return `<button type="button" class="ledger-tab${on}" data-ledger-tab="${tab.id}" role="tab" aria-selected="${ledgerTab === tab.id}">`
        + `${esc(tab.label)}<span class="tab-badge">${n}</span></button>`;
    }).join('');
  }

  const filtered = rows.filter((r) => {
    if (ledgerTab === 'all') return true;
    if (ledgerTab === 'voucher') return LEDGER_TAB_TYPES.voucher.includes(r.type);
    if (ledgerTab === 'bank') return LEDGER_TAB_TYPES.bank.includes(r.type);
    return r.kind === ledgerTab;
  });

  if (!filtered.length) {
    listEl.innerHTML = '<div class="ledger-empty muted">Пока пусто в этой вкладке</div>';
    return;
  }

  listEl.innerHTML = filtered.map((t) => {
    const side = t.token != null
      ? ((Number(t.token) % 2 === 0) ? 'white' : 'red')
      : 'mystery';
    const tok = t.token != null
      ? `<span class="token ${side}">${t.token}</span>`
      : `<span class="token mystery">?</span>`;
    const who = t.name ? `<span class="ledger-name">${esc(t.name)}</span>` : '';
    const time = ledgerTime(t.created_at);
    const action = ledgerAction(t, players);
    const sign = t.spend ? 'out' : 'in';
    return `<div class="ledger-row ledger-${sign}">`
      + `<div class="ledger-who">${tok}${who}</div>`
      + `<div class="ledger-act">${esc(action)}</div>`
      + (time ? `<div class="ledger-time muted">${esc(time)}</div>` : '')
      + `</div>`;
  }).join('');
}

function barCoin(n) {
  const count = Math.max(0, Number(n) || 0);
  const coin = count
    ? `<span class="coin-pile bar-coin" title="${count}"><span class="coin" style="bottom:0"><i></i></span></span>`
    : '';
  return `<span class="coin-with-n">${coin}<b class="coin-n">${count}</b></span>`;
}

function coinPile(n) {
  const count = Math.max(0, Math.min(12, Number(n) || 0));
  if (!count) {
    return '<div class="coin-pile ghost" title="Ставок нет" aria-label="Ставок нет"><span class="coin" style="bottom:0"><i></i></span></div>';
  }
  const shown = Math.min(3, count);
  const coins = Array.from({ length: shown }, (_, i) =>
    `<span class="coin" style="bottom:${i * 4}px"><i></i></span>`).join('');
  const badge = count > shown ? `<span class="coin-count">${count}</span>` : '';
  return `<div class="coin-pile" title="Куча ${count}" aria-label="Куча ${count}">${coins}${badge}</div>`;
}

function avatarStack(betters, hideNames) {
  const list = Array.isArray(betters) ? betters : [];
  if (!list.length) return '<div class="avatar-stack empty"></div>';
  // Пока видно до 4 кружков, дальше +N (дизайнер дорисует расклад).
  const visible = 4;
  const more = Math.max(0, list.length - visible);
  const avatars = list.map((b, i) => {
    if (hideNames) {
      // Инкогнито: только анонимные кружки, без номера/стороны/команды.
      const tip = b.amount ? `ставка · ${b.amount}` : 'ставка';
      return `<span class="bet-avatar mystery${i >= visible ? ' is-extra' : ''}" title="${esc(tip)}">?</span>`;
    }
    const mate = isMyTeamMate(b.team_id);
    const tip = `№${b.token} ${b.name} · ${b.amount}${mate ? ' · ★' : ''}`;
    const pip = mate ? '<i class="team-pip" aria-hidden="true">★</i>' : '';
    return `<span class="bet-avatar ${b.side || ''}${mate ? ' is-mate' : ''}${i >= visible ? ' is-extra' : ''}" title="${esc(tip)}">${b.token}${pip}</span>`;
  }).join('');
  const badge = more > 0
    ? `<span class="bet-more" title="${hideNames ? 'ещё ставки' : list.slice(visible).map((b) => `№${b.token} ${b.name}`).join(', ')}">+${more}</span>`
    : '';
  return `<div class="avatar-stack" tabindex="0">${avatars}${badge}</div>`;
}

const LAY_UP = '<svg viewBox="0 0 32 20" width="28" height="16" aria-hidden="true"><path d="M6 18V8h20v10" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/><path d="M16 14V3M11.5 7L16 2.5 20.5 7" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

/**
 * Три фиксированные позы кучи (как у дизайнера), дальше только цифра:
 * 1 — диагональ ↘ (правый верх → левый низ)
 * 2 — почти вертикаль, −30°
 * 3 — почти горизонталь сверху, +20° от горизонтали вниз
 */
const LAY_POSES = [
  { transform: 'translate(-8%, 6%) rotate(45deg)', z: 1, cls: 'lay-1' },
  { transform: 'translate(6%, -3%) rotate(-30deg)', z: 2, cls: 'lay-2' },
  { transform: 'translate(-2%, 8%) rotate(110deg)', z: 3, cls: 'lay-3' },
];

function handCardChrome(c, canLay, canAuction) {
  const title = esc(c.title || 'Карта');
  const body = esc(c.body || '');
  const info = `<button type="button" class="card-info" data-info-title="${title}" data-info-body="${body}" aria-label="Название карты">i</button>`;
  const zoom = loupeButton(c.image);
  const lay = canLay
    ? `<button type="button" class="card-lay-up" data-lay="${c.id}" aria-label="Положить карту">${LAY_UP}</button>`
    : '';
  const auction = canAuction
    ? `<button type="button" class="card-auction-up" data-auction-list="${c.id}" aria-label="Выставить на аукцион" title="Выставить на аукцион · 1">аук</button>`
    : '';
  return `${info}${zoom}${lay}${auction}`;
}

function openCardInfo(title, body) {
  $('card-info-title').textContent = title || 'Карта';
  $('card-info-body').textContent = body || '';
  $('card-info-modal')?.classList.remove('hide');
}

function closeCardInfo() {
  $('card-info-modal')?.classList.add('hide');
}

function paintAccountGate() {
  const box = $('account-gate');
  if (!box) return;
  const logged = !!accountUser;
  const loginPane = $('auth-login-pane');
  const hubPane = $('account-hub-pane');
  const line = $('auth-user-line');
  if (loginPane) loginPane.hidden = logged;
  if (hubPane) hubPane.hidden = !logged;
  if (line && logged) {
    const via = accountUser.vk_id ? 'VK' : (accountUser.email || 'email');
    line.textContent = `${accountUser.display_name || 'Игрок'} · ${via}`;
  }
  if (logged && accountUser.display_name) {
    if ($('name') && !$('name').value) $('name').value = accountUser.display_name;
    if ($('name-guest') && !$('name-guest').value) $('name-guest').value = accountUser.display_name;
  }
  paintHubResume();
}

function render() {
  const account = $('account-gate');
  const gate = $('gate');
  const game = $('game');
  paintAccountGate();
  if (!state) {
    game.classList.add('hide');
    if (!accountUser) {
      if (account) {
        account.classList.remove('hide');
        account.hidden = false;
      }
      gate.classList.add('hide');
      gate.hidden = true;
      return;
    }
    const hasResume = !!store.get()?.player_id && !!store.get()?.secret;
    const needGate = !hasResume && (setupOpen || !!pendingJoinCode);
    if (needGate) {
      if (account) {
        account.classList.add('hide');
        account.hidden = true;
      }
      gate.classList.remove('hide');
      gate.hidden = false;
      showGateMode(pendingJoinCode ? 'guest' : 'host');
    } else {
      if (account) {
        account.classList.remove('hide');
        account.hidden = false;
      }
      gate.classList.add('hide');
      gate.hidden = true;
      setupOpen = false;
    }
    return;
  }
  if (account) {
    account.classList.add('hide');
    account.hidden = true;
  }
  gate.classList.add('hide');
  gate.hidden = true;
  game.classList.remove('hide');
  const { me, session, round, situation, hand, board, players, ledger, flags, rules, teams, settle, card_auctions: cardAuctions, voucher_auctions: voucherAuctions } = state;
  $('code').textContent = session.code;
  const invite = joinUrl(session.code);
  $('invite-url').textContent = invite;
  // В игре блок кода/QR не показываем (лобби — да; зритель — позже).
  const showInvite = session.status === 'lobby';
  $('invite-block')?.classList.toggle('hide', !showInvite);
  const inLobby = session.status === 'lobby';
  const aftergame = session.status === 'redeem' || session.status === 'finished';
  const inTable = session.status === 'playing' || aftergame;
  // aftergame = архив: стол как в игре (CSS #game.aftergame), без лобби-заглушки.
  $('game').classList.toggle('playing', session.status === 'playing');
  $('game').classList.toggle('aftergame', aftergame);
  paintPlayRail(session, round);
  if (session.status === 'playing') {
    $('meta').textContent = '';
    const token = me.token_ready
      ? `<span class="token ${me.side}">${me.token}</span>`
      : `<span class="token mystery">?</span>`;
    $('who').innerHTML = token;
    renderKit(me, players, true);
  } else if (aftergame) {
    $('meta').textContent = 'Архив катки · рейтинги, гроссбух, выкуп векселей';
    const token = me.token_ready
      ? `<span class="token ${me.side}">${me.token}</span>`
      : `<span class="token mystery">?</span>`;
    $('who').innerHTML = token;
    renderKit(me, players, true);
  } else {
    $('meta').textContent = '';
    $('who').innerHTML = `Ты <b>${esc(me.name)}</b>${me.is_host ? ' · хост' : ''}`;
    renderKit(me, players, false);
  }
  const drinkBtn = $('drink-toggle');
  if (drinkBtn) {
    const isBlue = me.drink_tag === 'blue';
    drinkBtn.classList.toggle('blue', isBlue);
    drinkBtn.classList.toggle('steklyshki', !isBlue);
    drinkBtn.title = isBlue
      ? 'Синие. Нажми — стать стеклышком'
      : 'Стеклышки. Нажми — в синие';
    const drinkLabel = $('drink-label');
    if (drinkLabel) drinkLabel.textContent = isBlue ? 'Синие' : 'Стеклышки';
  }

  $('host-actions').classList.toggle('hide', !me.is_host);
  $('start-btn').classList.toggle('hide', !inLobby);
  $('bots-btn').classList.toggle('hide', !inLobby || !me.is_host);
  const tickBtn = $('bots-tick-btn');
  if (tickBtn) {
    tickBtn.classList.toggle('hide', !(me.is_host && session.status === 'playing' && session.bots_auto === false));
  }
  const sizeBox = $('table-size-box');
  if (sizeBox) {
    const showSize = me.is_host && inLobby;
    sizeBox.classList.toggle('hide', !showSize);
    if (showSize) {
      const target = Number(session.target_players) || 6;
      document.querySelectorAll('.size-preset').forEach((b) => {
        b.classList.toggle('on', Number(b.dataset.size) === target);
      });
      const custom = $('table-size-custom');
      if (custom && ![6, 12, 24].includes(target)) custom.value = String(target);
      const now = (players || []).length;
      const needBots = Math.max(0, target - now);
      const countEl = $('table-size-count');
      if (countEl) countEl.textContent = `${now} / ${target}`;
      $('table-size-hint').textContent = needBots
        ? `«Добить ботами» добавит ещё ${needBots}.`
        : 'Стол полный — можно начинать.';
      $('bots-btn').textContent = needBots ? `Добить ботами (+${needBots})` : 'Стол полный';
    }
  }

  const lobbyBox = $('lobby-box');
  if (lobbyBox) {
    lobbyBox.classList.toggle('hide', !inLobby);
    lobbyBox.hidden = !inLobby;
    if (inLobby) {
      const rows = (players || []).map((p) => {
        const meta = p.is_host ? 'хост' : (p.is_bot ? 'бот' : 'игрок');
        return `<div class="lobby-seat${p.id === me.id ? ' me' : ''}"><span class="seat-name">${esc(p.name)}</span><span class="seat-meta">${meta}</span></div>`;
      }).join('');
      lobbyBox.innerHTML = `<div class="muted">Кто уже за столом</div><div class="lobby-players">${rows || '<div class="muted">Пока никого</div>'}</div>`;
    }
  }

  if (inLobby) {
    return;
  }

  // Архив / игра: стол, рейтинги, банк доступны.
  renderSeats(players, me);

  if (round) {
    const maxR = round.max_rounds || session.max_rounds || 10;
    $('round-bubble').textContent = `Тур ${round.number}/${maxR}`;
    const allBet = !!flags?.all_can_bet;
    const allLay = !!flags?.all_can_lay;
    let sideText = allLay
      ? (allBet ? 'Кладут все, ставят все.' : `Кладут все, ставят ${sideLabel(round.betting_side)}.`)
      : (allBet
        ? `Кладут ${sideLabel(round.laying_side)}, ставят все.`
        : `Кладут ${sideLabel(round.laying_side)}, ставят ${sideLabel(round.betting_side)}.`);
    if (round.phase === 'lay') {
      sideText = allLay
        ? (allBet ? 'Выкладка: карты кладут все. Потом ставят все.' : `Выкладка: карты кладут все.`)
        : (allBet
          ? `Выкладка: ${sideLabel(round.laying_side)} кладут карты. Потом ставят все.`
          : `Выкладка: ${sideLabel(round.laying_side)} кладут карты. ${sideLabel(round.betting_side)} ждут.`);
    } else if (round.phase === 'bet') {
      sideText = allBet
        ? 'Ставки: ставят все игроки (на свою карту нельзя).'
        : `Ставки: ${sideLabel(round.betting_side)} ставят. ${sideLabel(round.laying_side)} ждут.`;
    } else if (round.phase === 'settle') {
      sideText = 'Итог тура — прочитай и отметь 👍 или ✕';
    }
    $('side-frame').textContent = sideText;
    $('side-frame').classList.remove('hide');
    $('situation').textContent = situation && situation.body ? situation.body : '';
    $('situation-bubble').classList.toggle('hide', !(situation && situation.body));
    const cap = flags?.bet_total_cap || 1;
    $('bet-cap').textContent = round.phase === 'bet'
      ? `Ставки: ${me.bet_total || 0} из ${cap} за тур${flags?.bet_split ? ' (можно дробить по картам)' : ''}.`
      : '';
    paintPhaseBar(round, me, session);
  } else {
    $('round-bubble').textContent = 'Стол';
    $('side-frame').textContent = '';
    $('side-frame').classList.add('hide');
    $('situation').textContent = '';
    $('situation-bubble').classList.add('hide');
    $('bet-cap').textContent = '';
    paintPhaseBar(null, me, session);
  }
  renderRulesCards(rules);

  const cards = hand || [];
  const canLayEarly = round && round.phase === 'lay'
    && (flags?.all_can_lay || me.side === round.laying_side)
    && !me.laid && session.status === 'playing';
  const cardMarketMax = 3;
  const canAuctionHand = session.status === 'playing' && !!flags?.card_market
    && (Number(me.card_sold_this_round) || 0) < cardMarketMax;
  const handCount = $('hand-count');
  if (handCount) {
    handCount.textContent = cards.length ? String(cards.length) : '';
    handCount.hidden = !cards.length;
  }
  $('hand').innerHTML = cards.map((c) => `
    <div class="slot art-card hand-card ${selectedCard === c.id ? 'picked' : ''}${canLayEarly ? ' has-lay' : ''}${canAuctionHand ? ' has-auction' : ''}" data-card="${c.id}">
      ${cardArt(c, handCardChrome(c, canLayEarly, canAuctionHand))}
    </div>`).join('') || '<div class="muted">Рука пуста</div>';

  const layingNow = round && round.phase === 'lay';
  const laid = board || [];
  const layPile = $('lay-pile');

  if (layingNow) {
    // Стол дизайнера (пунктир + высота 1 ряд + ~2/3 второго) всегда виден.
    // Рубашки — поверх, кучей по центру, без меток.
    $('board').innerHTML = '';
    $('board').hidden = true;
    $('empty-table').hidden = false;
    if (layPile) {
      if (!laid.length) {
        layPile.hidden = true;
        layPile.setAttribute('aria-hidden', 'true');
        layPile.innerHTML = '';
      } else {
        layPile.hidden = false;
        layPile.setAttribute('aria-hidden', 'false');
        const show = Math.min(3, laid.length);
        const imgs = LAY_POSES.slice(0, show).map((p) =>
          `<img class="lay ${p.cls}" src="/assets/card-back.jpg" alt="" style="transform:${p.transform};z-index:${p.z}" draggable="false">`
        ).join('');
        // С 4-й карты визуально не кладём — на куче цифра.
        const count = laid.length >= 4 ? `<b class="lay-count">${laid.length}</b>` : '';
        layPile.innerHTML = imgs + count;
      }
    }
  } else {
    if (layPile) {
      layPile.hidden = true;
      layPile.setAttribute('aria-hidden', 'true');
      layPile.innerHTML = '';
    }
    const bettingUi = round?.phase === 'bet'
      && (flags?.all_can_bet || me.side === round.betting_side)
      && !me.ready
      && session.status === 'playing';
    const myBetSlots = new Set((me.my_bets || []).map((b) => Number(b.slot)));
    const boardHtml = laid.map((s) => {
      const plus = (bettingUi && !s.mine)
        ? `<button type="button" class="bet-plus ${myBetSlots.has(Number(s.slot)) ? 'on' : ''}" data-bet-slot="${s.slot}" aria-label="Поставить на эту карту">+</button>`
        : '';
      const overlay = `${ownerMark(s)}${loupeButton(s.image)}${plus}<div class="bet-layer">${coinPile(s.pile || 0)}${avatarStack(s.betters || [], !!flags?.hide_owners && round?.phase === 'bet')}</div>`;
      return `
      <div class="slot art-card board-card stand-card ${s.mine ? 'mine' : ''}${myBetSlots.has(Number(s.slot)) ? ' my-bet' : ''}" data-slot="${s.slot}">
        ${cardArt(s, overlay)}
      </div>`;
    }).join('');
    const ghost = boardHtml && laid.length % 2 === 1
      ? '<div class="slot-ghost" aria-hidden="true"></div>'
      : '';
    $('board').innerHTML = boardHtml + ghost;
    $('board').hidden = !boardHtml;
    $('empty-table').hidden = !!boardHtml;
  }

  const settleOv = $('settle-overlay');
  const settleReopen = $('settle-reopen');
  if (round?.phase !== 'settle') settleDismissed = false;
  if (settleOv) {
    const inSettle = round?.phase === 'settle' && settle;
    const showSettle = inSettle && !settleDismissed;
    settleOv.classList.toggle('hide', !showSettle);
    settleOv.hidden = !showSettle;
    settleOv.setAttribute('aria-hidden', showSettle ? 'false' : 'true');
    if (settleReopen) {
      const showReopen = inSettle && settleDismissed && !settle.me_acked;
      settleReopen.classList.toggle('hide', !showReopen);
      settleReopen.hidden = !showReopen;
    }
    if (inSettle) {
      $('settle-title').textContent = `Итог тура ${round.number}`;
      const list = settle.payouts || [];
      $('settle-list').innerHTML = list.length
        ? list.map((p) => {
          const side = p.side || ((Number(p.token) % 2 === 0) ? 'white' : 'red');
          return `<div class="settle-row">
            <span class="token ${side}">${p.token}</span>
            <span class="settle-dots" aria-hidden="true"></span>
            <span class="settle-plus">+</span>
            ${coinPile(p.gold)}
          </div>`;
        }).join('')
        : '<div class="settle-row"><span class="muted">Никто не получил золото</span></div>';
      const waiting = !settle.me_acked;
      $('settle-hint').textContent = waiting
        ? `Ознакомься с итогом. Ждём игроков: ${settle.acks_humans || 0} / ${settle.humans || 0}`
        : `Ознакомлен. Ждём игроков: ${settle.acks_humans || 0} / ${settle.humans || 0}`;
      $('settle-like').disabled = !waiting;
    }
  }

  renderTeamRanks(players, teams);

  $('players').innerHTML = players.map((p) => {
    const who = `${p.name || ''}${p.is_host ? ' · хост' : ''}${p.is_bot ? ' · бот' : ''}`;
    const tok = p.token_ready
      ? `<span class="token ${p.side}" title="${esc(who)}">${p.token}</span>`
      : `<span class="token mystery" title="${esc(who)}">?</span>`;
    return `<tr>
      <td>${tok}</td>
      <td>${rankMarksCell(p)}</td>
      <td>${Number(p.balance) || 0}</td>
      <td>${Number(p.debt) || 0}</td>
      <td>${p.spend}</td>
      <td>${p.points_top} / ${p.points_volume}</td>
    </tr>`;
  }).join('');

  renderLedger(ledger || [], players || []);

  const canLay = !!canLayEarly;
  const bettingSide = round && round.phase === 'bet'
    && session.status === 'playing'
    && (!!flags?.all_can_bet || me.side === round.betting_side);
  const canBet = bettingSide && !me.ready && (me.bet_left > 0 || !(me.my_bets || []).length);
  const hasMyBet = bettingSide && (me.my_bets || []).length > 0 && !me.ready;
  const trayCue = $('tray-cue');
  if (trayCue) {
    let cue = '';
    if (session.status === 'playing' && round) {
      if (canLay) {
        cue = 'Стрелка вверх на карте — положить. Пас справа сверху.';
      } else if (round.phase === 'lay' && me.laid) {
        cue = flags?.all_can_lay ? 'Уже выложил — ждём остальных.' : 'Уже выложил — ждём свою сторону.';
      } else if (round.phase === 'lay') {
        cue = flags?.all_can_lay ? 'Кладут все.' : `Кладут ${sideLabel(round.laying_side)}. Ты ждёшь.`;
      } else if (bettingSide && me.ready) {
        cue = flags?.all_can_bet ? 'Ты готов — ждём остальных.' : 'Ты готов — ждём остальных красных.';
      } else if (hasMyBet) {
        cue = 'Ставка стоит. Можно снять и переставить или нажать «Готов».';
      } else if (canBet) {
        cue = 'Плюс на карте — ставка. Пас — без ставки. Готов — зафиксировать.';
      } else if (round.phase === 'bet') {
        cue = flags?.all_can_bet ? 'Ставят все.' : `Ставят ${sideLabel(round.betting_side)}.`;
      }
    }
    trayCue.textContent = cue;
    trayCue.classList.toggle('hide', !cue);
  }
  $('lay-pass')?.classList.toggle('hide', !canLay);
  $('bet-pass')?.classList.toggle('hide', !(bettingSide && !me.ready && !(me.my_bets || []).length));
  $('bet-cancel')?.classList.toggle('hide', !hasMyBet);
  $('ready-btn')?.classList.toggle('hide', !(bettingSide && !me.ready && ((me.my_bets || []).length > 0 || me.bet_done)));
  // Пас или ставка+готов всегда видны до ready
  if (bettingSide && !me.ready) {
    $('ready-btn')?.classList.toggle('hide', (me.my_bets || []).length === 0 && !me.bet_done);
  }
  const showActions = ['bet-pass', 'bet-cancel', 'ready-btn'].some((id) => {
    const el = $(id);
    return el && !el.classList.contains('hide');
  }) || !!$('bet-cap').textContent;
  $('actions-card').classList.toggle('hide', !showActions);
  $('econ').classList.toggle('hide', session.status === 'lobby');
  const playing = session.status === 'playing';
  const blanksNow = blankVoucherCount(me);
  const bankBtn = $('card-bank-btn');
  if (bankBtn) {
    bankBtn.classList.toggle('hide', aftergame || !(playing && flags?.card_bank));
    const bankUsed = Number(me?.bank_card_this_round) > 0;
    const bankPrice = 1;
    const canBank = playing && !!flags?.card_bank && !bankUsed && (Number(me?.balance) || 0) >= bankPrice;
    bankBtn.disabled = !canBank;
    bankBtn.classList.toggle('is-spent', bankUsed);
    bankBtn.title = bankUsed
      ? 'Уже купил карту из банка в этом туре'
      : ((Number(me?.balance) || 0) < bankPrice ? 'Нужна 1 монетка' : 'Одна карта из банка за тур');
  }
  const econVouchBuy = $('voucher-btn');
  if (econVouchBuy) {
    const buyUsed = Number(me?.voucher_buys_this_round) > 0;
    const canBuy = playing && !buyUsed && (Number(me?.balance) || 0) >= 1;
    econVouchBuy.classList.toggle('hide', aftergame);
    econVouchBuy.disabled = !canBuy;
    econVouchBuy.classList.toggle('is-spent', buyUsed);
    econVouchBuy.title = buyUsed
      ? 'Уже купил вексель в этом туре'
      : ((Number(me?.balance) || 0) < 1 ? 'Нужна 1 монетка' : 'Купить вексель у банка за 1');
  }
  // Продажа векселя только на аукционе игрокам — кнопки «в банк» больше нет.
  const loanBtn = $('loan-btn');
  if (loanBtn) {
    const loanUsed = Number(me?.loans_this_round) > 0;
    const canLoan = playing && !!flags?.loan_bank && !loanUsed && blanksNow > 0;
    loanBtn.classList.toggle('hide', aftergame);
    loanBtn.disabled = !canLoan;
    loanBtn.classList.toggle('is-spent', loanUsed || (playing && blanksNow < 1));
    loanBtn.title = !flags?.loan_bank
      ? 'Займ ещё закрыт правилом'
      : (loanUsed ? 'Уже занимал в этом туре' : (blanksNow < 1 ? 'Нужен вексель' : 'Займ на весь лимит векселя'));
  }
  $('card-auction')?.classList.toggle('hide', aftergame || !flags?.card_market);
  const depBtn = $('deposit-btn');
  if (depBtn) {
    const depRule = playing && !!flags?.deposit && !aftergame;
    depBtn.classList.toggle('hide', !depRule);
    if (depRule) {
      const need = 5;
      const usedRound = Number(me?.deposits_this_round) > 0;
      const units = Number(me?.deposited) || 0;
      const canDep = !usedRound && (Number(me?.balance) || 0) >= need;
      depBtn.disabled = !canDep;
      depBtn.classList.toggle('is-spent', !canDep);
      depBtn.title = usedRound
        ? 'Уже клал вклад в этом туре — следующий тур снова можно'
        : ((Number(me?.balance) || 0) < need
          ? `Нужно ${need} монет`
          : (units > 0
            ? `Ещё один вклад 5→6 (уже ${units}). В конце катки вернётся всё.`
            : 'Положить 5, в конце катки вернётся 6'));
    }
  }
  paintDepositsBlock(me, playing || session.status === 'redeem');
  paintRedeemBlock(me, playing || session.status === 'redeem');
  const showComm = session.status === 'redeem' || !!state.communique_ready;
  $('communique-open-row')?.classList.toggle('hide', !showComm);
  if (showComm) {
    maybeShowCommunique();
  }
  $('team-box').classList.toggle('hide', !(playing && flags?.teams));
  const statusRu = { pending: 'ждёт', accepted: 'принял', declined: 'отказал' };
  const myT = myTeam(me, teams);
  const myInvites = me.invites || [];
  const invEl = $('invites');
  if (invEl) {
    invEl.innerHTML = myInvites.map((i) =>
      `<div class="team-invite-banner">`
      + `<div class="team-invite-banner-text"><strong>В «${esc(i.team_name)}»</strong>`
      + `<span>от ${esc(i.captain_name)}</span></div>`
      + `<div class="team-invite-banner-actions">`
      + `<button type="button" data-accept-team="${i.team_id}">Войти · 1 монетка</button>`
      + `<button type="button" class="ghost" data-decline-team="${i.team_id}">Отказать</button>`
      + `</div></div>`
    ).join('');
    invEl.classList.toggle('has-invites', myInvites.length > 0);
  }

  const titleEl = $('team-box-title');
  const roleEl = $('team-box-role');
  const sumEl = $('team-box-summary');
  const openBtn = $('team-open-btn');
  const tableWrap = $('team-box-table-wrap');
  const membersEl = $('team-box-members');
  const inActiveTeam = !!(myT && myT.status === 'active');
  const inFormingTeam = !!(myT && myT.status === 'forming');
  const isLeader = !!(myT && myT.captain_id === me.id);

  if (openBtn) {
    if (inFormingTeam && isLeader) {
      openBtn.classList.remove('hide');
      openBtn.textContent = 'Продолжить набор';
    } else if (!me.team_id) {
      openBtn.classList.remove('hide');
      openBtn.textContent = 'Набор команды';
    } else {
      // команда собрана (или участник набора) — кнопки нет, роль справа
      openBtn.classList.add('hide');
    }
  }

  if (titleEl) {
    titleEl.textContent = myT
      ? `Команда (${myT.name || '—'})`
      : 'Команда';
  }
  if (roleEl) {
    if (myT) {
      roleEl.classList.remove('hide');
      roleEl.textContent = isLeader ? 'Ты лидер' : 'Ты участник';
    } else {
      roleEl.classList.add('hide');
      roleEl.textContent = '';
    }
  }

  if (sumEl) {
    if (inActiveTeam) {
      sumEl.textContent = '';
    } else if (inFormingTeam && isLeader) {
      const outs = me.team_invites_out || [];
      const brief = outs.slice(0, 4).map((o) => `№${o.token} ${statusRu[o.status] || o.status}`).join(' · ');
      sumEl.textContent = `Набор идёт${brief ? ` · ${brief}` : ''}${outs.length > 4 ? ` · +${outs.length - 4}` : ''}`;
    } else if (inFormingTeam) {
      sumEl.textContent = 'Команда ещё собирается — ждём завершения набора.';
    } else if (myInvites.length > 1) {
      sumEl.textContent = `${myInvites.length} приглашения — выбери, куда войти, или начни свой набор.`;
    } else if (myInvites.length === 1) {
      sumEl.textContent = 'Тебе предложили команду — прими сверху или начни свой набор.';
    } else {
      sumEl.textContent = 'Пока без команды. Открой набор и пригласи свободных плюсиком.';
    }
  }

  if (tableWrap && membersEl) {
    if (myT && (myT.members || []).length) {
      tableWrap.classList.remove('hide');
      const byId = new Map((players || []).map((p) => [p.id, p]));
      const rows = [...(myT.members || [])].sort((a, b) => {
        if (a.id === myT.captain_id) return -1;
        if (b.id === myT.captain_id) return 1;
        return (Number(a.token) || 0) - (Number(b.token) || 0);
      });
      membersEl.innerHTML = rows.map((m) => {
        const full = byId.get(m.id) || m;
        const role = m.id === myT.captain_id ? 'лидер' : 'участник';
        const spend = Number(full.spend ?? m.spend) || 0;
        const bal = Number(full.balance ?? m.balance) || 0;
        const tok = full.token ?? m.token ?? '?';
        const side = full.side || ((Number(tok) % 2 === 0) ? 'white' : 'red');
        return `<tr>
          <td><span class="token ${side}">${tok}</span></td>
          <td>${esc(full.name || m.name)}</td>
          <td>${role}</td>
          <td><b class="team-bal">${bal}</b></td>
          <td><b>${spend}</b></td>
        </tr>`;
      }).join('');
    } else {
      tableWrap.classList.add('hide');
      membersEl.innerHTML = '';
    }
  }
  if (!$('team-modal')?.classList.contains('hide')) paintTeamModal();
  const owed = (me.debts_owed || []).map((d) =>
    `Должен №${d.token} ${d.name}: ${d.amount} <button data-repay="${d.lender_id}">Вернуть 1</button>`
  );
  const lent = (me.debts_lent || []).map((d) => `Тебе должен №${d.token} ${d.name}: ${d.amount}`);
  $('debts').innerHTML = [...owed, ...lent].join('<br>');
  renderCardAuction(cardAuctions || [], voucherAuctions || [], !!flags?.card_market, me);
}

/** Разложить лоты (уже FIFO по id): свои / команда / стол. */
function splitAuctionLots(lots, me) {
  const myId = Number(me?.id) || 0;
  const myTid = Number(me?.team_id) || 0;
  const mine = [];
  const mates = [];
  const others = [];
  for (const lot of lots || []) {
    const sid = Number(lot.seller_id);
    if (sid === myId) {
      mine.push(lot);
      continue;
    }
    const tid = Number(lot.seller_team_id) || 0;
    if (myTid > 0 && tid > 0 && tid === myTid) {
      mates.push(lot);
    } else {
      others.push(lot);
    }
  }
  return { mine, mates, others };
}

function auctionLotThumb(lot, kind) {
  if (kind === 'card' && lot.card_image) {
    return `<img src="${esc(lot.card_image)}" alt="" class="auction-thumb">`;
  }
  const title = kind === 'voucher' ? 'Вексель' : 'Карта';
  return `<div class="auction-thumb auction-thumb-empty" title="${title}"></div>`;
}

/** Пачка лотов одной категории: один «Купить» = самый ранний лот в очереди. */
function renderAuctionPack(opts) {
  const {
    title, kind, lots, me, bal, blocked, blockTip, defaultPrice, buyAttr,
  } = opts;
  if (!lots.length) return '';
  const next = lots[0];
  const price = Number(next.price) || defaultPrice;
  const tok = Number(next.seller_token);
  const side = tok % 2 === 0 ? 'white' : 'red';
  const n = lots.length;
  const stack = lots.slice(0, 3).map((lot, i) => (
    `<span class="auction-stack-item" style="--i:${i}">${auctionLotThumb(lot, kind)}</span>`
  )).join('');
  const more = n > 3 ? `<span class="auction-stack-more">+${n - 3}</span>` : '';
  const from = `№${tok} ${esc(next.seller_name || '')}`.trim();
  const queueHint = n > 1
    ? ` · в очереди ${n}, берёшь первым у ${from}`
    : ` · у ${from}`;
  const canBuy = !blocked && bal >= price;
  const tip = blocked
    ? blockTip
    : (bal < price
      ? `Нужно ${price}`
      : (n > 1 ? `Купить следующий в очереди (${from})` : `Купить у ${from}`));
  const label = kind === 'voucher' ? 'вексель' : 'карта';
  return `<div class="auction-pack" data-kind="${kind}">`
    + `<div class="auction-stack" aria-hidden="true">${stack}${more}</div>`
    + `<div class="auction-pack-body">`
    + `<div class="auction-pack-title">${esc(title)}</div>`
    + `<div class="auction-pack-meta">`
    + `<span class="token ${side}" title="№${tok}">${tok}</span>`
    + `<span class="auction-price">${price} · ${label}${queueHint}</span>`
    + `</div></div>`
    + `<button type="button" class="auction-buy${canBuy ? '' : ' is-spent'}" ${buyAttr}="${next.id}" ${canBuy ? '' : 'disabled'} title="${esc(tip)}">Купить</button>`
    + `</div>`;
}

function renderMyAuctionLots(lots, kind, sellPrice) {
  return lots.map((lot) => {
    const price = Number(lot.price) || (kind === 'voucher' ? sellPrice : 1);
    const tok = Number(lot.seller_token);
    const side = tok % 2 === 0 ? 'white' : 'red';
    const label = kind === 'voucher' ? 'вексель' : 'карта';
    const cancelAttr = kind === 'voucher' ? 'data-voucher-cancel' : 'data-auction-cancel';
    const cancelTip = kind === 'voucher' ? 'Снять вексель с аукциона' : 'Вернуть карту в руку';
    return `<div class="auction-lot auction-lot-mine">`
      + auctionLotThumb(lot, kind)
      + `<span class="token ${side}" title="№${tok}">${tok}</span>`
      + `<span class="auction-price">${price} · ${label} · мой лот</span>`
      + `<button type="button" class="auction-return" ${cancelAttr}="${lot.id}" title="${cancelTip}">Вернуть</button>`
      + `</div>`;
  }).join('');
}

function renderCardAuction(lots, voucherLots, marketOn, me) {
  const box = $('card-auction');
  const list = $('card-auction-list');
  const hint = $('card-auction-hint');
  const listBtn = $('auction-list-btn');
  const vouchBtn = $('auction-voucher-sell-btn');
  if (!box || !list) return;
  box.classList.toggle('hide', !marketOn);
  if (!marketOn) {
    list.innerHTML = '';
    paintAuctionRequest(me, false);
    return;
  }
  const bal = Number(me?.balance) || 0;
  const alreadyBought = Number(me?.card_bought_this_round) > 0;
  const vouchBought = Number(me?.voucher_buys_this_round) > 0;
  const soldN = Number(me?.card_sold_this_round) || 0;
  const alreadySold = soldN >= 3;
  const blanks = blankVoucherCount(me);
  const sellPrice = Math.max(1, Number(state?.flags?.voucher_sell_price) || ((Number(state?.session?.loan_limit) || 3) - 1));
  const cards = splitAuctionLots(lots || [], me);
  const vouchers = splitAuctionLots(voucherLots || [], me);
  const total = (lots || []).length + (voucherLots || []).length;
  if (hint) {
    hint.textContent = total
      ? 'Пачки: команда и стол. «Купить» берёт самый ранний лот в очереди.'
      : (blanks > 0
        ? `Лотов нет. Выстави карту или вексель за ${sellPrice} (игрокам, не банку).`
        : 'Лотов нет. Выбери карту в руке или запроси у сокомандника.');
  }
  if (listBtn) {
    listBtn.disabled = alreadySold;
    listBtn.classList.toggle('is-spent', alreadySold);
    listBtn.title = alreadySold
      ? 'Уже 3 карты на рынке в этом туре'
      : (selectedCard
        ? `Выставить карту #${selectedCard} (${soldN}/3)`
        : `Кликни карту или «аук» · выставлено ${soldN}/3`);
  }
  if (vouchBtn) {
    const soldUsed = Number(me?.voucher_sold_this_round) > 0;
    const canSellVouch = blanks > 0 && !soldUsed && !!state?.flags?.voucher_sell;
    vouchBtn.classList.remove('hide');
    vouchBtn.disabled = !canSellVouch;
    vouchBtn.classList.toggle('is-spent', soldUsed || blanks < 1);
    vouchBtn.textContent = `Выставить вексель · ${sellPrice}`;
    vouchBtn.title = soldUsed
      ? 'Уже выставлял вексель в этом туре'
      : (blanks < 1 ? 'Нет векселя' : `Выставить вексель на аукцион за ${sellPrice} (игрокам)`);
  }

  const parts = [];
  parts.push(renderAuctionPack({
    title: 'Команда · карты',
    kind: 'card',
    lots: cards.mates,
    me,
    bal,
    blocked: alreadyBought,
    blockTip: 'Уже купил карту в этом туре',
    defaultPrice: 1,
    buyAttr: 'data-auction-buy',
  }));
  parts.push(renderAuctionPack({
    title: 'Команда · векселя',
    kind: 'voucher',
    lots: vouchers.mates,
    me,
    bal,
    blocked: vouchBought,
    blockTip: 'Уже купил вексель в этом туре',
    defaultPrice: sellPrice,
    buyAttr: 'data-voucher-buy',
  }));
  parts.push(renderAuctionPack({
    title: 'Стол · карты',
    kind: 'card',
    lots: cards.others,
    me,
    bal,
    blocked: alreadyBought,
    blockTip: 'Уже купил карту в этом туре',
    defaultPrice: 1,
    buyAttr: 'data-auction-buy',
  }));
  parts.push(renderAuctionPack({
    title: 'Стол · векселя',
    kind: 'voucher',
    lots: vouchers.others,
    me,
    bal,
    blocked: vouchBought,
    blockTip: 'Уже купил вексель в этом туре',
    defaultPrice: sellPrice,
    buyAttr: 'data-voucher-buy',
  }));
  const mineHtml = renderMyAuctionLots(cards.mine, 'card', sellPrice)
    + renderMyAuctionLots(vouchers.mine, 'voucher', sellPrice);
  if (mineHtml) {
    parts.push(`<div class="auction-pack-title auction-mine-label">Мои лоты</div>${mineHtml}`);
  }
  const html = parts.filter(Boolean).join('');
  list.innerHTML = html || '<div class="muted" style="font-size:13px">Пусто — ждём лоты</div>';
  paintAuctionRequest(me, true);
}

function paintAuctionRequest(me, marketOn) {
  const wrap = $('auction-request');
  const sel = $('auction-mate');
  const btn = $('auction-request-btn');
  const tip = $('auction-request-hint');
  if (!wrap || !sel || !btn) return;
  const team = myTeam(me, state?.teams || []);
  const byId = new Map((state?.players || []).map((p) => [p.id, p]));
  const mates = (team?.members || [])
    .map((m) => byId.get(m.id) || m)
    .filter((p) => p && Number(p.id) !== Number(me?.id) && p.is_bot);
  wrap.classList.toggle('hide', !marketOn || !team);
  if (!marketOn || !team) {
    sel.innerHTML = '';
    return;
  }
  const prev = sel.value;
  sel.innerHTML = mates.map((p) => {
    const soldN = Number(p.card_sold_this_round) || 0;
    const full = soldN >= 3;
    const bal = Number(p.balance) || 0;
    const mark = full ? ' · лимит 3/3' : ` · ${soldN}/3 · ${bal} мон.`;
    return `<option value="${p.id}" ${full ? 'disabled' : ''}>№${p.token} ${esc(p.name)}${mark}</option>`;
  }).join('');
  if (!mates.length) {
    sel.innerHTML = '<option value="">Нет ботов в команде</option>';
  } else if (prev && [...sel.options].some((o) => o.value === prev && !o.disabled)) {
    sel.value = prev;
  } else {
    const firstOk = [...sel.options].find((o) => o.value && !o.disabled);
    if (firstOk) sel.value = firstOk.value;
  }
  const mateId = Number(sel.value) || 0;
  const mate = mates.find((p) => Number(p.id) === mateId);
  const mateBusy = !mate || (Number(mate.card_sold_this_round) || 0) >= 3;
  btn.disabled = !mateId || mateBusy;
  btn.classList.toggle('is-spent', btn.disabled);
  if (tip) {
    tip.textContent = !mates.length
      ? 'В команде нет ботов — запросить не у кого.'
      : (mateBusy
        ? 'У этого уже 3 карты на рынке. Выбери другого.'
        : 'Бот сразу выставит карту на аукцион — купи лот сам.');
  }
}

document.addEventListener('click', async (e) => {
  const aucBuy = e.target.closest?.('[data-auction-buy]');
  if (aucBuy && !aucBuy.disabled) {
    e.preventDefault();
    try {
      showErr('');
      state = await api('deal/auction-buy', authBody({ lot_id: Number(aucBuy.dataset.auctionBuy) }));
      store.set(state);
      render();
    } catch (err) {
      showErr(err.message);
    }
    return;
  }
  const aucCancel = e.target.closest?.('[data-auction-cancel]');
  if (aucCancel && !aucCancel.disabled) {
    e.preventDefault();
    try {
      showErr('');
      state = await api('deal/auction-cancel', authBody({ lot_id: Number(aucCancel.dataset.auctionCancel) }));
      store.set(state);
      render();
    } catch (err) {
      showErr(err.message);
    }
    return;
  }
  const vouchCancel = e.target.closest?.('[data-voucher-cancel]');
  if (vouchCancel && !vouchCancel.disabled) {
    e.preventDefault();
    try {
      showErr('');
      state = await api('deal/voucher-cancel', authBody({ lot_id: Number(vouchCancel.dataset.voucherCancel) }));
      store.set(state);
      render();
    } catch (err) {
      showErr(err.message);
    }
    return;
  }
  const aucListCard = e.target.closest?.('[data-auction-list]');
  if (aucListCard && !aucListCard.disabled) {
    e.preventDefault();
    e.stopPropagation();
    try {
      showErr('');
      state = await api('deal/auction-list', authBody({ card_id: Number(aucListCard.dataset.auctionList) }));
      selectedCard = null;
      store.set(state);
      render();
    } catch (err) {
      showErr(err.message);
    }
    return;
  }
  if (e.target.id === 'auction-list-btn') {
    e.preventDefault();
    if (!selectedCard) {
      showErr('Сначала кликни карту в руке');
      return;
    }
    try {
      showErr('');
      state = await api('deal/auction-list', authBody({ card_id: selectedCard }));
      selectedCard = null;
      store.set(state);
      render();
    } catch (err) {
      showErr(err.message);
    }
    return;
  }
  if (e.target.id === 'auction-voucher-sell-btn') {
    // на аукционе — игрокам; в банк — кнопка в кошельке
    e.preventDefault();
    try {
      showErr('');
      state = await api('deal/voucher-list', authBody());
      store.set(state);
      render();
    } catch (err) {
      showErr(err.message);
    }
    return;
  }
  const vouchBuy = e.target.closest?.('[data-voucher-buy]');
  if (vouchBuy && !vouchBuy.disabled) {
    e.preventDefault();
    try {
      showErr('');
      state = await api('deal/voucher-buy', authBody({ lot_id: Number(vouchBuy.dataset.voucherBuy) }));
      store.set(state);
      render();
    } catch (err) {
      showErr(err.message);
    }
    return;
  }
  if (e.target.id === 'auction-request-btn') {
    e.preventDefault();
    const mateId = Number($('auction-mate')?.value) || 0;
    if (!mateId) {
      showErr('Выбери сокомандника');
      return;
    }
    try {
      showErr('');
      state = await api('deal/auction-request', authBody({ mate_id: mateId }));
      store.set(state);
      render();
    } catch (err) {
      showErr(err.message);
    }
    return;
  }
  if (e.target.closest?.('#pack-fan')) {
    e.preventDefault();
    togglePackPeek();
    return;
  }
  if (!$('pack-peek')?.hidden && !e.target.closest?.('#pack-peek')) closePackPeek();
  const zoomBtn = e.target.closest?.('.card-loupe');
  if (zoomBtn) {
    e.preventDefault();
    e.stopPropagation();
    openCardZoom(zoomBtn.dataset.zoom, zoomBtn);
    return;
  }
  const infoBtn = e.target.closest?.('.card-info');
  if (infoBtn) {
    e.preventDefault();
    e.stopPropagation();
    openCardInfo(infoBtn.dataset.infoTitle, infoBtn.dataset.infoBody);
    return;
  }
  const layUp = e.target.closest?.('[data-lay]');
  if (layUp) {
    e.preventDefault();
    e.stopPropagation();
    (async () => {
      try {
        showErr('');
        const id = Number(layUp.dataset.lay);
        state = await api('round/lay', authBody({ card_id: id }));
        selectedCard = null;
        render();
      } catch (err) {
        showErr(err.message);
      }
    })();
    return;
  }
  if (e.target.id === 'card-info-close' || e.target.id === 'card-info-modal') {
    closeCardInfo();
    return;
  }
  try {
    showErr('');
    if (e.target.id === 'auth-login-btn') {
      const me = await api('auth/login', {
        email: $('auth-email')?.value || '',
        password: $('auth-password')?.value || '',
      });
      accountUser = me.user || null;
      if ($('auth-password')) $('auth-password').value = '';
      render();
      return;
    }
    if (e.target.id === 'auth-register-btn') {
      const me = await api('auth/register', {
        email: $('auth-email')?.value || '',
        password: $('auth-password')?.value || '',
        name: $('auth-name')?.value || $('name')?.value || '',
      });
      accountUser = me.user || null;
      if ($('auth-password')) $('auth-password').value = '';
      render();
      return;
    }
    if (e.target.id === 'auth-logout-btn') {
      const me = await api('auth/logout', {});
      accountUser = me.user || null;
      setupOpen = false;
      render();
      return;
    }
    if (e.target.id === 'hub-create-btn') {
      if (store.get()?.player_id) throw new Error('Сначала выйди из текущей катки');
      openSetup('host');
      return;
    }
    if (e.target.id === 'hub-join-btn') {
      if (store.get()?.player_id) throw new Error('Сначала выйди из текущей катки');
      openSetup('join');
      return;
    }
    if (e.target.id === 'gate-back-btn') {
      closeSetup();
      return;
    }
    if (e.target.id === 'create') {
      if (!accountUser) throw new Error('Сначала войди в аккаунт');
      const nm = ($('name').value || accountUser.display_name || '').trim();
      if (!nm) throw new Error('Как звать за столом?');
      state = await api('session/create', {
        name: nm,
        drink_tag: 'steklyshki',
        pack_id: $('pack').value,
      });
      store.set(state);
      render();
    }
    if (e.target.id === 'join') {
      await doJoin($('join-code').value || pendingJoinCode);
    }
    if (e.target.id === 'goto-join-btn') {
      const code = ($('join-code-host')?.value || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 6);
      if (!code) throw new Error('Введи код комнаты');
      pendingJoinCode = code;
      $('join-code').value = code;
      showGateMode('guest');
      showErr(`Комната ${code} — введи ник и жми «За стол».`);
    }
    if (e.target.id === 'goto-host-btn') {
      pendingJoinCode = null;
      setupOpen = true;
      history.replaceState({}, '', location.pathname);
      showGateMode('host');
      showErr('');
      render();
    }
    if (e.target.id === 'scan-qr-guest-btn') {
      await openQrScan();
    }
    if (e.target.closest('#drink-toggle')) {
      const next = state?.me?.drink_tag === 'blue' ? 'steklyshki' : 'blue';
      state = await api('player/drink', authBody({ drink_tag: next }));
      render();
    }
    if (e.target.closest('#copy-code-btn')) {
      if (!state?.session?.code) throw new Error('Нет кода комнаты');
      await copyText(state.session.code);
      showErr(`Код ${state.session.code} скопирован`);
    }
    if (e.target.closest('#share-invite-btn')) {
      if (!state?.session?.code) throw new Error('Нет кода комнаты');
      const url = joinUrl(state.session.code);
      const text = `UFGium — код ${state.session.code}\n${url}`;
      if (navigator.share) {
        await navigator.share({ title: 'UFGium', text, url });
      } else {
        await copyText(text);
        showErr('Ссылка скопирована — вставь в чат');
      }
    }
    if (e.target.closest('#show-qr-btn')) {
      if (!state?.session?.code) throw new Error('Нет кода комнаты');
      await openQrShow(state.session.code);
    }
    if (e.target.id === 'scan-qr-btn') {
      await openQrScan();
    }
    if (e.target.id === 'bots-btn') {
      state = await api('session/bots', authBody());
      render();
    }
    if (e.target.id === 'bots-tick-btn') {
      state = await api('session/bots-tick', authBody());
      const tick = state.bot_tick;
      if (tick?.action === 'teams') {
        showErr('Боты: волна команд (займы / набор / вход)');
      } else if (tick?.name) {
        const act = tick.action === 'lay' ? 'выложил карту' : (tick.action === 'bet' ? 'поставил' : (tick.action === 'pass' ? 'пас' : 'сходил'));
        showErr(`Бот №${tick.token} ${tick.name}: ${act}`);
      } else {
        showErr('Больше некому ходить в этой фазе');
      }
      render();
    }
    if (e.target.classList?.contains('size-preset')) {
      const size = Number(e.target.dataset.size);
      state = await api('session/table-size', authBody({ size }));
      render();
    }
    if (e.target.id === 'table-size-apply') {
      const size = Number($('table-size-custom').value);
      if (!size) throw new Error('Впиши число игроков');
      state = await api('session/table-size', authBody({ size }));
      render();
    }
    if (e.target.id === 'start-btn') {
      state = await api('session/start', authBody());
      render();
    }
    if (e.target.id === 'end-btn') {
      state = await api('session/end', authBody());
      render();
    }
    const extendBtn = e.target.closest?.('[data-extend]');
    if (extendBtn && extendBtn.closest('#phase-extend')) {
      const seconds = Number(extendBtn.dataset.extend);
      state = await api('round/extend', authBody({ seconds }));
      render();
      showPhaseToast(`Хост добавил +${seconds / 60} мин к этапу`);
    }
    if (e.target.id === 'lay-pass') {
      state = await api('round/lay', authBody({ card_id: null }));
      selectedCard = null;
      render();
    }
    if (e.target.id === 'bet-pass') {
      state = await api('round/pass', authBody());
      render();
    }
    if (e.target.id === 'bet-cancel') {
      state = await api('round/bet-cancel', authBody());
      render();
    }
    if (e.target.id === 'ready-btn') {
      state = await api('round/ready', authBody());
      render();
    }
    if (e.target.id === 'settle-like' || e.target.closest?.('#settle-like')) {
      state = await api('round/settle-ack', authBody({ choice: 'like' }));
      settleDismissed = false;
      render();
    }
    if (e.target.id === 'settle-close' || e.target.closest?.('#settle-close')) {
      settleDismissed = true;
      render();
      return;
    }
    if (e.target.id === 'settle-reopen') {
      settleDismissed = false;
      render();
      return;
    }
    if (e.target.id === 'bet-confirm-no' || e.target.closest?.('#bet-confirm-no') || e.target.id === 'bet-confirm-modal') {
      closeBetConfirm();
      return;
    }
    const amtPick = e.target.closest?.('[data-bet-amt]');
    if (amtPick && !amtPick.disabled && $('bet-confirm-modal') && !$('bet-confirm-modal').classList.contains('hide')) {
      const slot = pendingBetSlot;
      const amount = Math.max(1, Number(amtPick.dataset.betAmt) || 1);
      const split = !!state?.flags?.bet_split;
      const has = (state?.me?.my_bets || []).length > 0;
      closeBetConfirm();
      if (!slot) return;
      // Дробный пыл — докидываем. Без сплита — снимаем старое и ставим заново.
      if (has && !split) {
        state = await api('round/bet-cancel', authBody());
      }
      state = await api('round/bet', authBody({ slot, amount }));
      render();
      return;
    }
    if (e.target.id === 'loan-btn') {
      openLoanModal();
      return;
    }
    if (e.target.id === 'voucher-btn') {
      state = await api('wallet/voucher', authBody());
      render();
    }
    if (e.target.id === 'card-bank-btn') {
      state = await api('wallet/card-bank', authBody());
      render();
    }
    if (e.target.id === 'deposit-btn') {
      state = await api('wallet/deposit', authBody());
      render();
    }
    if (e.target.id === 'team-open-btn') {
      openTeamModal();
      return;
    }
    if (e.target.id === 'team-create-btn') {
      state = await api('team/create', authBody({ name: $('team-name').value || 'Без имени' }));
      pendingTeamInviteId = null;
      render();
      paintTeamModal();
      return;
    }
    if (e.target.id === 'team-finalize-btn') {
      if (e.target.classList.contains('is-struck') || e.target.disabled) return;
      try {
        state = await api('team/finalize', authBody());
        pendingTeamInviteId = null;
        render();
        paintTeamModal();
      } catch (err) {
        const finCost = $('team-finalize-cost');
        if (finCost) finCost.textContent = err.message || 'Не удалось завершить';
        openNotice('Нельзя завершить создание', err.message || 'Проверь взносы участников (по 1 монетке)');
        showErr(err.message);
      }
      return;
    }
    const kickBtn = e.target.closest?.('[data-team-kick]');
    if (kickBtn) {
      state = await api('team/kick', authBody({ member_id: Number(kickBtn.dataset.teamKick) }));
      pendingTeamInviteId = null;
      render();
      paintTeamModal();
      return;
    }
    if (e.target.closest?.('[data-team-replace-cancel]')) {
      pendingTeamInviteId = null;
      paintTeamModal();
      return;
    }
    const replaceBtn = e.target.closest?.('[data-team-replace]');
    if (replaceBtn && pendingTeamInviteId) {
      state = await api('team/invite', authBody({
        to_player_id: pendingTeamInviteId,
        replace_player_id: Number(replaceBtn.dataset.teamReplace),
      }));
      pendingTeamInviteId = null;
      render();
      paintTeamModal();
      return;
    }
    const infoBtn = e.target.closest?.('[data-team-info]');
    if (infoBtn) {
      const pick = infoBtn.closest('.team-pick');
      const open = pick?.classList.contains('is-info-open');
      $('team-free-grid')?.querySelectorAll('.team-pick.is-info-open').forEach((el) => el.classList.remove('is-info-open'));
      if (pick && !open) pick.classList.add('is-info-open');
      return;
    }
    const inviteBtn = e.target.closest?.('[data-team-invite]');
    if (inviteBtn && !inviteBtn.disabled) {
      const toId = Number(inviteBtn.dataset.teamInvite);
      const team = myTeam(state.me, state.teams);
      const nonCap = (team?.members || []).filter((m) => m.id !== team?.captain_id);
      if (team?.status === 'forming' && nonCap.length >= 2) {
        pendingTeamInviteId = toId;
        paintTeamModal();
        return;
      }
      state = await api('team/invite', authBody({ to_player_id: toId }));
      pendingTeamInviteId = null;
      render();
      paintTeamModal();
    }
    if (e.target.dataset.acceptTeam) {
      const tid = Number(e.target.dataset.acceptTeam);
      if ((Number(state?.me?.balance) || 0) < 1) {
        openTopUpForTeam(tid);
        return;
      }
      try {
        state = await api('team/accept', authBody({ team_id: tid }));
        render();
      } catch (err) {
        if (/монет/i.test(err.message || '')) {
          openTopUpForTeam(tid);
        } else {
          throw err;
        }
      }
    }
    if (e.target.dataset.declineTeam) {
      state = await api('team/decline', authBody({ team_id: Number(e.target.dataset.declineTeam) }));
      render();
    }
    if (e.target.dataset.repay) {
      state = await api('wallet/p2p-repay', authBody({ lender_id: Number(e.target.dataset.repay) }));
      render();
    }
    const redeemOne = e.target.closest?.('[data-redeem-voucher]');
    if (redeemOne && !redeemOne.disabled) {
      state = await api('wallet/redeem', authBody({ voucher_id: Number(redeemOne.dataset.redeemVoucher) }));
      render();
      return;
    }
    if (e.target.id === 'leave') {
      forceStartScreen();
    }
    const card = e.target.closest('[data-card]');
    if (card && state?.session?.status === 'playing') {
      const id = Number(card.dataset.card);
      selectedCard = selectedCard === id ? null : id;
      render();
    }
    const plus = e.target.closest?.('[data-bet-slot]');
    if (plus) {
      e.preventDefault();
      e.stopPropagation();
      openBetConfirm(Number(plus.dataset.betSlot));
      return;
    }
  } catch (err) {
    showErr(err.message);
  }
});

function betCoinsAccusative(n) {
  const a = Math.abs(Number(n) || 0);
  const mod10 = a % 10;
  const mod100 = a % 100;
  let word = 'монет';
  if (mod100 < 11 || mod100 > 14) {
    if (mod10 === 1) word = 'монету';
    else if (mod10 >= 2 && mod10 <= 4) word = 'монеты';
  }
  return `${a} ${word}`;
}

function betOnSlotNow(slot) {
  return (state?.me?.my_bets || [])
    .filter((b) => Number(b.slot) === Number(slot))
    .reduce((sum, b) => sum + (Number(b.amount) || 0), 0);
}

/** Сколько можно поставить одним кликом на слот. */
function maxBetAmountNow(slot) {
  const me = state?.me || {};
  const flags = state?.flags || {};
  const slotCap = Math.max(1, Number(flags.bet_max_per_slot) || 1);
  const totalCap = Math.max(1, Number(flags.bet_total_cap) || 1);
  const myTotal = Number(me.bet_total) || 0;
  const has = (me.my_bets || []).length > 0;
  const split = !!flags.bet_split;
  const onSlot = betOnSlotNow(slot);
  const slotLeft = Math.max(0, slotCap - onSlot);

  if (split || !has) {
    const bal = Number(me.balance) || 0;
    const left = Math.max(0, Number(me.bet_left) || Math.max(0, totalCap - myTotal));
    return Math.max(0, Math.min(slotLeft, left, bal));
  }
  // Без сплита: перестановка — баланс вернётся после снятия.
  const bal = (Number(me.balance) || 0) + myTotal;
  return Math.max(0, Math.min(slotCap, totalCap, bal));
}

function paintBetConfirmAmount() {
  const slot = pendingBetSlot;
  const has = (state?.me?.my_bets || []).length > 0;
  const split = !!state?.flags?.bet_split;
  const max = maxBetAmountNow(slot);
  const showTo = Math.max(1, Number(state?.flags?.bet_max_per_slot) || 1);
  const left = Math.max(0, Number(state?.me?.bet_left) || 0);
  const verb = has && !split ? 'Переставить' : 'Поставить';
  const row = $('bet-amt-row');
  if (row) {
    row.innerHTML = '';
    const bal = Number(state?.me?.balance) || 0;
    const refundBal = bal + (has && !split ? (Number(state?.me?.bet_total) || 0) : 0);
    for (let n = 1; n <= showTo; n += 1) {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.dataset.betAmt = String(n);
      btn.textContent = `${verb} ${betCoinsAccusative(n)}`;
      btn.disabled = n > max;
      if (n > max) {
        btn.title = n > refundBal
          ? 'Не хватает монет'
          : (split && n > left
            ? `Осталось ${left} из лимита за тур`
            : 'Сейчас нельзя');
      }
      row.appendChild(btn);
    }
  }
  const text = $('bet-confirm-text');
  if (text && slot) {
    if (has && !split) {
      text.textContent = `Снять текущую и выбрать сумму на карту #${slot}.`;
    } else if (has && split) {
      text.textContent = `Карта #${slot} — осталось ${left} из лимита.`;
    } else {
      text.textContent = `Карта #${slot} — сколько ставим?`;
    }
  }
}

function openBetConfirm(slot) {
  pendingBetSlot = slot;
  const has = (state?.me?.my_bets || []).length > 0;
  const split = !!state?.flags?.bet_split;
  const title = $('bet-confirm-title');
  if (title) {
    title.textContent = has && !split ? 'Переставить ставку?' : 'Поставить ставку?';
  }
  paintBetConfirmAmount();
  $('bet-confirm-modal')?.classList.remove('hide');
}

function closeBetConfirm() {
  pendingBetSlot = null;
  pendingBetAmount = 1;
  $('bet-confirm-modal')?.classList.add('hide');
}

async function takeLoan(amount) {
  showErr('');
  state = await api('wallet/loan', authBody({ amount }));
  closeLoanModal();
  render();
  await tryAcceptPendingTeam();
}

function openLoanModal() {
  const limit = Math.max(1, Number(state?.session?.loan_limit) || 3);
  const text = $('loan-modal-text');
  if (text) {
    text.textContent = limit > 3
      ? `Лимит векселя — ${limit}. Можно взять 3 или весь лимит.`
      : `Лимит векселя — ${limit}.`;
  }
  const row = $('loan-amt-row');
  if (row) {
    row.innerHTML = '';
    const amounts = limit > 3 ? [3, limit] : [limit];
    for (const n of amounts) {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.dataset.loanAmt = String(n);
      btn.textContent = n === limit && limit > 3
        ? `Занять ${n} · весь лимит`
        : `Занять ${n}`;
      row.appendChild(btn);
    }
  }
  $('loan-modal')?.classList.remove('hide');
}

function closeLoanModal() {
  $('loan-modal')?.classList.add('hide');
}

document.getElementById('qr-file')?.addEventListener('change', async (e) => {
  try {
    showErr('');
    $('qr-scan-err').textContent = '';
    await decodeQrFromFile(e.target.files?.[0]);
  } catch (err) {
    $('qr-scan-err').textContent = err.message || 'Не удалось прочитать QR';
  }
});

document.getElementById('card-zoom-close')?.addEventListener('click', (e) => {
  e.preventDefault();
  e.stopPropagation();
  closeCardZoom();
});
document.getElementById('card-modal')?.addEventListener('click', (e) => {
  if (e.target.id === 'card-modal') closeCardZoom();
});
document.getElementById('rules-open')?.addEventListener('click', (e) => {
  e.preventDefault();
  openRules();
});
document.getElementById('rail-rules')?.addEventListener('click', (e) => {
  e.preventDefault();
  setRailNavOn('rail-rules');
  openRules();
});
document.getElementById('rail-rank')?.addEventListener('click', (e) => {
  e.preventDefault();
  setRailNavOn('rail-rank');
  openRank();
});
document.getElementById('rail-cards')?.addEventListener('click', (e) => {
  e.preventDefault();
  setRailNavOn('rail-cards');
  document.querySelector('#game .tray')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
});
document.getElementById('rail-bank')?.addEventListener('click', (e) => {
  e.preventDefault();
  setRailNavOn('rail-bank');
  $('econ')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
});
document.getElementById('rules-close')?.addEventListener('click', (e) => {
  e.preventDefault();
  e.stopPropagation();
  closeRules();
});
document.getElementById('rules-modal')?.addEventListener('click', (e) => {
  if (e.target.id === 'rules-modal') closeRules();
});
document.getElementById('rules-tabs')?.addEventListener('click', (e) => {
  const tab = e.target.closest('[data-rules-tab]');
  if (!tab) return;
  rulesTab = tab.dataset.rulesTab;
  paintRulesTabs();
});

document.getElementById('ledger-tabs')?.addEventListener('click', (e) => {
  const tab = e.target.closest('[data-ledger-tab]');
  if (!tab || !state) return;
  ledgerTab = tab.dataset.ledgerTab || 'all';
  renderLedger(state.ledger || [], state.players || []);
});

document.getElementById('loan-cancel')?.addEventListener('click', (e) => {
  e.preventDefault();
  closeLoanModal();
});
document.getElementById('loan-modal')?.addEventListener('click', async (e) => {
  if (e.target.id === 'loan-modal' || e.target.closest?.('#loan-cancel')) {
    closeLoanModal();
    return;
  }
  const pick = e.target.closest?.('[data-loan-amt]');
  if (!pick || pick.disabled) return;
  try {
    await takeLoan(Math.max(1, Number(pick.dataset.loanAmt) || 3));
  } catch (err) {
    showErr(err.message);
  }
});

document.getElementById('topup-cancel')?.addEventListener('click', (e) => {
  e.preventDefault();
  pendingAcceptTeamId = null;
  closeTopUp();
});
document.getElementById('topup-modal')?.addEventListener('click', (e) => {
  if (e.target.id === 'topup-modal') {
    pendingAcceptTeamId = null;
    closeTopUp();
  }
});
document.getElementById('topup-loan')?.addEventListener('click', (e) => {
  e.preventDefault();
  closeTopUp();
  openLoanModal(); // по умолчанию весь лимит (3 / 5)
});
document.getElementById('topup-voucher')?.addEventListener('click', async (e) => {
  e.preventDefault();
  const keepTeam = pendingAcceptTeamId;
  try {
    showErr('');
    state = await api('wallet/voucher', authBody());
    closeTopUp();
    render();
    pendingAcceptTeamId = keepTeam;
    if (blankVoucherCount(state.me) > 0 && state.flags?.loan_bank && keepTeam) {
      openTopUpForTeam(keepTeam);
    }
  } catch (err) {
    showErr(err.message);
  }
});

document.getElementById('rank-open')?.addEventListener('click', (e) => {
  e.preventDefault();
  openRank();
});
document.getElementById('rank-close')?.addEventListener('click', (e) => {
  e.preventDefault();
  e.stopPropagation();
  closeRank();
});
document.getElementById('rank-modal')?.addEventListener('click', (e) => {
  if (e.target.id === 'rank-modal') closeRank();
});
document.getElementById('communique-open')?.addEventListener('click', (e) => {
  e.preventDefault();
  openCommunique(true);
});
document.getElementById('communique-close')?.addEventListener('click', (e) => {
  e.preventDefault();
  e.stopPropagation();
  closeCommunique();
});
document.getElementById('communique-close-btn')?.addEventListener('click', (e) => {
  e.preventDefault();
  closeCommunique();
});
document.getElementById('communique-modal')?.addEventListener('click', (e) => {
  if (e.target.id === 'communique-modal') closeCommunique();
});
document.getElementById('communique-dl-md')?.addEventListener('click', async (e) => {
  e.preventDefault();
  try {
    const data = await loadCommunique(false);
    const code = data.communique?.meta?.code || 'session';
    downloadText(`ufgium-${code}-communique.md`, data.markdown || '', 'text/markdown;charset=utf-8');
  } catch (err) {
    showErr(err.message);
  }
});
document.getElementById('communique-dl-json')?.addEventListener('click', async (e) => {
  e.preventDefault();
  try {
    const data = await loadCommunique(false);
    const code = data.communique?.meta?.code || 'session';
    downloadText(
      `ufgium-${code}-communique.json`,
      JSON.stringify(data.communique, null, 2),
      'application/json;charset=utf-8'
    );
  } catch (err) {
    showErr(err.message);
  }
});
document.getElementById('communique-dl-xls')?.addEventListener('click', async (e) => {
  e.preventDefault();
  try {
    const data = await loadCommunique(false);
    const code = data.communique?.meta?.code || 'session';
    downloadText(
      `ufgium-${code}-communique.xls`,
      data.excel_xml || '',
      'application/vnd.ms-excel;charset=utf-8'
    );
  } catch (err) {
    showErr(err.message);
  }
});
document.getElementById('rank-tabs')?.addEventListener('click', (e) => {
  const tab = e.target.closest('[data-rank-tab]');
  if (!tab) return;
  rankTab = tab.dataset.rankTab;
  paintRankTabs();
});

document.getElementById('team-close')?.addEventListener('click', (e) => {
  e.preventDefault();
  e.stopPropagation();
  closeTeamModal();
});
document.getElementById('team-modal')?.addEventListener('click', (e) => {
  if (e.target.id === 'team-modal') closeTeamModal();
});
document.getElementById('notice-ok')?.addEventListener('click', (e) => {
  e.preventDefault();
  closeNotice();
});
document.getElementById('notice-modal')?.addEventListener('click', (e) => {
  if (e.target.id === 'notice-modal') closeNotice();
});

document.getElementById('invite-modal-close')?.addEventListener('click', (e) => {
  e.preventDefault();
  e.stopPropagation();
  closeInviteModal();
});

document.getElementById('invite-modal')?.addEventListener('click', (e) => {
  if (e.target.id === 'invite-modal') closeInviteModal();
});

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && !$('pack-peek')?.hidden) {
    closePackPeek();
    return;
  }
  if (e.key === 'Escape' && !$('card-modal').classList.contains('hide')) {
    closeCardZoom();
  }
  if (e.key === 'Escape' && !$('card-info-modal')?.classList.contains('hide')) {
    closeCardInfo();
  }
  if (e.key === 'Escape' && !$('bet-confirm-modal')?.classList.contains('hide')) {
    closeBetConfirm();
  }
  if (e.key === 'Escape' && !$('loan-modal')?.classList.contains('hide')) {
    closeLoanModal();
  }
  if (e.key === 'Escape' && !$('invite-modal').classList.contains('hide')) {
    closeInviteModal();
  }
  if (e.key === 'Escape' && !$('rules-modal').classList.contains('hide')) {
    closeRules();
  }
  if (e.key === 'Escape' && !$('rank-modal')?.classList.contains('hide')) {
    closeRank();
  }
  if (e.key === 'Escape' && !$('communique-modal')?.classList.contains('hide')) {
    closeCommunique();
  }
  if (e.key === 'Escape' && !$('notice-modal')?.classList.contains('hide')) {
    closeNotice();
    return;
  }
  if (e.key === 'Escape' && !$('topup-modal')?.classList.contains('hide')) {
    pendingAcceptTeamId = null;
    closeTopUp();
    return;
  }
  if (e.key === 'Escape' && !$('team-modal')?.classList.contains('hide')) {
    closeTeamModal();
  }
});

(function initTheme() {
  const btn = document.getElementById('theme');
  if (!btn) return;
  const paint = (light) => {
    document.documentElement.classList.toggle('light', light);
    btn.classList.toggle('light', light);
  };
  paint(document.documentElement.classList.contains('light'));
  btn.addEventListener('click', () => {
    const light = !document.documentElement.classList.contains('light');
    paint(light);
    try { localStorage.setItem('ufgium-theme', light ? 'light' : 'dark'); } catch (e) {}
  });
})();

window.addEventListener('load', async () => {
  const params = new URLSearchParams(location.search);
  const fromLink = (params.get('join') || params.get('code') || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 6);
  const forceLeave = params.get('reset') === '1' || params.get('leave') === '1';

  if (params.get('auth_error')) {
    showErr(params.get('auth_error'));
  }

  // Явный выход. Если в ссылке ещё и join= — оставляем приглашение в URL.
  if (forceLeave) {
    forceStartScreen();
    history.replaceState({}, '', fromLink ? `/?join=${fromLink}` : location.pathname);
  } else if (claimSeatFromParams(params)) {
    history.replaceState({}, '', location.pathname);
  }

  if (fromLink) {
    pendingJoinCode = fromLink;
    $('join-code').value = fromLink;
  }

  const remembered = store.lastName();
  if (remembered) {
    if ($('name-guest') && !$('name-guest').value) $('name-guest').value = remembered;
    if ($('name') && !$('name').value) $('name').value = remembered;
  }

  paintPackFan();
  $('pack')?.addEventListener('change', paintPackFan);

  try {
    const me = await api('auth/me', {}, 'GET');
    accountUser = me.user || null;
    const vkBtn = $('auth-vk-btn');
    if (vkBtn && me.vk_enabled === false) {
      vkBtn.title = 'VK ID ещё не настроен на сервере (vk_app_id / vk_secure_key)';
    }
  } catch (e) {
    accountUser = null;
  }

  if (params.get('auth') === 'vk_ok' || params.get('auth_error')) {
    history.replaceState({}, '', fromLink ? `/?join=${fromLink}` : location.pathname);
  }

  render();

  const auth = store.get();
  const authCode = String(auth?.code || '').toUpperCase();
  const inviteOtherTable = !!(fromLink && authCode && fromLink !== authCode);

  if (!accountUser) {
    // Ждём логин — стол после аккаунта.
  } else if (inviteOtherTable) {
    state = null;
    showGateMode('guest');
    showErr(
      `Приглашение за стол ${fromLink}. На устройстве ещё висит катка ${authCode} — `
      + `ниже зайди новым ником или нажми «Выйти с этого устройства» в старой, если она открыта.`
    );
    render();
  } else if (auth) {
    try {
      await refresh();
      if (fromLink && state?.session?.code && fromLink === state.session.code) {
        history.replaceState({}, '', location.pathname);
      }
    } catch (e) {
      state = null;
      if (e.status === 401 || e.status === 403) {
        const stale = store.get();
        store.clear();
        if (fromLink || stale?.code) {
          pendingJoinCode = fromLink || stale.code;
          showErr(`Сессия устарела. Катка ${pendingJoinCode}.`);
        } else {
          showErr(e.message || 'Сессия устарела');
        }
      } else {
        showErr((e.message || 'Сервер недоступен') + ' — жми «Вернуться в катку».');
      }
      render();
    }
  } else if (fromLink) {
    showGateMode('guest');
    showErr(`Стол ${fromLink}. Жми «За стол» под своим аккаунтом.`);
    render();
  }
  timer = setInterval(() => { if (store.get()) refresh().catch(() => {}); }, 2000);
  clockTimer = setInterval(() => { tickPhaseClock(); }, 1000);
});

document.getElementById('resume-btn')?.addEventListener('click', async (e) => {
  e.preventDefault();
  try {
    showErr('');
    await refresh();
  } catch (err) {
    showErr(err.message);
  }
});
document.getElementById('resume-leave')?.addEventListener('click', (e) => {
  e.preventDefault();
  forceStartScreen();
});
