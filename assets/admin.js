(function () {
	'use strict';

	var $ = function (sel, root) { return (root || document).querySelector(sel); };
	var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

	var busy = false;
	var lastScan = null;

	/* ---------- Helpers ---------- */

	function post(action, data) {
		var body = data instanceof FormData ? data : new FormData();
		if (!(data instanceof FormData)) {
			Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
		}
		body.append('action', 'tfmu_' + action);
		body.append('nonce', TFMU.nonce);
		return fetch(TFMU.ajax, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) {
				return r.text().then(function (text) {
					var json;
					try { json = JSON.parse(text); } catch (e) {
						throw new Error('El servidor respondió algo inesperado (código ' + r.status + '). Revisa que la sesión siga abierta.');
					}
					if (!json.success) { throw new Error((json.data && json.data.message) || 'Ocurrió un error.'); }
					return json.data;
				});
			});
	}

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') { node.textContent = attrs[k]; }
			else if (k === 'class') { node.className = attrs[k]; }
			else { node.setAttribute(k, attrs[k]); }
		});
		(children || []).forEach(function (c) { if (c) { node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); } });
		return node;
	}

	function escapeRegex(s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }

	/** Text with every old domain wrapped in <mark>, built without innerHTML. */
	function highlighted(text, hosts) {
		var span = el('span');
		if (!hosts.length) { span.textContent = text; return span; }
		var re = new RegExp('(' + hosts.map(escapeRegex).join('|') + ')', 'ig');
		text.split(re).forEach(function (part, i) {
			span.appendChild(i % 2 ? el('mark', { text: part }) : document.createTextNode(part));
		});
		return span;
	}

	function setBusy(state) {
		busy = state;
		$$('#tfmu-scan, #tfmu-apply, #tfmu-import, .tfmu-undo, #tfmu-add-pair, .tfmu-remove-pair').forEach(function (b) { b.disabled = state; });
	}

	function progress(label, percent, detail) {
		var box = $('#tfmu-progress');
		box.hidden = false;
		$('#tfmu-progress-label').textContent = label;
		$('#tfmu-progress-percent').textContent = Math.max(0, Math.min(100, percent)) + '%';
		$('#tfmu-bar-fill').style.width = Math.max(0, Math.min(100, percent)) + '%';
		$('#tfmu-progress-detail').textContent = detail || '';
		box.classList.toggle('is-done', percent >= 100);
	}

	function fail(error) {
		setBusy(false);
		progress('Se detuvo el proceso', 0, error.message || String(error));
		$('#tfmu-progress').classList.add('is-error');
		window.alert(error.message || String(error));
	}

	function refreshHistory() {
		return post('history').then(function (data) {
			$('#tfmu-history').innerHTML = data.html;
			$('#tfmu-runtime').innerHTML = data.runtime;
		});
	}

	/* ---------- Pairs ---------- */

	function readPairs() {
		return $$('.tfmu-pair').map(function (row) {
			return { from: $('.tfmu-from', row).value.trim(), to: $('.tfmu-to', row).value.trim() };
		}).filter(function (p) { return p.from || p.to; });
	}

	$('#tfmu-add-pair').addEventListener('click', function () {
		var rows = $$('.tfmu-pair');
		var clone = rows[rows.length - 1].cloneNode(true);
		$$('input', clone).forEach(function (i) { i.value = ''; });
		$('#tfmu-pairs').appendChild(clone);
		$('.tfmu-from', clone).focus();
	});

	$('#tfmu-pairs').addEventListener('click', function (e) {
		var btn = e.target.closest('.tfmu-remove-pair');
		if (!btn) { return; }
		var rows = $$('.tfmu-pair');
		if (rows.length === 1) { $$('input', rows[0]).forEach(function (i) { i.value = ''; }); return; }
		btn.closest('.tfmu-pair').remove();
	});

	/* ---------- Scan ---------- */

	$('#tfmu-scan').addEventListener('click', function () {
		if (busy) { return; }
		var pairs = readPairs();
		if (!pairs.length) { window.alert('Escribe al menos un dominio para buscar.'); return; }
		setBusy(true);
		$('#tfmu-results').hidden = true;
		$('#tfmu-report').hidden = true;
		$('#tfmu-progress').classList.remove('is-error');
		progress('Iniciando rastreo…', 0, '');
		post('scan_start', { pairs: JSON.stringify(pairs) }).then(scanLoop).catch(fail);
	});

	function scanLoop(data) {
		progress(data.label, data.percent, data.found ? data.found + ' lugares encontrados hasta ahora' : '');
		if (!data.done) { return post('scan_step').then(scanLoop); }
		setBusy(false);
		lastScan = data;
		renderResults(data);
	}

	function statusBadge(item) {
		if (item.kind !== 'file') { return null; }
		if (item.status === 'ok') { return el('span', { class: 'tfmu-badge tfmu-badge--ok', text: 'Se puede editar' }); }
		if (item.status === 'report') { return el('span', { class: 'tfmu-badge tfmu-badge--muted', text: 'Solo informe: edítalo a mano' }); }
		if (item.status === 'shadow') { return el('span', { class: 'tfmu-badge tfmu-badge--ok', text: '⚡ Ya corregido en tiempo real' }); }
		if (item.theme) { return el('span', { class: 'tfmu-badge tfmu-badge--warn', text: 'Sin permiso de escritura', title: 'El servidor no deja escribir este archivo. Se intentará editarlo; si no se puede, usa "Implementar en tiempo real".' }); }
		return el('span', { class: 'tfmu-badge tfmu-badge--warn', text: 'Sin permiso de escritura → corrección al vuelo', title: 'El servidor no deja escribir este archivo. Se corrige al mostrar la página.' });
	}

	function renderResults(data) {
		var hosts = data.pairs.map(function (p) { return p.from; });
		var box = $('#tfmu-groups');
		box.innerHTML = '';
		$('#tfmu-results').hidden = false;

		var total = data.items.reduce(function (s, i) { return s + i.count; }, 0);
		var summary = $('#tfmu-summary');
		summary.innerHTML = '';
		if (!data.items.length) {
			summary.appendChild(el('div', { class: 'tfmu-empty' }, [
				el('strong', { text: '🎉 No quedó ninguna referencia al dominio antiguo.' }),
				el('p', { text: 'Se revisaron páginas, Elementor, menús, ajustes, el tema y los plugins.' })
			]));
			$('#tfmu-apply-bar').hidden = true;
			return;
		}
		$('#tfmu-apply-bar').hidden = false;
		summary.appendChild(el('p', {}, [
			el('strong', { text: total + ' coincidencias' }),
			' en ' + data.items.length + ' lugares. Revisa la lista y desmarca lo que no quieras cambiar.'
		]));

		Object.keys(data.groups).forEach(function (key) {
			var items = data.items.filter(function (i) { return i.group === key; });
			if (!items.length) { return; }
			var count = items.reduce(function (s, i) { return s + i.count; }, 0);
			var selectable = items.filter(function (i) { return i.editable; }).length;

			var all = el('input', { type: 'checkbox', class: 'tfmu-group-check', title: 'Seleccionar todo el grupo' });
			all.checked = selectable > 0;
			all.disabled = !selectable;
			var summaryRow = el('summary', {}, [
				el('span', { class: 'tfmu-group-title', text: data.groups[key] }),
				el('span', { class: 'tfmu-group-count', text: items.length + ' lugares · ' + count + ' coincidencias' })
			]);
			var details = el('details', { class: 'tfmu-group', open: 'open' }, [summaryRow]);
			var head = el('label', { class: 'tfmu-group-select' }, [all, ' Seleccionar todo este grupo']);
			details.appendChild(head);

			var list = el('ul', { class: 'tfmu-items' });
			items.forEach(function (item) {
				var check = el('input', { type: 'checkbox', class: 'tfmu-item-check', value: item.id });
				check.checked = !!item.editable;
				check.disabled = !item.editable;

				var title = el('div', { class: 'tfmu-item-title' }, [
					el('strong', { text: item.label }),
					el('span', { class: 'tfmu-count', text: '×' + item.count }),
					statusBadge(item)
				]);
				var meta = el('div', { class: 'tfmu-item-meta' }, [el('span', { text: item.where })]);
				if (item.link) { meta.appendChild(el('a', { href: item.link, target: '_blank', rel: 'noopener', text: 'Abrir ↗' })); }
				if (item.kind === 'file' && item.theme && item.status === 'readonly') {
					meta.appendChild(shadowButton(item.theme, 'button button-small tfmu-btn-bolt'));
				}

				var body = el('div', { class: 'tfmu-item-body' }, [title, meta]);
				if (item.excerpt) { body.appendChild(el('code', { class: 'tfmu-excerpt' }, [highlighted(item.excerpt, hosts)])); }
				if (item.lines && item.lines.length) {
					var lines = el('div', { class: 'tfmu-lines' });
					item.lines.slice(0, 6).forEach(function (line) {
						lines.appendChild(el('div', { class: 'tfmu-line' }, [el('span', { class: 'tfmu-line-n', text: 'L' + line.n }), el('code', {}, [highlighted(line.text, hosts)])]));
					});
					if (item.lines.length > 6) { lines.appendChild(el('div', { class: 'tfmu-muted', text: '+ ' + (item.lines.length - 6) + ' líneas más' })); }
					body.appendChild(lines);
				}
				list.appendChild(el('li', { class: 'tfmu-item' + (item.editable ? '' : ' is-locked') }, [el('label', { class: 'tfmu-item-check-wrap' }, [check]), body]));
			});
			details.appendChild(list);
			box.appendChild(details);

			all.addEventListener('change', function () {
				$$('.tfmu-item-check:not(:disabled)', list).forEach(function (c) { c.checked = all.checked; });
			});
		});
	}

	/* ---------- Manual backup ---------- */

	$('#tfmu-snapshot').addEventListener('click', function (e) {
		e.preventDefault();
		if (busy || !lastScan) { return; }
		window.location.href = TFMU.snapshotUrl;
		progress('Respaldo descargado', 100, 'No se cambió nada. El respaldo también quedó guardado en el historial (abajo).');
		setTimeout(refreshHistory, 2500);
	});

	/* ---------- Apply ---------- */

	$('#tfmu-apply').addEventListener('click', function () {
		if (busy || !lastScan) { return; }
		var ids = $$('.tfmu-item-check:checked').map(function (c) { return c.value; });
		if (!ids.length) { window.alert('No hay nada seleccionado para cambiar.'); return; }
		var pairs = lastScan.pairs.map(function (p) { return p.from + ' → ' + p.to; }).join('\n');
		if (!window.confirm('Se cambiarán ' + ids.length + ' lugares:\n\n' + pairs + '\n\nAntes se guarda un respaldo de cada dato y archivo. ¿Continuar?')) { return; }
		setBusy(true);
		$('#tfmu-progress').classList.remove('is-error');
		progress('Preparando cambios…', 0, '');
		post('apply_start', { ids: JSON.stringify(ids) }).then(jobLoop).catch(fail);
	});

	function jobLoop(data) {
		var s = data.stats || {};
		var detail = data.mode === 'apply'
			? (s.db_changed || 0) + ' datos cambiados · ' + (s.files_changed || 0) + ' archivos editados · ' + (s.files_runtime || 0) + ' archivos al vuelo'
			: (s.restored || 0) + ' restaurados · ' + (s.skipped || 0) + ' omitidos';
		progress(data.label, data.percent, detail);
		if (!data.done) { return post('job_step').then(jobLoop); }
		setBusy(false);
		renderReport(data);
		$('#tfmu-results').hidden = true;
		return refreshHistory();
	}

	function renderReport(data) {
		var s = data.stats || {};
		var box = $('#tfmu-report');
		box.innerHTML = '';
		box.hidden = false;
		var apply = data.mode === 'apply';
		box.appendChild(el('h2', { text: apply ? '✅ Cambios aplicados' : '↺ Restauración terminada' }));

		var cards = apply ? [
			['Datos cambiados', s.db_changed || 0, 'ok'],
			['Archivos editados', s.files_changed || 0, 'ok'],
			['Archivos corregidos al vuelo', s.files_runtime || 0, 'warn'],
			['Omitidos', s.skipped || 0, 'muted'],
			['Avisos', s.errors || 0, s.errors ? 'error' : 'muted']
		] : [
			['Restaurados', s.restored || 0, 'ok'],
			['Omitidos', s.skipped || 0, 'muted'],
			['Avisos', s.errors || 0, s.errors ? 'error' : 'muted']
		];
		box.appendChild(el('div', { class: 'tfmu-stats' }, cards.map(function (c) {
			return el('div', { class: 'tfmu-stat tfmu-stat--' + c[2] }, [el('strong', { text: String(c[1]) }), el('span', { text: c[0] })]);
		})));

		if (apply && data.themes && data.themes.length) {
			var bolt = el('div', { class: 'tfmu-note tfmu-note--bolt' }, [
				el('strong', { text: '⚡ El servidor no dejó editar el código del tema (' + data.themes.join(', ') + ').' }),
				el('p', { text: 'Puedes implementar el cambio en tiempo real: WordPress usará una copia corregida de functions.php con el dominio nuevo, sin tocar el original.' })
			]);
			data.themes.forEach(function (t) { bolt.appendChild(shadowButton(t, 'button button-primary tfmu-btn')); });
			box.appendChild(bolt);
		} else if (apply && s.files_runtime) {
			box.appendChild(el('p', { class: 'tfmu-note', text: 'Los archivos sin permiso de escritura no se modificaron en el servidor, pero la corrección al vuelo ya cambia el dominio en todo lo que ven los visitantes. Si algún día dan permisos, vuelve a rastrear y cámbialos de verdad.' }));
		}
		if (data.log && data.log.length) {
			var list = el('ul', { class: 'tfmu-log' });
			data.log.forEach(function (entry) { list.appendChild(el('li', { class: 'tfmu-log--' + entry.type, text: entry.text })); });
			box.appendChild(el('details', {}, [el('summary', { text: 'Ver detalle (' + data.log.length + ')' }), list]));
		}

		var actions = el('div', { class: 'tfmu-actions' });
		if (apply && data.run_id) {
			actions.appendChild(el('a', { class: 'button tfmu-btn-secondary', href: TFMU.downloadUrl + '&run=' + encodeURIComponent(data.run_id), text: '⬇ Descargar respaldo' }));
		}
		var again = el('button', { type: 'button', class: 'button button-primary tfmu-btn', text: '🔍 Rastrear de nuevo para verificar' });
		again.addEventListener('click', function () { $('#tfmu-scan').click(); window.scrollTo({ top: 0, behavior: 'smooth' }); });
		actions.appendChild(again);
		box.appendChild(actions);
		box.scrollIntoView({ behavior: 'smooth', block: 'start' });
	}

	/* ---------- Tema en tiempo real ---------- */

	function shadowButton(theme, cls) {
		var b = el('button', { type: 'button', class: cls + ' tfmu-shadow-on', 'data-theme': theme, text: '⚡ Implementar en tiempo real' });
		return b;
	}

	document.addEventListener('click', function (e) {
		var on = e.target.closest('.tfmu-shadow-on');
		var off = e.target.closest('.tfmu-shadow-off');
		if ((!on && !off) || busy) { return; }
		var theme = (on || off).getAttribute('data-theme');
		if (on && !window.confirm('Se creará una copia corregida del tema "' + theme + '" (functions.php con el dominio nuevo) y WordPress la usará en lugar del original, que no se toca.\n\nDespués se comprueba que el sitio cargue bien; si no, se revierte solo. ¿Continuar?')) { return; }
		if (off && !window.confirm('¿Desactivar el tiempo real? WordPress volverá a usar el tema original con el dominio antiguo.')) { return; }
		setBusy(true);
		$('#tfmu-progress').classList.remove('is-error');
		progress(on ? 'Creando la copia corregida del tema y comprobando el sitio…' : 'Desactivando…', on ? 50 : 60, '');
		post('shadow', { theme: theme, mode: on ? 'on' : 'off' }).then(function (d) {
			setBusy(false);
			progress(on ? 'Tema implementado en tiempo real' : 'Tiempo real desactivado', 100, d.message);
			$('#tfmu-runtime').innerHTML = d.runtime;
			$('#tfmu-history').innerHTML = d.html;
			$$('.tfmu-shadow-on[data-theme="' + theme + '"]').forEach(function (b) {
				if (on) { b.replaceWith(el('span', { class: 'tfmu-badge tfmu-badge--ok', text: '⚡ Corregido en tiempo real' })); }
			});
			window.alert(d.message);
		}).catch(fail);
	});

	/* ---------- Undo / import ---------- */

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.tfmu-undo');
		if (!btn || busy) { return; }
		if (!window.confirm('Se restaurarán los valores anteriores de este cambio. Lo que se haya editado después se respeta y no se toca. ¿Continuar?')) { return; }
		setBusy(true);
		$('#tfmu-progress').classList.remove('is-error');
		progress('Preparando restauración…', 0, '');
		window.scrollTo({ top: 0, behavior: 'smooth' });
		post('undo_start', { run: btn.getAttribute('data-run') }).then(jobLoop).catch(fail);
	});

	$('#tfmu-import').addEventListener('click', function () {
		if (busy) { return; }
		var input = $('#tfmu-import-file');
		if (!input.files.length) { window.alert('Selecciona primero el archivo de respaldo (.json).'); return; }
		var data = new FormData();
		data.append('backup', input.files[0]);
		setBusy(true);
		progress('Leyendo el respaldo…', 0, '');
		post('import', data).then(function (res) {
			setBusy(false);
			input.value = '';
			var msg = 'Respaldo cargado: ' + res.accepted + ' elementos listos para restaurar.' + (res.rejected ? ' ' + res.rejected + ' no corresponden a este sitio y se ignoraron.' : '') + '\n\n¿Restaurar ahora?';
			return refreshHistory().then(function () {
				if (!window.confirm(msg)) { progress('Respaldo cargado en el historial', 100, 'Puedes restaurarlo cuando quieras desde el historial.'); return; }
				setBusy(true);
				return post('undo_start', { run: res.run_id }).then(jobLoop);
			});
		}).catch(fail);
	});

	/* ---------- Runtime ---------- */

	document.addEventListener('change', function (e) {
		if (e.target.id !== 'tfmu-runtime-enabled') { return; }
		post('runtime', { enabled: e.target.checked ? '1' : '0' }).then(function (d) { $('#tfmu-runtime').innerHTML = d.html; }).catch(fail);
	});

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.tfmu-runtime-remove');
		if (!btn) { return; }
		if (!window.confirm('¿Quitar ' + btn.getAttribute('data-from') + ' de la corrección al vuelo? Los archivos que aún lo contengan volverán a mostrarlo.')) { return; }
		post('runtime', { remove: btn.getAttribute('data-from') }).then(function (d) { $('#tfmu-runtime').innerHTML = d.html; }).catch(fail);
	});

	window.addEventListener('beforeunload', function (e) {
		if (!busy) { return; }
		e.preventDefault();
		e.returnValue = '';
	});
}());
