/* Konfiguracja panelu praktyki.feer.org.pl — jedyny plik do zmiany przy wdrożeniu. */
window.PRK_CONFIG = {
  apiBase: 'https://szo.feer.org.pl/api/v1/internships',
  logto: {
    endpoint: 'https://logto.feer.org.pl',
    appId: '',                                        // aplikacja SPA w Logto (puste = logowanie tylko tokenem ipk_)
    resource: 'https://szo.feer.org.pl/api/praktyki', // = ustawienie praktyki_api_resource w SZO
    scopes: 'openid profile email praktyki:self'
  },
  rodoUrl: 'https://feer.pl/polityka-prywatnosci',
  contactEmail: 'praktyki@feer.pl'
};
