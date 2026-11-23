<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RecentlyViewed;

use Symfony\Component\HttpFoundation\Request;

/**
 * The cookie-consent entry for recently viewed (R2). Shopware's cookie
 * configuration sets the cookie NAME with VALUE when the shopper accepts the
 * entry "Recently viewed products" (comfort features) and removes it on revocation.
 *
 * Every read and write of the history checks it on the server: without it
 * nothing is stored and the recentlyViewed type returns nothing.
 *
 * The cookie name "mn-recently-viewed" is public API (storefront JS and
 * placeholders check it); this class is not.
 *
 * @internal
 */
final class ConsentCookie
{
    public const NAME = 'mn-recently-viewed';

    public const VALUE = '1';

    /** Consent lifetime in days, like Shopware's own comfort-feature cookies. */
    public const EXPIRATION_DAYS = 30;

    public static function isGiven(?Request $request): bool
    {
        return $request !== null && $request->cookies->get(self::NAME) === self::VALUE;
    }
}
