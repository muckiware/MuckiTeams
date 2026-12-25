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
namespace MuckiTeamsPlugin\tests\Unit\Setup;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use MuckiTeamsPlugin\Setup\FlowRolePrivileges;

/**
 * The connection is faked by a list of roles which takes over every update.
 */
final class FlowRolePrivilegesTest extends TestCase
{
    /** @var array<string, string|null> stored JSON by role ID */
    private array $roles = [];

    private int $updates = 0;

    public function testRolesWithFlowViewerGetTheReadPrivilege(): void
    {
        $this->roles = [
            'viewer' => '["flow.viewer","flow:read"]',
            'editor' => '["product:read","flow.editor","flow.viewer"]',
            'other' => '["product:read"]',
        ];

        $this->grant();

        self::assertSame([
            'viewer' => '["flow.viewer","flow:read","muwa_teams_channel:read"]',
            'editor' => '["product:read","flow.editor","flow.viewer","muwa_teams_channel:read"]',
            'other' => '["product:read"]',
        ], $this->roles);
        self::assertSame(2, $this->updates);
    }

    public function testRepeatedRunsChangeNothing(): void
    {
        $this->roles = ['viewer' => '["flow.viewer"]'];

        $this->grant();
        $this->grant();

        self::assertSame(['viewer' => '["flow.viewer","muwa_teams_channel:read"]'], $this->roles);
        self::assertSame(1, $this->updates);
    }

    #[DataProvider('unusableValues')]
    public function testUnusableValuesAreSkipped(?string $stored): void
    {
        $this->roles = ['broken' => $stored, 'viewer' => '["flow.viewer"]'];

        $this->grant();

        self::assertSame($stored, $this->roles['broken']);
        self::assertSame('["flow.viewer","muwa_teams_channel:read"]', $this->roles['viewer']);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function unusableValues(): iterable
    {
        yield 'SQL null' => [null];
        yield 'JSON null' => ['null'];
        yield 'empty' => [''];
        yield 'broken JSON' => ['["flow.viewer"'];
        yield 'text' => ['"flow.viewer"'];
        yield 'broken JSON with plugin privilege' => ['["muwa_teams_channel:read"'];
        yield 'plugin privilege as text' => ['"muwa_teams_channel:read"'];
        yield 'no privileges' => ['[]'];
    }

    public function testAllPluginPrivilegesAreRemoved(): void
    {
        $this->roles = [
            'editor' => '["muwa_teams_channel:read","flow.viewer","muwa_teams_channel:update","muwa_teams_channel.editor","flow:read"]',
            'only' => '["muwa_teams_channel.viewer","muwa_teams_channel:read"]',
            'similar' => '["muwa_teams_channel_log:read","muwa_teams_channels.viewer","other_muwa_teams_channel:read","muwa_teams:read"]',
            'other' => '["product:read"]',
        ];

        $this->service()->removeAll();
        $this->service()->removeAll();

        self::assertSame([
            'editor' => '["flow.viewer","flow:read"]',
            'only' => '[]',
            'similar' => '["muwa_teams_channel_log:read","muwa_teams_channels.viewer","other_muwa_teams_channel:read","muwa_teams:read"]',
            'other' => '["product:read"]',
        ], $this->roles);
        self::assertSame(2, $this->updates);
    }

    #[DataProvider('unusableValues')]
    public function testRemovalSkipsUnusableValues(?string $stored): void
    {
        $this->roles = ['broken' => $stored, 'viewer' => '["muwa_teams_channel:read","flow.viewer"]'];

        $this->service()->removeAll();

        self::assertSame(['broken' => $stored, 'viewer' => '["flow.viewer"]'], $this->roles);
    }

    private function grant(): void
    {
        $this->service()->grantChannelRead();
    }

    private function service(): FlowRolePrivileges
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn(array_map(
            static fn (string $id, ?string $privileges): array => ['id' => $id, 'privileges' => $privileges],
            array_keys($this->roles),
            $this->roles
        ));
        $connection->method('update')->willReturnCallback(
            function (string $table, array $data, array $criteria): int {
                self::assertSame('acl_role', $table);
                self::assertSame(['privileges', 'updated_at'], array_keys($data));
                $this->roles[$criteria['id']] = $data['privileges'];
                ++$this->updates;

                return 1;
            }
        );

        return new FlowRolePrivileges($connection);
    }
}
