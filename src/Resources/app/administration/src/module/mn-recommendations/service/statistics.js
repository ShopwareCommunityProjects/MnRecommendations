/*
 * Pure helpers of the statistics tab, the setup's 30-day card and the order line
 * origin (FEAT-0004 R14, R15, R17, R18, R19). No Shopware globals, so they run in
 * node (tests/js/statistics.test.mjs).
 *
 * Rows come from POST /api/_action/mn-recommendations/statistics (see
 * src/Controller/Admin/StatisticsController.php). Rates are calculated here from
 * the sums: click-through rate = clicks ÷ impressions, conversion rate =
 * orders ÷ clicks; a divisor of 0 gives null, shown as "–" (R15).
 */

export const FIGURES = ['impressions', 'clicks', 'addToCart', 'orders', 'revenue'];

/** The table columns in R15 order; "label" is the setup or placement. */
export const COLUMNS = ['label', 'impressions', 'clicks', 'ctr', 'addToCart', 'orders', 'revenue', 'conversion'];

export const RATE_COLUMNS = ['ctr', 'conversion'];

export const ELEMENT_PLACEMENT = 'mn-recommendations';

export const PERIOD_PRESETS = { last7: 7, last30: 30, last90: 90 };

export const NO_VALUE = '–';

const SNIPPETS = 'mn-recommendations.statistics';

export function rate(numerator, divisor) {
    const n = Number(numerator) || 0;
    const d = Number(divisor) || 0;

    return d > 0 ? n / d : null;
}

function figures(row) {
    return Object.fromEntries(FIGURES.map((figure) => [figure, Number(row?.[figure]) || 0]));
}

function withRates(values) {
    return {
        ...values,
        ctr: rate(values.clicks, values.impressions),
        conversion: rate(values.orders, values.clicks),
    };
}

/**
 * Label of a placement (and, for the Shopping Experiences element, its page type).
 *   translate, exists  $t and $te of the component
 *   labelSnippets      { <placement name>: <label snippet> } from the placement registry (optional)
 * A placement without a known label (its extension was removed) shows the technical name.
 */
export function placementLabel(translate, exists, placement, pageType = '', labelSnippets = {}) {
    if (placement === ELEMENT_PLACEMENT) {
        const element = translate(`${SNIPPETS}.element`);
        const pageTypeKey = `${SNIPPETS}.pageTypes.${pageType || 'other'}`;
        const pageTypeLabel = exists(pageTypeKey) ? translate(pageTypeKey) : pageType;

        return pageTypeLabel ? `${element} · ${pageTypeLabel}` : element;
    }

    const snippet = labelSnippets[placement] || `mn-recommendations.placements.${placement}.label`;

    return exists(snippet) ? translate(snippet) : placement;
}

/** Label of a setup row: its name, or the "unknown setup" text when the name is gone. */
export function setupLabel(translate, row) {
    return row?.name || translate(`${SNIPPETS}.unknownSetup`);
}

/** Table rows per setup: { key, setupId, label, deleted, <figures>, ctr, conversion }. */
export function setupRows(setups, translate) {
    return (Array.isArray(setups) ? setups : []).map((row) => ({
        key: row.setupId,
        setupId: row.setupId,
        label: setupLabel(translate, row),
        deleted: !!row.deleted,
        ...withRates(figures(row)),
    }));
}

/** Table rows per placement (element rows per page type): { key, placement, pageType, label, deleted, ... }. */
export function placementRows(placements, translate, exists, labelSnippets = {}) {
    return (Array.isArray(placements) ? placements : []).map((row) => ({
        key: row.key,
        placement: row.placement,
        pageType: row.pageType || '',
        label: placementLabel(translate, exists, row.placement, row.pageType, labelSnippets),
        deleted: false,
        ...withRates(figures(row)),
    }));
}

/** The 30-day summary of a setup (R18) with its rates. */
export function summary(payload) {
    return withRates(figures(payload));
}

/**
 * Sorted copy of the rows. Text sorts by label; numbers numerically, a rate
 * without a value ("–") counts as the lowest. Ties keep the label order.
 */
export function sortRows(rows, column, direction = 'DESC') {
    const factor = String(direction).toUpperCase() === 'ASC' ? 1 : -1;
    const byLabel = (a, b) => String(a.label).localeCompare(String(b.label));

    return [...rows].sort((a, b) => {
        if (column === 'label') {
            return factor * byLabel(a, b) || String(a.key).localeCompare(String(b.key));
        }

        const left = a[column] ?? -Infinity;
        const right = b[column] ?? -Infinity;

        if (left !== right) {
            return left < right ? -factor : factor;
        }

        return byLabel(a, b);
    });
}

/** The first sort direction when a column header is clicked: names A–Z, figures highest first. */
export function defaultDirection(column) {
    return column === 'label' ? 'ASC' : 'DESC';
}

/**
 * Display text of one cell, the same in the table and the CSV (R17).
 *   format = { number(value), percent(value), currency(value), deleted(label) }
 */
export function formatCell(row, column, format) {
    if (column === 'label') {
        return row.deleted ? format.deleted(row.label) : row.label;
    }
    if (RATE_COLUMNS.includes(column)) {
        return row[column] === null ? NO_VALUE : format.percent(row[column]);
    }
    if (column === 'revenue') {
        return format.currency(row.revenue);
    }

    return format.number(row[column]);
}

function csvField(value) {
    const text = String(value ?? '');

    return /[";\r\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
}

/**
 * CSV of the rows as shown (R17): first the active filters (one "name;value" line
 * each), an empty line, then the header and one line per row with the cells as in
 * the table. Semicolon separated, CRLF, UTF-8 with BOM (spreadsheet programs
 * detect the encoding by it).
 *   headers  { <column>: <header text> } for COLUMNS
 *   filters  [[name, value], ...]
 */
export function toCsv(rows, { headers, filters = [], format }) {
    const lines = [
        ...filters.map(([name, value]) => [name, value]),
        ...(filters.length > 0 ? [[]] : []),
        COLUMNS.map((column) => headers[column]),
        ...rows.map((row) => COLUMNS.map((column) => formatCell(row, column, format))),
    ];

    return `﻿${lines.map((line) => line.map(csvField).join(';')).join('\r\n')}\r\n`;
}

/** File name of a CSV export, e.g. recommendation-statistics-setups-2026-10-26-2026-11-24.csv */
export function csvFileName(table, period) {
    return `recommendation-statistics-${table}-${period.from}-${period.to}.csv`;
}

function pad(number) {
    return String(number).padStart(2, '0');
}

/** Today as a UTC day (Y-m-d); the statistics days are UTC days. */
export function utcToday(now = new Date()) {
    return `${now.getUTCFullYear()}-${pad(now.getUTCMonth() + 1)}-${pad(now.getUTCDate())}`;
}

/** { from, to } of a preset (last7, last30, last90), today included. */
export function presetPeriod(preset, today) {
    const days = PERIOD_PRESETS[preset] ?? PERIOD_PRESETS.last30;
    const end = new Date(`${today}T00:00:00Z`);
    const start = new Date(end.getTime() - (days - 1) * 86400000);

    return { from: utcToday(start), to: today };
}

/**
 * A date picker value as a day (Y-m-d), or null. A plain day stays as it is;
 * a date with a time is read in the browser's time zone, since that is the
 * calendar day the user picked.
 */
export function toDay(value) {
    if (value === null || value === undefined || value === '') {
        return null;
    }
    if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return value;
    }

    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/**
 * The request body of the statistics endpoint for the filters, or null when a
 * custom range is incomplete or reversed.
 */
export function requestBody({ salesChannelId = null, setupId = null, preset = 'last30', from = null, to = null, figure = 'impressions', split = 'none' }, today) {
    let period;
    if (preset === 'custom') {
        const start = toDay(from);
        const end = toDay(to);
        if (!start || !end || start > end) {
            return null;
        }
        period = { from: start, to: end };
    } else {
        period = presetPeriod(preset, today);
    }

    return { salesChannelId: salesChannelId || null, setupId: setupId || null, ...period, figure, split };
}

/**
 * The text of an order line's origin (R19): "<setup> · <placement>"; a deleted
 * setup is marked.
 */
export function originText(translate, exists, origin) {
    const name = origin.setupName || translate(`${SNIPPETS}.unknownSetup`);
    const setup = origin.deleted ? translate(`${SNIPPETS}.deletedName`, { name }) : name;

    return `${setup} · ${placementLabel(translate, exists, origin.placement, origin.pageType)}`;
}
