import { getCssVariable, post } from './helpers';

const MODERN_SERIES_PALETTE = [
	{ line: '#38bdf8', fillTop: 'rgba(56, 189, 248, 0.28)', fillBottom: 'rgba(56, 189, 248, 0.0)' },
	{ line: '#a855f7', fillTop: 'rgba(168, 85, 247, 0.24)', fillBottom: 'rgba(168, 85, 247, 0.0)' },
	{ line: '#10b981', fillTop: 'rgba(16, 185, 129, 0.24)', fillBottom: 'rgba(16, 185, 129, 0.0)' },
	{ line: '#f59e0b', fillTop: 'rgba(245, 158, 11, 0.22)', fillBottom: 'rgba(245, 158, 11, 0.0)' },
	{ line: '#fb7185', fillTop: 'rgba(251, 113, 133, 0.22)', fillBottom: 'rgba(251, 113, 133, 0.0)' },
];

// Create Chart.js charts from in-page data on RRD Telemetry page
export default async function initRrdCharts() {
	const chartCanvases = document.querySelectorAll('.js-rrd-chart');

	if (!chartCanvases.length) {
		return;
	}

	const Chart = await loadChartJs();

	for (const chartCanvas of chartCanvases) {
		const service = chartCanvas.dataset.service;
		const period = chartCanvas.dataset.period;
		const rrdData = await post('/list/rrd/ajax.php', { service, period });
		const chartData = prepareChartData(chartCanvas, rrdData, period);
		const chartOptions = getChartOptions(rrdData.unit, rrdData.service);

		new Chart(chartCanvas, {
			type: 'line',
			data: chartData,
			options: chartOptions,
		});
	}
}

async function loadChartJs() {
	// NOTE: String expression used to prevent ESBuild from resolving
	// the import on build (Chart.js is a separate bundle)
	const chartJsBundlePath = '/js/dist/chart.js-auto.min.js';
	const chartJsModule = await import(`${chartJsBundlePath}`);
	return chartJsModule.Chart;
}

function makeVerticalGradient(canvas, topColor, bottomColor) {
	const ctx = canvas.getContext('2d');
	if (!ctx) return topColor;
	const height = canvas.parentElement?.clientHeight || 240;
	const gradient = ctx.createLinearGradient(0, 0, 0, height);
	gradient.addColorStop(0, topColor);
	gradient.addColorStop(1, bottomColor);
	return gradient;
}

function prepareChartData(canvas, rrdData, period) {
	return {
		labels: rrdData.data.map((_, index) => {
			const timestamp = rrdData.meta.start + index * rrdData.meta.step;
			const date = new Date(timestamp * 1000);
			return formatLabel(date, period);
		}),
		datasets: rrdData.meta.legend.map((legend, legendIndex) => {
			const fallback = MODERN_SERIES_PALETTE[legendIndex % MODERN_SERIES_PALETTE.length];
			const cssColor = getCssVariable(`--chart-line-${legendIndex + 1}-color`);
			const lineColor = cssColor || fallback.line;

			return {
				label: legend,
				data: rrdData.data.map((dataPoint) => dataPoint[legendIndex]),
				tension: 0.38,
				fill: true,
				backgroundColor: makeVerticalGradient(canvas, fallback.fillTop, fallback.fillBottom),
				pointRadius: 0,
				pointHoverRadius: 5,
				pointHoverBorderWidth: 2,
				pointHoverBackgroundColor: lineColor,
				pointHoverBorderColor: '#0f172a',
				borderWidth: 2.2,
				borderColor: lineColor,
			};
		}),
	};
}

function formatLabel(date, period) {
	const options = {
		daily: { hour: '2-digit', minute: '2-digit', hour12: false },
		weekly: { weekday: 'short', day: 'numeric' },
		monthly: { month: 'short', day: 'numeric' },
		yearly: { month: 'long' },
		biennially: { month: 'long', year: 'numeric' },
		triennially: { month: 'long', year: 'numeric' },
	};

	return date.toLocaleString([], options[period]);
}

function formatValue(value, unit, service) {
	if (value === null || value === undefined || isNaN(value)) return '0';

	const absVal = Math.abs(value);

	// Memory: values are already in MB from RRD (via free -m)
	if (unit === 'MB' || service === 'mem') {
		if (absVal >= 1024) {
			return (value / 1024).toFixed(1) + ' GB';
		}
		return value.toFixed(0) + ' MB';
	}

	// Network: values are in bytes/sec from RRD
	if (unit === 'KB/s' || (service && service.startsWith('net_'))) {
		if (absVal >= 1073741824) {
			return (value / 1073741824).toFixed(2) + ' GB/s';
		} else if (absVal >= 1048576) {
			return (value / 1048576).toFixed(1) + ' MB/s';
		} else if (absVal >= 1024) {
			return (value / 1024).toFixed(1) + ' KB/s';
		}
		return value.toFixed(0) + ' B/s';
	}

	// Database queries: add /s suffix
	if (unit === 'Sorgu/sn' || (service && (service.startsWith('mysql_') || service.startsWith('pgsql_')))) {
		if (absVal >= 1000000) {
			return (value / 1000000).toFixed(1) + 'M/s';
		} else if (absVal >= 1000) {
			return (value / 1000).toFixed(1) + 'K/s';
		}
		return value.toFixed(0) + '/s';
	}

	if (absVal >= 1000000) {
		return (value / 1000000).toFixed(1) + 'M';
	} else if (absVal >= 10000) {
		return (value / 1000).toFixed(1) + 'K';
	}

	if (Number.isInteger(value)) {
		return value.toString();
	}
	return value.toFixed(2);
}

function getUnitLabel(unit) {
	const labels = {
		MB: 'Bellek (MB/GB)',
		'KB/s': 'Bant Genişliği',
		'Sorgu/sn': 'Sorgu/sn',
		Bağlantı: 'Bağlantı Sayısı',
		Kuyruk: 'Kuyruk Boyutu',
		Yük: 'Yük Ortalaması',
	};
	return labels[unit] || unit || '';
}

function getChartOptions(unit, service) {
	const labelColor = getCssVariable('--chart-label-color') || '#94a3b8';
	const gridColor = getCssVariable('--chart-grid-color') || 'rgba(148, 163, 184, 0.14)';
	const prefersReducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

	return {
		responsive: true,
		maintainAspectRatio: false,
		animation: prefersReducedMotion ? false : { duration: 420, easing: 'easeOutQuart' },
		interaction: {
			mode: 'index',
			intersect: false,
		},
		plugins: {
			legend: {
				position: 'bottom',
				labels: {
					color: labelColor,
					padding: 16,
					usePointStyle: true,
					pointStyle: 'circle',
					boxWidth: 8,
					boxHeight: 8,
					font: { size: 12, weight: '500' },
				},
			},
			tooltip: {
				backgroundColor: 'rgba(15, 23, 42, 0.94)',
				titleColor: '#f8fafc',
				bodyColor: '#e2e8f0',
				borderColor: 'rgba(56, 189, 248, 0.35)',
				borderWidth: 1,
				cornerRadius: 10,
				padding: 12,
				boxPadding: 5,
				usePointStyle: true,
				displayColors: true,
				callbacks: {
					label: function (context) {
						const label = context.dataset.label || '';
						const val = context.parsed.y;
						return ` ${label}: ${formatValue(val, unit, service)}`;
					},
				},
			},
		},
		scales: {
			x: {
				border: { display: false },
				ticks: {
					color: labelColor,
					maxTicksLimit: 10,
					maxRotation: 0,
					font: { size: 11 },
				},
				grid: {
					display: false,
				},
			},
			y: {
				border: { display: false, dash: [4, 4] },
				title: {
					display: Boolean(unit),
					text: getUnitLabel(unit),
					color: labelColor,
					font: { size: 11, weight: '600' },
				},
				ticks: {
					color: labelColor,
					callback: function (value) {
						return formatValue(value, unit, service);
					},
					maxTicksLimit: 6,
					font: { size: 11 },
					padding: 8,
				},
				grid: {
					color: gridColor,
				},
				beginAtZero: true,
			},
		},
	};
}
