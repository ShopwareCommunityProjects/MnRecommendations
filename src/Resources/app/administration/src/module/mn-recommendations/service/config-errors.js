/*
 * Extracts the type config errors from a failed setup write (the rejection of
 * repository.save()). The server rejects an invalid config with one
 * WriteConstraintViolation per error on /config/<n> (pointer e.g. "/0/config/1")
 * and an unknown type on /type. The type's
 * validateConfig() returns error keys; they arrive as the violation code, and
 * their texts are the snippets "global.error-codes.<key>" (as for sw-field-error).
 * Pure helpers (no Shopware globals), so they can be tested in node.
 */

const CONFIG_POINTER = /(^|\/)(config|type)(\/|$)/;

export function extractConfigErrors(errorResponse) {
    const errors = errorResponse?.response?.data?.errors;

    if (!Array.isArray(errors)) {
        return [];
    }

    return errors.filter((error) => typeof error?.source?.pointer === 'string' && CONFIG_POINTER.test(error.source.pointer));
}

/**
 * The message for one error: the first known snippet among
 * global.error-codes.<code>, <code> (then the same for detail and message template),
 * else the detail as sent by the server.
 */
export function configErrorMessage(error, translate, exists) {
    const parameters = error?.meta?.parameters ?? {};
    const codes = [error?.code, error?.detail, parameters.messageTemplate]
        .filter((candidate) => typeof candidate === 'string' && candidate !== '');
    // Error codes are resolved like sw-field-error does: global.error-codes.<code>.
    const candidates = codes.flatMap((code) => [`global.error-codes.${code}`, code]);

    const key = candidates.find((candidate) => exists(candidate));

    if (key) {
        return translate(key, parameters);
    }

    return error?.detail || error?.code || '';
}

export function configErrorMessages(errorResponse, translate, exists) {
    const messages = extractConfigErrors(errorResponse).map((error) => configErrorMessage(error, translate, exists));

    return [...new Set(messages.filter((message) => message !== ''))];
}
