/* The staff screens (v0.20.0). Everything works without this file; it only adds comfort. */
(function () {
	'use strict';
	var shell = document.querySelector('.tr-admin');
	if (!shell) { return; }

	// "Collapse Menu": at once, and remembered for this staff member. The form does the same with a page load.
	var form = shell.querySelector('.tr-admin__collapse');
	form.addEventListener('submit', function (event) {
		var button = form.querySelector('button'), collapse = button.value === '1', data = new FormData(form);
		if (!window.fetch) { return; }
		event.preventDefault();
		data.append('collapsed', button.value);
		// "manual": the answer is a redirect back to this page, which nobody needs to load.
		fetch(form.action, { method: 'POST', body: data, credentials: 'same-origin', redirect: 'manual' });
		shell.classList.toggle('is-collapsed', collapse);
		button.value = collapse ? '0' : '1';
		button.setAttribute('aria-pressed', collapse ? 'true' : 'false');
	});

	// "More..." and the bell: only one open, closed by a click elsewhere or by Escape.
	function closeAll(except) {
		shell.querySelectorAll('details.tr-more[open], details.tr-admin__drop[open]').forEach(function (box) {
			if (box !== except) { box.open = false; }
		});
	}
	document.addEventListener('click', function (event) {
		closeAll(event.target.closest ? event.target.closest('details') : null);
	});
	document.addEventListener('keydown', function (event) {
		var box = event.key === 'Escape' && document.activeElement ? document.activeElement.closest('details.tr-more[open], details.tr-admin__drop[open]') : null;
		if (event.key === 'Escape') { closeAll(null); }
		if (box) { box.querySelector('summary').focus(); }
	});
}());
