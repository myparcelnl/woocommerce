<?php
/** @noinspection StaticClosureCanBeUsedInspection */

declare(strict_types=1);

namespace MyParcelNL\WooCommerce\Pdk\Hooks;

use MyParcelNL\Pdk\App\Order\Collection\PdkOrderCollection;
use MyParcelNL\Pdk\App\Order\Contract\PdkOrderRepositoryInterface;
use MyParcelNL\Pdk\Base\PdkBootstrapper;
use MyParcelNL\Pdk\Base\Support\Arr;
use MyParcelNL\Pdk\Facade\Logger;
use MyParcelNL\Pdk\Facade\Pdk;
use MyParcelNL\Pdk\Shipment\Model\DeliveryOptions;
use MyParcelNL\Pdk\Tests\Bootstrap\TestBootstrapper;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\RefCapabilitiesSharedCarrierV2;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\ShipmentParametersCarrierName;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\ShipmentResponsesDeliveryOptionsPackageTypeV2;
use MyParcelNL\WooCommerce\Contract\WpFilterServiceInterface;
use MyParcelNL\WooCommerce\Tests\Uses\UsesMockWcPdkInstance;
use TypeError;
use WC_Order;
use WP_REST_Request;
use function MyParcelNL\Pdk\Tests\mockPdkProperties;
use function MyParcelNL\Pdk\Tests\usesShared;
use function MyParcelNL\WooCommerce\Tests\wpFactory;

usesShared(new UsesMockWcPdkInstance());

/*
 * Shadow filter_input_array() within this namespace, so the classic checkout reads $_POST. The real
 * filter_input_array(INPUT_POST) reads the request body of the SAPI, which is empty under the CLI
 * test runner.
 */
if (! function_exists(__NAMESPACE__ . '\\filter_input_array')) {
    function filter_input_array($type, $options = null, $addEmpty = true)
    {
        if (INPUT_POST === $type) {
            return $_POST ?: null;
        }

        return \filter_input_array($type, $options, $addEmpty);
    }
}

beforeEach(function () {
    TestBootstrapper::hasAccount();
});

afterEach(function () {
    $_POST = [];
});

it('saves delivery options for the blocks checkout', function ($orderId, $deliveryOptions, $expectedCarrier) {
    $namespace = PdkBootstrapper::PLUGIN_NAMESPACE;
    $body      = json_encode([
        'extensions' => [
            "$namespace-delivery-options" => [
                'carrier'     => $deliveryOptions['carrier'],
                'packageType' => $deliveryOptions['packageType'],
            ],
        ],
    ]);

    // The Store API hook passes a WP_REST_Request; the selection is read from its raw body.
    $request = new class($body) {
        /** @var string */
        private $body;

        public function __construct(string $body)
        {
            $this->body = $body;
        }

        public function get_body(): string
        {
            return $this->body;
        }

        public function get_method(): string
        {
            return 'POST';
        }
    };

    $wcOrder            =
        wpFactory(WC_Order::class)
            ->withId($orderId)
            ->make();
    $checkoutHooksClass = Pdk::get(PdkCheckoutPlaceOrderHooks::class);

    $checkoutHooksClass->saveBlocksDeliveryOptions($wcOrder, $request);

    $orderRepository = Pdk::get(PdkOrderRepositoryInterface::class);
    $pdkOrder        = $orderRepository->get($wcOrder->get_id());

    expect($pdkOrder->getDeliveryOptions()->getCarrier()->carrier)
        ->toBe($expectedCarrier)
        ->and(
            $pdkOrder->getDeliveryOptions()
                ->getPackageTypeId()
        )
        ->toBe($deliveryOptions['packageType']);
})->with([
    'dhl order'    => [
        'orderId'         => 2,
        'deliveryOptions' => [
            'carrier'     => 'dhlforyou',
            'packageType' => 2,
        ],
        'expectedCarrier' => RefCapabilitiesSharedCarrierV2::DHL_FOR_YOU,
    ],
    'postnl order' => [
        'orderId'         => 1,
        'deliveryOptions' => [
            'carrier'     => 'postnl',
            'packageType' => 1,
        ],
        'expectedCarrier' => RefCapabilitiesSharedCarrierV2::POSTNL,
    ],
]);

it('saves delivery options when the checkout body contains escaped characters', function () {
    $namespace = PdkBootstrapper::PLUGIN_NAMESPACE;

    /**
     * A quote anywhere in the checkout is sent as \" in the raw body. The raw body is not slashed by
     * WordPress, so stripping slashes from it breaks the JSON and silently loses the selection.
     */
    $body = json_encode([
        'customer_note' => 'Lever af bij de "achterdeur"',
        'extensions'    => [
            "$namespace-delivery-options" => [
                'carrier'     => 'dhlforyou',
                'packageType' => 1,
            ],
        ],
    ]);

    $request = new class($body) {
        /** @var string */
        private $body;

        public function __construct(string $body)
        {
            $this->body = $body;
        }

        public function get_body(): string
        {
            return $this->body;
        }

        public function get_method(): string
        {
            return 'POST';
        }
    };

    $wcOrder = wpFactory(WC_Order::class)
        ->withId(3)
        ->make();

    Pdk::get(PdkCheckoutPlaceOrderHooks::class)->saveBlocksDeliveryOptions($wcOrder, $request);

    $pdkOrder = Pdk::get(PdkOrderRepositoryInterface::class)->get($wcOrder->get_id());

    expect($pdkOrder->getDeliveryOptions()->getCarrier()->carrier)
        ->toBe(RefCapabilitiesSharedCarrierV2::DHL_FOR_YOU);
});

/**
 * Creates the request of the blocks checkout, which carries the delivery options in its raw body.
 *
 * @param  mixed  $deliveryOptions Null for a checkout that sends no delivery options.
 * @param  string $method          POST places the order, PUT and PATCH update the checkout.
 */
function createBlocksCheckoutRequest($deliveryOptions, string $method = 'POST'): WP_REST_Request
{
    $namespace = PdkBootstrapper::PLUGIN_NAMESPACE;
    $request   = new WP_REST_Request($method);

    $request->set_body(
        json_encode(['extensions' => null === $deliveryOptions ? [] : ["$namespace-delivery-options" => $deliveryOptions]])
    );

    return $request;
}

/**
 * Registers a callback on the place order filter that sets the package type to mailbox.
 *
 * @param  null|WC_Order $filteredOrder Receives the order that the filter passes to the callback.
 */
function setMailboxWithPlaceOrderFilter(?WC_Order &$filteredOrder = null): void
{
    add_filter(
        'mpwc_checkout_place_order_delivery_options',
        function (array $deliveryOptions, WC_Order $order) use (&$filteredOrder) {
            $filteredOrder                  = $order;
            $deliveryOptions['packageType'] = ShipmentResponsesDeliveryOptionsPackageTypeV2::MAILBOX;

            return $deliveryOptions;
        },
        10,
        2
    );
}

/**
 * Counts how often the plugin applies the place order filter. The mock add_filter() drops a callback
 * after one call, so a counter in the callback does not see a second call.
 *
 * @param  null|int $calls Receives the number of calls.
 */
function countPlaceOrderFilterCalls(?int &$calls): void
{
    $calls = 0;

    mockPdkProperties([
        WpFilterServiceInterface::class => new class(Pdk::get(WpFilterServiceInterface::class), $calls) implements
            WpFilterServiceInterface {
            /** @var int */
            private $calls;

            /** @var WpFilterServiceInterface */
            private $service;

            public function __construct(WpFilterServiceInterface $service, int &$calls)
            {
                $this->service = $service;
                $this->calls   = &$calls;
            }

            public function apply(string $name, $value, ...$args)
            {
                if ('placeOrderDeliveryOptions' === $name) {
                    $this->calls++;
                }

                return $this->service->apply($name, $value, ...$args);
            }
        },
    ]);
}

it('saves the delivery options that a filter changes when an order is placed', function (callable $placeOrder) {
    $wcOrder = wpFactory(WC_Order::class)
        ->withId(4)
        ->make();

    setMailboxWithPlaceOrderFilter($filteredOrder);

    $placeOrder($wcOrder, [
        'carrier'     => ShipmentParametersCarrierName::POSTNL,
        'packageType' => DeliveryOptions::DEFAULT_PACKAGE_TYPE_NAME,
    ]);

    $deliveryOptions = Pdk::get(PdkOrderRepositoryInterface::class)
        ->get($wcOrder->get_id())
        ->getDeliveryOptions();

    expect($filteredOrder)
        ->toBe($wcOrder)
        ->and($deliveryOptions->packageType)
        ->toBe(ShipmentResponsesDeliveryOptionsPackageTypeV2::MAILBOX)
        ->and($deliveryOptions->getCarrier()->carrier)
        ->toBe(RefCapabilitiesSharedCarrierV2::POSTNL);
})->with('checkouts');

it('saves the delivery options from a filter when the checkout sends none', function (callable $placeOrder) {
    $wcOrder = wpFactory(WC_Order::class)
        ->withId(5)
        ->make();

    setMailboxWithPlaceOrderFilter();

    $placeOrder($wcOrder, null);

    $pdkOrder = Pdk::get(PdkOrderRepositoryInterface::class)->get($wcOrder->get_id());

    expect($pdkOrder->getDeliveryOptions()->packageType)
        ->toBe(ShipmentResponsesDeliveryOptionsPackageTypeV2::MAILBOX);
})->with('checkouts');

it('saves the delivery options from the checkout when the filter does not return an array', function (
    callable $placeOrder
) {
    $wcOrder = wpFactory(WC_Order::class)
        ->withId(7)
        ->make();

    // The mock apply_filters replaces null with the input value, so return another non-array.
    add_filter('mpwc_checkout_place_order_delivery_options', function () {
        return false;
    });

    $placeOrder($wcOrder, [
        'carrier'     => ShipmentParametersCarrierName::POSTNL,
        'packageType' => ShipmentResponsesDeliveryOptionsPackageTypeV2::MAILBOX,
    ]);

    $pdkOrder = Pdk::get(PdkOrderRepositoryInterface::class)->get($wcOrder->get_id());

    expect($pdkOrder->getDeliveryOptions()->packageType)
        ->toBe(ShipmentResponsesDeliveryOptionsPackageTypeV2::MAILBOX)
        ->and(Arr::last(Logger::getLogs()))
        ->toEqual([
            'level'   => 'warning',
            'message' => '[PDK]: The placeOrderDeliveryOptions filter did not return an array, using the unfiltered delivery options.',
            'context' => ['type' => 'boolean'],
        ]);
})->with('checkouts');

it('saves no delivery options when the filter returns an empty array', function (callable $placeOrder) {
    $wcOrder = wpFactory(WC_Order::class)
        ->withId(9)
        ->make();

    add_filter('mpwc_checkout_place_order_delivery_options', function () {
        return [];
    });

    $placeOrder($wcOrder, [
        'carrier'     => ShipmentParametersCarrierName::POSTNL,
        'packageType' => ShipmentResponsesDeliveryOptionsPackageTypeV2::MAILBOX,
    ]);

    expect(wc_get_order($wcOrder->get_id())->get_meta(Pdk::get('metaKeyOrderData')))->toBeEmpty();
})->with('checkouts');

it('saves the order data when the classic checkout sends delivery options without a selection', function () {
    $wcOrder = wpFactory(WC_Order::class)
        ->withId(8)
        ->make();

    $_POST[Pdk::get('checkoutHiddenInputName')] = json_encode(null);

    Pdk::get(PdkCheckoutPlaceOrderHooks::class)->saveDeliveryOptions($wcOrder->get_id(), [], $wcOrder);

    expect(wc_get_order($wcOrder->get_id())->get_meta(Pdk::get('metaKeyOrderData')))->not->toBeEmpty();
});

it('applies the place order filter once when an order is placed', function (callable $placeOrder) {
    $wcOrder = wpFactory(WC_Order::class)
        ->withId(10)
        ->make();

    countPlaceOrderFilterCalls($calls);

    $placeOrder($wcOrder, [
        'carrier'     => ShipmentParametersCarrierName::POSTNL,
        'packageType' => DeliveryOptions::DEFAULT_PACKAGE_TYPE_NAME,
    ]);

    expect($calls)->toBe(1);
})->with('checkouts');

it('does not apply the place order filter when the blocks checkout updates an order', function (string $method) {
    $wcOrder = wpFactory(WC_Order::class)
        ->withId(11)
        ->make();
    $hooks   = Pdk::get(PdkCheckoutPlaceOrderHooks::class);

    $hooks->saveBlocksDeliveryOptions(
        $wcOrder,
        createBlocksCheckoutRequest([
            'carrier'     => ShipmentParametersCarrierName::POSTNL,
            'packageType' => DeliveryOptions::DEFAULT_PACKAGE_TYPE_NAME,
        ])
    );

    setMailboxWithPlaceOrderFilter();
    countPlaceOrderFilterCalls($calls);

    // An update of the checkout carries no delivery options.
    $hooks->saveBlocksDeliveryOptions($wcOrder, createBlocksCheckoutRequest(null, $method));

    $deliveryOptions = Pdk::get(PdkOrderRepositoryInterface::class)
        ->get($wcOrder->get_id())
        ->getDeliveryOptions();

    expect($calls)
        ->toBe(0)
        ->and($deliveryOptions->getCarrier()->carrier)
        ->toBe(RefCapabilitiesSharedCarrierV2::POSTNL)
        ->and($deliveryOptions->packageType)
        ->toBe(DeliveryOptions::DEFAULT_PACKAGE_TYPE_NAME);
})->with(['PUT', 'PATCH']);

it('applies the place order filter to delivery options that an update of the blocks checkout sends', function (
    string $method
) {
    $wcOrder = wpFactory(WC_Order::class)
        ->withId(15)
        ->make();

    setMailboxWithPlaceOrderFilter();

    Pdk::get(PdkCheckoutPlaceOrderHooks::class)
        ->saveBlocksDeliveryOptions(
            $wcOrder,
            createBlocksCheckoutRequest([
                'carrier'     => ShipmentParametersCarrierName::POSTNL,
                'packageType' => DeliveryOptions::DEFAULT_PACKAGE_TYPE_NAME,
            ], $method)
        );

    $pdkOrder = Pdk::get(PdkOrderRepositoryInterface::class)->get($wcOrder->get_id());

    expect($pdkOrder->getDeliveryOptions()->packageType)
        ->toBe(ShipmentResponsesDeliveryOptionsPackageTypeV2::MAILBOX);
})->with(['PUT', 'PATCH']);

it('logs an error and does not stop the checkout when a place order filter throws', function (callable $placeOrder) {
    $wcOrder = wpFactory(WC_Order::class)
        ->withId(12)
        ->make();

    // A TypeError is an Error, not an Exception: PHP throws it when a callback breaks its own type declarations.
    add_filter('mpwc_checkout_place_order_delivery_options', function () {
        throw new TypeError('Return value must be of the type array, null returned');
    });

    $placeOrder($wcOrder, [
        'carrier'     => ShipmentParametersCarrierName::POSTNL,
        'packageType' => DeliveryOptions::DEFAULT_PACKAGE_TYPE_NAME,
    ]);

    $log = Arr::last(Logger::getLogs());

    expect($log['level'])
        ->toBe('error')
        ->and($log['message'])
        ->toBe('[PDK]: Error saving pdk order data during checkout.')
        ->and($log['context']['exception'])
        ->toBeInstanceOf(TypeError::class);
})->with('checkouts');

it('logs an error and does not stop the checkout when the checkout sends delivery options that are not an array', function (
    callable $placeOrder
) {
    $wcOrder = wpFactory(WC_Order::class)
        ->withId(13)
        ->make();

    $placeOrder($wcOrder, 'not an array');

    $log = Arr::last(Logger::getLogs());

    expect($log['level'])
        ->toBe('error')
        ->and($log['message'])
        ->toBe('[PDK]: Error saving pdk order data during checkout.')
        ->and($log['context']['exception'])
        ->toBeInstanceOf(TypeError::class);
})->with('checkouts');

it('does not apply the place order filter when it reads an order', function () {
    $wcOrder = wpFactory(WC_Order::class)
        ->withId(6)
        ->make();

    $calls = 0;

    add_filter('mpwc_checkout_place_order_delivery_options', function (array $deliveryOptions) use (&$calls) {
        $calls++;

        return $deliveryOptions;
    });

    Pdk::get(PdkOrderRepositoryInterface::class)->get($wcOrder->get_id());

    expect($calls)->toBe(0);
});

it('keeps a package type that the admin changes after an order is placed', function (callable $placeOrder) {
    $wcOrder = wpFactory(WC_Order::class)
        ->withId(14)
        ->make();
    $repository = Pdk::get(PdkOrderRepositoryInterface::class);

    setMailboxWithPlaceOrderFilter();

    $placeOrder($wcOrder, [
        'carrier'     => ShipmentParametersCarrierName::POSTNL,
        'packageType' => DeliveryOptions::DEFAULT_PACKAGE_TYPE_NAME,
    ]);

    // The order admin saves a change through the update of the repository.
    $pdkOrder                               = $repository->get($wcOrder->get_id());
    $placedPackageType                      = $pdkOrder->deliveryOptions->packageType;
    $pdkOrder->deliveryOptions->packageType = ShipmentResponsesDeliveryOptionsPackageTypeV2::DIGITAL_STAMP;

    $repository->updateMany(new PdkOrderCollection([$pdkOrder]));

    // The mock add_filter() drops a callback after one call, so register the filter again before the read.
    setMailboxWithPlaceOrderFilter();
    countPlaceOrderFilterCalls($calls);

    $deliveryOptions = $repository
        ->get($wcOrder->get_id())
        ->getDeliveryOptions();

    expect($placedPackageType)
        ->toBe(ShipmentResponsesDeliveryOptionsPackageTypeV2::MAILBOX)
        ->and($deliveryOptions->packageType)
        ->toBe(ShipmentResponsesDeliveryOptionsPackageTypeV2::DIGITAL_STAMP)
        ->and($calls)
        ->toBe(0);
})->with('checkouts');

dataset('checkouts', [
    'classic checkout' => function () {
        return function (WC_Order $wcOrder, $deliveryOptions): void {
            if (null !== $deliveryOptions) {
                $_POST[Pdk::get('checkoutHiddenInputName')] = json_encode($deliveryOptions);
            }

            Pdk::get(PdkCheckoutPlaceOrderHooks::class)->saveDeliveryOptions($wcOrder->get_id(), [], $wcOrder);
        };
    },
    'blocks checkout'  => function () {
        return function (WC_Order $wcOrder, $deliveryOptions): void {
            Pdk::get(PdkCheckoutPlaceOrderHooks::class)
                ->saveBlocksDeliveryOptions($wcOrder, createBlocksCheckoutRequest($deliveryOptions));
        };
    },
]);
