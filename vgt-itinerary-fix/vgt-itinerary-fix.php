<?php
/**
 * Plugin Name:       VGT Itinerary Fix
 * Description:       Hiện lại lịch trình chi tiết (Day 1, Day 2…) trên trang tour / cruise không có mục "Itinerary": tạo sẵn mục lịch trình ngay sau mục Route để đoạn code chèn lịch trình của site có chỗ đặt vào. Không sửa database.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            VietGo Travels
 * License:           GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * The site prints, on each tour page, an inline script holding the day-by-day itinerary.
 * That script looks for a section whose heading contains "Itinerary" (or an #itinerary
 * anchor) and fills it. Tours whose template no longer outputs such a section show no
 * itinerary at all. This adds an empty "Itinerary" section right after the Route section
 * before that script runs (our DOMContentLoaded listener is registered first, in <head>).
 */
add_action(
	'wp_head',
	function () {
		if ( ! is_singular() || is_admin() ) {
			return;
		}
		?>
<script id="vgt-itinerary-fix">
(function () {
	var re = /(detailed itinerary|itinerary)/i;
	function fix() {
		if (document.querySelector('[data-vgt-itinerary-tabs], [data-vgt-itinerary-server], #vgt-detail-itinerary, #itinerary')) {
			return;
		}
		var sections = Array.prototype.slice.call(document.querySelectorAll('main .section'));
		var hasItinerary = sections.some(function (s) {
			var t = s.querySelector('.section-title');
			return t && re.test(t.textContent || '');
		});
		if (hasItinerary) {
			return;
		}
		var hasData = Array.prototype.some.call(document.scripts, function (s) {
			return s.textContent.indexOf('data-vgt-itinerary-tabs') > -1;
		});
		if (!hasData) {
			return;
		}
		var after = document.getElementById('vgt-tour-route')
			|| document.getElementById('vgt-detail-highlights')
			|| document.getElementById('vgt-tour-section-gallery');
		if (!after || !after.parentNode) {
			return;
		}
		var title = after.querySelector('.section-title');
		var section = document.createElement(after.tagName);
		section.className = after.className.replace(/\bbricks-lazy-hidden\b/g, '').trim() || 'section';
		section.id = 'vgt-detail-itinerary';
		var h = document.createElement(title ? title.tagName : 'h2');
		h.className = title ? title.className : 'section-title';
		h.textContent = 'Itinerary';
		section.appendChild(h);
		after.parentNode.insertBefore(section, after.nextSibling);
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', fix);
	} else {
		fix();
	}
})();
</script>
		<?php
	},
	1
);
