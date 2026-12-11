<?php
declare(strict_types=1);

namespace Kiener\MolliePayments\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
class Migration1786622400ExpressComponentsBetaConfig extends MigrationStep
{
    private const CONFIG_PREFIX = 'MolliePayments.config.';

    public function getCreationTimestamp(): int
    {
        return 1786622400;
    }

    public function update(Connection $connection): void
    {
        // the beta was configured in the .env file, the restrictions only counted while the beta flag was set
        $enabled = EnvironmentHelper::getVariable('MOLLIE_EXPRESS_COMPONENTS_BETA');
        if ($enabled === null) {
            return;
        }

        $this->setConfig($connection, 'expressComponentsEnabled', (bool) $enabled);

        $restrictions = trim((string) EnvironmentHelper::getVariable('MOLLIE_EXPRESS_COMPONENTS_RESTRICTIONS', ''));
        if ($restrictions !== '') {
            $this->setConfig($connection, 'expressComponentsRestrictions', array_values(array_filter(explode(' ', $restrictions))));
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }

    private function setConfig(Connection $connection, string $key, mixed $value): void
    {
        $key = self::CONFIG_PREFIX . $key;
        $json = json_encode(['_value' => $value], \JSON_THROW_ON_ERROR);

        $id = $connection->fetchOne('SELECT id FROM system_config WHERE configuration_key = :key AND sales_channel_id IS NULL', ['key' => $key]);

        if ($id !== false) {
            $connection->update('system_config', ['configuration_value' => $json], ['id' => $id]);

            return;
        }

        $connection->insert('system_config', [
            'id' => Uuid::randomBytes(),
            'configuration_key' => $key,
            'configuration_value' => $json,
            'sales_channel_id' => null,
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.v'),
        ]);
    }
}
