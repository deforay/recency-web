/**
 * A field for a range of dates, such as "27-Dec-2026 to 02-Jan-2027".
 *
 * dateRange('#testDate')        starts empty
 * dateRange('#testDate', 30)    starts with the last 30 days
 */
function dateRange(field, days) {
  'use strict';

  var format = 'DD-MMM-YYYY';
  var today = moment().endOf('day');
  function daysAgo(number) { return moment().startOf('day').subtract(number, 'days'); }
  function write(picker) {
    $(field).val(picker.startDate.format(format) + ' to ' + picker.endDate.format(format));
  }

  $(field).daterangepicker({
    autoUpdateInput: false,
    locale: { format: format, separator: ' to ' },
    startDate: daysAgo(days || 29),
    endDate: today,
    maxDate: today,
    ranges: {
      'Today': [daysAgo(0), today],
      'Yesterday': [daysAgo(1), daysAgo(1).endOf('day')],
      'Last 7 Days': [daysAgo(6), today],
      'Last 30 Days': [daysAgo(29), today],
      'Last 60 Days': [daysAgo(59), today],
      'Last 180 Days': [daysAgo(179), today],
      'This Month': [moment().startOf('month'), moment().endOf('month')],
      'Last Month': [moment().subtract(1, 'month').startOf('month'), moment().subtract(1, 'month').endOf('month')]
    }
  }).on('apply.daterangepicker', function (event, picker) { write(picker); });

  if (days) write($(field).data('daterangepicker'));
}
