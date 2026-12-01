/**
 * @file plugins/generic/recommendBySimilarity/js/recommendBySimilarity.js
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @brief Goes through the pages of the list of similar articles in place: the article page has the
 *  first page; a button asks the plugin for another one (window.recommendBySimilarityUrl, set on the
 *  article page) and puts it in the place of the section. Copies of the section kept by 2.0.0.5 have
 *  links to ?articlesBySimilarityPage=N instead of buttons: they are taken the same way.
 */
(function () {
	'use strict';

	// The whole section, not only #articlesBySimilarityPages: the pagination of some themes is a <nav>,
	// which the browser moves out of that <p>.
	var SELECTOR = '#articlesBySimilarityList [data-rbs-page], #articlesBySimilarityList a[href*="articlesBySimilarityPage="]';
	var busy = false;

	function pageOf(element) {
		var page = element.getAttribute('data-rbs-page');
		if (!page) {
			var match = (element.getAttribute('href') || '').match(/[?&]articlesBySimilarityPage=(\d+)/);
			page = match ? match[1] : '';
		}
		return parseInt(page, 10) || 0;
	}

	function target(event) {
		return event.target && event.target.closest ? event.target.closest(SELECTOR) : null;
	}

	// Whether the page is asked for here; false leaves an old link to the browser.
	function go(element) {
		var url = window.recommendBySimilarityUrl;
		var page = pageOf(element);
		var section = document.getElementById('articlesBySimilarityList');
		if (!url || !page || !section || !window.fetch) {
			return false;
		}
		if (busy) {
			return true;
		}
		busy = true;
		section.setAttribute('aria-busy', 'true');
		window.fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'page=' + page, {credentials: 'same-origin'})
			.then(function (response) {
				if (!response.ok) {
					throw new Error(String(response.status));
				}
				return response.text();
			})
			.then(function (html) {
				var box = document.createElement('div');
				box.innerHTML = html;
				var fresh = box.querySelector('#articlesBySimilarityList');
				if (!fresh) {
					throw new Error('no section');
				}
				section.parentNode.replaceChild(fresh, section);
				var heading = fresh.querySelector('#articlesBySimilarity');
				if (heading) {
					heading.setAttribute('tabindex', '-1');
					heading.focus({preventScroll: true});
				}
			})
			.catch(function () {
				section.removeAttribute('aria-busy');
			})
			.then(function () {
				busy = false;
			});
		return true;
	}

	document.addEventListener('click', function (event) {
		var element = target(event);
		if (element && go(element)) {
			event.preventDefault();
		}
	});

	document.addEventListener('keydown', function (event) {
		var element = target(event);
		if (element && element.getAttribute('role') === 'button' && (event.key === 'Enter' || event.key === ' ')) {
			event.preventDefault();
			go(element);
		}
	});
})();
