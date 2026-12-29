/**
 * Shows a message in the top-right corner. It does not stop the page.
 *
 * alert(message)          something worked, goes after five seconds
 * alert(message, 'info')  something to know, goes after ten seconds
 * alert(message, 'err')   something failed, stays until the user closes it or
 *                         the next message replaces it
 */
window.alert = function (message, type) {
  var seconds = { err: 0, info: 10 }[type];
  if (seconds === undefined) {
    type = 'success';
    seconds = 5;
  }

  var stack = document.querySelector('.messages');
  if (!stack) {
    stack = document.createElement('div');
    stack.className = 'messages';
    stack.setAttribute('role', 'status');
    stack.setAttribute('aria-live', 'polite');
    document.body.appendChild(stack);
  }
  stack.querySelectorAll('.message-err').forEach(function (old) { old.remove(); });

  var item = document.createElement('div');
  item.className = 'message message-' + type;
  var text = document.createElement('span');
  text.className = 'message-text';
  // As text, because a message can contain a name that someone typed
  text.textContent = message;
  var close = document.createElement('button');
  close.type = 'button';
  close.className = 'message-close';
  close.setAttribute('aria-label', 'Close');
  close.textContent = '\u00d7';
  close.addEventListener('click', function () { item.remove(); });
  item.append(text, close);
  stack.appendChild(item);

  if (seconds) {
    var timer;
    var start = function () { timer = setTimeout(function () { item.remove(); }, seconds * 1000); };
    // A person who reads it keeps it open
    item.addEventListener('mouseenter', function () { clearTimeout(timer); });
    item.addEventListener('mouseleave', start);
    start();
  }
};
