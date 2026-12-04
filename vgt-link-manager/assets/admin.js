/* global jQuery, VLM, wp */
(function ($) {
	'use strict';

	function post(action, data) {
		return $.post(VLM.ajax, $.extend({ action: 'vlm_' + action, nonce: VLM.nonce }, data || {}));
	}

	function esc(s) {
		return $('<div>').text(s == null ? '' : String(s)).html();
	}

	function notice(text, type, details, batch) {
		var html = '<div class="notice notice-' + (type || 'success') + ' is-dismissible vlm-flash"><p>' + esc(text);
		if (batch) {
			html += ' <button type="button" class="button button-small vlm-undo-batch" data-batch="' + esc(batch) + '">Hoàn tác</button>';
		}
		html += '</p>';
		if (details && details.length) {
			html += '<ul class="vlm-details">' + details.map(function (d) { return '<li>' + esc(d) + '</li>'; }).join('') + '</ul>';
		}
		html += '<button type="button" class="notice-dismiss"></button></div>';
		$('#vlm-msg').html(html);
		$('html, body').animate({ scrollTop: $('#vlm-msg').offset().top - 60 }, 150);
	}

	$(document).on('click', '.vlm-flash .notice-dismiss', function () {
		$(this).closest('.notice').remove();
	});

	function updateCounts(c) {
		if (!c) { return; }
		var map = { all: c.all, ok: c.ok, redirect: c.redirect, broken: c.broken, malformed: c.malformed, server_error: (c.server_error || 0) + (c.error || 0) };
		$.each(map, function (k, v) {
			$('.vlm-card-' + (k === 'all' ? 'all' : k) + ' .vlm-card-n').text(v);
		});
	}

	/* ---------------- Scan ---------------- */

	var scanning = false;

	function setScanning(on) {
		scanning = on;
		$('#vlm-scan-full, #vlm-scan-recheck').prop('disabled', on);
		$('#vlm-scan-cancel').toggle(on);
		$('.vlm-progress').toggle(on);
	}

	function handleJob(res) {
		if (!res || !res.success) {
			setScanning(false);
			$('#vlm-scan-status').text('Lỗi khi quét. Hãy thử lại.');
			return;
		}
		var d = res.data;
		if (typeof d.percent !== 'undefined') {
			$('.vlm-progress-bar').css('width', d.percent + '%');
		}
		$('#vlm-scan-status').text(d.text || '');
		updateCounts(d.counts);
		var phase = d.job ? d.job.phase : 'done';
		if (phase === 'collect' || phase === 'check') {
			setTimeout(step, d.job && d.job.busy ? 2000 : 200);
		} else {
			setScanning(false);
			if (phase === 'done') {
				$('#vlm-scan-status').text('Hoàn tất. Đang tải lại danh sách…');
				window.location.reload();
			}
		}
	}

	function step() {
		if (!scanning) { return; }
		post('scan_step').done(handleJob).fail(function () {
			// Transient failure (timeout…) — retry a little later.
			setTimeout(step, 3000);
		});
	}

	$('#vlm-scan-full, #vlm-scan-recheck').on('click', function () {
		var mode = this.id === 'vlm-scan-full' ? 'full' : 'recheck';
		setScanning(true);
		$('.vlm-progress-bar').css('width', '1%');
		$('#vlm-scan-status').text('Đang bắt đầu…');
		post('scan_start', { mode: mode }).done(handleJob).fail(function () {
			setScanning(false);
			$('#vlm-scan-status').text('Không bắt đầu được. Hãy thử lại.');
		});
	});

	$('#vlm-scan-cancel').on('click', function () {
		setScanning(false);
		post('scan_cancel').done(function () {
			$('#vlm-scan-status').text('Đã dừng.');
		});
	});

	if (VLM.running && $('#vlm-scan-full').length) {
		setScanning(true);
		step();
	}

	/* ---------------- Instances toggle ---------------- */

	$(document).on('click', '.vlm-toggle', function () {
		var $btn = $(this), id = $btn.data('link'), $row = $('#vlm-row-' + id), $next = $row.next('.vlm-inst-row');
		if ($next.length) {
			$next.remove();
			return;
		}
		var cols = $row.children('th, td').length;
		var $ir = $('<tr class="vlm-inst-row"><td colspan="' + cols + '"><em>Đang tải…</em></td></tr>');
		$row.after($ir);
		post('instances', { link: id }).done(function (res) {
			$ir.find('td').html(res && res.success ? res.data.html : 'Lỗi tải dữ liệu.');
		});
	});

	/* ---------------- Actions ---------------- */

	function applyResult(id, res, reopen) {
		if (!res || !res.success) {
			notice((res && res.data && res.data.message) || 'Có lỗi xảy ra.', 'error');
			return;
		}
		var d = res.data, $row = $('#vlm-row-' + id), wasOpen = $row.next('.vlm-inst-row').length > 0;
		updateCounts(d.counts);
		if (d.message) {
			notice(d.message, d.ok === false ? 'warning' : 'success', d.details, d.ok ? d.batch : '');
		}
		$row.next('.vlm-inst-row').remove();
		if (d.removed) {
			$row.addClass('vlm-done').fadeOut(400, function () { $(this).remove(); });
		} else if (d.row) {
			var $new = $(d.row);
			$row.replaceWith($new);
			if (wasOpen || reopen) {
				$new.find('.vlm-toggle').trigger('click');
			}
		}
	}

	function fix(btn, extra) {
		var $b = $(btn), id = $b.data('link');
		var data = $.extend({ link: id, op: $b.data('op'), instance: $b.data('instance') || 0 }, extra || {});
		$b.closest('.vlm-actions').find('button').prop('disabled', true);
		$b.addClass('updating-message');
		post('fix', data).done(function (res) {
			applyResult(id, res, !!data.instance);
		}).fail(function () {
			notice('Lỗi kết nối, hãy thử lại.', 'error');
		}).always(function () {
			$b.removeClass('updating-message');
			$b.closest('.vlm-actions').find('button').prop('disabled', false);
		});
	}

	function scopeText(btn) {
		return $(btn).data('instance') ? 'Chỉ áp dụng cho nguồn dữ liệu này.' : 'Áp dụng cho TẤT CẢ vị trí chứa link này.';
	}

	function rowUrl(btn) {
		return $('#vlm-row-' + $(btn).data('link') + ' .vlm-url').text();
	}

	$(document).on('click', '.vlm-act', function () {
		var btn = this, op = $(btn).data('op'), id = $(btn).data('link');

		switch (op) {
			case 'replace':
				openModal(btn);
				break;
			case 'replace_final':
				if (window.confirm('Thay link:\n' + rowUrl(btn) + '\n→ ' + $(btn).data('final') + '\n\n' + scopeText(btn))) {
					fix(btn);
				}
				break;
			case 'fix_malformed':
				if (window.confirm('Sửa link dị dạng thành URL đúng?\n' + scopeText(btn))) {
					fix(btn);
				}
				break;
			case 'unlink':
				if (window.confirm('Gỡ thẻ link (giữ nguyên chữ):\n' + rowUrl(btn) + '\n\n' + scopeText(btn))) {
					fix(btn);
				}
				break;
			case 'remove_image':
				if (window.confirm('Xoá ảnh khỏi nội dung:\n' + rowUrl(btn) + '\n\n' + scopeText(btn))) {
					fix(btn);
				}
				break;
			case 'replace_image':
				pickImage(btn);
				break;
			case 'recheck':
				$(btn).addClass('updating-message').prop('disabled', true);
				post('recheck', { link: id }).done(function (res) { applyResult(id, res); });
				break;
			case 'ignore':
			case 'unignore':
				post('ignore', { link: id, value: op === 'ignore' ? 1 : 0 }).done(function (res) { applyResult(id, res); });
				break;
		}
	});

	/* ---------------- Media picker ---------------- */

	function pickImage(btn) {
		if (typeof wp === 'undefined' || !wp.media) {
			notice('Không mở được thư viện Media.', 'error');
			return;
		}
		var frame = wp.media({ title: 'Chọn ảnh thay thế', library: { type: 'image' }, multiple: false, button: { text: 'Dùng ảnh này' } });
		frame.on('select', function () {
			var att = frame.state().get('selection').first().toJSON();
			fix(btn, { attachment_id: att.id });
		});
		frame.open();
	}

	/* ---------------- Replace modal ---------------- */

	var modalBtn = null, searchTimer = null;

	function openModal(btn) {
		modalBtn = btn;
		$('#vlm-modal-old').text(rowUrl(btn));
		$('#vlm-modal-scope').text(scopeText(btn));
		$('#vlm-modal-input').val($(btn).data('final') || '');
		$('#vlm-modal-results').empty();
		$('#vlm-modal').show();
		$('#vlm-modal-input').trigger('focus');
	}

	function closeModal() {
		$('#vlm-modal').hide();
		modalBtn = null;
	}

	$('#vlm-modal-cancel').on('click', closeModal);
	$('#vlm-modal').on('click', function (e) {
		if (e.target === this) { closeModal(); }
	});
	$(document).on('keydown', function (e) {
		if (e.key === 'Escape' && $('#vlm-modal').is(':visible')) { closeModal(); }
	});

	$('#vlm-modal-input').on('input', function () {
		var q = $.trim($(this).val());
		clearTimeout(searchTimer);
		if (q.length < 2 || /^(https?:)?\/\//i.test(q) || q.charAt(0) === '/') {
			$('#vlm-modal-results').empty();
			return;
		}
		searchTimer = setTimeout(function () {
			post('search', { q: q }).done(function (res) {
				var $ul = $('#vlm-modal-results').empty();
				if (!res || !res.success || !res.data.length) {
					$ul.append('<li class="vlm-sub">Không tìm thấy.</li>');
					return;
				}
				res.data.forEach(function (r) {
					$('<li class="vlm-result"></li>')
						.attr('data-url', r.url)
						.html('<strong>' + esc(r.title) + '</strong> <span class="vlm-sub">' + esc(r.type) + '</span><br><code>' + esc(r.url) + '</code>')
						.appendTo($ul);
				});
			});
		}, 300);
	}).on('keydown', function (e) {
		if (e.key === 'Enter') {
			e.preventDefault();
			$('#vlm-modal-ok').trigger('click');
		}
	});

	$(document).on('click', '.vlm-result', function () {
		$('#vlm-modal-input').val($(this).data('url'));
		$('#vlm-modal-results').empty();
	});

	$('#vlm-modal-ok').on('click', function () {
		var url = $.trim($('#vlm-modal-input').val());
		if (!url) {
			$('#vlm-modal-input').trigger('focus');
			return;
		}
		if (!/^(https?:\/\/|\/)/i.test(url)) {
			window.alert('URL phải bắt đầu bằng https:// hoặc /');
			return;
		}
		var btn = modalBtn;
		closeModal();
		fix(btn, { new_url: url });
	});

	/* ---------------- Undo (log page) ---------------- */

	$(document).on('click', '.vlm-undo', function () {
		var $b = $(this);
		if (!window.confirm('Khôi phục dữ liệu như trước lần sửa này?')) { return; }
		$b.prop('disabled', true).addClass('updating-message');
		post('undo', { log: $b.data('log') }).done(function (res) {
			if (res && res.success) {
				$b.replaceWith('<span class="vlm-sub">Đã hoàn tác</span>');
				notice(res.data.message, 'success');
			} else {
				notice((res && res.data && res.data.message) || 'Không hoàn tác được.', 'error');
				$b.prop('disabled', false);
			}
		}).always(function () {
			$b.removeClass('updating-message');
		});
	});

	/* ---------------- Undo a whole batch ("lượt") ---------------- */

	$(document).on('click', '.vlm-undo-batch', function () {
		var $b = $(this);
		if (!window.confirm('Hoàn tác toàn bộ lượt sửa này? Mọi nguồn dữ liệu trong lượt sẽ trở về như trước khi sửa.')) { return; }
		$b.prop('disabled', true).addClass('updating-message');
		post('undo_batch', { batch: $b.data('batch') }).done(function (res) {
			if (res && res.success) {
				// The server keeps the message and shows it after reload.
				window.location.reload();
			} else {
				notice((res && res.data && res.data.message) || 'Không hoàn tác được.', 'error');
				$b.prop('disabled', false).removeClass('updating-message');
			}
		}).fail(function () {
			notice('Lỗi kết nối, hãy thử lại.', 'error');
			$b.prop('disabled', false).removeClass('updating-message');
		});
	});

	$(document).on('click', '.vlm-batch-toggle', function () {
		var bk = $(this).closest('tr').data('batch');
		$('tr.vlm-batch-item').filter(function () { return String($(this).data('parent')) === String(bk); }).toggle();
	});

	/* Confirm destructive bulk actions. */
	$('#vlm-links-form').on('submit', function () {
		var a = $(this).find('select[name="action"]').val();
		if (a === '-1' || !a) { a = $(this).find('select[name="action2"]').val(); }
		var n = $(this).find('input[name="link_ids[]"]:checked').length;
		if (n && (a === 'unlink' || a === 'replace_final' || a === 'fix_malformed')) {
			return window.confirm('Áp dụng cho ' + n + ' link đã chọn, ở TẤT CẢ vị trí chứa chúng?');
		}
		return true;
	});
}(jQuery));
