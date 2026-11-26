(function () {
  'use strict';

  var config = window.optookiAdmin || {};
  var i18n = config.i18n || {};

  var testButton = document.getElementById('optooki-test');
  var result = document.getElementById('optooki-test-result');

  if (testButton && result) {
    testButton.addEventListener('click', function () {
      testButton.disabled = true;
      result.className = 'optooki-test__result is-pending';
      result.textContent = i18n.testing || '…';

      var body = new URLSearchParams();
      body.append('action', 'optooki_test_connection');
      body.append('nonce', config.nonce || '');

      fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
        .then(function (response) {
          return response.json();
        })
        .then(function (json) {
          var ok = json && json.success;
          result.className = 'optooki-test__result ' + (ok ? 'is-ok' : 'is-error');
          result.textContent = (json && json.data && json.data.message) || i18n.error;
        })
        .catch(function () {
          result.className = 'optooki-test__result is-error';
          result.textContent = i18n.error || 'Error';
        })
        .finally(function () {
          testButton.disabled = false;
        });
    });
  }

  document.querySelectorAll('[data-copy-target]').forEach(function (button) {
    button.addEventListener('click', function () {
      var target = document.getElementById(button.getAttribute('data-copy-target'));
      if (!target || !navigator.clipboard) return;
      navigator.clipboard.writeText(target.textContent.trim()).then(function () {
        var label = button.textContent;
        button.textContent = i18n.copied || 'OK';
        button.classList.add('is-copied');
        setTimeout(function () {
          button.textContent = label;
          button.classList.remove('is-copied');
        }, 1600);
      });
    });
  });
})();
