<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Core;

use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Core\Validation\SetupConfigValidator;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin API and Sync API writes of setups are validated by the type (R9, R12, R22).
 *
 * The shop has no type with config errors to rely on, so the tests that need
 * one swap the registered validator for one whose registry also knows a fake
 * type; the swap is undone after each test.
 */
class SetupConfigValidationTest extends IntegrationTestCase
{
    private const TYPE = 'mnRecommendationsValidationFake';

    private const ERROR_VERSION = 'mn-recommendations.validation-fake.errors.version';

    private const ERROR_BAD = 'mn-recommendations.validation-fake.errors.bad';

    /** @var list<string> setup ids, deleted after the test */
    private array $created = [];

    private ?SetupConfigValidator $swapped = null;

    protected function tearDown(): void
    {
        if ($this->swapped !== null) {
            $this->dispatcher()->removeListener(PreWriteValidationEvent::class, [$this->swapped, 'validate']);
            $this->dispatcher()->addListener(PreWriteValidationEvent::class, [static::service(SetupConfigValidator::class), 'validate']);
            $this->swapped = null;
        }
        if ($this->created !== []) {
            static::repository('mn_recommendation_setup')->delete(
                array_map(static fn (string $id): array => ['id' => $id], $this->created),
                static::adminContext(),
            );
            $this->created = [];
        }
    }

    public function testTheValidatorIsRegisteredForWrites(): void
    {
        static::assertContains(
            [static::service(SetupConfigValidator::class), 'validate'],
            $this->dispatcher()->getListeners(PreWriteValidationEvent::class),
        );
    }

    public function testAnUnknownTypeIsRejectedOnInsert(): void
    {
        $id = Uuid::randomHex();
        $response = static::adminApi('POST', '/api/mn-recommendation-setup', ['id' => $id, 'name' => 'T2b unknown type ' . $id, 'type' => 'mnRecommendationsNotInstalled', 'config' => ['v' => 1]]);
        $this->created[] = $id;

        static::assertSame([['/type', SetupConfigValidator::ERROR_UNKNOWN_TYPE]], $this->errors($response));
        static::assertFalse($this->exists($id));
    }

    public function testAnInvalidConfigIsRejectedAndAValidOneStored(): void
    {
        $this->swapValidator();

        $invalid = Uuid::randomHex();
        $response = static::adminApi('POST', '/api/mn-recommendation-setup', ['id' => $invalid, 'name' => 'T2b invalid ' . $invalid, 'type' => self::TYPE, 'config' => ['v' => 2, 'bad' => true]]);
        $this->created[] = $invalid;
        static::assertSame([['/config/0', self::ERROR_VERSION], ['/config/1', self::ERROR_BAD]], $this->errors($response));
        static::assertFalse($this->exists($invalid));

        $valid = Uuid::randomHex();
        static::json(static::adminApi('POST', '/api/mn-recommendation-setup', ['id' => $valid, 'name' => 'T2b valid ' . $valid, 'type' => self::TYPE, 'config' => ['v' => 1]]), 204);
        $this->created[] = $valid;
        static::assertTrue($this->exists($valid));
    }

    public function testPartialUpdatesAreValidatedWithTheStoredType(): void
    {
        $this->swapValidator();
        $id = Uuid::randomHex();
        static::json(static::adminApi('POST', '/api/mn-recommendation-setup', ['id' => $id, 'name' => 'T2b partial ' . $id, 'type' => self::TYPE, 'config' => ['v' => 1]]), 204);
        $this->created[] = $id;

        // only the config: the stored type validates it
        $response = static::adminApi('PATCH', '/api/mn-recommendation-setup/' . $id, ['config' => ['v' => 1, 'bad' => true]]);
        static::assertSame([['/config/0', self::ERROR_BAD]], $this->errors($response));
        static::assertSame('{"v": 1}', $this->storedConfig($id));

        // only the type: the stored config is checked against the new type
        $response = static::adminApi('PATCH', '/api/mn-recommendation-setup/' . $id, ['type' => 'mnRecommendationsNotInstalled']);
        static::assertSame([['/type', SetupConfigValidator::ERROR_UNKNOWN_TYPE]], $this->errors($response));

        // neither: not validated
        static::json(static::adminApi('PATCH', '/api/mn-recommendation-setup/' . $id, ['name' => 'T2b renamed ' . $id, 'active' => false]), 204);
        static::json(static::adminApi('PATCH', '/api/mn-recommendation-setup/' . $id, ['config' => ['v' => 1, 'rules' => []]]), 204);
        static::assertSame('{"v": 1, "rules": []}', $this->storedConfig($id));
    }

    public function testTheSyncApiIsValidated(): void
    {
        $this->swapValidator();
        $invalid = Uuid::randomHex();
        $valid = Uuid::randomHex();
        $this->created[] = $invalid;
        $this->created[] = $valid;

        $response = static::adminApi('POST', '/api/_action/sync', ['setups' => [
            'entity' => 'mn_recommendation_setup',
            'action' => 'upsert',
            'payload' => [['id' => $invalid, 'name' => 'T2b sync invalid ' . $invalid, 'type' => self::TYPE, 'config' => ['v' => 2]]],
        ]]);
        static::assertSame([['/config/0', self::ERROR_VERSION]], $this->errors($response));
        static::assertFalse($this->exists($invalid));

        static::json(static::adminApi('POST', '/api/_action/sync', ['setups' => [
            'entity' => 'mn_recommendation_setup',
            'action' => 'upsert',
            'payload' => [['id' => $valid, 'name' => 'T2b sync valid ' . $valid, 'type' => self::TYPE, 'config' => ['v' => 1]]],
        ]]), 200);
        static::assertTrue($this->exists($valid));
    }

    public function testASyncUpsertWithOnlyTheConfigIsValidatedWithTheStoredType(): void
    {
        $this->swapValidator();
        $id = Uuid::randomHex();
        static::json(static::adminApi('POST', '/api/mn-recommendation-setup', ['id' => $id, 'name' => 'T14 sync config only ' . $id, 'type' => self::TYPE, 'config' => ['v' => 1]]), 204);
        $this->created[] = $id;

        // an upsert of an existing setup with only the config becomes an update without the type
        static::assertSame([['/config/0', self::ERROR_BAD]], $this->errors($this->syncConfig($id, ['v' => 1, 'bad' => true])));
        static::assertSame('{"v": 1}', $this->storedConfig($id));

        static::json($this->syncConfig($id, ['v' => 1, 'rules' => []]), 200);
        static::assertSame('{"v": 1, "rules": []}', $this->storedConfig($id));
    }

    /**
     * Replaces the registered validator by one that also knows the fake type.
     */
    private function swapValidator(): void
    {
        $fake = new class([]) extends FakeIntegrationType {
            public function getName(): string
            {
                return 'mnRecommendationsValidationFake';
            }

            public function validateConfig(array $config): array
            {
                $errors = [];
                if (($config['v'] ?? null) !== 1) {
                    $errors[] = 'mn-recommendations.validation-fake.errors.version';
                }
                if (isset($config['bad'])) {
                    $errors[] = 'mn-recommendations.validation-fake.errors.bad';
                }

                return $errors;
            }
        };
        $types = array_values(static::service(TypeRegistry::class)->all());
        $this->swapped = new SetupConfigValidator(new TypeRegistry([...$types, $fake]), static::connection());

        $this->dispatcher()->removeListener(PreWriteValidationEvent::class, [static::service(SetupConfigValidator::class), 'validate']);
        $this->dispatcher()->addListener(PreWriteValidationEvent::class, [$this->swapped, 'validate']);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function syncConfig(string $id, array $config): Response
    {
        return static::adminApi('POST', '/api/_action/sync', ['setups' => [
            'entity' => 'mn_recommendation_setup',
            'action' => 'upsert',
            'payload' => [['id' => $id, 'config' => $config]],
        ]]);
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);

        return $dispatcher;
    }

    /**
     * The JSON pointer suffix and code of each error of a rejected write.
     *
     * @return list<array{string, string}>
     */
    private function errors(Response $response): array
    {
        $body = static::json($response, 400);
        static::assertIsArray($body['errors'] ?? null);

        $errors = [];
        foreach ($body['errors'] as $error) {
            static::assertIsArray($error);
            $pointer = $error['source']['pointer'] ?? '';
            static::assertIsString($pointer);
            static::assertIsString($error['code']);
            // the pointer starts with the command's path, e.g. "/0" or "/setups/0"
            static::assertMatchesRegularExpression('#/(config/\d+|type)$#', $pointer);
            $errors[] = [(string) preg_replace('#^.*?(/(?:config/\d+|type))$#', '$1', $pointer), $error['code']];
        }

        return $errors;
    }

    private function exists(string $id): bool
    {
        return static::connection()->fetchOne('SELECT 1 FROM mn_recommendation_setup WHERE id = :id', ['id' => Uuid::fromHexToBytes($id)]) !== false;
    }

    private function storedConfig(string $id): ?string
    {
        $config = static::connection()->fetchOne('SELECT config FROM mn_recommendation_setup WHERE id = :id', ['id' => Uuid::fromHexToBytes($id)]);

        return \is_string($config) ? $config : null;
    }
}
