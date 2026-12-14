/* AI Photo Feedback: upload form behaviour for the [ai_photo_feedback] shortcode. */
(function () {
	'use strict';

	var cfg = window.aipfConfig;
	if (!cfg) {
		return;
	}

	function escapeHtml(s) {
		return s.replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	// Escape first, then add only our own tags, so Claude's text can never inject HTML.
	function inline(s) {
		return escapeHtml(s)
			.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
			.replace(/(^|[^*])\*(?!\s)([^*]+?)\*/g, '$1<em>$2</em>')
			.replace(/`([^`]+)`/g, '<code>$1</code>');
	}

	// Small markdown subset: headings, bullet and numbered lists, paragraphs.
	function renderMarkdown(src) {
		var out = [];
		var list = null;
		var para = [];

		function flushPara() {
			if (para.length) {
				out.push('<p>' + para.map(inline).join('<br>') + '</p>');
				para = [];
			}
		}
		function closeList() {
			if (list) {
				out.push('</' + list + '>');
				list = null;
			}
		}

		src.split(/\r?\n/).forEach(function (raw) {
			var line = raw.trim();
			var m;
			if (!line) {
				flushPara();
				closeList();
			} else if ((m = line.match(/^(#{1,6})\s+(.*)$/))) {
				flushPara();
				closeList();
				var level = Math.min(6, m[1].length + 2);
				out.push('<h' + level + '>' + inline(m[2]) + '</h' + level + '>');
			} else if ((m = line.match(/^[-*•]\s+(.*)$/)) || (m = line.match(/^\d+[.)]\s+(.*)$/))) {
				flushPara();
				var type = /^\d/.test(line) ? 'ol' : 'ul';
				if (list !== type) {
					closeList();
					out.push('<' + type + '>');
					list = type;
				}
				out.push('<li>' + inline(m[1]) + '</li>');
			} else {
				closeList();
				para.push(line);
			}
		});
		flushPara();
		closeList();
		return out.join('');
	}

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text !== undefined && text !== null) {
			node.textContent = text;
		}
		return node;
	}

	function bulletList(items) {
		var ul = el('ul');
		items.forEach(function (item) {
			ul.appendChild(el('li', null, item));
		});
		return ul;
	}

	function section(title, content) {
		var s = el('section', 'aipf-section');
		s.appendChild(el('h4', null, title));
		s.appendChild(typeof content === 'string' ? el('p', null, content) : content);
		return s;
	}

	function formatScore(n) {
		return Number(n).toFixed(1).replace('.', cfg.decimal || '.');
	}

	// Title, image name, date (and overall score) beside a thumbnail of the photo.
	function reportHead(title, meta, rows, className) {
		var head = el('div', 'aipf-report-head' + (className ? ' ' + className : ''));
		var info = el('div', 'aipf-report-info');
		info.appendChild(el('h3', 'aipf-report-title', title));
		var dl = el('dl', 'aipf-report-meta');
		[[cfg.i18n.image, meta.name], [cfg.i18n.date, meta.date]].concat(rows || []).forEach(function (row) {
			dl.appendChild(el('dt', null, row[0]));
			dl.appendChild(el('dd', row[2] || null, row[1]));
		});
		info.appendChild(dl);
		head.appendChild(info);
		if (meta.imageUrl) {
			var img = el('img', 'aipf-report-thumb');
			img.src = meta.imageUrl;
			img.alt = '';
			head.appendChild(img);
		}
		return head;
	}

	function renderFeedback(json, meta) {
		var report = el('div', 'aipf-report aipf-report-feedback');
		// The header is only shown when printing; on screen the photo is already in the form.
		var tone = json.tone && cfg.i18n.tones[json.tone];
		report.appendChild(reportHead(cfg.i18n.feedbackTitle, meta, tone ? [[cfg.i18n.feedbackType, tone]] : null, 'aipf-print-only'));
		var body = el('div', 'aipf-feedback-body');
		var html = renderMarkdown(json.feedback || '');
		if (json.truncated) {
			html += '<p><em>' + escapeHtml(cfg.i18n.truncated) + '</em></p>';
		}
		body.innerHTML = html; // safe: renderMarkdown escapes Claude's text first
		report.appendChild(body);
		return report;
	}

	function renderScorecard(sc, meta) {
		var t = cfg.i18n;
		var band = 'aipf-overall aipf-band-' + sc.band;
		var report = el('div', 'aipf-report aipf-report-scorecard');
		report.appendChild(reportHead(t.scorecardTitle, meta, [
			[t.overallScore, formatScore(sc.overall) + ' / 10 — ' + sc.label, band]
		]));

		var table = el('table', 'aipf-scores');
		var thead = el('thead');
		var hr = el('tr');
		[t.category, t.score, t.notes].forEach(function (h) {
			hr.appendChild(el('th', null, h));
		});
		thead.appendChild(hr);
		table.appendChild(thead);
		var tbody = el('tbody');
		sc.categories.forEach(function (c) {
			var tr = el('tr');
			tr.appendChild(el('td', null, c.name));
			tr.appendChild(el('td', 'aipf-score', formatScore(c.score)));
			tr.appendChild(el('td', null, c.note));
			tbody.appendChild(tr);
		});
		table.appendChild(tbody);
		var tfoot = el('tfoot');
		var fr = el('tr');
		fr.appendChild(el('td', null, t.overall));
		fr.appendChild(el('td', 'aipf-score', formatScore(sc.overall)));
		fr.appendChild(el('td', null, sc.label));
		tfoot.appendChild(fr);
		table.appendChild(tfoot);
		report.appendChild(section(t.scores, table));

		if (sc.first_impression) {
			report.appendChild(section(t.firstImpression, sc.first_impression));
		}
		[['working', t.working], ['not_working', t.notWorking], ['easy_fixes', t.easyFixes]].forEach(function (s) {
			if (sc[s[0]] && sc[s[0]].length) {
				report.appendChild(section(s[1], bulletList(sc[s[0]])));
			}
		});
		if (sc.bottom_line) {
			report.appendChild(section(t.bottomLine, sc.bottom_line));
		}

		var tones = [['serious', t.serious], ['poetic', t.poetic], ['funny', t.funny]].filter(function (tone) {
			return sc.titles && sc.titles[tone[0]] && sc.titles[tone[0]].length;
		});
		if (tones.length) {
			var titles = el('table', 'aipf-titles');
			var tb = el('tbody');
			tones.forEach(function (tone) {
				var tr = el('tr');
				tr.appendChild(el('th', null, tone[1]));
				sc.titles[tone[0]].forEach(function (title) {
					tr.appendChild(el('td', null, title));
				});
				tb.appendChild(tr);
			});
			titles.appendChild(tb);
			report.appendChild(section(t.titleIdeas, titles));
		}
		return report;
	}

	// Prints only the report: it is copied into a hidden iframe with the plugin's stylesheet,
	// so the PDF has no theme header, menus or form. "Save as PDF" is in the browser's print dialog.
	function printReport(report, title) {
		var iframe = document.createElement('iframe');
		iframe.setAttribute('aria-hidden', 'true');
		iframe.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;';
		document.body.appendChild(iframe);

		var doc = iframe.contentDocument;
		doc.open();
		doc.write('<!doctype html><html><head><meta charset="utf-8"><title></title></head><body class="aipf-print-doc"></body></html>');
		doc.close();
		doc.documentElement.lang = document.documentElement.lang || '';
		doc.title = title;

		var link = doc.createElement('link');
		link.rel = 'stylesheet';
		link.href = cfg.cssUrl;
		var cssLoaded = new Promise(function (resolve) {
			link.onload = link.onerror = resolve;
		});
		doc.head.appendChild(link);
		doc.body.appendChild(doc.importNode(report, true));

		var waits = [cssLoaded];
		Array.prototype.forEach.call(doc.images, function (img) {
			if (!img.complete) {
				waits.push(new Promise(function (resolve) { img.onload = img.onerror = resolve; }));
			}
		});

		Promise.all(waits).then(function () {
			var win = iframe.contentWindow;
			var removed = false;
			function cleanup() {
				if (!removed) {
					removed = true;
					iframe.remove();
				}
			}
			win.addEventListener('afterprint', function () { setTimeout(cleanup, 100); });
			setTimeout(cleanup, 60000); // fallback for browsers without afterprint
			win.focus();
			win.print();
		});
	}

	// Claude's highest image resolution: 2576 px on the long edge and about 4784 visual
	// tokens (~3.5 megapixels). Larger photos are scaled to this before upload, which
	// loses nothing for the review and keeps the upload far below the 5 MB API limit.
	var MAX_EDGE = 2576;
	var MAX_PIXELS = 3500000;

	function loadImage(file) {
		return new Promise(function (resolve, reject) {
			var url = URL.createObjectURL(file);
			var img = new Image();
			img.onload = function () { resolve({ img: img, url: url }); };
			img.onerror = function () {
				URL.revokeObjectURL(url);
				reject(new Error(cfg.i18n.unreadable));
			};
			img.src = url;
		});
	}

	function encodeJpeg(canvas, qualities) {
		return new Promise(function (resolve) {
			canvas.toBlob(resolve, 'image/jpeg', qualities[0]);
		}).then(function (blob) {
			if (blob && blob.size <= cfg.uploadBytes) {
				return blob;
			}
			if (qualities.length > 1) {
				return encodeJpeg(canvas, qualities.slice(1));
			}
			throw new Error(cfg.i18n.tooLarge);
		});
	}

	// Returns the original file when it is already small enough, otherwise a scaled-down JPEG.
	function prepareUpload(file, img) {
		var w = img.naturalWidth;
		var h = img.naturalHeight;
		var scale = Math.min(1, MAX_EDGE / Math.max(w, h), Math.sqrt(MAX_PIXELS / (w * h)));
		if (scale >= 1 && file.size <= cfg.uploadBytes) {
			return Promise.resolve({ blob: file, name: file.name });
		}
		var canvas = document.createElement('canvas');
		canvas.width = Math.max(1, Math.round(w * scale));
		canvas.height = Math.max(1, Math.round(h * scale));
		var ctx = canvas.getContext('2d');
		ctx.fillStyle = '#fff'; // JPEG has no transparency
		ctx.fillRect(0, 0, canvas.width, canvas.height);
		ctx.imageSmoothingQuality = 'high';
		ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
		return encodeJpeg(canvas, [0.9, 0.82, 0.72, 0.6]).then(function (blob) {
			return { blob: blob, name: file.name.replace(/\.[^.]*$/, '') + '.jpg' };
		});
	}

	function setup(root) {
		var form = root.querySelector('.aipf-form');
		if (!form) {
			return;
		}
		var fileInput = form.querySelector('.aipf-file');
		var drop = form.querySelector('.aipf-drop');
		var emptyView = drop.querySelector('.aipf-drop-empty');
		var chosenView = drop.querySelector('.aipf-drop-chosen');
		var preview = drop.querySelector('.aipf-preview');
		var filename = drop.querySelector('.aipf-drop-filename');
		var prompt = form.querySelector('textarea[name=prompt]');
		var button = form.querySelector('.aipf-submit');
		var status = root.querySelector('.aipf-status');
		var result = root.querySelector('.aipf-result');
		var remainingEl = root.querySelector('.aipf-remaining');
		var chosen = null; // { file, img, url }
		var busy = false;
		var mode = root.getAttribute('data-mode') === 'scorecard' ? 'scorecard' : 'feedback';
		var canPrint = root.getAttribute('data-print') !== '0';
		var reportUrl = null; // the report's own copy of the photo, so choosing a new photo doesn't break it

		function setStatus(text, isError) {
			status.textContent = text || '';
			status.classList.toggle('aipf-error', !!isError);
		}

		function clearChoice() {
			if (chosen) {
				URL.revokeObjectURL(chosen.url);
			}
			chosen = null;
			chosenView.hidden = true;
			emptyView.hidden = false;
		}

		function choose(file) {
			if (!file || busy) {
				return;
			}
			setStatus('');
			// An invalid file keeps the photo already chosen; only the error is shown.
			if (cfg.types.indexOf(file.type) === -1) {
				setStatus(cfg.i18n.badType, true);
				return;
			}
			if (file.size > cfg.selectBytes) {
				setStatus(cfg.i18n.tooLarge, true);
				return;
			}
			loadImage(file).then(function (loaded) {
				clearChoice();
				chosen = { file: file, img: loaded.img, url: loaded.url };
				preview.src = loaded.url;
				filename.textContent = file.name;
				emptyView.hidden = true;
				chosenView.hidden = false;
			}, function (err) {
				setStatus(err.message, true);
			});
		}

		fileInput.addEventListener('change', function () {
			choose(fileInput.files[0]);
			fileInput.value = ''; // so choosing the same file again still fires change
		});

		['dragenter', 'dragover'].forEach(function (type) {
			drop.addEventListener(type, function (e) {
				e.preventDefault();
				e.dataTransfer.dropEffect = 'copy';
				drop.classList.add('is-dragover');
			});
		});
		drop.addEventListener('dragleave', function (e) {
			if (!drop.contains(e.relatedTarget)) {
				drop.classList.remove('is-dragover');
			}
		});
		drop.addEventListener('drop', function (e) {
			e.preventDefault();
			drop.classList.remove('is-dragover');
			choose(e.dataTransfer.files[0]);
		});

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			if (busy) {
				return;
			}
			if (!chosen) {
				setStatus(cfg.i18n.noImage, true);
				return;
			}

			busy = true;
			button.disabled = true;
			root.classList.add('aipf-loading');
			result.hidden = true;
			setStatus(cfg.i18n.preparing);

			prepareUpload(chosen.file, chosen.img)
				.then(function (upload) {
					var data = new FormData();
					data.append('image', upload.blob, upload.name);
					data.append('prompt', prompt.value);
					data.append('mode', mode);
					if (form.elements.tone) {
						data.append('tone', form.elements.tone.value);
					}
					setStatus(cfg.i18n.working);
					return fetch(cfg.restUrl, {
						method: 'POST',
						credentials: 'same-origin',
						headers: { 'X-WP-Nonce': cfg.nonce },
						body: data
					});
				})
				.then(function (res) {
					return res.json().then(
						function (json) { return { ok: res.ok, json: json }; },
						function () { return { ok: false, json: {} }; }
					);
				})
				.then(function (r) {
					if (!r.ok) {
						throw new Error((r.json && r.json.message) || cfg.i18n.failed);
					}
					if (reportUrl) {
						URL.revokeObjectURL(reportUrl);
					}
					reportUrl = URL.createObjectURL(chosen.file);
					var meta = {
						name: chosen.file.name.replace(/\.[^.]*$/, ''),
						date: new Date().toLocaleDateString(document.documentElement.lang || undefined),
						imageUrl: reportUrl
					};
					var report = r.json.mode === 'scorecard' && r.json.scorecard
						? renderScorecard(r.json.scorecard, meta)
						: renderFeedback(r.json, meta);

					result.textContent = '';
					result.appendChild(report);
					if (canPrint) {
						var printButton = el('button', 'aipf-print-button', cfg.i18n.print);
						printButton.type = 'button';
						var docTitle = (mode === 'scorecard' ? cfg.i18n.scorecardTitle : cfg.i18n.feedbackTitle) + ' - ' + meta.name;
						printButton.addEventListener('click', function () {
							printReport(report, docTitle);
						});
						result.appendChild(printButton);
					}
					result.hidden = false;
					setStatus('');
					if (remainingEl && typeof r.json.remaining === 'number') {
						remainingEl.textContent = cfg.i18n.remaining.replace('%d', r.json.remaining);
					}
				})
				.catch(function (err) {
					setStatus(err && err.message ? err.message : cfg.i18n.failed, true);
				})
				.then(function () {
					busy = false;
					button.disabled = false;
					root.classList.remove('aipf-loading');
				});
		});
	}

	function init() {
		var roots = document.querySelectorAll('.aipf');
		roots.forEach(setup);

		// A file dropped just outside the drop zone would otherwise make the browser open it.
		if (roots.length) {
			['dragover', 'drop'].forEach(function (type) {
				window.addEventListener(type, function (e) {
					var isFile = e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types, 'Files') !== -1;
					if (isFile && !(e.target instanceof Element && e.target.closest('.aipf-drop'))) {
						e.preventDefault();
					}
				});
			});
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
