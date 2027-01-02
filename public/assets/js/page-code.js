// The browser runs only script blocks that carry the code of this page. A page part that
// the page loads later has scripts too, so the server needs the code. See PageCode.php.
(function ($, code) {
  'use strict';
  $.ajaxPrefilter(function (options, original, request) {
    if (!options.crossDomain) request.setRequestHeader('X-Page-Code', code);
  });
})(jQuery, document.currentScript.nonce);
