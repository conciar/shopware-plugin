<?php declare(strict_types=1);

namespace Conciar\Shopware\Order;

use Conciar\Shopware\Connection\Account;
use Conciar\Shopware\Connection\Api;
use Conciar\Shopware\Connection\ApiException;
use Conciar\Shopware\Connection\State;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Orders shipped from Conciar: puts the tracking code on the delivery here and marks it shipped. The
 * mail to the customer is Shopware's own, sent by its flow for shipped orders.
 */
class Shipments
{
    public function __construct(
        private readonly Connection $db,
        private readonly Api $api,
        private readonly Account $account,
        private readonly State $state,
        private readonly OrderBook $orders,
        private readonly StateMachineRegistry $stateMachine,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'order_delivery.repository')] private readonly EntityRepository $deliveries,
    ) {
    }

    /** @throws ApiException */
    public function pull(): void
    {
        if (!$this->account->has('shipments') || !$this->account->settings()['orders']) {
            return;
        }
        for ($page = 0; $page < 50; ++$page) {
            $answer = $this->api->get('shipments', ['after' => (int) $this->state->get('shipment_cursor')]);
            foreach ($answer['shipments'] as $shipment) {
                try {
                    $this->apply($shipment);
                } catch (\Throwable $e) {
                    $this->logger->error("Shipment {$shipment['id']} from Conciar could not be saved: " . $e->getMessage(), ['exception' => $e]);
                }
            }
            $this->state->set('shipment_cursor', $answer['next']);
            if (!$answer['more']) {
                return;
            }
        }
    }

    private function apply(array $shipment): void
    {
        $orderId = $shipment['order_external_id'];
        $known = Uuid::isValid($orderId) ? $this->orders->shipments($orderId) : null;
        if ($known === null || \in_array($shipment['id'], $known, true)) {
            return; // Conciar repeats the last minutes, so nothing is missed.
        }

        // A shipping discount is a delivery too, with a negative price.
        $delivery = $this->db->fetchAssociative(
            "SELECT LOWER(HEX(d.id)) AS id, d.tracking_codes, d.custom_fields, s.technical_name AS state FROM order_delivery d INNER JOIN state_machine_state s ON s.id = d.state_id
             WHERE d.order_id = ? AND d.version_id = ? ORDER BY CAST(JSON_EXTRACT(d.shipping_costs, '$.totalPrice') AS DECIMAL(20,4)) >= 0 DESC, d.created_at LIMIT 1",
            [Uuid::fromHexToBytes($orderId), Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );
        if ($delivery) {
            $context = Context::createDefaultContext();
            if ($code = $shipment['tracking_number']) {
                $codes = json_decode((string) $delivery['tracking_codes'], true) ?: [];
                $fields = json_decode((string) $delivery['custom_fields'], true) ?: [];
                $this->deliveries->update([[
                    'id' => $delivery['id'],
                    'trackingCodes' => array_values(array_unique([...$codes, $code])),
                    // Shopware makes tracking links per shipping method; this is the one Conciar has.
                    'customFields' => ['conciar_tracking_urls' => array_filter([$code => $shipment['tracking_url']] + ($fields['conciar_tracking_urls'] ?? []))],
                ]], $context);
            }
            $action = $shipment['complete'] ? 'ship' : 'ship_partially';
            if (\in_array($delivery['state'], $shipment['complete'] ? ['open', 'shipped_partially'] : ['open'], true)) {
                $this->stateMachine->transition(new Transition('order_delivery', $delivery['id'], $action, 'stateId'), $context);
            }
        }
        $this->orders->saveShipments($orderId, [...$known, $shipment['id']]);
    }
}
