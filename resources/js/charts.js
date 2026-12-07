// Dashboard charts (wireframe 03). No inline script: each <canvas data-chart="..."> names a
// <script type="application/json"> data block (data-chart-source), which the browser never runs.
// The same numbers are printed on the page as text, so nothing depends on this file.
import Chart from 'chart.js/auto';

// The same colours as app.scss: severity means the same thing in a chart and in a table.
const colours = {
    ink: '#202124',
    muted: '#55585E',
    grid: '#E8E9EB',
    alerts: '#A9ABB0',
    incidents: '#0B5ED7',
    severity: ['#B42318', '#C2500A', '#F3CF7A', '#C9CBD0'], // Critical, High, Medium, Low
};

Chart.defaults.font.family = '"Inter", system-ui, sans-serif';
Chart.defaults.font.size = 12;
Chart.defaults.color = colours.muted;
Chart.defaults.animation = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 300 };

const countAxis = { beginAtZero: true, border: { display: false }, grid: { color: colours.grid }, ticks: { precision: 0, maxTicksLimit: 6 } };
const labelAxis = { border: { color: colours.grid }, grid: { display: false } };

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

// Monotone: the curve never rises above or drops below the real counts.
const line = { cubicInterpolationMode: 'monotone', pointRadius: 0, pointHoverRadius: 4, pointHitRadius: 12 };

const builders = {
    'alert-volume': (data) => ({
        type: 'line',
        data: {
            labels: data.labels,
            datasets: [
                {
                    label: 'Alerts received',
                    data: data.alerts,
                    borderColor: colours.alerts,
                    backgroundColor: 'rgba(169, 171, 176, 0.22)',
                    pointBackgroundColor: colours.alerts,
                    borderWidth: 2,
                    fill: true,
                    ...line,
                },
                {
                    // What the analysts really work on, so this line gets the accent.
                    label: 'Incidents after correlation',
                    data: data.incidents,
                    borderColor: colours.incidents,
                    backgroundColor: colours.incidents,
                    borderWidth: 2.5,
                    ...line,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            scales: { x: labelAxis, y: countAxis },
            plugins: { legend: { position: 'top', align: 'start', labels: { color: colours.ink, usePointStyle: true, pointStyle: 'line', pointStyleWidth: 20, padding: 16 } } },
        },
    }),
    severity: (data) => ({
        type: 'bar',
        data: {
            labels: data.labels,
            datasets: [{
                label: 'Open cases',
                data: data.values,
                backgroundColor: colours.severity,
                borderRadius: 3,
                maxBarThickness: 28,
            }],
        },
        options: {
            indexAxis: 'y', // Critical and High at the top
            responsive: true,
            maintainAspectRatio: false,
            scales: { x: countAxis, y: { ...labelAxis, ticks: { color: colours.ink } } },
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
