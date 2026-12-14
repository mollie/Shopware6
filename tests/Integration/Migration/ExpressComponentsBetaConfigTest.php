<?php
declare(strict_types=1);

namespace Mollie\Shopware\Integration\Migration;

use Doctrine\DBAL\Connection;
use Kiener\MolliePayments\Migration\Migration1786622400ExpressComponentsBetaConfig;
use Mollie\Shopware\Integration\Data\ShopwareTestBehaviour;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;

#[CoversClass(Migration1786622400ExpressComponentsBetaConfig::class)]
#[Group('core')]
final class ExpressComponentsBetaConfigTest extends TestCase
{
    use ShopwareTestBehaviour;
    use IntegrationTestBehaviour;

    private const ENABLED = 'MolliePayments.config.expressComponentsEnabled';
    private const RESTRICTIONS = 'MolliePayments.config.expressComponentsRestrictions';
    private const ENV_KEYS = ['MOLLIE_EXPRESS_COMPONENTS_BETA', 'MOLLIE_EXPRESS_COMPONENTS_RESTRICTIONS'];

    /** @var array<string, array<string, mixed>> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        // the shop .env of the test container may already carry the beta flag
        $this->envBackup = ['server' => $_SERVER, 'env' => $_ENV];
        foreach (self::ENV_KEYS as $key) {
            unset($_SERVER[$key], $_ENV[$key]);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::ENV_KEYS as $key) {
            unset($_SERVER[$key], $_ENV[$key]);
            if (\array_key_exists($key, $this->envBackup['server'])) {
                $_SERVER[$key] = $this->envBackup['server'][$key];
            }
            if (\array_key_exists($key, $this->envBackup['env'])) {
                $_ENV[$key] = $this->envBackup['env'][$key];
            }
        }
    }

    public function testTheBetaConfigurationOfTheEnvironmentIsMovedToThePluginConfiguration(): void
    {
        $this->getConnection()->executeStatement('DELETE FROM system_config WHERE configuration_key = :key', ['key' => self::RESTRICTIONS]);
        $this->setConfig(self::ENABLED, false);
        $_SERVER['MOLLIE_EXPRESS_COMPONENTS_BETA'] = '1';
        $_SERVER['MOLLIE_EXPRESS_COMPONENTS_RESTRICTIONS'] = 'cart  confirm';

        (new Migration1786622400ExpressComponentsBetaConfig())->update($this->getConnection());

        $this->assertSame(true, $this->getConfig(self::ENABLED));
        $this->assertSame(['cart', 'confirm'], $this->getConfig(self::RESTRICTIONS));
    }

    public function testNothingChangesWithoutTheBetaFlag(): void
    {
        $this->setConfig(self::ENABLED, false);

        (new Migration1786622400ExpressComponentsBetaConfig())->update($this->getConnection());

        $this->assertSame(false, $this->getConfig(self::ENABLED));
    }

    private function setConfig(string $key, mixed $value): void
    {
        $this->getConnection()->executeStatement('DELETE FROM system_config WHERE configuration_key = :key', ['key' => $key]);
        $this->getConnection()->insert('system_config', [
            'id' => random_bytes(16),
            'configuration_key' => $key,
            'configuration_value' => json_encode(['_value' => $value]),
            'created_at' => '2026-01-01 00:00:00.000',
        ]);
    }

    private function getConfig(string $key): mixed
    {
        $rows = $this->getConnection()->fetchFirstColumn('SELECT configuration_value FROM system_config WHERE configuration_key = :key AND sales_channel_id IS NULL', ['key' => $key]);
        $this->assertCount(1, $rows);

        return json_decode((string) $rows[0], true)['_value'];
    }

    private function getConnection(): Connection
    {
        /** @var Connection $connection */
        return $this->getContainer()->get(Connection::class);
    }
}
