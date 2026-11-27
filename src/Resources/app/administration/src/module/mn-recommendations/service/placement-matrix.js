/*
 * The placements tab state: one cell per placement and sales channel, backed by
 * at most one mn_recommendation_placement_setting row (unique placement +
 * sales_channel_id). A missing row means inactive without a setup (R19, R29)
 * and box settings `null` (the FEAT-0001 boxes, FEAT-0002 R5).
 * Pure helpers (no Shopware globals), so they can be tested in node.
 */
import { isTypeAllowed } from './registry.js';
import { ERROR_INVALID, validate as validateBoxSettings } from '../../../box-settings/box-settings.js';

/** Deep copy of a JSON value (box settings are plain JSON); `undefined` becomes `null`. */
function copyJson(value) {
    return value === undefined || value === null ? null : JSON.parse(JSON.stringify(value));
}

/** Deep equality of two JSON values; object key order doesn't matter, list order does. */
export function jsonEquals(a, b) {
    if (a === b) {
        return true;
    }

    if (a === null || b === null || typeof a !== 'object' || typeof b !== 'object') {
        return false;
    }

    if (Array.isArray(a) !== Array.isArray(b)) {
        return false;
    }

    if (Array.isArray(a)) {
        return a.length === b.length && a.every((item, index) => jsonEquals(item, b[index]));
    }

    const keys = Object.keys(a);

    return keys.length === Object.keys(b).length
        && keys.every((key) => Object.prototype.hasOwnProperty.call(b, key) && jsonEquals(a[key], b[key]));
}

export function cellKey(placementName, salesChannelId) {
    return `${placementName}|${salesChannelId}`;
}

export function buildMatrix(placements, salesChannelIds, settings) {
    const rows = {};

    settings.forEach((setting) => {
        rows[cellKey(setting.placement, setting.salesChannelId)] = setting;
    });

    const matrix = {};

    placements.forEach((placement) => {
        matrix[placement.name] = {};

        salesChannelIds.forEach((salesChannelId) => {
            const row = rows[cellKey(placement.name, salesChannelId)] ?? null;
            const setupId = row?.setupId ?? null;
            const active = !!row?.active;
            const boxSettings = copyJson(row?.boxSettings);

            matrix[placement.name][salesChannelId] = {
                id: row?.id ?? null,
                setupId,
                active,
                boxSettings,
                originalSetupId: setupId,
                originalActive: active,
                originalBoxSettings: copyJson(boxSettings),
            };
        });
    });

    return matrix;
}

export function isBoxSettingsChanged(cell) {
    return !jsonEquals(cell.boxSettings ?? null, cell.originalBoxSettings ?? null);
}

export function isCellChanged(cell) {
    return cell.setupId !== cell.originalSetupId
        || cell.active !== cell.originalActive
        || isBoxSettingsChanged(cell);
}

/**
 * The rows to write: cells the merchandiser changed (setup, active or box settings).
 * For placements without a sales channel switch, a chosen setup is stored as active;
 * a change of the box settings alone keeps the stored active state.
 * Box settings are written as they are in the cell (`null` = not customised).
 */
export function collectChanges(matrix, placements) {
    const changes = [];

    placements.forEach((placement) => {
        Object.entries(matrix[placement.name] ?? {}).forEach(([salesChannelId, cell]) => {
            // Untouched cells are never rewritten.
            if (!isCellChanged(cell)) {
                return;
            }

            // Only the box settings changed: the stored active state stays as it is.
            const onlyBoxSettings = cell.setupId === cell.originalSetupId && cell.active === cell.originalActive;
            let active = cell.active;

            if (!placement.supportsSalesChannelSwitch) {
                active = onlyBoxSettings ? cell.originalActive : cell.setupId !== null;
            }

            changes.push({
                id: cell.id,
                placement: placement.name,
                salesChannelId,
                setupId: cell.setupId,
                active,
                boxSettings: copyJson(cell.boxSettings),
            });
        });
    });

    return changes;
}

/**
 * Problems that block saving: changed box settings the server would reject
 * (`boxSettingsInvalid`; an unchanged stored value, even an unreadable one, never blocks),
 * a changed cell that is active without a setup (`missingSetup`), or a setup whose type
 * the placement doesn't allow. An unchanged stored row that is active without a setup
 * (left behind by a setup deleted before 1.0.0) never blocks: collectChanges() doesn't
 * rewrite it, so saving the other cells can't make it worse.
 * `setupTypes` maps setup id to type.
 */
export function validateMatrix(matrix, placements, setupTypes) {
    const problems = [];

    placements.forEach((placement) => {
        Object.entries(matrix[placement.name] ?? {}).forEach(([salesChannelId, cell]) => {
            if (isBoxSettingsChanged(cell) && validateBoxSettings(cell.boxSettings ?? null).length > 0) {
                problems.push({ placement: placement.name, salesChannelId, reason: 'boxSettingsInvalid' });
            }

            if (cell.setupId !== null && setupTypes[cell.setupId] !== undefined
                && !isTypeAllowed(placement, setupTypes[cell.setupId])) {
                problems.push({ placement: placement.name, salesChannelId, reason: 'typeNotAllowed' });

                return;
            }

            if (placement.supportsSalesChannelSwitch && cell.active && cell.setupId === null && isCellChanged(cell)) {
                problems.push({ placement: placement.name, salesChannelId, reason: 'missingSetup' });
            }
        });
    });

    return problems;
}

export function setupsForPlacement(placement, setups) {
    return setups.filter((setup) => isTypeAllowed(placement, setup.type));
}

/**
 * Server violations of a sync upsert on the box settings, per cell. `changes` is the list
 * that was written, in payload order. Pointers look like `/<key>/<index>/boxSettings/<n>`
 * (the raw sync response) or `<index>/boxSettings/<n>` (after the administration repository
 * stripped the operation key). Violations of other fields are ignored here.
 * Returns {"<placement>|<salesChannelId>": [{code, detail}, ...]} without duplicate codes.
 */
export function boxSettingsErrorsByCell(errors, changes) {
    const result = {};

    (Array.isArray(errors) ? errors : []).forEach((error) => {
        const segments = String(error?.source?.pointer ?? '').split('/').filter((segment) => segment !== '');
        const field = segments.indexOf('boxSettings');

        if (field < 1 || !/^\d+$/.test(segments[field - 1])) {
            return;
        }

        const change = changes[Number(segments[field - 1])];

        if (!change) {
            return;
        }

        const key = cellKey(change.placement, change.salesChannelId);
        const code = typeof error.code === 'string' && error.code !== '' ? error.code : ERROR_INVALID;

        result[key] = result[key] ?? [];

        if (!result[key].some((known) => known.code === code)) {
            result[key].push({ code, detail: error.detail ?? code });
        }
    });

    return result;
}
