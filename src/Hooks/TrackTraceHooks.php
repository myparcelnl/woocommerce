<?php

declare(strict_types=1);

namespace MyParcelNL\WooCommerce\Hooks;

use Exception;
use MyParcelNL\Pdk\App\Order\Contract\PdkOrderRepositoryInterface;
use MyParcelNL\Pdk\App\Order\Model\PdkOrder;
use MyParcelNL\Pdk\Facade\Language;
use MyParcelNL\Pdk\Facade\Logger;
use MyParcelNL\Pdk\Facade\Pdk;
use MyParcelNL\Pdk\Facade\Settings;
use MyParcelNL\Pdk\Settings\Model\OrderSettings;
use MyParcelNL\Pdk\Shipment\Model\DeliveryOptions;
use MyParcelNL\Pdk\Shipment\Model\RetailLocation;
use MyParcelNL\Pdk\Shipment\Model\Shipment;
use MyParcelNL\WooCommerce\Facade\Filter;
use MyParcelNL\WooCommerce\Facade\WordPress;
use MyParcelNL\WooCommerce\Hooks\Contract\WordPressHooksInterface;
use Throwable;
use WC_Order;

final class TrackTraceHooks implements WordPressHooksInterface
{
    /**
     * @var \MyParcelNL\Pdk\App\Order\Contract\PdkOrderRepositoryInterface
     */
    private $orderRepository;

    /**
     * @param  \MyParcelNL\Pdk\App\Order\Contract\PdkOrderRepositoryInterface $pdkOrderRepository
     */
    public function __construct(PdkOrderRepositoryInterface $pdkOrderRepository)
    {
        $this->orderRepository = $pdkOrderRepository;
    }

    /**
     * @return void
     */
    public function apply(): void
    {
        add_action(
            'woocommerce_email_before_order_table',
            [$this, 'renderTrackTraceInEmail'],
            Filter::apply('trackTraceInEmailPriority')
        );

        add_action(
            'woocommerce_email_customer_details',
            [$this, 'renderPickupLocationInEmail'],
            Filter::apply('pickupLocationInEmailPriority'),
            3
        );

        add_action(
            'woocommerce_after_order_details',
            [$this, 'renderTrackTraceInAccountOrderDetails'],
            Filter::apply('trackTraceInOrderDetailsPriority')
        );

        add_filter(
            'woocommerce_my_account_my_orders_actions',
            [$this, 'registerTrackTraceActions'],
            Filter::apply('trackTraceInMyAccountPriority'),
            2
        );
    }

    /**
     * @param  \WC_Order $wcOrder
     *
     * @return \MyParcelNL\Pdk\App\Order\Model\PdkOrder
     */
    public function getPdkOrder(WC_Order $wcOrder): PdkOrder
    {
        return $this->orderRepository->get($wcOrder);
    }

    /**
     * @param  array    $actions
     * @param  WC_Order $wcOrder
     *
     * @return array
     * @throws Exception
     */
    public function registerTrackTraceActions(array $actions, WC_Order $wcOrder): array
    {
        if (! $this->shouldRender(OrderSettings::TRACK_TRACE_IN_ACCOUNT, $wcOrder)) {
            return $actions;
        }

        $lastShipment = $this->getLastShipmentWithTrackTrace($wcOrder);
        $appInfo      = Pdk::getAppInfo();

        if ($lastShipment) {
            $actions["{$appInfo->name}_track_trace"] = [
                'url'  => $lastShipment->linkConsumerPortal,
                'name' => Filter::apply('trackTraceLabel', Language::translate('track_trace'), $lastShipment),
            ];
        }

        return $actions;
    }

    /**
     * @param  \WC_Order $order
     *
     * @return void
     */
    public function renderTrackTraceInAccountOrderDetails(WC_Order $order): void
    {
        $pdkOrder = $this->getPdkOrder($order);

        if (! $pdkOrder->isDeliverable()) {
            return;
        }

        $rows           = $this->createDeliveryOptionsRows($pdkOrder->deliveryOptions);
        $showTrackTrace = Settings::get(OrderSettings::TRACK_TRACE_IN_ACCOUNT, OrderSettings::ID);

        if (! $rows && ! $showTrackTrace) {
            return;
        }

        ob_start();

        if ($rows) {
            printf('<h2>%s</h2>', Language::translate('delivery_options'));

            WordPress::renderTable($rows);
        }

        // The setting covers the track and trace link only: the delivery options show without it.
        if ($showTrackTrace) {
            $this->renderTrackTraceLink($order, 'trackTraceInOrderDetailsText');
        }

        printf('<section class="%s-delivery-options">%s</section>', Pdk::getAppInfo()->name, ob_get_clean());
    }

    /**
     * Render the pickup location that the consumer chose in the checkout in an order email.
     *
     * @param  \WC_Order $order
     * @param  bool      $sentToAdmin Unused, WooCommerce passes it before $plainText.
     * @param  bool      $plainText
     *
     * @return void
     */
    public function renderPickupLocationInEmail(WC_Order $order, bool $sentToAdmin = false, bool $plainText = false): void
    {
        $deliveryOptions = $this->getPdkOrder($order)->deliveryOptions;

        if (! $deliveryOptions->isPickup()) {
            return;
        }

        $heading = Language::translate('delivery_options');

        if ($plainText) {
            printf("\n%s\n%s: %s\n", $heading, ...$this->createPickupLocationRow($deliveryOptions->pickupLocation, ', '));

            return;
        }

        printf('<h2>%s</h2>', $heading);

        WordPress::renderTable([$this->createPickupLocationRow($deliveryOptions->pickupLocation, '<br/>')]);
    }

    /**
     * @param  \WC_Order $wcOrder
     *
     * @return void
     */
    public function renderTrackTraceInEmail(WC_Order $wcOrder): void
    {
        if (! $this->shouldRender(OrderSettings::TRACK_TRACE_IN_EMAIL, $wcOrder)) {
            return;
        }

        $this->renderTrackTraceLink($wcOrder, 'trackTraceInEmailText');
    }

    /**
     * @param  string    $setting
     * @param  \WC_Order $wcOrder
     *
     * @return bool
     */
    protected function shouldRender(string $setting, WC_Order $wcOrder): bool
    {
        if (! Settings::get($setting, OrderSettings::ID)) {
            return false;
        }

        return $this->getPdkOrder($wcOrder)->isDeliverable();
    }

    /**
     * @param  \MyParcelNL\Pdk\Shipment\Model\Shipment $lastShipment
     *
     * @return string
     * @noinspection HtmlUnknownTarget
     */
    private function createTrackTraceLink(Shipment $lastShipment): string
    {
        return sprintf('<a href="%s">%s</a>', $lastShipment->linkConsumerPortal, $lastShipment->barcode);
    }

    /**
     * @param  \MyParcelNL\Pdk\Shipment\Model\DeliveryOptions $deliveryOptions
     *
     * @return string[][] The table rows, or none when the consumer chose no carrier or the carrier is not available.
     */
    private function createDeliveryOptionsRows(DeliveryOptions $deliveryOptions): array
    {
        // Read the stored value: the carrier accessor falls back to the default carrier of the shop.
        if (! ($deliveryOptions->getAttributes()[DeliveryOptions::CARRIER] ?? null)) {
            return [];
        }

        try {
            $carrier = $deliveryOptions->carrier->carrier;
        } catch (Throwable $exception) { // @phpstan-ignore catch.neverThrown (the carrier accessor throws for a carrier that is not available)
            Logger::error('Could not show the delivery options of an order', ['error' => $exception->getMessage()]);

            return [];
        }

        $rows = [
            [Language::translate('carrier'), Language::translate('carrier_' . strtolower($carrier))],
            [Language::translate('package_type'), Language::translate("package_type_$deliveryOptions->packageType")],
        ];

        $date = $deliveryOptions->getDateAsString();

        if ($date) {
            $rows[] = [Language::translate('delivery_moment'), $date];
        }

        if ($deliveryOptions->isPickup()) {
            $rows[] = $this->createPickupLocationRow($deliveryOptions->pickupLocation, '<br/>');
        }

        return $rows;
    }

    /**
     * @param  \MyParcelNL\Pdk\Shipment\Model\RetailLocation $pickupLocation
     * @param  string                                        $separator
     *
     * @return string[] The label and the formatted address of the pickup location.
     */
    private function createPickupLocationRow(RetailLocation $pickupLocation, string $separator): array
    {
        // get_formatted_address() escapes each value itself, so pass the raw checkout data.
        $address = WC()->countries->get_formatted_address(
            [
                'company'   => $pickupLocation->locationName,
                'address_1' => implode(
                    ' ',
                    array_filter([$pickupLocation->street, $pickupLocation->number, $pickupLocation->numberSuffix])
                ),
                'postcode'  => $pickupLocation->postalCode,
                'city'      => $pickupLocation->city,
                'country'   => $pickupLocation->cc,
            ],
            $separator
        );

        return [Language::translate('delivery_type_pickup'), $address];
    }

    /**
     * @param  \WC_Order $wcOrder
     *
     * @return null|\MyParcelNL\Pdk\Shipment\Model\Shipment
     */
    private function getLastShipmentWithTrackTrace(WC_Order $wcOrder): ?Shipment
    {
        return $this->getPdkOrder($wcOrder)
            ->shipments
            ->where('linkConsumerPortal', '!=', null)
            ->last();
    }

    /**
     * @param  \WC_Order $wcOrder
     * @param  string    $filter
     *
     * @return void
     */
    private function renderTrackTraceLink(WC_Order $wcOrder, string $filter): void
    {
        $lastShipment = $this->getLastShipmentWithTrackTrace($wcOrder);

        if (! $lastShipment) {
            return;
        }

        printf(
            '<p>%s %s</p>',
            Filter::apply($filter, Language::translate('track_trace_link'), $lastShipment),
            $this->createTrackTraceLink($lastShipment)
        );
    }
}
