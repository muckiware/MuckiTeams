<?php declare(strict_types=1);
/**
 * MuckiTeamsPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiTeams
 * @copyright  Copyright (c) 2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiTeamsPlugin\Setup;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;

/**
 * Maintains the plugin privileges in the stored roles. Plugin::enrichPrivileges() only extends roles loaded
 * through the DAL, but the API reads the privileges of a user with plain SQL.
 */
final readonly class FlowRolePrivileges
{
    public const FLOW_VIEWER = 'flow.viewer';

    public const CHANNEL_READ = 'muwa_teams_channel:read';

    /**
     * Entity privileges ("muwa_teams_channel:read") and role keys of the administration ("muwa_teams_channel.viewer").
     */
    private const PLUGIN_PREFIXES = ['muwa_teams_channel:', 'muwa_teams_channel.'];

    public function __construct(private Connection $connection)
    {}

    /**
     * Gives every role which may see flows the read privilege for channels. Can run repeatedly.
     */
    public function grantChannelRead(): void
    {
        $this->changeRoles(static function (array $privileges): array {
            if (\in_array(self::FLOW_VIEWER, $privileges, true) && !\in_array(self::CHANNEL_READ, $privileges, true)) {
                $privileges[] = self::CHANNEL_READ;
            }

            return $privileges;
        });
    }

    /**
     * Removes every privilege of this plugin, also the ones assigned by hand. The roles stay.
     */
    public function removeAll(): void
    {
        $this->changeRoles(static function (array $privileges): array {
            $kept = array_filter($privileges, static fn (mixed $privilege): bool => !self::isPluginPrivilege($privilege));

            // Without gaps in the keys, or JSON would store an object
            return \count($kept) === \count($privileges) ? $privileges : array_values($kept);
        });
    }

    /**
     * Skips roles without a readable list and does not write unchanged ones.
     *
     * @param \Closure(array<mixed>): array<mixed> $change
     */
    private function changeRoles(\Closure $change): void
    {
        foreach ($this->connection->fetchAllAssociative('SELECT `id`, `privileges` FROM `acl_role`') as $role) {
            $privileges = json_decode((string) $role['privileges'], true);
            if (!\is_array($privileges)) {
                continue;
            }

            $changed = $change($privileges);
            if ($changed === $privileges) {
                continue;
            }

            $this->connection->update('acl_role', [
                'privileges' => json_encode($changed, JSON_THROW_ON_ERROR),
                'updated_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ], ['id' => $role['id']]);
        }
    }

    private static function isPluginPrivilege(mixed $privilege): bool
    {
        if (!\is_string($privilege)) {
            return false;
        }

        foreach (self::PLUGIN_PREFIXES as $prefix) {
            if (str_starts_with($privilege, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
