/**
 * Settings and helpers for the lists (DataTables 3).
 *
 * listRequest(url, filters, onAnswer) goes into the "ajax" setting of a list. filters is a
 * function that returns the values of the search fields, and onAnswer gets each answer
 * before the list shows it.
 */
(function ($) {
  'use strict';

  // DataTables puts numbers and dates on the right side by itself. Our pages keep them on the left.
  DataTable.ext.type.className = {};

  // A click on a heading changes between the two directions. The third state, "no order", is off.
  DataTable.defaults.column.orderSequence = ['asc', 'desc'];

  Object.assign(DataTable.defaults, {
    autoWidth: false,
    pagingType: 'simple_numbers',
    layout: { topStart: 'pageLength', topEnd: 'search', bottomStart: 'info', bottomEnd: 'paging' }
  });
  $.extend(true, DataTable.defaults.language, {
    emptyTable: 'No data available',
    paginate: { previous: 'Previous', next: 'Next' }
  });

  // The server reads the field names from the first versions of DataTables.
  function listFields(request) {
    var fields = [
      { name: 'sEcho', value: request.draw },
      { name: 'iDisplayStart', value: request.start },
      { name: 'iDisplayLength', value: request.length },
      { name: 'sSearch', value: request.search.value },
      { name: 'iSortingCols', value: request.order.length }
    ];
    request.columns.forEach(function (column, i) {
      fields.push({ name: 'sSearch_' + i, value: column.search.value });
      fields.push({ name: 'bSearchable_' + i, value: column.searchable });
      fields.push({ name: 'bSortable_' + i, value: column.orderable });
    });
    request.order.forEach(function (order, i) {
      fields.push({ name: 'iSortCol_' + i, value: order.column });
      fields.push({ name: 'sSortDir_' + i, value: order.dir });
    });
    return fields;
  }

  window.listRequest = function (url, filters, onAnswer) {
    return function (request, show, settings) {
      var fields = listFields(request);
      $.each(filters ? filters() : {}, function (name, value) {
        fields.push({ name: name, value: value });
      });
      $.ajax({
        dataType: 'json',
        type: 'POST',
        url: url,
        data: fields,
        success: function (data) {
          if (onAnswer) onAnswer(data);
          show(data);
        },
        // layout.phtml shows the message
        error: function () {
          // DataTables keeps "Processing" on the page while this is true
          settings.doingDraw = false;
          new DataTable.Api(settings).processing(false);
        }
      });
    };
  };
}(jQuery));
