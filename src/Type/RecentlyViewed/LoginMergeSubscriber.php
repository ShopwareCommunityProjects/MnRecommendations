<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RecentlyViewed;

use Shopware\Core\Checkout\Customer\Event\CustomerLoginEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * When a guest logs in, merges the guest cookie's list into the customer's
 * stored list (R5), whatever login path dispatched CustomerLoginEvent, and
 * expires the guest cookie on the response of that request.
 *
 * Guest accounts (checkout without registration) keep their cookie.
 *
 * @internal
 */
class LoginMergeSubscriber implements EventSubscriberInterface
{
    /** Request attribute: expire the guest cookie on this request's response. */
    public const EXPIRE_ATTRIBUTE = '_mn_recommendations_expire_guest_history';

    public function __construct(
        private readonly RecentlyViewedHistory $history,
        private readonly RequestStack $requestStack,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CustomerLoginEvent::class => 'onLogin',
            KernelEvents::RESPONSE => 'onResponse',
        ];
    }

    public function onLogin(CustomerLoginEvent $event): void
    {
        $request = $this->requestStack->getMainRequest();
        if ($request === null || !GuestHistoryCookie::has($request) || $event->getCustomer()->getGuest()) {
            return;
        }

        $this->history->mergeGuestHistory($request, $event->getCustomer()->getId());
        $request->attributes->set(self::EXPIRE_ATTRIBUTE, true);
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || !$event->getRequest()->attributes->getBoolean(self::EXPIRE_ATTRIBUTE)) {
            return;
        }

        $event->getResponse()->headers->setCookie(GuestHistoryCookie::expire($event->getRequest()));
    }
}
