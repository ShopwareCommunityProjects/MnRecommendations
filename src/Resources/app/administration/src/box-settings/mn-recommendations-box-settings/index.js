import template from './mn-recommendations-box-settings.html.twig';
import './mn-recommendations-box-settings.scss';
import {
    defaultBoxSettings,
    ERROR_NAME_OR_IMAGE_REQUIRED,
    isSupported,
    normalize,
    partLabelKey,
    PARTS,
    SIZES,
    sizeLabelKey,
    withPart,
    withSize,
} from '../box-settings';

/**
 * Shared editor for box settings v1 (R1, R2), used by the Shopping Experiences element
 * config and the placements tab. Internal component.
 *   modelValue  `null` (not customised, the FEAT-0001 boxes) or {v: 1, size, parts}
 *   disabled    read only
 * Emits `update:modelValue` with `null` or a normalized v1 value, only on user changes.
 * A value of another version is shown read only and kept unchanged (as type configs, R24);
 * so is an unreadable value (not an object or without "v"), with its own message.
 */
Shopware.Component.register('mn-recommendations-box-settings', {
    template,

    emits: ['update:modelValue'],

    props: {
        // No type: a broken stored value ('' or a list) must reach the editor without a
        // prop warning and is shown read only (see isUnreadable).
        modelValue: {
            required: false,
            default: null,
        },

        disabled: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    data() {
        return {
            refusedPart: null,
            // Re-creates a refused checkbox so it shows the unchanged (checked) state again.
            refusalCount: 0,
        };
    },

    computed: {
        isSupported() {
            return isSupported(this.modelValue);
        },

        /** Not an object or without "v": nothing to name a version for. */
        isUnreadable() {
            const value = this.modelValue;

            return !this.isSupported
                && (value === null || typeof value !== 'object' || Array.isArray(value) || value.v === undefined);
        },

        isCustomised() {
            return this.modelValue !== null && this.modelValue !== undefined;
        },

        isDisabled() {
            return this.disabled || !this.isSupported;
        },

        settings() {
            return normalize(this.modelValue);
        },

        sizeOptions() {
            return SIZES.map((size) => ({
                id: size,
                value: size,
                label: this.$t(sizeLabelKey(size)),
            }));
        },

        partOptions() {
            return PARTS.map((part) => ({
                part,
                label: this.$t(partLabelKey(part)),
            }));
        },

        refusalError() {
            return { code: ERROR_NAME_OR_IMAGE_REQUIRED };
        },
    },

    watch: {
        modelValue() {
            this.refusedPart = null;
        },
    },

    methods: {
        isPartSelected(part) {
            return this.settings?.parts.includes(part) ?? false;
        },

        partKey(part) {
            return this.refusedPart === part ? `${part}-${this.refusalCount}` : part;
        },

        onToggleCustomise(enabled) {
            if (this.isDisabled) {
                return;
            }

            this.refusedPart = null;
            this.$emit('update:modelValue', enabled ? defaultBoxSettings() : null);
        },

        onChangeSize(size) {
            const next = withSize(this.settings, size);

            if (next !== null && !this.isDisabled) {
                this.$emit('update:modelValue', next);
            }
        },

        onChangePart(part, selected) {
            if (this.isDisabled) {
                return;
            }

            const next = withPart(this.settings, part, selected);

            if (next === null) {
                // R1: the last of name and image can't be switched off.
                this.refusedPart = part;
                this.refusalCount += 1;

                return;
            }

            this.refusedPart = null;
            this.$emit('update:modelValue', next);
        },
    },
});
