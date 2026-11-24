/*
 * Pure logic of the statistics chart (FEAT-0004 R16): sw-chart series from the
 * "series" object of POST /api/_action/mn-recommendations/statistics. No Shopware
 * globals, so it runs in node (tests/js/statistics-chart.test.mjs).
 *
 * series = { days: ['Y-m-d', ...], total: Values, groups: [{ key, setupId, name, deleted,
 *            placement, pageType, values: Values }], others: Values|null }
 * Values = { impressions: [...], clicks: [...], addToCart: [...], orders: [...], revenue: [...] },
 * aligned with days.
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

function points(values, figure, days) {
    return figureValues(values, figure, days).map((y, index) => ({ x: dayTimestamp(days[index]), y }));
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
 */
export function chartSeries(series, figure, split, names) {
    const days = Array.isArray(series?.days) ? series.days : [];
    if (days.length === 0 || !FIGURES.includes(figure)) {
        return [];
    }

    const lines = [{ name: names.total, data: points(series.total, figure, days) }];
    if (split === 'none') {
        return lines;
    }

    const groups = Array.isArray(series.groups) ? series.groups : [];
    let others = series.others ? addValues({}, series.others, days) : null;
    for (const group of groups.slice(MAX_GROUPS)) {
        others = addValues(others ?? {}, group.values, days);
    }

    for (const group of groups.slice(0, MAX_GROUPS)) {
        lines.push({ name: names.group(group), data: points(group.values, figure, days) });
    }
    if (others) {
        lines.push({ name: names.others, data: points(others, figure, days) });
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
