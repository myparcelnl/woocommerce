<?php
/** @noinspection StaticClosureCanBeUsedInspection */

declare(strict_types=1);

namespace MyParcelNL\WooCommerce\Hooks;

use MyParcelNL\Pdk\Facade\Pdk;
use MyParcelNL\Pdk\Settings\Model\OrderSettings;
use MyParcelNL\Pdk\Shipment\Model\DeliveryOptions;
use MyParcelNL\Pdk\Shipment\Model\RetailLocation;
use MyParcelNL\Pdk\Shipment\Model\Shipment;
use MyParcelNL\Pdk\Tests\Bootstrap\TestBootstrapper;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\ShipmentDefsDeliveryOptionsDeliveryNameV2;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\ShipmentParametersCarrierName;
use MyParcelNL\WooCommerce\Tests\Mock\MockWpActions;
use MyParcelNL\WooCommerce\Tests\Uses\UsesMockWcPdkInstance;
use WC_Order;
use WC_Order_Factory;
use WC_Order_Item_Product;
use WC_Product;
use function MyParcelNL\Pdk\Tests\factory;
use function MyParcelNL\Pdk\Tests\usesShared;
use function MyParcelNL\WooCommerce\Tests\wpFactory;
use function Spatie\Snapshots\assertMatchesHtmlSnapshot;

usesShared(new UsesMockWcPdkInstance());

beforeEach(function () {
    TestBootstrapper::hasAccount();
});

it('renders order details in account', function (WC_Order_Factory $factory) {
    factory(OrderSettings::class)
        ->withTrackTraceInAccount(true)
        ->withTrackTraceInEmail(true)
        ->store();

    /** @var TrackTraceHooks $class */
    $class = Pdk::get(TrackTraceHooks::class);

    $order     = $factory->make();
    $orderData = $order->get_meta(Pdk::get('metaKeyOrderData')) ?: [];

    // An order without a chosen carrier renders nothing, so give the orders without delivery options a carrier.
    $orderData['deliveryOptions'] = $orderData['deliveryOptions'] ?? ['carrier' => ShipmentParametersCarrierName::POSTNL];
    $order->update_meta_data(Pdk::get('metaKeyOrderData'), $orderData);

    ob_start();
    $class->renderTrackTraceInAccountOrderDetails($order);
    assertMatchesHtmlSnapshot(ob_get_clean());
})->with('orders');

it('only renders order details in account for orders with a product that needs shipping', function (array $needsShipping, bool $renders) {
    factory(OrderSettings::class)
        ->withTrackTraceInAccount(true)
        ->store();

    $order = wpFactory(WC_Order::class)
        ->withMeta([Pdk::get('metaKeyOrderData') => ['deliveryOptions' => ['carrier' => ShipmentParametersCarrierName::POSTNL]]])
        ->make();
    $order->set_items(array_map(function (bool $physical) {
        return wpFactory(WC_Order_Item_Product::class)
            ->withProduct(wpFactory(WC_Product::class)->withNeedsShipping($physical))
            ->make();
    }, $needsShipping));

    /** @var TrackTraceHooks $class */
    $class = Pdk::get(TrackTraceHooks::class);

    ob_start();
    $class->renderTrackTraceInAccountOrderDetails($order);
    expect(ob_get_clean() !== '')->toBe($renders);
})->with([
    'virtual only' => [[false, false], false],
    'physical'     => [[true], true],
    'mixed'        => [[false, true], true],
]);

const PICKUP_LOCATION_HTML = 'Phone House Aalsmeer<br/>Zijdstraat 38<br/>1431ED AALSMEER';

function orderWithDeliveryType(string $deliveryType, array $shipments = []): WC_Order
{
    $deliveryOptions = factory(DeliveryOptions::class)
        ->withCarrier(ShipmentParametersCarrierName::POSTNL)
        ->withDeliveryType($deliveryType);

    if ('pickup' === $deliveryType) {
        $deliveryOptions->withPickupLocation(factory(RetailLocation::class));
    }

    return wpFactory(WC_Order::class)
        ->withMeta([
            Pdk::get('metaKeyOrderData')      => ['deliveryOptions' => $deliveryOptions->make()->toStorableArray()],
            Pdk::get('metaKeyOrderShipments') => $shipments,
        ])
        ->store();
}

function renderHook(string $method, ...$args): string
{
    ob_start();
    Pdk::get(TrackTraceHooks::class)->{$method}(...$args);

    return (string) ob_get_clean();
}

it('registers the pickup location in emails after the customer details', function () {
    Pdk::get(TrackTraceHooks::class)->apply();

    $actions = MockWpActions::get('woocommerce_email_customer_details');

    expect($actions)
        ->toHaveCount(1)
        ->and($actions[0]['priority'])
        ->toBe(19)
        ->and($actions[0]['acceptedArgs'])
        ->toBe(3);
});

it('renders the pickup location in order details, and the track and trace link only with the setting', function (bool $setting) {
    factory(OrderSettings::class)
        ->withTrackTraceInAccount($setting)
        ->store();

    $shipment = factory(Shipment::class)
        ->withBarcode('3SMYPA000000001')
        ->withLinkConsumerPortal('https://example.com/track-trace')
        ->make()
        ->toStorableArray();

    $output = renderHook(
        'renderTrackTraceInAccountOrderDetails',
        orderWithDeliveryType('pickup', [$shipment])
    );

    expect($output)->toContain(PICKUP_LOCATION_HTML)
        ->and(str_contains($output, 'https://example.com/track-trace'))
        ->toBe($setting);
})->with([
    'setting on'  => [true],
    'setting off' => [false],
]);

it('renders the pickup location in the html and plain text email', function (bool $plainText, string $expected) {
    $output = renderHook('renderPickupLocationInEmail', orderWithDeliveryType('pickup'), false, $plainText);

    expect($output)->toContain($expected);
})->with([
    'html'       => [false, PICKUP_LOCATION_HTML],
    'plain text' => [true, 'Phone House Aalsmeer, Zijdstraat 38, 1431ED AALSMEER'],
]);

it('renders no pickup location in the email for an order with home delivery', function (bool $plainText) {
    $order = orderWithDeliveryType(ShipmentDefsDeliveryOptionsDeliveryNameV2::STANDARD);

    expect(renderHook('renderPickupLocationInEmail', $order, false, $plainText))->toBe('');
})->with([
    'html'       => [false],
    'plain text' => [true],
]);

it('translates the carrier with the lowercase key that the translation files use', function () {
    expect(renderHook('renderTrackTraceInAccountOrderDetails', orderWithDeliveryType('pickup')))
        ->toContain('<td>carrier_postnl</td>');
});

it('renders nothing in order details when the order has no stored carrier and no track and trace link', function (bool $setting) {
    factory(OrderSettings::class)
        ->withTrackTraceInAccount($setting)
        ->store();

    $order = wpFactory(WC_Order::class)->store();

    expect(renderHook('renderTrackTraceInAccountOrderDetails', $order))->toBe('');
})->with([
    'setting on'  => [true],
    'setting off' => [false],
]);

it('renders no delivery options in order details when the stored carrier is not available', function () {
    $order = wpFactory(WC_Order::class)
        ->withMeta([Pdk::get('metaKeyOrderData') => ['deliveryOptions' => ['carrier' => 'NOT_A_CARRIER']]])
        ->store();

    expect(renderHook('renderTrackTraceInAccountOrderDetails', $order))->toBe('');
});

it('renders the track and trace link without delivery options when the order has no stored carrier', function () {
    factory(OrderSettings::class)
        ->withTrackTraceInAccount(true)
        ->store();

    $shipment = factory(Shipment::class)
        ->withBarcode('3SMYPA000000001')
        ->withLinkConsumerPortal('https://example.com/track-trace')
        ->make()
        ->toStorableArray();

    $order = wpFactory(WC_Order::class)
        ->withMeta([Pdk::get('metaKeyOrderShipments') => [$shipment]])
        ->store();

    expect(renderHook('renderTrackTraceInAccountOrderDetails', $order))
        ->toContain('https://example.com/track-trace')
        ->not->toContain('<table');
});
