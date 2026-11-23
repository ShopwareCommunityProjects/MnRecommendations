<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RecentlyViewed;

use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;

/**
 * Sales channel contexts for shoppers: Generator always adds a customer.
 */
final class Contexts
{
    public static function guest(): SalesChannelContext
    {
        $context = Generator::generateSalesChannelContext();
        $context->assign(['customer' => null]);
        \assert($context->getCustomer() === null);

        return $context;
    }

    public static function customer(string $id, bool $guestAccount = false): SalesChannelContext
    {
        $customer = new CustomerEntity();
        $customer->setId($id);
        $customer->setGuest($guestAccount);

        return Generator::generateSalesChannelContext(customer: $customer);
    }
}
