// Адрес сервера (API). Для сайта оставьте 'api'.
// Для будущего приложения (Capacitor) впишите полный адрес, например 'https://postmap.ваш-домен.nl/api'.
window.POSTMAP_CONFIG = {
  apiBase: 'api',
  // Максимальный размер одного письма (все страницы вместе), МБ. Должен совпадать с MAX_LETTER_MB в .env.
  maxLetterMb: 25,
};
