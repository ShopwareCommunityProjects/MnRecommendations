<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi\Session;

use Mn\Recommendations\StoreApi\StoreApiScope;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedHistory;
use Shopware\Core\Checkout\Customer\Event\CustomerLoginEvent;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * On a Store API login (R9, R13), moves the guest token's state to the
 * customer's new context token:
 *
 * 1. a registered customer's guest list (with recently-viewed consent) is
 *    merged into the customer's stored list, by the storefront's merge rule
 *    (RecentlyViewedHistory::mergeListIntoCustomer());
 * 2. ApiSessionStore::transfer(): consent and origins move to the new
 *    token, a registered customer is linked only with statistics consent
 *    (a guest account never, as in ConsentRoute), the old row is deleted;
 * 3. a guest account (checkout without registration) has no stored list:
 *    its guest list stays with the new token, as the storefront keeps the
 *    guest cookie for guest accounts.
 *
 * Only for Store API main requests (StoreApiScope; never the storefront or
 * the administration's sales channel proxy). The old token is the
 * `sw-context-token` header as the request arrived (remembered on
 * kernel.request: core's register route switches the request's header and
 * context to the new token before it dispatches the login event), else the
 * token of the request's context; the new one is the event's. The
 * storefront's cookie merge (LoginMergeSubscriber) is untouched.
 *
 * @internal
 */
class ApiLoginSubscriber implements EventSubscriberInterface
{
    /** Request attribute: the context token header as the request arrived. */
    public const TOKEN_ATTRIBUTE = '_mn_recommendations_request_context_token';

    public function __construct(
        private readonly ApiSessionStore $sessions,
        private readonly RecentlyViewedHistory $history,
        private readonly RequestStack $requestStack,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // before anything resolves or replaces the sales channel context
            KernelEvents::REQUEST => ['rememberToken', 4096],
            CustomerLoginEvent::class => 'onLogin',
        ];
    }

    public function rememberToken(RequestEvent $event): void
    {
        $token = $event->getRequest()->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN);
        if ($event->isMainRequest() && \is_string($token) && $token !== '') {
            $event->getRequest()->attributes->set(self::TOKEN_ATTRIBUTE, $token);
        }
    }

    public function onLogin(CustomerLoginEvent $event): void
    {
        $request = $this->requestStack->getMainRequest();
        if (!StoreApiScope::isStoreApiRequest($request)) {
            return;
        }
        \assert($request !== null);

        $oldToken = $request->attributes->get(self::TOKEN_ATTRIBUTE);
        if (!\is_string($oldToken) || $oldToken === '') {
            $oldToken = $request->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN);
        }
        if (!\is_string($oldToken) || $oldToken === '') {
            $context = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
            $oldToken = $context instanceof SalesChannelContext ? $context->getToken() : null;
        }
        if ($oldToken === null || $oldToken === '') {
            return;
        }

        $salesChannelId = $event->getSalesChannelId();
        $session = $this->sessions->load($oldToken, $salesChannelId);
        if (!$session->isStored()) {
            return;
        }

        $customer = $event->getCustomer();
        $guestList = $session->hasRecentlyViewedConsent() ? $session->getGuestList() : null;
        if ($guestList !== null && !$customer->getGuest()) {
            $this->history->mergeListIntoCustomer($guestList, $customer->getId());
        }

        $newToken = $event->getContextToken();
        // a guest account is never linked for attribution across sessions, as in ConsentRoute
        $this->sessions->transfer($oldToken, $newToken, $salesChannelId, $customer->getGuest() ? null : $customer->getId());

        if ($guestList !== null && !$guestList->isEmpty() && $customer->getGuest()) {
            $this->sessions->saveGuestList($newToken, $salesChannelId, $guestList);
        }
    }
}
