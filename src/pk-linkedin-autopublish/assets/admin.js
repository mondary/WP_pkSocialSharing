(function () {
	var sel = document.querySelector('select[name="pkliap_options[translate_provider]"]');
	if (!sel) {
		return;
	}
	function refresh() {
		var rows = document.querySelectorAll('[data-pks-tr-row]');
		rows.forEach(function (row) {
			row.style.display = (row.getAttribute('data-pks-tr-row') === sel.value) ? '' : 'none';
		});
	}
	sel.addEventListener('change', refresh);
	refresh();
})();
