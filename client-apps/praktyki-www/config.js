/* Konfiguracja panelu praktyki.feer.org.pl — jedyny plik do zmiany przy wdrożeniu. */
window.PRK_CONFIG = {
  apiBase: 'https://szo.feer.org.pl/api/v1/internships',
  logto: {
    endpoint: 'https://logto.feer.org.pl',
    appId: 'qybfvqo550x2mv1qd81jk',                   // aplikacja SPA „Praktyki i staże FEER” w Logto (puste = tylko kod ipk_)
    resource: 'https://szo.feer.org.pl/api/praktyki', // = ustawienie praktyki_api_resource w SZO
    scopes: 'openid profile email praktyki:self'
  },
  rodoUrl: 'https://feer.pl/polityka-prywatnosci',
  contactEmail: 'praktyki@feer.pl'
};
