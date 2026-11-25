/*
 * Pure logic of the statistics chart (FEAT-0004 R16): sw-chart series from the
 * "series" object of POST /api/_action/mn-recommendations/statistics. No Shopware
 * globals, so it runs in node (tests/js/statistics-chart.test.mjs).
 *
 * series = { granularity: 'day'|'month', days: ['Y-m-d', ...], total: Values, groups: [{ key, setupId,
 *            name, deleted, placement, pageType, values: Values }], others: Values|null }
 * Values = { impressions: [...], clicks: [...], addToCart: [...], orders: [...], revenue: [...] },
 * aligned with days. With granularity 'month' (periods longer than 92 days), days holds the first
 * day of each month and the values are monthly sums.
 */

export const FIGURES = ['impressions', 'clicks', 'addToCart', 'orders', 'revenue'];

export const SPLITS = ['none', 'setup', 'placement'];

/** At most this many groups get their own line; the rest are summed up in "others". */
export const MAX_GROUPS = 10;

/** Epoch milliseconds of a UTC day (the statistics days are UTC days). */
export function dayTimestamp(day) {
    return Date.parse(`${day}T00:00:00Z`);
}

/** One figure of Values, aligned with days; a missing or invalid value is 0. */
export function figureValues(values, figure, days) {
    const list = Array.isArray(values?.[figure]) ? values[figure] : [];

    return days.map((_, index) => Number(list[index]) || 0);
}

/** The x values of the points: UTC day timestamps (datetime axis), or per month its label (category axis). */
function xValues(series, days, locale) {
    return granularity(series) === 'month'
        ? days.map((day) => monthLabel(dayTimestamp(day), locale))
        : days.map(dayTimestamp);
}

function points(values, figure, days, xs) {
    return figureValues(values, figure, days).map((y, index) => ({ x: xs[index], y }));
}

function addValues(target, values, days) {
    for (const figure of FIGURES) {
        const add = figureValues(values, figure, days);
        target[figure] = figureValues(target, figure, days).map((value, index) => value + add[index]);
    }

    return target;
}

/**
 * sw-chart line series: the total first, then (split setup or placement) one line
 * per group and "others". Groups beyond MAX_GROUPS are added to "others".
 *   names = { total, others, group(group) }  texts of the lines
 *   locale  for the month labels of a series per month
 */
export function chartSeries(series, figure, split, names, locale = 'en-GB') {
    const days = Array.isArray(series?.days) ? series.days : [];
    if (days.length === 0 || !FIGURES.includes(figure)) {
        return [];
    }
    const xs = xValues(series, days, locale);

    const lines = [{ name: names.total, data: points(series.total, figure, days, xs) }];
    if (split === 'none') {
        return lines;
    }

    const groups = Array.isArray(series.groups) ? series.groups : [];
    let others = series.others ? addValues({}, series.others, days) : null;
    for (const group of groups.slice(MAX_GROUPS)) {
        others = addValues(others ?? {}, group.values, days);
    }

    for (const group of groups.slice(0, MAX_GROUPS)) {
        lines.push({ name: names.group(group), data: points(group.values, figure, days, xs) });
    }
    if (others) {
        lines.push({ name: names.others, data: points(others, figure, days, xs) });
    }

    return lines;
}

/**
 * Text of a group line: the label of the setup id or placement key from the
 * tables, else the group's own name or key.
 */
export function groupName(group, labels, deletedName) {
    const id = group.setupId ?? group.key;
    const name = labels[id] ?? group.name ?? group.key;

    return group.deleted ? deletedName(name) : name;
}

/** 'month' when the series has one value per month, else 'day' (also for a missing granularity). */
export function granularity(series) {
    return series?.granularity === 'month' ? 'month' : 'day';
}

/** Label of a month point (x axis and tooltip): month and year of the UTC timestamp, e.g. "Nov 2026". */
export function monthLabel(timestamp, locale) {
    const date = new Date(Number(timestamp));
    if (Number.isNaN(date.getTime())) {
        return '';
    }

    return new Intl.DateTimeFormat(locale, { month: 'short', year: 'numeric', timeZone: 'UTC' }).format(date);
}

/**
 * The x axis and tooltip options of sw-chart (ApexCharts) for a granularity. Per day a datetime
 * axis; per month a category axis whose categories are the month labels of the points (a
 * datetime axis would place its ticks between month starts and could repeat or skip a month).
 */
export function xAxisOptions(seriesGranularity) {
    if (seriesGranularity === 'month') {
        return {
            xaxis: { type: 'category', labels: { hideOverlappingLabels: true } },
            tooltipX: {},
        };
    }

    return {
        xaxis: { type: 'datetime', labels: { datetimeUTC: true } },
        tooltipX: { format: 'dd MMM yyyy' },
    };
}
