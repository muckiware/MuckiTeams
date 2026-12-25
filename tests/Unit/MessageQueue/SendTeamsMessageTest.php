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
namespace MuckiTeamsPlugin\tests\Unit\MessageQueue;

use MuckiTeamsPlugin\MessageQueue\SendTeamsMessage;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class SendTeamsMessageTest extends TestCase
{
    public function testIsHandledAsynchronously(): void
    {
        self::assertInstanceOf(AsyncMessageInterface::class, new SendTeamsMessage('id', 'title', 'text', 'event'));
    }

    public function testFirstAttemptIsTheDefault(): void
    {
        self::assertSame(1, (new SendTeamsMessage('id', 'title', 'text', 'event'))->attempt);
    }

    public function testSurvivesSerialization(): void
    {
        $serializer = new Serializer([new ObjectNormalizer()], [new JsonEncoder()]);
        $message = new SendTeamsMessage('0190c2f5a1b27c3d', 'Title ✅', "Line 1\nLine 2", 'backup.failed', 3);

        $restored = $serializer->deserialize(
            $serializer->serialize($message, 'json'),
            SendTeamsMessage::class,
            'json'
        );

        self::assertEquals($message, $restored);
    }
}
