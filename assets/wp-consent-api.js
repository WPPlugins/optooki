/**
 * Bridge between Optooki and the WP Consent API.
 * https://wordpress.org/plugins/wp-consent-api/
 */
(function () {
  'use strict';

  window.wp_consent_type = window.wp_consent_type || 'optin';

  var MAP = {
    necessary: ['functional'],
    preferences: ['preferences'],
    analytics: ['statistics', 'statistics-anonymous'],
    marketing: ['marketing'],
  };

  function sync(choices) {
    if (typeof window.wp_set_consent !== 'function' || !choices) return;
    Object.keys(MAP).forEach(function (category) {
      var value = category === 'necessary' || choices[category] ? 'allow' : 'deny';
      MAP[category].forEach(function (wpCategory) {
        window.wp_set_consent(wpCategory, value);
      });
    });
  }

  window.addEventListener('optooki:consent', function (event) {
    sync(event.detail && event.detail.choices);
  });

  // Consent already stored on a previous page. The WP Consent API script loads in the
  // footer, after this one: wait for the document to be parsed before syncing.
  function syncStored() {
    if (window.Optooki && typeof window.Optooki.getConsent === 'function') {
      var current = window.Optooki.getConsent();
      if (current) sync(current.choices);
    }
  }

  if (typeof window.wp_set_consent === 'function' || document.readyState !== 'loading') {
    syncStored();
  } else {
    document.addEventListener('DOMContentLoaded', syncStored);
  }
})();
