<?php

declare(strict_types=1);

namespace MyParcelNL\WooCommerce\Pdk\Hooks;

use MyParcelNL\Pdk\App\Order\Contract\PdkOrderRepositoryInterface;
use MyParcelNL\Pdk\Base\PdkBootstrapper;
use MyParcelNL\Pdk\Facade\Logger;
use MyParcelNL\Pdk\Facade\Pdk;
use MyParcelNL\Pdk\Shipment\Model\DeliveryOptions;
use MyParcelNL\WooCommerce\Facade\Filter;
use MyParcelNL\WooCommerce\Hooks\Contract\WordPressHooksInterface;
use Throwable;
use WC_Order;

/**
 * Hooks into the checkout process when an order is placed.
 */
final class PdkCheckoutPlaceOrderHooks implements WordPressHooksInterface
{
    /**
     * @var PdkOrderRepositoryInterface
     */
    private $repository;

    /**
     * @param  PdkOrderRepositoryInterface $repository
     */
    public function __construct(PdkOrderRepositoryInterface $repository)
    {
        $this->repository = $repository;
    }

    public function apply(): void
    {
        add_action('woocommerce_checkout_order_processed', [$this, 'saveDeliveryOptions'], 10, 3);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [$this, 'saveBlocksDeliveryOptions'], 10, 2);
    }

    /**
     * Saves the delivery options to the new PDK order.
     *
     * @param  WC_Order         $wcOrder
     * @param  \WP_REST_Request $request Carries the raw checkout body with the selection.
     *
     * @return void
     */
    public function saveBlocksDeliveryOptions(WC_Order $wcOrder, $request): void
    {
        $namespace = PdkBootstrapper::PLUGIN_NAMESPACE;

        try {
            $body = $request->get_body();

            if (! is_string($body) || '' === $body) {
                return;
            }

            // WordPress slashes $_POST but not the raw body, so stripping slashes here would destroy
            // the JSON escapes and silently lose the selection.
            $postData            = json_decode($body, true);
            $deliveryOptionsData = is_array($postData)
                ? ($postData['extensions']["$namespace-delivery-options"] ?? null)
                : null;

            // The Store API also fires this hook for a PUT or PATCH of the checkout. Without delivery options,
            // only a POST has something to save: it places the order, and the filter can then set them.
            if (empty($deliveryOptionsData) && 'POST' !== $request->get_method()) {
                return;
            }

            $deliveryOptionsData = $this->filterDeliveryOptions($deliveryOptionsData, $wcOrder);

            if (empty($deliveryOptionsData)) {
                return;
            }

            $deliveryOptions = new DeliveryOptions($deliveryOptionsData);

            $pdkOrder = $this->repository->get($wcOrder);

            $pdkOrder->deliveryOptions = $deliveryOptions;

            $this->repository->update($pdkOrder);
        } catch (Throwable $e) {
            Logger::error(
                'Error saving pdk order data during checkout.',
                [
                    'exception'       => $e,
                    'deliveryOptions' => $deliveryOptionsData ?? null,
                ]
            );
        }
    }

    /**
     * Saves the delivery options to the new PDK order.
     *
     * @param  mixed    $orderId
     * @param  mixed    $wcPost
     * @param  WC_Order $wcOrder
     *
     * @return void
     */
    public function saveDeliveryOptions($orderId, $wcPost, WC_Order $wcOrder): void
    {
        try {
            $post                = wp_unslash(filter_input_array(INPUT_POST));
            $deliveryOptionsData = $post[Pdk::get('checkoutHiddenInputName')] ?? null;
            $checkoutData        = empty($deliveryOptionsData)
                ? null
                : json_decode(stripslashes($deliveryOptionsData), true);
            $filteredData        = $this->filterDeliveryOptions($checkoutData, $wcOrder);

            // The classic checkout sends "null" when the customer made no selection. Keep saving the defaults then.
            $sentWithoutSelection = ! empty($deliveryOptionsData) && empty($checkoutData);

            if (empty($filteredData) && ! $sentWithoutSelection) {
                return;
            }

            $deliveryOptions = new DeliveryOptions($filteredData);

            $pdkOrder = $this->repository->get($wcOrder);

            $pdkOrder->deliveryOptions = $deliveryOptions;

            $this->repository->update($pdkOrder);
        } catch (Throwable $e) {
            Logger::error(
                'Error saving pdk order data during checkout.',
                [
                    'exception'       => $e,
                    'deliveryOptions' => $deliveryOptionsData ?? null,
                ]
            );
        }
    }

    /**
     * Lets code of third parties change the delivery options from the checkout, before they are saved to the order.
     *
     * @param  null|array $deliveryOptionsData Null when the checkout sent no delivery options.
     */
    private function filterDeliveryOptions(?array $deliveryOptionsData, WC_Order $wcOrder): array
    {
        $deliveryOptionsData = $deliveryOptionsData ?? [];
        $filtered            = Filter::apply('placeOrderDeliveryOptions', $deliveryOptionsData, $wcOrder);

        if (! is_array($filtered)) {
            Logger::warning(
                'The placeOrderDeliveryOptions filter did not return an array, using the unfiltered delivery options.',
                ['type' => gettype($filtered)]
            );

            return $deliveryOptionsData;
        }

        return $filtered;
    }
}
