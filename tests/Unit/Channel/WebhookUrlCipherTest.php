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
namespace MuckiTeamsPlugin\tests\Unit\Channel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use MuckiTeamsPlugin\Channel\ChannelStore;
use MuckiTeamsPlugin\Channel\WebhookUrlCipher;
use MuckiTeamsPlugin\Channel\WebhookUrlValidator;
use MuckiTeamsPlugin\Exception\WebhookUrlUnreadableException;

final class WebhookUrlCipherTest extends TestCase
{
    public function testRoundTripAndPrefix(): void
    {
        $cipher = new WebhookUrlCipher('secret-a');
        $stored = $cipher->encrypt('https://example.com/hook?sig=abc');

        self::assertStringStartsWith('v1:', $stored);
        self::assertStringNotContainsString('sig=abc', $stored);
        self::assertSame('https://example.com/hook?sig=abc', $cipher->decrypt($stored));
    }

    public function testSameUrlIsEncryptedDifferentlyEachTime(): void
    {
        $cipher = new WebhookUrlCipher('secret-a');

        self::assertNotSame($cipher->encrypt('https://example.com/hook'), $cipher->encrypt('https://example.com/hook'));
    }

    public function testChangedSecretIsReportedWithoutLeakingTheValue(): void
    {
        $stored = (new WebhookUrlCipher('secret-a'))->encrypt('https://example.com/hook');

        try {
            (new WebhookUrlCipher('secret-b'))->decrypt($stored);
            self::fail('Expected WebhookUrlUnreadableException');
        } catch (WebhookUrlUnreadableException $exception) {
            self::assertStringNotContainsString($stored, $exception->getMessage());
            self::assertStringNotContainsString('example.com', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }

    #[DataProvider('unreadableValues')]
    public function testMalformedValuesAreUnreadable(string $stored): void
    {
        $this->expectException(WebhookUrlUnreadableException::class);
        (new WebhookUrlCipher('secret-a'))->decrypt($stored);
    }

    public static function unreadableValues(): array
    {
        return [
            'empty' => [''],
            'plain url' => ['https://example.com/hook'],
            'foreign prefix' => ['v2:' . base64_encode(str_repeat('a', 64))],
            'prefix only' => ['v1:'],
            'no base64' => ['v1:!!!not-base64!!!'],
            'shorter than nonce' => ['v1:' . base64_encode('short')],
            'nonce without cipher text' => ['v1:' . base64_encode(str_repeat('a', 24))],
            'foreign cipher text' => ['v1:' . base64_encode(str_repeat('a', 64))],
        ];
    }

    public function testTruncatedValueIsUnreadable(): void
    {
        $cipher = new WebhookUrlCipher('secret-a');
        $stored = $cipher->encrypt('https://example.com/hook');

        $this->expectException(WebhookUrlUnreadableException::class);
        $cipher->decrypt(substr($stored, 0, -7));
    }

    public function testEncryptRefusesAnEmptySecret(): void
    {
        $cipher = new WebhookUrlCipher('');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('APP_SECRET is empty');
        $cipher->encrypt('https://example.com/hook');
    }

    public function testEmptySecretMakesStoredValuesUnreadable(): void
    {
        // Encrypted with the key an empty secret would yield.
        $key = sodium_crypto_generichash('MuckiTeamsPlugin:webhook-url:v1', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $nonce = str_repeat('n', SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $stored = 'v1:' . base64_encode($nonce . sodium_crypto_secretbox('https://example.com/hook', $nonce, $key));

        $this->expectException(WebhookUrlUnreadableException::class);
        (new WebhookUrlCipher(''))->decrypt($stored);
    }

    #[DataProvider('sensitiveParameters')]
    public function testSecretsAreHiddenFromStackTraces(string $class, string $method, string $parameter): void
    {
        $parameters = [];
        foreach ((new \ReflectionMethod($class, $method))->getParameters() as $reflection) {
            $parameters[$reflection->getName()] = $reflection;
        }

        self::assertNotEmpty($parameters[$parameter]->getAttributes(\SensitiveParameter::class));
    }

    /**
     * @return list<list<string>>
     */
    public static function sensitiveParameters(): array
    {
        return [
            [ChannelStore::class, 'save', 'webhookUrl'],
            [WebhookUrlValidator::class, 'normalize', 'url'],
            [WebhookUrlCipher::class, 'encrypt', 'url'],
            [WebhookUrlCipher::class, '__construct', 'appSecret'],
        ];
    }
}
