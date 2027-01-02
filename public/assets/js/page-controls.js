/**
 * The menu, tabs, pop-ups, the user menu, hints and date fields of the pages.
 * The styles are in dashmix.min.css, and the pages use this markup:
 *   data-toggle="submenu | layout | tab | dropdown | tooltip", data-dismiss="modal"
 *   class="js-datepicker"     a date field
 *   $('#x').modal('show')     opens a pop-up, 'hide' closes it
 */
(function ($) {
  'use strict';

  // The browser blocks href="javascript:void(0)" and reports each click as an error. These
  // links do nothing themselves. On window, so the handlers of the page run first.
  window.addEventListener('click', function (event) {
    var link = event.target.closest && event.target.closest('a[href^="javascript:void"]');
    if (link) event.preventDefault();
  });

  // ---- Pop-ups, one at a time ----

  var openPopUp = null; // { element, backdrop, returnTo }

  function showPopUp(element) {
    if (openPopUp) return;
    openPopUp = {
      element: element,
      backdrop: $('<div class="modal-backdrop fade show">').appendTo(document.body),
      returnTo: document.activeElement
    };
    $(document.body).addClass('modal-open');
    $(element).show().scrollTop(0).attr({ 'aria-modal': 'true' }).removeAttr('aria-hidden');
    void element.offsetWidth; // so the fade starts from the hidden state
    $(element).addClass('show');
    element.focus();
  }

  function hidePopUp() {
    if (!openPopUp) return;
    var popUp = openPopUp;
    openPopUp = null;
    popUp.backdrop.remove();
    $(document.body).removeClass('modal-open');
    $(popUp.element).removeClass('show').hide().attr('aria-hidden', 'true').removeAttr('aria-modal');
    if (popUp.returnTo) popUp.returnTo.focus({ preventScroll: true });
  }

  $.fn.modal = function (action) {
    return this.each(function () {
      if (action !== 'hide') {
        showPopUp(this);
      } else if (openPopUp && openPopUp.element === this) {
        hidePopUp();
      }
    });
  };

  // ---- Tabs ----

  function showTab(link) {
    var pane = document.getElementById((link.getAttribute('href') || '').slice(1));
    if (!pane) return;
    $(link).closest('.nav').find('[data-toggle="tab"]').removeClass('active').attr('aria-selected', 'false');
    $(link).addClass('active').attr('aria-selected', 'true');
    $(pane).siblings('.tab-pane').removeClass('active show');
    $(pane).addClass('active show');
  }

  // ---- The user menu ----

  function closeDropdowns(except) {
    $('[data-toggle="dropdown"]').not(except || []).attr('aria-expanded', 'false').siblings('.dropdown-menu').removeClass('show');
  }

  // Up and Down open the menu and move through its links
  function moveInDropdown(event) {
    var box = $(event.target).closest('.dropdown');
    var button = box.children('[data-toggle="dropdown"]');
    var menu = button.siblings('.dropdown-menu');
    // The link beside the button is in the same box
    if (!menu.length || (event.target !== button[0] && !menu[0].contains(event.target))) return;
    event.preventDefault();
    if (!menu.hasClass('show')) button.trigger('click');
    var links = menu.find('.dropdown-item');
    var next = links.index(event.target) + (event.key === 'ArrowDown' ? 1 : -1);
    links.eq(Math.max(0, Math.min(next, links.length - 1))).trigger('focus');
  }

  // ---- Hints ----

  function hideHint() {
    $('.tooltip').remove();
  }

  function showHint(element) {
    // The browser would show the title next to this hint
    if (element.title) $(element).attr({ 'data-hint': element.title, title: '' });
    hideHint();
    var hint = $('<div class="tooltip bs-tooltip-left show" role="tooltip"><div class="arrow"></div><div class="tooltip-inner"></div></div>');
    hint.find('.tooltip-inner').text(element.getAttribute('data-hint') || '');
    hint.css({ top: 0, left: 0 }).appendTo(document.body);
    var place = element.getBoundingClientRect();
    var top = place.top + (place.height - hint.outerHeight()) / 2;
    hint.css({ top: window.scrollY + top, left: window.scrollX + place.left - hint.outerWidth() });
    hint.find('.arrow').css('top', (hint.outerHeight() - hint.find('.arrow').outerHeight()) / 2);
  }

  // ---- What the user clicks and types ----

  $(document)
    .on('click', '[data-toggle="submenu"]', function (event) {
      event.preventDefault();
      var item = $(this).parent('li');
      var open = !item.hasClass('open');
      item.siblings('li').removeClass('open').children('[data-toggle="submenu"]').attr('aria-expanded', 'false');
      item.toggleClass('open', open);
      $(this).attr('aria-expanded', String(open));
    })
    .on('click', '[data-toggle="layout"]', function () {
      // A narrow window hides the menu at first, a wide one shows it
      $('#page-container').toggleClass(window.innerWidth > 991 ? 'sidebar-o' : 'sidebar-o-xs');
    })
    .on('click', '[data-toggle="tab"]', function (event) {
      event.preventDefault();
      showTab(this);
    })
    .on('click', '[data-dismiss="modal"]', hidePopUp)
    // A click beside the pop-up closes it. One that began inside it, such as selecting text, does not.
    .on('mousedown', '.modal', function (event) {
      this.pressedBeside = event.target === this;
    })
    .on('click', '.modal', function (event) {
      if (event.target === this && this.pressedBeside) hidePopUp();
    })
    // The keyboard stays in the pop-up
    .on('focusin', function (event) {
      if (openPopUp && !openPopUp.element.contains(event.target)) openPopUp.element.focus();
    })
    .on('click', function (event) {
      var button = $(event.target).closest('[data-toggle="dropdown"]');
      closeDropdowns(button);
      if (button.length) {
        var menu = button.siblings('.dropdown-menu').toggleClass('show');
        button.attr('aria-expanded', String(menu.hasClass('show')));
      }
    })
    .on('keydown', function (event) {
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') moveInDropdown(event);
      if (event.key !== 'Escape') return;
      hideHint();
      var menu = $(event.target).closest('.dropdown-menu.show');
      menu.siblings('[data-toggle="dropdown"]').trigger('focus');
      closeDropdowns();
      hidePopUp();
    })
    .on('mouseenter', '[data-toggle="tooltip"]', function () { showHint(this); })
    .on('mouseleave', '[data-toggle="tooltip"]', hideHint);

  $(function () {
    // The menu slides only after the first drawing of the page
    $('#page-container').addClass('side-trans-enabled');

    $('.js-datepicker').each(function () {
      var field = $(this);
      field.datepicker({
        weekStart: field.data('week-start') || 0,
        autoclose: field.data('autoclose') || false,
        todayHighlight: field.data('today-highlight') || false,
        orientation: 'bottom'
      });
    });
  });
}(jQuery));
