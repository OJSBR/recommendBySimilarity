/**
 * @file plugins/generic/recommendBySimilarity/js/recommendBySimilarity.js
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @brief Goes through the pages of the list of similar articles in place: every page is already in
 *  the article page, one shown; the buttons show the previous or the next one.
 */
(function () {
	'use strict';

	function go(button) {
		var section = document.getElementById('articlesBySimilarityList');
		if (!section) {
			return;
		}
		var pages = section.querySelectorAll('[data-rbs-page]');
		var current = 0;
		for (var i = 0; i < pages.length; i++) {
			if (pages[i].style.display !== 'none' && !pages[i].hidden) {
				current = i;
			}
		}
		var next = Math.max(0, Math.min(pages.length - 1, current + parseInt(button.getAttribute('data-rbs-go'), 10)));
		for (var j = 0; j < pages.length; j++) {
			show(pages[j], j === next);
		}
		var label = section.querySelector('#articlesBySimilarityPages .current');
		if (label) {
			label.textContent = pages[next].getAttribute('data-rbs-label');
		}
		show(section.querySelector('[data-rbs-go="-1"]'), next > 0);
		show(section.querySelector('[data-rbs-go="1"]'), next < pages.length - 1);
	}

	// Themes style the links of the pagination with a display of their own, which wins over the
	// attribute hidden: the inline style is set too.
	function show(element, visible) {
		element.hidden = !visible;
		element.style.display = visible ? '' : 'none';
	}

	function target(event) {
		return event.target.closest ? event.target.closest('#articlesBySimilarityPages [data-rbs-go]') : null;
	}

	document.addEventListener('click', function (event) {
		var button = target(event);
		if (button) {
			event.preventDefault();
			go(button);
		}
	});

	document.addEventListener('keydown', function (event) {
		var button = target(event);
		if (button && (event.key === 'Enter' || event.key === ' ')) {
			event.preventDefault();
			go(button);
		}
	});
})();
