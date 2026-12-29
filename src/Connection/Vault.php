<?php declare(strict_types=1);

namespace Conciar\Shopware\Connection;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Conciar's tokens, encrypted with a key from APP_SECRET: a copy of the database alone is not enough to use them. */
class Vault
{
    private const NAME = 'tokens';

    public function __construct(
        private readonly State $state,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
    ) {
    }

    /** @param array{client_id: string, access: string, refresh: string, expires: int} $tokens */
    public function save(array $tokens): void
    {
        $this->state->set(self::NAME, $this->seal($tokens));
    }

    /** @return array{client_id: string, access: string, refresh: string, expires: int}|null null too when APP_SECRET was changed */
    public function read(): ?array
    {
        return $this->open($this->state->get(self::NAME));
    }

    public function clear(): void
    {
        $this->state->forget(self::NAME);
    }

    public function seal(array $data): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox(json_encode($data, \JSON_THROW_ON_ERROR), $nonce, $this->key()));
    }

    public function open(mixed $sealed): ?array
    {
        $raw = \is_string($sealed) ? base64_decode($sealed, true) : false;
        if (!$raw || \strlen($raw) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key(),
        );
        $data = $plain === false ? null : json_decode($plain, true);

        return \is_array($data) ? $data : null;
    }

    private function key(): string
    {
        return sodium_crypto_generichash($this->secret . 'conciar', '', \SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
