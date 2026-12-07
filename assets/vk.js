/**
 * Тонкий слой VK Mini Apps: тот же веб-клиент внутри ВК.
 * Не ломает обычный браузер — активируется только в окружении VK.
 */
(function (global) {
  const params = new URLSearchParams(global.location.search);
  const force = params.get('vk') === '1' || params.get('vk_app') === '1';
  const inFrame = (() => {
    try {
      return global.self !== global.top;
    } catch (e) {
      return true;
    }
  })();
  const hasVkQuery = [...params.keys()].some((k) => k.indexOf('vk_') === 0);
  const enabled = force || hasVkQuery || (inFrame && /vk\.(com|ru)|vkontakte/i.test(String(document.referrer || '')));

  const api = {
    enabled,
    userId: null,
    platform: null,
    ready: false,
    async init() {
      if (!enabled) {
        return { ok: false, reason: 'not_vk' };
      }
      document.documentElement.classList.add('vk-mini-app');
      const bridge = global.vkBridge || global.vk_bridge || null;
      if (!bridge || typeof bridge.send !== 'function') {
        console.warn('[ufgium-vk] bridge missing — UI всё равно веб');
        this.ready = true;
        return { ok: true, bridge: false };
      }
      try {
        await bridge.send('VKWebAppInit');
        this.ready = true;
        try {
          const u = await bridge.send('VKWebAppGetUserInfo');
          this.userId = u && u.id ? Number(u.id) : null;
          if (this.userId) {
            try {
              sessionStorage.setItem('ufgium-vk-uid', String(this.userId));
            } catch (e) {}
          }
        } catch (e) {
          /* нет прав / отказ — играем анонимно */
        }
        try {
          const client = await bridge.send('VKWebAppGetClientVersion');
          this.platform = client && client.platform ? String(client.platform) : null;
        } catch (e) {}
        return { ok: true, bridge: true, userId: this.userId, platform: this.platform };
      } catch (err) {
        console.warn('[ufgium-vk] init failed', err);
        this.ready = true;
        return { ok: false, error: String(err && err.message ? err.message : err) };
      }
    },
  };

  global.ufgiumVk = api;
})(window);
