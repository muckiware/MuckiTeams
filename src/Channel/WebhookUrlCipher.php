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
namespace MuckiTeamsPlugin\Channel;

use MuckiTeamsPlugin\Exception\WebhookUrlUnreadableException;

/**
 * Encrypts webhook URLs with a key derived from APP_SECRET.
 * A changed APP_SECRET makes the stored URLs unreadable; they have to be entered again.
 */
final class WebhookUrlCipher
{
    /**
     * Version prefix, allows another method later without losing stored values.
     */
    private const CIPHER_PREFIX = 'v1:';

    /**
     * Separates this key from other uses of the same secret.
     */
    private const KEY_CONTEXT = 'MuckiTeamsPlugin:webhook-url:v1';

    public function __construct(
        #[\SensitiveParameter]
        private readonly string $appSecret
    )
    {}

    /**
     * @throws \RuntimeException If APP_SECRET is empty
     */
    public function encrypt(#[\SensitiveParameter] string $url): string
    {
        $this->assertSecret();

        $key = $this->getKey();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipherText = sodium_crypto_secretbox($url, $nonce, $key);

        sodium_memzero($key);

        return self::CIPHER_PREFIX . base64_encode($nonce . $cipherText);
    }

    /**
     * @throws WebhookUrlUnreadableException
     */
    public function decrypt(string $stored): string
    {
        $raw = $this->decode($stored);
        if ($this->appSecret === '') {
            throw new WebhookUrlUnreadableException();
        }

        $key = $this->getKey();
        $url = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $key
        );

        sodium_memzero($key);

        if ($url === false) {
            throw new WebhookUrlUnreadableException();
        }

        return $url;
    }

    /**
     * Returns nonce and cipher text, long enough to be passed to sodium.
     *
     * @throws WebhookUrlUnreadableException
     */
    private function decode(string $stored): string
    {
        if (!str_starts_with($stored, self::CIPHER_PREFIX)) {
            throw new WebhookUrlUnreadableException();
        }

        $raw = base64_decode(substr($stored, strlen(self::CIPHER_PREFIX)), true);
        $minimumLength = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;
        if ($raw === false || strlen($raw) < $minimumLength) {
            throw new WebhookUrlUnreadableException();
        }

        return $raw;
    }

    /**
     * Without a secret the key would be derived from public constants only.
     * Checked on use, because the container is also built without APP_SECRET.
     */
    private function assertSecret(): void
    {
        if ($this->appSecret === '') {
            throw new \RuntimeException('APP_SECRET is empty, webhook URLs cannot be encrypted.');
        }
    }

    private function getKey(): string
    {
        return sodium_crypto_generichash(
            self::KEY_CONTEXT . $this->appSecret,
            '',
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES
        );
    }
}
