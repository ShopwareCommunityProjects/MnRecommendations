<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi;

use Shopware\Core\Framework\HttpException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The documented errors of the Store API routes (R7, architecture section 7),
 * in Shopware's Store API error format (`errors[].code`, `status`, `detail`).
 * The codes are public (docs/compatibility.md).
 *
 * @internal
 */
class RecommendationsStoreApiException extends HttpException
{
    /**
     * A malformed id: setup, product, or an entry of sourceProductIds (400).
     */
    public static function invalidId(string $parameter, string $value): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            StoreApiConventions::ERROR_INVALID_ID,
            'The parameter "{{ parameter }}" is not a valid id: "{{ value }}".',
            ['parameter' => $parameter, 'value' => self::excerpt($value)],
        );
    }

    /**
     * A parameter of the wrong type, or more than 10 sourceProductIds (400).
     */
    public static function invalidParameter(string $parameter, string $reason): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            StoreApiConventions::ERROR_INVALID_PARAMETER,
            'The parameter "{{ parameter }}" is invalid: {{ reason }}',
            ['parameter' => $parameter, 'reason' => $reason],
        );
    }

    /**
     * A placement name no extension registered (404).
     */
    public static function placementNotFound(string $placement): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            StoreApiConventions::ERROR_PLACEMENT_NOT_FOUND,
            'The placement "{{ placement }}" is not registered.',
            ['placement' => self::excerpt($placement)],
        );
    }

    /**
     * The product of the assigned route is unknown, inactive or not visible in the sales channel (404).
     */
    public static function productNotFound(string $productId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            StoreApiConventions::ERROR_PRODUCT_NOT_FOUND,
            'The product "{{ productId }}" was not found in this sales channel.',
            ['productId' => self::excerpt($productId)],
        );
    }

    /**
     * Shopper input in a message: at most 64 characters.
     */
    private static function excerpt(string $value): string
    {
        return mb_strlen($value) > 64 ? mb_substr($value, 0, 64) . '…' : $value;
    }
}
