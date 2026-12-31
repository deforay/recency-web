// Settings for the pages with two lists: sorted by name, with a search box above each list
$.fn.dualbox.defaults.sort = (a, b) => a.text.localeCompare(b.text, undefined, { numeric: true });
$.fn.dualbox.defaults.search = {
    left: '<input type="text" class="form-control" placeholder="Search..." aria-label="Search the available entries" />',
    right: '<input type="text" class="form-control" placeholder="Search..." aria-label="Search the selected entries" />',
};
