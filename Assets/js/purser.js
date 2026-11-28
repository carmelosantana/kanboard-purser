// Purser panel: the chart readout. Reads only data-* attributes and writes only textContent.
(function () {
    'use strict';

    function readout(day) {
        var chart = day.closest('[data-purser-chart]');
        var output = chart && chart.querySelector('[data-purser-readout]');
        if (!output) {
            return;
        }
        chart.querySelectorAll('[data-active]').forEach(function (node) {
            node.removeAttribute('data-active');
        });
        output.textContent = day.getAttribute('data-detail') || output.getAttribute('data-default') || '';
        day.setAttribute('data-active', '');
    }

    document.addEventListener('mouseover', function (event) {
        var day = event.target.closest && event.target.closest('[data-purser-chart] [data-date]');
        if (day) {
            readout(day);
        }
    });

    document.addEventListener('mouseleave', function (event) {
        var chart = event.target.closest && event.target.matches('[data-purser-chart] svg') && event.target.closest('[data-purser-chart]');
        var output = chart && chart.querySelector('[data-purser-readout]');
        if (output) {
            output.textContent = output.getAttribute('data-default') || '';
            chart.querySelectorAll('[data-active]').forEach(function (node) {
                node.removeAttribute('data-active');
            });
        }
    }, true);
}());
