(function () {
  'use strict';

  if (typeof window.fetch !== 'function') {
    return;
  }

  function readCookie(name) {
    var parts = ('; ' + document.cookie).split('; ' + name + '=');
    return parts.length === 2 ? parts.pop().split(';').shift() : '';
  }

  function isUnsafeMethod(method) {
    return ['GET', 'HEAD', 'OPTIONS', 'TRACE'].indexOf(method) === -1;
  }

  var originalFetch = window.fetch.bind(window);

  window.fetch = function (input, init) {
    try {
      var request = typeof Request !== 'undefined' && input instanceof Request ? input : null;
      var method = String((init && init.method) || (request ? request.method : 'GET')).toUpperCase();

      if (!isUnsafeMethod(method)) {
        return originalFetch(input, init);
      }

      var rawUrl = request ? request.url : String(input);
      var url = new URL(rawUrl, window.location.href);
      if (url.origin !== window.location.origin) {
        return originalFetch(input, init);
      }

      var token = readCookie('csrf_token');
      if (!token) {
        return originalFetch(input, init);
      }

      var headers = new Headers(request ? request.headers : undefined);
      if (init && init.headers) {
        new Headers(init.headers).forEach(function (value, name) {
          headers.set(name, value);
        });
      }
      if (!headers.has('X-CSRF-Token')) {
        headers.set('X-CSRF-Token', token);
      }

      var nextInit = {};
      if (init) {
        Object.keys(init).forEach(function (key) {
          nextInit[key] = init[key];
        });
      }
      nextInit.headers = headers;

      return originalFetch(input, nextInit);
    } catch (error) {
      return originalFetch(input, init);
    }
  };

  function injectCsrfFields() {
    var token = readCookie('csrf_token');
    if (!token) {
      return;
    }

    var forms = document.getElementsByTagName('form');
    for (var i = 0; i < forms.length; i++) {
      var form = forms[i];
      var method = String(form.getAttribute('method') || form.method || 'GET').toUpperCase();
      if (method !== 'POST' || form.querySelector('input[name="csrf_token"]')) {
        continue;
      }

      var input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'csrf_token';
      input.value = token;
      form.insertBefore(input, form.firstChild);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', injectCsrfFields);
  } else {
    injectCsrfFields();
  }

  if (typeof MutationObserver !== 'undefined') {
    var csrfFormObserver = new MutationObserver(injectCsrfFields);
    csrfFormObserver.observe(document.documentElement, { childList: true, subtree: true });
  }

})();
