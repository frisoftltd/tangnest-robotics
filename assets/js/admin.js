/* The staff screens (v0.20.0). Everything works without this file; it only adds comfort. */
(function () {
	'use strict';
	var shell = document.querySelector('.tr-admin');
	if (!shell) { return; }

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
