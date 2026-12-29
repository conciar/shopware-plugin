<?php declare(strict_types=1);

namespace Conciar\Shopware\Connection;

use Conciar\Shopware\Catalogue\Links;
use Conciar\Shopware\Order\OrderBook;
use Conciar\Shopware\Stock\Corrections;
use Doctrine\DBAL\Connection;
use GuzzleHttp\RequestOptions;

/** The connection to one Conciar business: signing in, what Conciar said about it, and the merchant's choices. */
class Account
{
    /** Who decides about products: nobody (not synced), Conciar, or this shop. */
    public const OWNERS = ['', 'conciar', 'shopware'];

    private const DEFAULTS = ['owner' => '', 'orders' => true, 'vouchers' => true, 'channels' => [], 'category' => null];

    public function __construct(
        private readonly State $state,
        private readonly Vault $vault,
        private readonly Api $api,
        private readonly Links $links,
        private readonly OrderBook $orders,
        private readonly Corrections $corrections,
        private readonly Connection $db,
    ) {
    }

    /** @return array<string, mixed>|null what GET shopware/v1/connection answered last */
    public function get(): ?array
    {
        return $this->state->get('account');
    }

    public function connected(): bool
    {
        return $this->get() !== null;
    }

    public function has(string $feature): bool
    {
        return (bool) ($this->get()['features'][$feature] ?? false);
    }

    /** Whose products count, or '' when products and stock are not synced (now). */
    public function owner(): string
    {
        return $this->has('catalogue') ? $this->settings()['owner'] : '';
    }

    /** @return array{owner: string, orders: bool, vouchers: bool, channels: list<string>, category: ?string} */
    public function settings(): array
    {
        return ($this->state->get('settings') ?? []) + self::DEFAULTS;
    }

    public function saveSettings(array $settings): void
    {
        $this->state->set('settings', array_intersect_key($settings, self::DEFAULTS) + $this->settings());
    }

    /** Reads the account again: a merchant may have changed packages, or added a shipping method. */
    public function refresh(): array
    {
        $account = $this->api->get('connection');
        $this->state->set('account', $account);

        return $account;
    }

    // ---------------------------------------------------------------- signing in

    /** @return string the page of Conciar to send the merchant to */
    public function connect(string $shopUrl, string $adminUser): string
    {
        $redirect = $shopUrl . '/api/conciar/callback';
        $shop = $this->api->request('POST', '/shopware/v1/register', [RequestOptions::JSON => ['site_url' => $shopUrl, 'redirect_uri' => $redirect]]);
        $login = [
            'state' => self::random(),
            'verifier' => self::random(),
            'client_id' => $shop['client_id'],
            'redirect_uri' => $redirect,
            'user' => $adminUser,
            'until' => time() + 1800,
        ];
        $this->state->set('login', $this->vault->seal($login));

        return $this->api->url . '/oauth/authorize?' . http_build_query([
            'client_id' => $shop['client_id'],
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'shopware',
            'state' => $login['state'],
            'code_challenge' => self::base64url(hash('sha256', $login['verifier'], true)),
            'code_challenge_method' => 'S256',
            'prompt' => 'consent',
        ]);
    }

    /** The merchant came back. Only the admin who started the sign-in can finish it. */
    public function finish(string $code, string $state, string $adminUser): void
    {
        $login = $this->vault->open($this->state->get('login'));
        if (!$login || $state === '' || !hash_equals($login['state'], $state) || $login['user'] !== $adminUser || $login['until'] < time()) {
            throw new ApiException('Your sign-in took too long or was started somewhere else. Try again.', 422, 'login_expired');
        }
        $this->state->forget('login');
        if ($code === '') {
            throw new ApiException('You did not connect Conciar. Nothing was changed.', 422, 'login_cancelled');
        }

        $answer = $this->api->request('POST', '/oauth/token', [RequestOptions::JSON => [
            'grant_type' => 'authorization_code',
            'client_id' => $login['client_id'],
            'redirect_uri' => $login['redirect_uri'],
            'code_verifier' => $login['verifier'],
            'code' => $code,
        ]]);
        $this->api->store($answer, $login['client_id']);
        $account = $this->refresh();

        $guid = $account['organization']['guid'];
        $before = $this->state->get('last_guid');
        if ($before && $before !== $guid) {
            // Another business: what was linked belongs to the previous one.
            $this->links->clear();
            $this->orders->clear();
            $this->corrections->clear();
            $this->state->forget('settings', 'connected_at');
        }
        $this->state->set('last_guid', $guid);
        $this->state->set('connected_at', $this->state->get('connected_at') ?? time());
        $this->state->forget('stock_cursor', Api::PROBLEM);
        $this->orders->adopt((int) $this->state->get('connected_at'));
    }

    /**
     * Ends the connection. Product links and the moment of the first connection stay: orders placed
     * while disconnected lowered the shop's stock, so connecting again sends them.
     *
     * @return bool false when Conciar could not be told
     */
    public function disconnect(): bool
    {
        $told = true;
        try {
            $this->api->delete('connection');
        } catch (ApiException $e) {
            $told = \in_array($e->status, [401, 403], true);
        }
        $this->vault->clear();
        $this->state->forget('account', 'stock_cursor', Api::PROBLEM);
        $this->db->executeStatement('DELETE FROM conciar_change');

        return $told;
    }

    private static function random(): string
    {
        return self::base64url(random_bytes(48));
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
