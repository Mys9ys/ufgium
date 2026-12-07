<!DOCTYPE html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>UFGium — Департамент странных синих дел</title>
  <link rel="icon" href="/assets/favicon.png" type="image/png" sizes="32x32">
  <link rel="stylesheet" href="/assets/app.css?v=table115">
  <script>
    try { if (localStorage.getItem('ufgium-theme') === 'light') document.documentElement.classList.add('light'); } catch (e) {}
  </script>
  <script src="https://unpkg.com/@vkontakte/vk-bridge/dist/browser.min.js" defer></script>
  <script src="/assets/vk.js?v=1" defer></script>
</head>
<body>
  <div id="busy" class="busy hide" hidden aria-hidden="true" role="status" aria-live="polite" aria-label="Запрос выполняется">
    <div class="busy-card">
      <div class="busy-coins" aria-hidden="true">
        <span class="busy-coin c1"><i></i></span>
        <span class="busy-coin c2"><i></i></span>
        <span class="busy-coin c3"><i></i></span>
        <span class="busy-coin c4"><i></i></span>
        <span class="busy-coin c5"><i></i></span>
        <span class="busy-pile"></span>
      </div>
      <p class="busy-label">Монеты в работе…</p>
    </div>
  </div>
  <div class="stage">
  <header>
    <button type="button" class="theme" id="theme" aria-label="Светлая или тёмная тема">
      <span class="sun" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4" fill="currentColor" stroke="none"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M19.1 4.9l-1.4 1.4M6.3 17.7l-1.4 1.4"/></svg></span>
      <span class="moon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M15 3a9 9 0 1 0 6 14A7 7 0 0 1 15 3z"/></svg></span>
      <i class="knob"></i>
    </button>
    <h1>UFGIUM</h1>
    <p>Департамент странных синих дел · урок финансовой грамотности</p>
  </header>
  <div class="wrap">
    <div id="err" class="err"></div>

    <section id="account-gate" class="card">
      <div id="auth-login-pane">
        <h2 class="account-title">Вход</h2>
        <p class="muted account-lead">Сначала аккаунт — потом стол. VK и сайт — один профиль.</p>
        <a class="auth-vk" id="auth-vk-btn" href="/api/auth/vk/start">Войти через VK</a>
        <div class="auth-or" aria-hidden="true"><span>или почта</span></div>
        <div id="auth-forms" class="auth-forms">
          <div>
            <label>Email</label>
            <input id="auth-email" type="email" autocomplete="email" placeholder="you@mail.ru">
          </div>
          <div>
            <label>Пароль</label>
            <input id="auth-password" type="password" autocomplete="current-password" placeholder="от 6 символов">
          </div>
          <div>
            <label>Имя за столом</label>
            <input id="auth-name" autocomplete="nickname" placeholder="Как звать (для регистрации)">
          </div>
          <div class="auth-actions">
            <button type="button" id="auth-login-btn">Войти по почте</button>
            <button type="button" class="ghost" id="auth-register-btn">Создать аккаунт</button>
          </div>
        </div>
      </div>

      <div id="account-hub-pane" hidden>
        <h2 class="account-title">Кабинет</h2>
        <p class="account-user" id="auth-user-line"></p>
        <div id="hub-resume" class="hub-resume hide" hidden>
          <p class="muted" style="margin:0 0 6px">Катка на этом устройстве</p>
          <div class="code" id="resume-code">————</div>
          <p class="muted" id="resume-hint" style="margin-top:8px"></p>
          <div class="row" style="margin-top:12px">
            <button type="button" id="resume-btn">Вернуться в катку</button>
            <button type="button" class="ghost" id="resume-leave">Выйти из катки</button>
          </div>
        </div>
        <div class="hub-actions" id="hub-actions">
          <button type="button" id="hub-create-btn">Создать катку</button>
          <button type="button" class="ghost" id="hub-join-btn">Войти по коду</button>
          <a class="btn-link btn-rating" href="/rating.php">Рейтинги</a>
          <button type="button" class="ghost" id="auth-logout-btn">Выйти из аккаунта</button>
        </div>
      </div>
    </section>

    <section id="gate" class="card hide" hidden>
      <button type="button" class="ghost gate-back" id="gate-back-btn">← В кабинет</button>
      <!-- Хост: создать стол -->
      <div id="gate-host">
        <div class="row">
          <div>
            <label>Имя</label>
            <input id="name" placeholder="Как звать за столом">
          </div>
          <div class="pack-field">
            <label>Колода</label>
            <div class="pack-row">
              <select id="pack">
                <option value="ink-yard">Чернильный Ярд</option>
                <option value="blue-dossier">Синее досье</option>
                <option value="balcony-tales">Балконные сказки</option>
              </select>
              <button type="button" class="pack-fan" id="pack-fan" aria-label="Показать карты колоды" aria-expanded="false"></button>
            </div>
            <div class="pack-peek" id="pack-peek" hidden>
              <p class="pack-peek-name" id="pack-peek-name"></p>
              <div class="pack-peek-cards" id="pack-peek-cards"></div>
            </div>
          </div>
        </div>
        <div class="row" style="margin-top:12px">
          <button id="create">Создать катку</button>
        </div>
        <div class="invite-box" style="margin-top:14px">
          <label>Уже есть код?</label>
          <div class="row">
            <input id="join-code-host" placeholder="Код комнаты" maxlength="6" style="text-transform:uppercase" autocomplete="off">
            <button class="ghost" id="goto-join-btn" type="button">К входу</button>
            <button class="ghost" id="scan-qr-btn" type="button">Сканировать QR</button>
          </div>
          <p class="muted" style="margin-top:8px">Хост создаёт стол и кидает QR/ссылку. Гости заходят без экрана «создать».</p>
        </div>
      </div>

      <!-- Гость: только присоединение -->
      <div id="gate-guest" class="hide">
        <p class="muted" style="margin:0 0 6px">Тебя пригласили за стол</p>
        <div class="code" id="guest-code-show">————</div>
        <p class="muted" id="guest-hint" style="margin-top:8px">Ник подставится из аккаунта. Если уже играл с этого устройства — жми «Вернуться в катку» выше.</p>
        <div style="margin-top:12px">
          <label>Как звать сегодня</label>
          <input id="name-guest" placeholder="Ник на этот вечер" autocomplete="nickname">
        </div>
        <input type="hidden" id="join-code" value="">
        <div class="row" style="margin-top:12px">
          <button id="join">За стол</button>
          <button class="ghost" id="scan-qr-guest-btn" type="button">Сканировать другой QR</button>
          <button class="ghost" id="goto-host-btn" type="button">Я хост — создать свою</button>
        </div>
      </div>
    </section>

    <section id="game" class="hide">
      <aside class="play-rail" id="play-rail" aria-label="Быстрые действия" hidden>
        <div class="rail-round" id="rail-round" title="Тур">—</div>
        <div class="kit rail-kit" id="kit">
          <span id="bar-coins"></span>
          <span id="bar-blank" class="blank hide" title="Вексель"></span>
        </div>
        <div class="kit marks rail-marks" id="marks">
          <span id="side-dot" class="side-dot" title="Сторона"></span>
          <button type="button" class="drink-toggle steklyshki" id="drink-toggle" title="Стеклышки / синие" aria-label="Рюмка">
            <svg class="shot" viewBox="0 0 32 32" aria-hidden="true">
              <path class="bowl" d="M6.2 5.2h19.6L23.2 16.4c-.5 2.7-3.1 4.5-7.2 4.5s-6.7-1.8-7.2-4.5L6.2 5.2z"/>
              <path class="pour" d="M9.2 10.2h13.6l-1.2 5.1c-.35 1.7-2.2 2.9-5.6 2.9s-5.25-1.2-5.6-2.9l-1.2-5.1z"/>
              <rect class="stem" x="14.5" y="20.6" width="3" height="3.8" rx=".3"/>
              <ellipse class="foot" cx="16" cy="25.6" rx="6.4" ry="1.6"/>
            </svg>
            <span class="drink-label" id="drink-label">Стеклышки</span>
          </button>
          <span class="rail-team-id hide" id="rail-team-id" title="Команда" hidden aria-hidden="true">—</span>
          <span class="team-plus hide" id="team-plus" hidden aria-hidden="true">+</span>
        </div>
        <div class="rail-nav" role="toolbar" aria-label="Разделы">
          <button type="button" class="rail-btn" id="rail-cards" title="Карты" aria-label="Карты">
            <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"><rect x="4.2" y="5.2" width="10.2" height="13.6" rx="1.4"/><path d="M10.4 3.8h7.2a1.4 1.4 0 0 1 1.4 1.4v12.4"/></g></svg>
          </button>
          <button type="button" class="rail-btn" id="rail-bank" title="Банк" aria-label="Банк">
            <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10.2 12 5.2l8 5"/><path d="M6.2 10.2v6.4M10 10.2v6.4M14 10.2v6.4M17.8 10.2v6.4"/><path d="M4.2 18.8h15.6"/></g></svg>
          </button>
          <button type="button" class="rail-btn" id="rail-rank" title="Рейтинг" aria-label="Рейтинг">
            <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 19V11"/><path d="M12 19V5"/><path d="M19 19v-7"/></g></svg>
          </button>
          <button type="button" class="rail-btn" id="rail-rules" title="Правила" aria-label="Правила">
            <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2.8v15.4"/><path d="M8 20.8h8"/><path d="M4.2 7.2h15.6"/><path d="M4.2 7.2v1.6c0 2.1 1.3 3.5 3 3.5s3-1.4 3-3.5V7.2"/><path d="M13.8 7.2v1.6c0 2.1 1.3 3.5 3 3.5s3-1.4 3-3.5V7.2"/></g></svg>
            <span class="rules-alert hide" id="rules-alert" hidden aria-hidden="true">!</span>
          </button>
        </div>
      </aside>
      <div class="play-main">
      <div class="card">
        <div id="invite-block" class="invite-tile">
          <div class="invite-head">
            <div class="invite-code-wrap">
              <div class="muted">Код комнаты</div>
              <div class="code" id="code"></div>
            </div>
            <div class="invite-actions" id="invite-actions">
              <button type="button" class="invite-ico" id="copy-code-btn" title="Копировать код" aria-label="Копировать код">
                <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"><rect x="8.2" y="8.2" width="11.2" height="11.2" rx="2"/><path d="M6.4 15.2H5.2A1.8 1.8 0 0 1 3.4 13.4V5.2A1.8 1.8 0 0 1 5.2 3.4h8.2A1.8 1.8 0 0 1 15.2 5.2v1.2"/></g></svg>
              </button>
              <button type="button" class="invite-ico" id="share-invite-btn" title="Отправить ссылку" aria-label="Отправить ссылку">
                <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="6.2" cy="12" r="2.2"/><circle cx="17" cy="6.2" r="2.2"/><circle cx="17" cy="17.8" r="2.2"/><path d="M8.2 11.1 14.8 7.3M8.3 12.9l6.5 3.7"/></g></svg>
              </button>
              <button type="button" class="invite-ico on" id="show-qr-btn" title="QR-код" aria-label="QR-код">
                <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"><path d="M4 4h6.2v6.2H4zM13.8 4H20v6.2h-6.2zM4 13.8h6.2V20H4z"/><path d="M13.8 13.8h2.4V16H13.8zM18.2 13.8H20V16h-1.8zM13.8 18.2H16V20h-2.2zM17.4 17.4H20V20h-2.6z"/></g></svg>
              </button>
            </div>
          </div>
          <div class="muted invite-url" id="invite-url"></div>
        </div>
        <div class="muted" id="meta"></div>
        <div id="table-size-box" class="table-size-box hide">
          <div class="table-size-head">
            <div>
              <div class="muted">За столом</div>
              <div class="table-size-count" id="table-size-count">— / —</div>
            </div>
            <div class="muted table-size-caption">места · добить ботами</div>
          </div>
          <div class="row" id="table-size-presets">
            <button type="button" class="ghost size-preset" data-size="6">6</button>
            <button type="button" class="ghost size-preset" data-size="12">12</button>
            <button type="button" class="ghost size-preset" data-size="24">24</button>
            <input id="table-size-custom" type="number" min="2" max="24" placeholder="своё" style="width:88px">
            <button type="button" class="ghost" id="table-size-apply">Ок</button>
          </div>
          <div class="muted" id="table-size-hint"></div>
        </div>
        <div class="bar-line">
          <div id="who"></div>
          <div class="row" id="host-actions">
            <button id="start-btn">Начать игру</button>
            <button class="ghost" id="bots-btn">Добить ботами</button>
            <button class="ghost hide" id="bots-tick-btn" type="button" title="Сначала волна команд ботов, потом один ход выкладки/ставки">След. бот</button>
            <button class="danger" id="end-btn" title="Закончить катку"><span class="long">Закончить катку</span><span class="short">Конец</span></button>
          </div>
          <button class="ghost" id="leave" title="Выйти с этого устройства" aria-label="Выйти">
            <span class="long">Выйти с этого устройства</span>
            <svg class="short door" viewBox="0 0 24 24" aria-hidden="true">
              <path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" d="M7 3.5h8.2A1.6 1.6 0 0 1 16.8 5.1V20.5H7V3.5z"/>
              <circle cx="14.2" cy="12" r="1" fill="currentColor"/>
            </svg>
          </button>
        </div>
        <div id="lobby-box" class="lobby-box hide" hidden></div>
      </div>

      <div class="grid">
        <div>
          <div class="card hide" id="actions-card">
            <div class="muted" id="bet-cap"></div>
            <div class="row bet-actions" style="margin-top:8px">
              <button class="ghost hide" id="bet-pass" type="button">Пас</button>
              <button class="ghost hide" id="bet-cancel" type="button">Снять ставку</button>
              <button class="hide" id="ready-btn" type="button">Готов</button>
            </div>
          </div>
          <div class="card table-card">
            <div class="table-head" id="table-head">
              <div class="phase-bar" id="phase-bar">
                <div class="stand-row">
                  <span class="round-bubble" id="round-bubble">Стол</span>
                  <span class="phase-label hide" id="phase-label"></span>
                  <span class="phase-clock hide" id="phase-clock" aria-live="polite">—:—</span>
                  <div class="stand-seals">
                    <button type="button" class="rules-seal" id="rank-open" aria-label="Рейтинг" title="Рейтинг">
                      <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true">
                        <g fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                          <path d="M5 19V11"/>
                          <path d="M12 19V5"/>
                          <path d="M19 19v-7"/>
                        </g>
                      </svg>
                    </button>
                    <button type="button" class="rules-seal" id="rules-open" aria-label="Правила игры" title="Правила">
                      <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true">
                        <g fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                          <path d="M12 2.8v15.4"/>
                          <path d="M8 20.8h8"/>
                          <path d="M4.2 7.2h15.6"/>
                          <path d="M4.2 7.2v1.6c0 2.1 1.3 3.5 3 3.5s3-1.4 3-3.5V7.2"/>
                          <path d="M13.8 7.2v1.6c0 2.1 1.3 3.5 3 3.5s3-1.4 3-3.5V7.2"/>
                        </g>
                      </svg>
                    </button>
                  </div>
                </div>
                <div class="side-frame hide" id="side-frame"></div>
                <div class="phase-extend hide" id="phase-extend" hidden>
                  <span class="muted phase-extend-label">Продлить</span>
                  <button type="button" class="ghost phase-extend-btn" data-extend="60">+1м</button>
                  <button type="button" class="ghost phase-extend-btn" data-extend="180">+3м</button>
                  <button type="button" class="ghost phase-extend-btn" data-extend="300">+5м</button>
                  <button type="button" class="ghost phase-extend-btn" data-extend="600">+10м</button>
                </div>
                <div class="phase-toast hide" id="phase-toast" role="status" aria-live="assertive" hidden></div>
              </div>
              <p class="situation-bubble hide" id="situation-bubble"><span id="situation"></span></p>
            </div>
            <div class="lights" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></div>
            <div class="seat-plate" id="seat-plate" aria-hidden="true">
              <div class="seat-plate-top">
                <span class="seat-plate-num" id="seat-plate-num"></span>
                <span class="seat-plate-name" id="seat-plate-name"></span>
              </div>
              <hr class="seat-plate-rule">
              <div class="seat-plate-bio" id="seat-plate-bio"></div>
              <div class="seat-plate-gold" id="seat-plate-gold"></div>
            </div>
            <div class="felt-wrap">
              <div id="seat-ring" class="seat-ring"></div>
              <div class="felt-core">
                <div class="table-view">
                  <div class="felt-table">
                  <div id="empty-table" class="empty-table table-scroll" hidden>
                    <div class="empty-spread">
                      <div class="slot-ghost" aria-hidden="true"></div>
                      <div class="slot-ghost" aria-hidden="true"></div>
                      <div class="slot-ghost" aria-hidden="true"></div>
                      <div class="slot-ghost" aria-hidden="true"></div>
                    </div>
                  </div>
                  <div id="board" class="hand table-scroll" hidden></div>
                  <div id="lay-pile" class="lay-pile" hidden aria-hidden="true">
                    <img class="lay lay-1" src="/assets/card-back.jpg" alt="">
                    <img class="lay lay-2" src="/assets/card-back.jpg" alt="">
                    <img class="lay lay-3" src="/assets/card-back.jpg" alt="">
                    <img class="lay lay-4" src="/assets/card-back.jpg" alt="">
                    <b class="lay-count">24</b>
                  </div>
                  <div id="settle-overlay" class="settle-overlay hide" hidden aria-hidden="true">
                    <div class="settle-card">
                      <div class="settle-head">
                        <strong class="settle-title" id="settle-title">Итог тура</strong>
                        <button type="button" class="settle-close" id="settle-close" aria-label="Закрыть">
                          <svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
                        </button>
                      </div>
                      <div class="settle-list" id="settle-list"></div>
                      <div class="settle-actions" id="settle-actions">
                        <button type="button" class="settle-ack like" id="settle-like" aria-label="Ознакомлен">👍</button>
                        <span class="settle-hint muted" id="settle-hint"></span>
                      </div>
                    </div>
                  </div>
                  <button type="button" class="settle-reopen hide" id="settle-reopen" hidden>Итог тура</button>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <div class="card tray">
            <div class="tray-label">
              <span>Мои карты</span>
              <span class="tray-head-right">
                <span class="hand-count-pill" id="hand-count" hidden></span>
                <button type="button" class="tray-pass hide" id="lay-pass">Пас</button>
              </span>
            </div>
            <div class="tray-cue hide" id="tray-cue"></div>
            <div id="hand" class="hand"></div>
          </div>
        </div>
        <div>
          <div class="card" id="econ">
            <strong>Банк</strong>
            <div class="row" style="margin-top:8px">
              <button class="ghost" id="loan-btn">Займ по векселю</button>
              <button class="ghost" id="voucher-btn">Купить вексель за 1</button>
              <button class="ghost hide" id="card-bank-btn">Карта из банка за 1</button>
              <button class="ghost hide" id="deposit-btn">Вклад 5 → 6</button>
            </div>
            <div class="econ-deposits hide" id="econ-deposits">
              <div class="econ-redeem-line" aria-hidden="true"></div>
              <strong class="econ-redeem-title">Вклады</strong>
              <div class="deposit-list" id="deposit-list"></div>
            </div>
            <div class="econ-redeem" id="econ-redeem">
              <div class="econ-redeem-line" aria-hidden="true"></div>
              <strong class="econ-redeem-title">Выкупить векселя</strong>
              <div class="redeem-list" id="redeem-list"></div>
              <div class="muted econ-redeem-empty hide" id="redeem-empty">Пока нет векселей с долгом</div>
            </div>
            <div class="row hide" id="communique-open-row" style="margin-top:10px">
              <button type="button" id="communique-open">Коммюнике катки</button>
            </div>
            <div id="debts" class="muted" style="margin-top:8px"></div>
          </div>
          <div class="card hide" id="card-auction">
            <strong>Аукцион</strong>
            <p class="muted" id="card-auction-hint" style="margin:4px 0 8px;font-size:12px"></p>
            <div id="card-auction-list" class="auction-list"></div>
            <div class="row" style="margin-top:8px;gap:8px;flex-wrap:wrap">
              <button type="button" class="ghost" id="auction-list-btn">Выставить выбранную карту · 1</button>
              <button type="button" class="ghost" id="auction-voucher-sell-btn">Выставить вексель · 4</button>
            </div>
            <div class="auction-request" id="auction-request">
              <div class="econ-redeem-line" aria-hidden="true"></div>
              <label class="auction-request-label" for="auction-mate">Запросить карту у сокомандника</label>
              <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
                <select id="auction-mate"></select>
                <button type="button" class="ghost" id="auction-request-btn">Запросить карту</button>
              </div>
              <p class="muted" id="auction-request-hint" style="margin:6px 0 0;font-size:12px"></p>
            </div>
          </div>
          <div class="card hide" id="team-box">
            <span id="team-box-role" class="team-box-role muted hide"></span>
            <div id="invites" class="team-invite-banners"></div>
            <div class="row" style="justify-content:space-between;align-items:center;gap:8px">
              <strong id="team-box-title">Команда</strong>
              <button type="button" class="ghost" id="team-open-btn">Набор команды</button>
            </div>
            <div id="team-box-summary" class="muted" style="margin-top:6px"></div>
            <div id="team-box-table-wrap" class="hide" style="margin-top:10px">
              <table class="team-box-table">
                <thead><tr><th>№</th><th>Игрок</th><th>Роль</th><th>Монеты</th><th>Траты</th></tr></thead>
                <tbody id="team-box-members"></tbody>
              </table>
            </div>
          </div>
          <div class="card" id="ledger-card">
            <strong>Гроссбух</strong>
            <div class="ledger-tabs" id="ledger-tabs" role="tablist" aria-label="Фильтр гроссбуха"></div>
            <div id="ledger" class="ledger-list"></div>
          </div>
        </div>
      </div>
      </div>
    </section>
  </div>
  </div>

  <div id="card-modal" class="modal hide" role="dialog" aria-modal="true" aria-label="Карта">
    <div class="modal-card card-zoom">
      <button type="button" class="card-zoom-close" id="card-zoom-close" aria-label="Закрыть"><svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg></button>
      <div class="card-zoom-frame" id="card-zoom-frame">
        <img id="card-zoom-img" alt="">
      </div>
    </div>
  </div>

  <div id="card-info-modal" class="modal hide" role="dialog" aria-modal="true" aria-labelledby="card-info-title">
    <div class="modal-card card-info-sheet">
      <div class="row" style="justify-content:space-between;align-items:center;gap:8px">
        <strong id="card-info-title"></strong>
        <button type="button" class="ghost" id="card-info-close">Закрыть</button>
      </div>
      <p class="card-info-body" id="card-info-body"></p>
    </div>
  </div>

  <div id="bet-confirm-modal" class="modal hide" role="dialog" aria-modal="true" aria-labelledby="bet-confirm-title">
    <div class="modal-card bet-confirm-sheet">
      <button type="button" class="bet-confirm-close" id="bet-confirm-no" aria-label="Закрыть">
        <svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
      </button>
      <strong id="bet-confirm-title">Ставка</strong>
      <p class="muted" id="bet-confirm-text" style="margin:10px 0 12px"></p>
      <div class="bet-amt-row" id="bet-amt-row" role="group" aria-label="Поставить"></div>
    </div>
  </div>

  <div id="loan-modal" class="modal hide" role="dialog" aria-modal="true" aria-labelledby="loan-modal-title">
    <div class="modal-card bet-confirm-sheet">
      <button type="button" class="bet-confirm-close" id="loan-cancel" aria-label="Закрыть">
        <svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
      </button>
      <strong id="loan-modal-title">Займ по векселю</strong>
      <p class="muted" id="loan-modal-text" style="margin:10px 0 12px">Можно занять 3 или весь лимит.</p>
      <div class="bet-amt-row" id="loan-amt-row" role="group" aria-label="Сколько занять"></div>
    </div>
  </div>

  <div id="notice-modal" class="modal hide" role="dialog" aria-modal="true" aria-labelledby="notice-title">
    <div class="modal-card bet-confirm-sheet">
      <strong id="notice-title">Нельзя</strong>
      <p class="muted" id="notice-text" style="margin:10px 0 14px"></p>
      <div class="row" style="justify-content:flex-end;gap:8px">
        <button type="button" id="notice-ok">Понятно</button>
      </div>
    </div>
  </div>

  <div id="topup-modal" class="modal hide" role="dialog" aria-modal="true" aria-labelledby="topup-title">
    <div class="modal-card bet-confirm-sheet">
      <strong id="topup-title">Нужна 1 монетка</strong>
      <p class="muted" id="topup-text" style="margin:10px 0 14px"></p>
      <div class="row" style="flex-direction:column;align-items:stretch;gap:8px">
        <button type="button" id="topup-loan" class="hide">Займ по векселю</button>
        <button type="button" class="ghost hide" id="topup-voucher">Купить вексель за 1</button>
        <button type="button" class="ghost" id="topup-cancel">Позже</button>
      </div>
    </div>
  </div>

  <div id="team-modal" class="modal hide" role="dialog" aria-modal="true" aria-labelledby="team-modal-title">
    <div class="modal-card team-sheet">
      <button type="button" class="team-modal-close" id="team-close" aria-label="Закрыть">
        <svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
      </button>
      <div class="team-sheet-body">
        <div class="row" style="justify-content:space-between;align-items:center;gap:8px">
          <strong id="team-modal-title">Команда</strong>
        </div>
        <p class="muted" id="team-modal-hint" style="margin:8px 0 0">Имя → набор → плюс пригласить (до двоих) → «Завершить» в любой момент. Максимум трое; можно меньше. Крестик или плюс при полном наборе — заменить.</p>
        <div id="team-create-pane" class="hide" style="margin-top:12px">
          <div class="row" style="gap:8px;flex-wrap:wrap">
            <input id="team-name" placeholder="Имя команды" style="min-width:160px;flex:1">
            <button type="button" id="team-create-btn">Начать набор</button>
          </div>
          <div class="muted" id="team-create-cost" style="margin-top:6px"></div>
        </div>
        <div id="team-roster" class="team-roster hide" style="margin-top:12px"></div>
        <div id="team-replace-pane" class="hide" style="margin-top:10px">
          <div class="muted" id="team-replace-hint">Набор полный — кого выкинуть ради нового?</div>
          <div id="team-replace-row" class="team-replace-row" style="margin-top:8px"></div>
        </div>
        <div id="team-free-label" class="muted team-free-label hide" style="margin-top:14px">Свободные · пригласи двоих</div>
        <div id="team-free-grid" class="team-free-grid" style="margin-top:10px"></div>
        <div id="team-finalize-pane" class="hide" style="margin-top:16px;padding-top:12px;border-top:1px solid var(--line)">
          <button type="button" id="team-finalize-btn" style="width:100%">Завершить создание · 2 монетки</button>
          <div class="muted" id="team-finalize-cost" style="margin-top:6px"></div>
        </div>
      </div>
    </div>
  </div>

  <div id="communique-modal" class="modal hide" role="dialog" aria-modal="true" aria-labelledby="communique-title">
    <div class="modal-card rules-sheet communique-sheet">
      <div class="row" style="justify-content:space-between;align-items:center;gap:8px">
        <strong id="communique-title">Игра закончена</strong>
        <button type="button" class="settle-close" id="communique-close" aria-label="Закрыть">
          <svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
        </button>
      </div>
      <p class="muted" id="communique-lead" style="margin:8px 0 12px">Коммюнике катки — банк, долги, команды, траты.</p>
      <div id="communique-body" class="communique-body"></div>
      <div class="row communique-actions" style="margin-top:14px;flex-wrap:wrap;gap:8px">
        <button type="button" id="communique-dl-md">Скачать .md</button>
        <button type="button" class="ghost" id="communique-dl-json">Скачать .json</button>
        <button type="button" class="ghost" id="communique-dl-xls">Скачать Excel</button>
        <button type="button" class="ghost" id="communique-close-btn">Закрыть</button>
      </div>
    </div>
  </div>

  <div id="rank-modal" class="modal hide" role="dialog" aria-modal="true" aria-labelledby="rank-modal-title">
    <div class="modal-card rules-sheet rank-sheet">
      <div class="row" style="justify-content:space-between;align-items:center;gap:8px">
        <strong id="rank-modal-title">Рейтинг</strong>
        <button type="button" class="settle-close" id="rank-close" aria-label="Закрыть">
          <svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
        </button>
      </div>
      <div class="rules-tabs" id="rank-tabs" role="tablist">
        <button type="button" class="rules-tab on" role="tab" id="tab-rank-people" data-rank-tab="people" aria-controls="pane-rank-people" aria-selected="true">Личный</button>
        <button type="button" class="rules-tab" role="tab" id="tab-rank-teams" data-rank-tab="teams" aria-controls="pane-rank-teams" aria-selected="false">Команды</button>
      </div>
      <div id="pane-rank-people" class="rules-pane" role="tabpanel" aria-labelledby="tab-rank-people">
        <div class="rank-scroll">
          <table>
            <thead><tr>
              <th>№</th>
              <th class="rank-marks-h" title="Метка и департамент" aria-label="Метка и департамент"></th>
              <th class="rank-coin-h" title="Монеты"><span class="rank-th-coin" aria-hidden="true"></span><span class="sr-only">Монеты</span></th>
              <th>Долг</th>
              <th>Траты</th>
              <th>Баллы</th>
            </tr></thead>
            <tbody id="players"></tbody>
          </table>
        </div>
      </div>
      <div id="pane-rank-teams" class="rules-pane hide" role="tabpanel" aria-labelledby="tab-rank-teams" hidden>
        <div class="rank-scroll">
          <div class="team-rank-block">
            <div class="muted team-rank-label">Команды стола · набор и собранные</div>
            <table>
              <thead><tr>
                <th>Команда</th><th>Состав</th><th>Траты</th>
                <th class="rank-coin-h" title="Монеты"><span class="rank-th-coin" aria-hidden="true"></span></th>
                <th>Долг</th>
              </tr></thead>
              <tbody id="rank-squads"></tbody>
            </table>
          </div>
          <div class="team-rank-block" style="margin-top:14px">
            <div class="muted team-rank-label">Метки · Белые / Красные</div>
            <table>
              <thead><tr>
                <th>Команда</th><th>Игр.</th><th>Траты</th>
                <th class="rank-coin-h" title="Монеты"><span class="rank-th-coin" aria-hidden="true"></span></th>
                <th>Долг</th><th>Баллы</th>
              </tr></thead>
              <tbody id="rank-sides"></tbody>
            </table>
          </div>
          <div class="team-rank-block" style="margin-top:14px">
            <div class="muted team-rank-label">Департамент · Синие / Стеклышки</div>
            <table>
              <thead><tr>
                <th>Команда</th><th>Игр.</th><th>Траты</th>
                <th class="rank-coin-h" title="Монеты"><span class="rank-th-coin" aria-hidden="true"></span></th>
                <th>Долг</th><th>Баллы</th>
              </tr></thead>
              <tbody id="rank-drinks"></tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>

  <div id="rules-modal" class="modal hide" role="dialog" aria-modal="true" aria-labelledby="rules-modal-title">
    <div class="modal-card rules-sheet">
      <div class="row" style="justify-content:space-between;align-items:center">
        <strong id="rules-modal-title">Правила</strong>
        <button class="ghost" id="rules-close" type="button">Закрыть</button>
      </div>
      <div class="rules-tabs" id="rules-tabs" role="tablist" aria-label="Разделы правил"></div>
      <div id="pane-rules-rounds" class="rules-pane hide" role="tabpanel">
        <p class="muted" id="rules-round-hint" style="margin:0 0 8px">Карточки этого тура. Новое сильнее старого.</p>
        <div id="rules-cards"></div>
      </div>
      <div id="pane-rules-base" class="rules-pane hide" role="tabpanel">
        <p class="muted" style="margin:0 0 8px">База стола. Действует всю катку, пока карточка не отменит пункт.</p>
        <ol class="rules-base">
          <li>Рассадка: места с 14 подряд, игроков на места — случайно. Чётный — белый, нечётный — красный.</li>
          <li>Нечётный тур: белые кладут карту, красные ставят. Чётный тур — наоборот.</li>
          <li>На стенде ситуация. Под неё кладут карту из руки. Кто не успел — карта остаётся.</li>
          <li>Ставка — одна монета на чужую карту. На свою нельзя. Кто выложил карту, в этот тур не ставит.</li>
          <li>Монеты на карте забирает её владелец.</li>
          <li>На старте 1 золотой, вексель и 6 карт. Занять у банка можно со 2-го тура, не больше лимита.</li>
          <li>Сделки пишутся в гроссбух. Дарить монеты и карты нельзя.</li>
        </ol>
      </div>
    </div>
  </div>

  <div id="invite-modal" class="modal hide" role="dialog" aria-modal="true" aria-labelledby="invite-modal-title">
    <div class="modal-card">
      <div class="row" style="justify-content:space-between;align-items:center">
        <strong id="invite-modal-title">Приглашение</strong>
        <button class="ghost" id="invite-modal-close" type="button">Закрыть</button>
      </div>
      <div id="qr-show-pane" class="hide" style="margin-top:12px;text-align:center">
        <canvas id="qr-canvas" width="240" height="240"></canvas>
        <p class="muted" id="qr-code-label" style="margin-top:8px"></p>
        <p class="muted">Наведи камеру телефона на QR — откроется вход в комнату.</p>
        <p class="muted" id="qr-host-hint"></p>
      </div>
      <div id="qr-scan-pane" class="hide" style="margin-top:12px">
        <video id="qr-video" playsinline muted></video>
        <canvas id="qr-scan-canvas" class="hide"></canvas>
        <p class="muted" style="margin-top:8px">Наведи на QR хоста. Или загрузи фото QR:</p>
        <input type="file" id="qr-file" accept="image/*" capture="environment">
        <p class="err" id="qr-scan-err" style="margin-top:6px"></p>
      </div>
    </div>
  </div>

  <script src="/assets/vendor/qrcode.min.js"></script>
  <script src="/assets/vendor/jsQR.js"></script>
  <script src="/assets/app.js?v=table115"></script>
  <script>
    document.addEventListener('DOMContentLoaded', function () {
      if (window.ufgiumVk && typeof window.ufgiumVk.init === 'function') {
        window.ufgiumVk.init().catch(function () {});
      }
    });
  </script>
</body>
</html>
