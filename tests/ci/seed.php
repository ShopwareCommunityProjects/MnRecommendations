<?php declare(strict_types=1);

/*
 * Test data for the integration tests, in a shop with the plugin active.
 * Prints the variables the integration tests read, as KEY=value lines
 * (append them to $GITHUB_ENV, or export them locally):
 *
 *   php tests/ci/seed.php /path/to/shopware >> "$GITHUB_ENV"
 *
 * Base data (this file):
 *   MN_RECOMMENDATIONS_SALES_CHANNEL_ID  the first storefront sales channel
 *   MN_RECOMMENDATIONS_CUSTOMER_ID       a customer of that channel (created once, reused)
 *
 * Each area adds its own data in tests/ci/seed/<area>.php. Such a file is
 * included in this scope and returns the variables to print:
 *
 *   return ['MN_RECOMMENDATIONS_SOMETHING_ID' => $id];   // array<string, string>
 *
 * Available in its scope: $container (the booted container), $connection
 * (Doctrine\DBAL\Connection), $context (CLI Context), $salesChannelId,
 * $customerId and $hex (fails on missing data, returns lowercase hex).
 * Area files should be idempotent, so the seed can run again in a dev shop.
 * They print nothing themselves; errors go to stderr.
 */

use Doctrine\DBAL\Connection;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Kernel\KernelFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Dotenv\Dotenv;

$root = $argv[1] ?? dirname(__DIR__, 5);
$classLoader = require $root . '/vendor/autoload.php';
// errors to the log, not into $GITHUB_ENV with the output
ini_set('display_errors', 'stderr');
// a Shopware checkout in CI has no .env: the variables come from the environment
if (is_file($root . '/.env') || is_file($root . '/.env.dist')) {
    (new Dotenv())->usePutenv()->bootEnv($root . '/.env');
}
$kernel = KernelFactory::create(environment: getenv('APP_ENV') ?: 'prod', debug: false, classLoader: $classLoader);
assert($kernel instanceof Symfony\Component\HttpKernel\KernelInterface);
$kernel->boot();
$container = $kernel->getContainer();
$connection = $container->get(Connection::class);
assert($connection instanceof Connection);
$context = Context::createCLIContext();

$hex = static fn (mixed $value): string => is_string($value) ? strtolower($value) : throw new RuntimeException('Missing test data in the installation.');

$salesChannelId = $hex($connection->fetchOne(
    'SELECT LOWER(HEX(id)) FROM sales_channel WHERE type_id = UNHEX(:type) ORDER BY created_at LIMIT 1',
    ['type' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT],
));

$customerNumber = 'MN-REC-CI-1';
$customerId = $connection->fetchOne(
    'SELECT LOWER(HEX(id)) FROM customer WHERE customer_number = :number AND sales_channel_id = UNHEX(:salesChannel) LIMIT 1',
    ['number' => $customerNumber, 'salesChannel' => $salesChannelId],
);
if (!is_string($customerId)) {
    $countryId = $hex($connection->fetchOne(
        'SELECT LOWER(HEX(country_id)) FROM sales_channel WHERE id = UNHEX(:id)',
        ['id' => $salesChannelId],
    ));
    $customerGroupId = $hex($connection->fetchOne(
        'SELECT LOWER(HEX(customer_group_id)) FROM sales_channel WHERE id = UNHEX(:id)',
        ['id' => $salesChannelId],
    ));
    $salutationId = $hex($connection->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1'));
    $addressId = Uuid::randomHex();
    $customerId = Uuid::randomHex();
    // Older 6.7 releases still require a default payment method on the customer.
    $customerDefinition = $container->get(CustomerDefinition::class);
    assert($customerDefinition instanceof CustomerDefinition);
    $payment = $customerDefinition->getField('defaultPaymentMethodId') !== null
        ? ['defaultPaymentMethodId' => $hex($connection->fetchOne('SELECT LOWER(HEX(id)) FROM payment_method WHERE active = 1 ORDER BY position LIMIT 1'))]
        : [];

    /** @var EntityRepository<Shopware\Core\Checkout\Customer\CustomerCollection> $customers */
    $customers = $container->get('customer.repository');
    $customers->create([[
        'id' => $customerId,
        'salesChannelId' => $salesChannelId,
        'groupId' => $customerGroupId,
        'customerNumber' => $customerNumber,
        'salutationId' => $salutationId,
        'firstName' => 'Ci',
        'lastName' => 'Recommendations',
        'email' => 'mn-recommendations-ci@example.com',
        'password' => 'shopware-ci',
        'defaultBillingAddressId' => $addressId,
        'defaultShippingAddressId' => $addressId,
        'addresses' => [[
            'id' => $addressId,
            'salutationId' => $salutationId,
            'firstName' => 'Ci',
            'lastName' => 'Recommendations',
            'street' => 'Teststraße 1',
            'zipcode' => '10115',
            'city' => 'Berlin',
            'countryId' => $countryId,
        ]],
        ...$payment,
    ]], $context);
}

$variables = [
    'MN_RECOMMENDATIONS_SALES_CHANNEL_ID' => $salesChannelId,
    'MN_RECOMMENDATIONS_CUSTOMER_ID' => $customerId,
];

$areas = glob(__DIR__ . '/seed/*.php') ?: [];
sort($areas);
foreach ($areas as $area) {
    $added = require $area;
    if (!is_array($added)) {
        throw new RuntimeException(basename($area) . ' must return an array of KEY => value.');
    }
    foreach ($added as $key => $value) {
        $variables[(string) $key] = (string) $value;
    }
}

foreach ($variables as $key => $value) {
    echo $key . '=' . $value . PHP_EOL;
}
