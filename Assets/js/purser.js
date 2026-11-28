// Purser panel: the chart readout, on hover and on keyboard focus. Reads only data-* attributes and writes only
// textContent.
(function () {
    'use strict';

    var DAY = '[data-purser-chart] [data-date]';

    function show(chart, day) {
        var output = chart.querySelector('[data-purser-readout]');
        if (!output) {
            return;
        }
        chart.querySelectorAll('[data-active]').forEach(function (node) {
            node.removeAttribute('data-active');
        });
        if (day) {
            day.setAttribute('data-active', '');
        }
        output.textContent = (day && day.getAttribute('data-detail')) || output.getAttribute('data-default') || '';
    }

    function onDay(event) {
        var day = event.target.closest && event.target.closest(DAY);
        if (day) {
            show(day.closest('[data-purser-chart]'), day);
        }
    }

    // Leaving the bars, by mouse or by focus, puts back the window summary.
    function onLeave(event) {
        var chart = event.target.closest && event.target.closest('[data-purser-chart]');
        var next = event.relatedTarget;
        if (chart && !(next && next.closest && next.closest(DAY) && chart.contains(next))) {
            show(chart, null);
        }
    }

    document.addEventListener('mouseover', onDay);
    document.addEventListener('focusin', onDay);
    document.addEventListener('mouseout', onLeave);
    document.addEventListener('focusout', onLeave);
}());
