// Тема оформления: «system» (как в телефоне), «light» или «dark».
// Обычный (не модульный) скрипт в <head>: ставит data-theme на <html> ДО отрисовки — без «вспышки» светлой темы.
(function () {
  var KEY = 'pm_theme';
  var BG = { light: '#F6F1E7', dark: '#16181D' }; // цвет строки состояния = цвет фона
  var mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

  function choice() {
    var v = null;
    try { v = localStorage.getItem(KEY); } catch (e) {}
    return v === 'light' || v === 'dark' ? v : 'system';
  }
  function resolved(c) {
    if (c === 'light' || c === 'dark') return c;
    return mq && mq.matches ? 'dark' : 'light';
  }
  function meta(name) {
    var m = document.querySelector('meta[name="' + name + '"]');
    if (!m) { m = document.createElement('meta'); m.name = name; document.head.appendChild(m); }
    return m;
  }
  function apply() {
    var t = resolved(choice());
    var root = document.documentElement;
    root.setAttribute('data-theme', t);
    root.style.colorScheme = t;
    meta('theme-color').content = BG[t];
    meta('color-scheme').content = t;
  }

  window.PostMapTheme = {
    get: choice,
    current: function () { return resolved(choice()); },
    set: function (c) {
      try { c === 'system' ? localStorage.removeItem(KEY) : localStorage.setItem(KEY, c); } catch (e) {}
      apply();
    },
  };
  // «Системная» тема меняется вместе с телефоном (например, ночной режим по расписанию)
  if (mq) {
    var onChange = function () { if (choice() === 'system') apply(); };
    mq.addEventListener ? mq.addEventListener('change', onChange) : mq.addListener(onChange);
  }
  apply();
  // язык и направление текста (слева направо / справа налево) — тоже до отрисовки
  try {
    var l = localStorage.getItem('pm_lang'), d = localStorage.getItem('pm_dir');
    if (l) document.documentElement.lang = l;
    if (d === 'rtl' || d === 'ltr') document.documentElement.dir = d;
  } catch (e) {}
})();
