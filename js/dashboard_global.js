/**
 * SupportCredits — Dashboard global chart renderer
 *
 * Reads data-chart-values from #sc-dashboard-chart and draws a bar chart
 * using the Canvas API. No external dependencies, no inline JS.
 *
 * @package SupportCredits
 * @version 1.18.3
 */
(function () {
    'use strict';

    function renderConsumptionChart() {
        var container = document.getElementById('sc-dashboard-chart');
        if (!container) return;

        var raw = container.getAttribute('data-chart-values');
        if (!raw) return;

        var data;
        try {
            data = JSON.parse(raw);
        } catch (e) {
            return;
        }

        var labels = data.labels || [];
        var values = data.values || [];
        if (!labels.length || !values.length) return;

        var canvas = document.getElementById('sc-consumption-canvas');
        if (!canvas || !canvas.getContext) return;

        // Size canvas to container
        canvas.width  = container.offsetWidth  || 600;
        canvas.height = container.offsetHeight || 180;

        var ctx    = canvas.getContext('2d');
        var W      = canvas.width;
        var H      = canvas.height;
        var padL   = 40;
        var padR   = 20;
        var padT   = 20;
        var padB   = 36;
        var chartW = W - padL - padR;
        var chartH = H - padT - padB;

        var maxVal = Math.max.apply(null, values);
        if (maxVal === 0) maxVal = 1;

        var barCount = values.length;
        var gap      = 8;
        var barW     = Math.floor((chartW - gap * (barCount + 1)) / barCount);

        ctx.clearRect(0, 0, W, H);

        // Grid lines
        ctx.strokeStyle = '#e9ecef';
        ctx.lineWidth   = 1;
        var steps = 4;
        for (var s = 0; s <= steps; s++) {
            var y = padT + chartH - Math.round((s / steps) * chartH);
            ctx.beginPath();
            ctx.moveTo(padL, y);
            ctx.lineTo(padL + chartW, y);
            ctx.stroke();

            // Y labels
            ctx.fillStyle = '#888';
            ctx.font      = '11px sans-serif';
            ctx.textAlign = 'right';
            ctx.fillText(Math.round((s / steps) * maxVal), padL - 4, y + 4);
        }

        // Bars
        for (var i = 0; i < barCount; i++) {
            var barH = Math.max(2, Math.round((values[i] / maxVal) * chartH));
            var x    = padL + gap + i * (barW + gap);
            var y2   = padT + chartH - barH;

            // Bar fill — gradient blue
            var grad = ctx.createLinearGradient(0, y2, 0, y2 + barH);
            grad.addColorStop(0, '#3498db');
            grad.addColorStop(1, '#1a5276');
            ctx.fillStyle = grad;
            ctx.fillRect(x, y2, barW, barH);

            // Value label on top
            if (values[i] > 0) {
                ctx.fillStyle = '#2c3e50';
                ctx.font      = 'bold 11px sans-serif';
                ctx.textAlign = 'center';
                ctx.fillText(values[i], x + barW / 2, y2 - 4);
            }

            // X label (month)
            ctx.fillStyle = '#555';
            ctx.font      = '11px sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText(labels[i] || '', x + barW / 2, H - 6);
        }

        // X axis line
        ctx.strokeStyle = '#adb5bd';
        ctx.lineWidth   = 1.5;
        ctx.beginPath();
        ctx.moveTo(padL, padT + chartH);
        ctx.lineTo(padL + chartW, padT + chartH);
        ctx.stroke();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', renderConsumptionChart);
    } else {
        renderConsumptionChart();
    }
})();
