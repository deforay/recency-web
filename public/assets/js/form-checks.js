/**
 * How the forms show what is missing or wrong. Litmus (https://github.com/deforay/litmusjs)
 * does the checking. Mark a field with the class isRequired. Its title is its message.
 *
 * To upgrade, copy dist/litmus.legacy.min.js from a Litmus release.
 */
(function () {
  // Focus would open the calendar over the messages, so a date field only scrolls into view
  function goTo(field) {
    var $field = $(field);
    var pane = $field.closest('.tab-pane:not(.active)')[0];
    if (pane && window.showStep) showStep(pane.id === 'wizard-progress-step1' ? 1 : 2);
    var shown = $field.next('.select2-container').find('.select2-selection')[0] || field;
    if (!$field.data('datepicker') && !$field.data('daterangepicker')) shown.focus({ preventScroll: true });
    shown.scrollIntoView({ block: 'center' });
  }

  // A page can fill a field or change what is required without an event on that field. So each
  // change in the form, and each answer from the server, checks the shown errors again.
  function watch(validator) {
    var recheck = function () {
      setTimeout(function () {
        validator.errors().forEach(function (error) { validator.validateField(error.element); });
      });
    };
    $(validator.root).off('.formChecks').on('input.formChecks change.formChecks click.formChecks', recheck);
    $(document).off('ajaxComplete.formChecks').on('ajaxComplete.formChecks', recheck);
  }

  function afterCheck(errors, now) {
    if (now.reason !== 'validate' || !errors.length) return;
    watch(now.validator);
    goTo(errors[0].element);
    var seen = Array.from(now.validator.root.querySelectorAll('.lt-message')).some(function (message) {
      return message.getClientRects().length > 0 && getComputedStyle(message).visibility === 'visible';
    });
    if (!seen) alert(errors[0].message, 'err');
  }

  /** Gives a field its own check: check(value) returns a message, or '' when the value is fine. */
  window.addFieldCheck = function (field, check) { field.ownCheck = check; };

  /** Does the same as addFieldCheck, and shows the result immediately. */
  window.showFieldCheck = function (field, check) {
    addFieldCheck(field, check);
    var validator = new Litmus.Validator(field.form, deforayValidator.defaults);
    watch(validator);
    validator.validateField(field);
  };

  /** Shows a message under a field until the user types or clicks again. It does not stop the form. */
  window.showFieldMessage = function (field, message) {
    var validator = new Litmus.Validator(field.form, deforayValidator.defaults);
    watch(validator);
    // Wait until the other checks of this event finish, because they would remove the message
    setTimeout(function () { validator.showErrors([{ element: field, message: message }]); }, 50);
  };

  /** Asks the server whether another record has this value, and says so under the field. */
  window.checkNameValidation = function (tableName, fieldName, field, fnct, message) {
    var value = field.value;
    var request = value.trim() ? $.ajax({
      type: 'POST',
      url: '/common',
      data: { tableName: tableName, fieldName: fieldName, value: value, fnct: fnct },
      isNameCheck: true
    }) : null;
    field.nameCheck = request;
    if (request) request.done(function (count) {
      // The user can type another name before the answer arrives
      if (field.nameCheck !== request || field.value !== value) return;
      showFieldCheck(field, function (now) { return count > 0 && now === value ? message : ''; });
    });
  };

  // A list that did not load can be empty or old, and a save would store that. saveForm() asks again
  // for the names, and a role that may not read a list (403) must still be able to save.
  var failedLists = new Set();
  $(document).ajaxError(function (event, response, settings) {
    if (response.statusText === 'abort' || response.status === 403 || settings.isNameCheck) return;
    failedLists.add(settings.url);
  }).ajaxSuccess(function (event, response, settings) {
    failedLists.delete(settings.url);
  });

  // The Back button can show the page as it was when the form was sent
  window.addEventListener('pageshow', function (event) {
    if (event.persisted) Array.from(document.forms).forEach(function (form) { form.isSaving = false; });
  });

  /** Checks the form and sends it. It asks for the names again and waits for the answers. */
  window.saveForm = function (formId) {
    var form = document.getElementById(formId);
    if (form.isSaving) return;
    if (failedLists.size) {
      alert('Your changes were not saved because a list on this page did not load. Reload the page and enter your changes again.', 'err');
      return;
    }
    var names = Array.from(form.elements).filter(function (field) {
      return /checkNameValidation/.test(field.getAttribute('onblur'));
    });
    // The name can be free by now, so an old answer alone does not stop the new question
    var oldChecks = names.map(function (field) { return field.ownCheck; });
    names.forEach(function (field) { field.ownCheck = null; });
    if (!deforayValidator.init({ formId: formId })) {
      names.forEach(function (field, i) { if (oldChecks[i]) showFieldCheck(field, oldChecks[i]); });
      return;
    }
    form.isSaving = true;
    BlockBlock.show();
    var asked = names.map(function (field) {
      field.onblur();
      // Tells the layout to leave the message to the code below
      if (field.nameCheck) field.nameCheck.hasOwnMessage = true;
      return field.value;
    });
    $.when.apply($, names.map(function (field) { return field.nameCheck; })).always(function () {
      form.isSaving = false;
    }).done(function () {
      var isSame = names.every(function (field, i) { return field.value === asked[i]; });
      if (isSame && deforayValidator.init({ formId: formId })) {
        form.isSaving = true;
        return form.submit();
      }
      BlockBlock.hide();
      if (!isSame) saveForm(formId);
    }).fail(function (response) {
      BlockBlock.hide();
      // The layout has a message for these two
      if (response.status !== 401 && response.status !== 403) {
        alert('Your changes were not saved because the server could not check for duplicates. Try again.', 'err');
      }
    });
  };

  Litmus.use({
    name: 'recency',
    // Nobody can fill a disabled field, such as the age when it is not reported
    legacy: { display: ['inline', afterCheck], focusInvalid: false, validateDisabled: false },
    messages: { required: 'Fill in this field.' },
    checks: [function (field) { return field.ownCheck ? field.ownCheck(field.value) : ''; }]
  });
})();
