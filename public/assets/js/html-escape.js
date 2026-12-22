(function () {
  'use strict';

  const htmlEscapes = {
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#039;'
  };

  window.escapeHtml = function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, function (character) {
      return htmlEscapes[character];
    });
  };

  // Serialize a value as a JavaScript string literal safe for interpolation into
  // a generated inline event-handler attribute. Prefer data-action handlers for
  // new code; this helper exists for legacy rows.
  window.escapeInlineJsArgument = function escapeInlineJsArgument(value) {
    return JSON.stringify(String(value ?? ''))
      .replace(/&/g, '&amp;')
      .replace(/"/g, '&quot;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  };
}());
