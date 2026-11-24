<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

/**
 * Known bots, crawlers, link previews, monitoring and headless browsers are
 * not counted (R6). An empty user agent counts as a bot. The list matches
 * case-insensitive parts of the user agent; it errs on the side of real
 * browsers (e.g. the phone brand "Cubot" is not a bot).
 *
 * @internal
 */
class BotFilter
{
    private const PATTERN = '~'
        . '(?<!cu)bot|crawl|spider|slurp|scrap|archiver|fetcher|'
        . 'headless|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|'
        . 'phantomjs|puppeteer|playwright|selenium|webdriver|'
        . 'facebookexternalhit|facebookcatalog|preview|embedly|whatsapp|telegram|slack|discord|skype|'
        . 'mediapartners|adsbot|apis-google|google-read-aloud|yandex|semrush|ahrefs|mj12|petalbot|'
        . 'curl|wget|python|java/|okhttp|go-http-client|httpclient|guzzle|axios|node-fetch|libwww|'
        . 'http_request|postman|insomnia|validator|checker'
        . '~i';

    public function isBot(?string $userAgent): bool
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return true;
        }

        return preg_match(self::PATTERN, $userAgent) === 1;
    }
}
