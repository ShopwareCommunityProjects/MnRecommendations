/*
 * The placements tab state: one cell per placement and sales channel, backed by
 * at most one mn_recommendation_placement_setting row (unique placement +
 * sales_channel_id). A missing row means inactive without a setup (R19, R29).
 * Pure helpers (no Shopware globals), so they can be tested in node.
 */
import { isTypeAllowed } from './registry.js';

export function buildMatrix(placements, salesChannelIds, settings) {
    const rows = {};

    settings.forEach((setting) => {
        rows[`${setting.placement}|${setting.salesChannelId}`] = setting;
    });

    const matrix = {};

    placements.forEach((placement) => {
        matrix[placement.name] = {};

        salesChannelIds.forEach((salesChannelId) => {
            const row = rows[`${placement.name}|${salesChannelId}`] ?? null;
            const setupId = row?.setupId ?? null;
            const active = !!row?.active;

            matrix[placement.name][salesChannelId] = {
                id: row?.id ?? null,
                setupId,
                active,
                originalSetupId: setupId,
                originalActive: active,
            };
        });
    });

    return matrix;
}

export function isCellChanged(cell) {
    return cell.setupId !== cell.originalSetupId || cell.active !== cell.originalActive;
}

/**
 * The rows to write: cells the merchandiser changed. For placements without a
 * sales channel switch, a chosen setup is stored as active.
 */
export function collectChanges(matrix, placements) {
    const changes = [];

    placements.forEach((placement) => {
        Object.entries(matrix[placement.name] ?? {}).forEach(([salesChannelId, cell]) => {
            // Untouched cells are never rewritten.
            if (!isCellChanged(cell)) {
                return;
            }

            const active = placement.supportsSalesChannelSwitch ? cell.active : cell.setupId !== null;

            changes.push({
                id: cell.id,
                placement: placement.name,
                salesChannelId,
                setupId: cell.setupId,
                active,
            });
        });
    });

    return changes;
}

/**
 * Problems that block saving: an active cell without a setup, or with a setup
 * whose type the placement doesn't allow. `setupTypes` maps setup id to type.
 */
export function validateMatrix(matrix, placements, setupTypes) {
    const problems = [];

    placements.forEach((placement) => {
        Object.entries(matrix[placement.name] ?? {}).forEach(([salesChannelId, cell]) => {
            if (cell.setupId !== null && setupTypes[cell.setupId] !== undefined
                && !isTypeAllowed(placement, setupTypes[cell.setupId])) {
                problems.push({ placement: placement.name, salesChannelId, reason: 'typeNotAllowed' });

                return;
            }

            if (placement.supportsSalesChannelSwitch && cell.active && cell.setupId === null) {
                problems.push({ placement: placement.name, salesChannelId, reason: 'missingSetup' });
            }
        });
    });

    return problems;
}

export function setupsForPlacement(placement, setups) {
    return setups.filter((setup) => isTypeAllowed(placement, setup.type));
}
