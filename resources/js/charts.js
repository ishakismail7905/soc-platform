// Dashboard charts (wireframe 03). No inline script: each <canvas data-chart="..."> names a
// <script type="application/json"> data block (data-chart-source), which the browser never runs.
// The same numbers are printed on the page as text, so nothing depends on this file.
import Chart from 'chart.js/auto';

const colours = {
    primary: '#0B5ED7',
    dark: '#1B2533',
    critical: '#DC3545',
    high: '#212529',
    medium: '#6C757D',
    low: '#CED4DA',
};

function readData(canvas) {
    const block = document.getElementById(canvas.dataset.chartSource || '');
    if (!block || block.type !== 'application/json') {
        return null;
    }
    try {
        return JSON.parse(block.textContent);
    } catch {
        return null;
    }
}

const builders = {
    'alert-volume': (data) => ({
        type: 'line',
        data: {
            labels: data.labels,
            datasets: [
                {
                    label: 'Alerts received',
                    data: data.alerts,
                    borderColor: colours.primary,
                    backgroundColor: 'rgba(11, 94, 215, 0.1)',
                    fill: true,
                    tension: 0.3,
                },
                {
                    label: 'Incidents after correlation',
                    data: data.incidents,
                    borderColor: colours.dark,
                    backgroundColor: colours.dark,
                    borderDash: [4, 4],
                    tension: 0.3,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            scales: { y: { beginAtZero: true, ticks: { precision: 0 } } },
            plugins: { legend: { position: 'bottom' } },
        },
    }),
    severity: (data) => ({
        type: 'bar',
        data: {
            labels: data.labels,
            datasets: [{
                label: 'Open cases',
                data: data.values,
                backgroundColor: [colours.critical, colours.high, colours.medium, colours.low],
            }],
        },
        options: {
            indexAxis: 'y', // Critical and High at the top
            responsive: true,
            maintainAspectRatio: false,
            scales: { x: { beginAtZero: true, ticks: { precision: 0 } } },
            plugins: { legend: { display: false } },
        },
    }),
};

export function drawCharts(root = document) {
    root.querySelectorAll('canvas[data-chart]').forEach((canvas) => {
        const build = builders[canvas.dataset.chart];
        const data = readData(canvas);
        if (build && data) {
            new Chart(canvas, build(data));
        }
    });
}

drawCharts();
