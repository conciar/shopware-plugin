<?php declare(strict_types=1);

namespace Conciar\Shopware\Controller;

use Conciar\Shopware\Catalogue\Links;
use Conciar\Shopware\Connection\Account;
use Conciar\Shopware\Connection\Api;
use Conciar\Shopware\Connection\ApiException;
use Conciar\Shopware\Connection\State;
use Conciar\Shopware\Order\OrderBook;
use Conciar\Shopware\Sync\Queue;
use Conciar\Shopware\Sync\Sync;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** What the Conciar page in the administration uses. For people who may manage plugins. */
#[Route(path: '/api/_action/conciar', defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID], '_acl' => ['system.plugin_maintain']])]
class AdminController
{
    public function __construct(
        private readonly Account $account,
        private readonly State $state,
        private readonly Api $api,
        private readonly Links $links,
        private readonly OrderBook $orders,
        private readonly Sync $sync,
        private readonly Queue $queue,
        private readonly Connection $db,
    ) {
    }

    #[Route(path: '/status', name: 'api.action.conciar.status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        $account = $this->account->get();
        if (!$account) {
            return new JsonResponse(['connected' => false]);
        }

        return new JsonResponse([
            'connected' => true,
            'account' => $account,
            'settings' => $this->account->settings(),
            'problem' => $this->state->get(Api::PROBLEM),
            'products' => [
                'linked' => $this->links->count(),
                'running' => $this->sync->running(),
                'problems' => $this->state->get('product_problems') ?? [],
            ],
            'orders' => $this->orders->summary(),
            'last_sync' => $this->state->get('last_sync'),
            'sales_channels' => $this->db->fetchAllAssociative(
                'SELECT LOWER(HEX(c.id)) AS id, (SELECT t.name FROM sales_channel_translation t WHERE t.sales_channel_id = c.id ORDER BY t.language_id = ? DESC LIMIT 1) AS name
                 FROM sales_channel c WHERE c.type_id IN (?, ?) ORDER BY name',
                [Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM), Uuid::fromHexToBytes(Defaults::SALES_CHANNEL_TYPE_STOREFRONT), Uuid::fromHexToBytes(Defaults::SALES_CHANNEL_TYPE_API)],
            ),
            'categories' => $this->db->fetchAllAssociative(
                "SELECT LOWER(HEX(c.id)) AS id, CONCAT(REPEAT('– ', c.level - 1), COALESCE(t.name, '?')) AS name
                 FROM category c LEFT JOIN category_translation t ON t.category_id = c.id AND t.category_version_id = c.version_id AND t.language_id = ?
                 WHERE c.version_id = ? AND c.level <= 3 AND c.type = 'page' ORDER BY CONCAT(IFNULL(c.path, '|'), LOWER(HEX(c.id))) LIMIT 500",
                [Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM), Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ),
        ]);
    }

    #[Route(path: '/connect', name: 'api.action.conciar.connect', methods: ['POST'])]
    public function connect(Request $request, Context $context): JsonResponse
    {
        return $this->answer(fn () => ['url' => $this->account->connect($request->getSchemeAndHttpHost() . $request->getBasePath(), self::user($context))]);
    }

    #[Route(path: '/finish', name: 'api.action.conciar.finish', methods: ['POST'])]
    public function finish(Request $request, Context $context): JsonResponse
    {
        return $this->answer(function () use ($request, $context) {
            $this->account->finish((string) $request->request->get('code'), (string) $request->request->get('state'), self::user($context));
            $this->queue->soon(Queue::CHANGES);
            $this->sync->startProducts(); // Connected before: carry on with the same settings.
        });
    }

    #[Route(path: '/disconnect', name: 'api.action.conciar.disconnect', methods: ['POST'])]
    public function disconnect(): JsonResponse
    {
        return $this->answer(fn () => ['told' => $this->account->disconnect()]);
    }

    #[Route(path: '/settings', name: 'api.action.conciar.settings', methods: ['POST'])]
    public function settings(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $data = $request->request;
            $owner = (string) $data->get('owner');
            $channels = array_values(array_filter($data->all('channels'), static fn ($id) => \is_string($id) && Uuid::isValid($id)));
            $category = (string) $data->get('category');
            $before = $this->account->settings();
            $this->account->saveSettings([
                'owner' => \in_array($owner, Account::OWNERS, true) ? $owner : '',
                'orders' => $data->getBoolean('orders'),
                'vouchers' => $data->getBoolean('vouchers'),
                'channels' => $channels,
                'category' => Uuid::isValid($category) ? $category : null,
            ]);
            $this->state->set('account', $this->api->post('connection', [
                'sales_channel_id' => (int) $data->get('sales_channel_id') ?: null,
                'shipping_method_id' => (int) $data->get('shipping_method_id') ?: null,
            ]));

            if ($before['owner'] !== $owner) {
                // Everything again, for the other direction, and all stock counts.
                $this->db->executeStatement('UPDATE conciar_link SET hash = NULL');
                $this->state->forget('stock_cursor');
            }
            $this->sync->startProducts();
            $this->queue->soon(Queue::CHANGES);
        });
    }

    #[Route(path: '/sync', name: 'api.action.conciar.sync', methods: ['POST'])]
    public function sync(): JsonResponse
    {
        return $this->answer(function () {
            $this->account->refresh();
            $this->orders->retry();
            $this->sync->exchange();
            $this->sync->startProducts();
        });
    }

    private function answer(callable $action): JsonResponse
    {
        try {
            return new JsonResponse($action() ?? ['ok' => true]);
        } catch (ApiException $e) {
            // Never 401 or 403: the administration would take that as its own sign-in.
            return new JsonResponse(['message' => $e->getMessage(), 'code' => $e->reason], $e->refused() ? 422 : 502);
        }
    }

    private static function user(Context $context): string
    {
        $source = $context->getSource();

        return $source instanceof AdminApiSource ? (string) ($source->getUserId() ?? $source->getIntegrationId()) : '';
    }
}
