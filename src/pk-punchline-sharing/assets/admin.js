/* PK Punchline — calendrier : glisser-déposer pour reprogrammer une punchline */
(function () {
	'use strict';
	var table = document.querySelector('.pkp-calendar[data-move-nonce]');
	if (!table) {
		return;
	}
	var ajaxUrl = table.getAttribute('data-ajax');
	var baseUrl = table.getAttribute('data-base-url');
	var nonce = table.getAttribute('data-move-nonce');
	var feedback = document.querySelector('.pkp-calendar-feedback');
	var dragged = null;
	var busy = false;
	var suppressClickUntil = 0;

	function showFeedback(message) {
		if (!feedback) {
			window.alert(message);
			return;
		}
		feedback.hidden = false;
		feedback.textContent = message;
		feedback.className = 'pkp-calendar-feedback is-error';
	}

	function hideFeedback() {
		if (!feedback) {
			return;
		}
		feedback.hidden = true;
		feedback.textContent = '';
		feedback.className = 'pkp-calendar-feedback';
	}

	function clearTargets() {
		var cells = table.querySelectorAll('td.pkp-day.is-drop-target');
		for (var i = 0; i < cells.length; i++) {
			cells[i].classList.remove('is-drop-target');
		}
	}

	function findCell(target) {
		var node = target;
		while (node && node !== table) {
			if (node.nodeType === 1 && node.tagName === 'TD' && node.classList.contains('pkp-day')) {
				return node;
			}
			node = node.parentNode;
		}
		return null;
	}

	function findEvent(target) {
		var node = target;
		while (node && node !== table) {
			if (node.nodeType === 1 && node.classList.contains('pkp-event')) {
				return node;
			}
			node = node.parentNode;
		}
		return null;
	}

	function findCard(target) {
		var node = findEvent(target);
		return node && node.classList.contains('is-draggable') ? node : null;
	}

	function hasLinkAncestor(target) {
		var node = target;
		while (node && node !== table) {
			if (node.nodeType === 1 && node.tagName === 'A') {
				return true;
			}
			node = node.parentNode;
		}
		return false;
	}

	table.addEventListener('click', function (e) {
		if (busy || Date.now() < suppressClickUntil || hasLinkAncestor(e.target)) {
			return;
		}
		var card = findEvent(e.target);
		if (!card) {
			return;
		}
		var url = card.getAttribute('data-edit-url');
		if (url) {
			window.location.href = url;
		}
	});

	table.addEventListener('dragstart', function (e) {
		if (busy) {
			e.preventDefault();
			return;
		}
		var card = findCard(e.target);
		if (!card) {
			return;
		}
		suppressClickUntil = Date.now() + 300;
		dragged = card;
		card.classList.add('is-dragging');
		if (e.dataTransfer) {
			e.dataTransfer.effectAllowed = 'move';
			try {
				e.dataTransfer.setData('text/plain', card.getAttribute('data-punchline-id') || '');
			} catch (err) {
				/* ignored */
			}
		}
		hideFeedback();
	});

	table.addEventListener('dragend', function () {
		if (dragged) {
			dragged.classList.remove('is-dragging');
		}
		dragged = null;
		suppressClickUntil = Date.now() + 250;
		clearTargets();
	});

	table.addEventListener('dragover', function (e) {
		if (!dragged || busy) {
			return;
		}
		var cell = findCell(e.target);
		if (!cell) {
			return;
		}
		e.preventDefault();
		if (e.dataTransfer) {
			e.dataTransfer.dropEffect = 'move';
		}
		if (!cell.classList.contains('is-drop-target')) {
			clearTargets();
			cell.classList.add('is-drop-target');
		}
	});

	table.addEventListener('dragleave', function (e) {
		if (!dragged) {
			return;
		}
		var cell = findCell(e.target);
		if (!cell) {
			return;
		}
		var related = e.relatedTarget;
		if (related && related.nodeType && cell.contains(related)) {
			return;
		}
		cell.classList.remove('is-drop-target');
	});

	table.addEventListener('drop', function (e) {
		if (!dragged || busy) {
			return;
		}
		var cell = findCell(e.target);
		if (!cell) {
			return;
		}
		e.preventDefault();
		suppressClickUntil = Date.now() + 300;
		var card = dragged;
		var id = card.getAttribute('data-punchline-id');
		var fromDate = card.getAttribute('data-date');
		var toDate = cell.getAttribute('data-pkp-date');
		card.classList.remove('is-dragging');
		dragged = null;
		clearTargets();
		if (!id || !toDate || toDate === fromDate) {
			return;
		}
		busy = true;
		table.classList.add('is-saving');
		var body = new URLSearchParams();
		body.set('action', 'pkp_move_punchline');
		body.set('nonce', nonce);
		body.set('id', id);
		body.set('date', toDate);
		fetch(ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (r) {
			return r.json();
		}).then(function (res) {
			if (res && res.success) {
				var month = res.data && res.data.month ? res.data.month : toDate.slice(0, 7);
				var url = baseUrl;
				url += (url.indexOf('?') === -1 ? '?' : '&') + 'month=' + encodeURIComponent(month);
				window.location.href = url;
				return;
			}
			var message = res && res.data && res.data.message ? res.data.message : 'Impossible de déplacer cette punchline.';
			showFeedback(message);
			busy = false;
			table.classList.remove('is-saving');
		}).catch(function () {
			showFeedback('Erreur réseau : la punchline n’a pas été déplacée.');
			busy = false;
			table.classList.remove('is-saving');
		});
	});
})();
