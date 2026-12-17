<?php
/** @noinspection PhpUnhandledExceptionInspection,StaticClosureCanBeUsedInspection */

declare(strict_types=1);

namespace MyParcelNL\WooCommerce\Pdk\Hooks;

use MyParcelNL\Pdk\App\Options\Definition\AgeCheckDefinition;
use MyParcelNL\Pdk\App\Options\Definition\DirectReturnDefinition;
use MyParcelNL\Pdk\App\Options\Definition\FreshFoodDefinition;
use MyParcelNL\Pdk\App\Options\Definition\FrozenDefinition;
use MyParcelNL\Pdk\App\Options\Definition\HideSenderDefinition;
use MyParcelNL\Pdk\App\Options\Definition\InsuranceDefinition;
use MyParcelNL\Pdk\App\Options\Definition\LargeFormatDefinition;
use MyParcelNL\Pdk\App\Options\Definition\OnlyRecipientDefinition;
use MyParcelNL\Pdk\App\Options\Definition\PriorityDeliveryDefinition;
use MyParcelNL\Pdk\App\Options\Definition\SignatureDefinition;
use MyParcelNL\Pdk\App\Options\Definition\NoTrackingDefinition;
use MyParcelNL\Pdk\App\Order\Contract\PdkProductRepositoryInterface;
use MyParcelNL\Pdk\Facade\Pdk;
use MyParcelNL\Pdk\Settings\Model\ProductSettings;
use MyParcelNL\Pdk\Types\Service\TriStateService;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\ShipmentResponsesDeliveryOptionsPackageTypeV2;
use MyParcelNL\WooCommerce\Tests\Uses\UsesMockWcPdkInstance;
use WC_Product;
use function MyParcelNL\Pdk\Tests\usesShared;
use function MyParcelNL\WooCommerce\Tests\wpFactory;

/*
 * filter_input_array(INPUT_POST) reads the request body, which is always empty in the CLI. Read $_POST instead.
 */
if (! function_exists(__NAMESPACE__ . '\\filter_input_array')) {
    function filter_input_array($type)
    {
        return INPUT_POST === $type ? ($_POST ?: null) : \filter_input_array($type);
    }
}

function defaultProductSettings(): array
{
    return [
        'id'                                       => ProductSettings::ID,
        ProductSettings::COUNTRY_OF_ORIGIN         => TriStateService::INHERIT,
        ProductSettings::CUSTOMS_CODE              => TriStateService::INHERIT,
        ProductSettings::DISABLE_DELIVERY_OPTIONS  => TriStateService::INHERIT,
        ProductSettings::DROP_OFF_DELAY            => 0,
        ProductSettings::EXTERNAL_PRODUCT_REFERENCE => TriStateService::INHERIT,
        (new AgeCheckDefinition())->getProductSettingsKey()      => TriStateService::INHERIT,
        (new HideSenderDefinition())->getProductSettingsKey()    => TriStateService::INHERIT,
        (new InsuranceDefinition())->getProductSettingsKey()     => TriStateService::INHERIT,
        (new LargeFormatDefinition())->getProductSettingsKey()   => TriStateService::INHERIT,
        (new OnlyRecipientDefinition())->getProductSettingsKey() => TriStateService::INHERIT,
        (new DirectReturnDefinition())->getProductSettingsKey()  => TriStateService::INHERIT,
        (new SignatureDefinition())->getProductSettingsKey()     => TriStateService::INHERIT,
        (new NoTrackingDefinition())->getProductSettingsKey()       => TriStateService::INHERIT,
        ProductSettings::FIT_IN_DIGITAL_STAMP      => TriStateService::INHERIT,
        ProductSettings::FIT_IN_MAILBOX            => TriStateService::INHERIT,
        ProductSettings::PACKAGE_TYPE              => ShipmentResponsesDeliveryOptionsPackageTypeV2::PACKAGE,
        ProductSettings::EXCLUDE_PARCEL_LOCKERS    => TriStateService::INHERIT,
        (new FreshFoodDefinition())->getProductSettingsKey()        => TriStateService::INHERIT,
        (new FrozenDefinition())->getProductSettingsKey()           => TriStateService::INHERIT,
        (new PriorityDeliveryDefinition())->getProductSettingsKey() => TriStateService::INHERIT,
    ];
}

usesShared(new UsesMockWcPdkInstance());

it('saves product data correctly', function (array $postData, array $productSettings) {
    /** @var PdkProductRepositoryInterface $productRepository */
    $productRepository = Pdk::get(PdkProductRepositoryInterface::class);

    /** @var \MyParcelNL\WooCommerce\Pdk\Hooks\PdkProductSettingsHooks $hooks */
    $hooks = Pdk::get(PdkProductSettingsHooks::class);

    wpFactory(WC_Product::class)
        ->withId(7000)
        ->withSettings($productSettings)
        ->make();

    $hooks->savePdkProduct($postData, 7000);

    $savedProductSettings = $productRepository
        ->getProduct(7000)
        ->settings
        ->toArray();

    expect($savedProductSettings)->toEqual($productSettings);
})->with([
    'some settings'       => [
        'postData'        => [
            'metakeyselect'          => '#NONE#',
            'metavalue'              => '',
            'pest-countryOfOrigin'   => 'DE',
            'pest-customsCode'       => '1234',
            'pest-dropOffDelay'      => '0',
            'pest-element'           => '1',
            'pest-exportInsurance'   => '10000',
            'pest-fitInDigitalStamp' => '-1',
            'pest-fitInMailbox'      => '10',
            'pest-packageType'       => 'mailbox',
            'newproduct_cat'         => 'New category name',
            'newproduct_cat_parent'  => '-1',
            'newtag'                 => [],
            'original_post_status'   => 'publish',
            'original_post_title'    => 'WordPress Pennant',
            'original_publish'       => 'Update',
            'post_ID'                => '7000',
        ],
        'productSettings' => array_replace(defaultProductSettings(), [
            ProductSettings::COUNTRY_OF_ORIGIN                   => 'DE',
            ProductSettings::CUSTOMS_CODE                        => '1234',
            ProductSettings::DROP_OFF_DELAY                      => 0,
            (new InsuranceDefinition())->getProductSettingsKey() => TriStateService::ENABLED,
            ProductSettings::FIT_IN_MAILBOX                      => 10,
            ProductSettings::PACKAGE_TYPE                        => ShipmentResponsesDeliveryOptionsPackageTypeV2::MAILBOX,
        ]),
    ],
    'change all settings' => [
        'postData'        => [
            'metakeyselect'               => '#NONE#',
            'metavalue'                   => '',
            'pest-countryOfOrigin'        => 'BE',
            'pest-customsCode'            => '9422',
            'pest-disableDeliveryOptions' => '0',
            'pest-dropOffDelay'           => '3',
            'pest-exportAgeCheck'         => '1',
            'pest-exportInsurance'        => '0',
            'pest-exportLargeFormat'      => '1',
            'pest-exportOnlyRecipient'    => '0',
            'pest-exportReturn'           => '1',
            'pest-exportSignature'        => '0',
            'pest-fitInDigitalStamp'      => '-1',
            'pest-fitInMailbox'           => '12',
            'pest-packageType'            => 'digital_stamp',
            'newproduct_cat'              => 'New category name',
            'newproduct_cat_parent'       => '-1',
            'newtag'                      => [],
            'original_post_status'        => 'publish',
            'original_post_title'         => 'WordPress Pennant',
            'original_publish'            => 'Update',
            'post_ID'                     => '7000',
        ],
        'productSettings' => array_replace(defaultProductSettings(), [
            ProductSettings::COUNTRY_OF_ORIGIN                       => 'BE',
            ProductSettings::CUSTOMS_CODE                            => '9422',
            ProductSettings::DISABLE_DELIVERY_OPTIONS                => TriStateService::DISABLED,
            ProductSettings::DROP_OFF_DELAY                          => 3,
            (new AgeCheckDefinition())->getProductSettingsKey()      => TriStateService::ENABLED,
            (new InsuranceDefinition())->getProductSettingsKey()     => TriStateService::DISABLED,
            (new LargeFormatDefinition())->getProductSettingsKey()   => TriStateService::ENABLED,
            (new OnlyRecipientDefinition())->getProductSettingsKey() => TriStateService::DISABLED,
            (new DirectReturnDefinition())->getProductSettingsKey()  => TriStateService::ENABLED,
            (new SignatureDefinition())->getProductSettingsKey()     => TriStateService::DISABLED,
            ProductSettings::FIT_IN_MAILBOX                          => 12,
            ProductSettings::PACKAGE_TYPE                            => ShipmentResponsesDeliveryOptionsPackageTypeV2::DIGITAL_STAMP,
        ]),
    ],
]);

it('strips tags from the posted product settings and keeps other characters as typed', function () {
    /** @var PdkProductRepositoryInterface $productRepository */
    $productRepository = Pdk::get(PdkProductRepositoryInterface::class);
    /** @var \MyParcelNL\WooCommerce\Pdk\Hooks\PdkProductSettingsHooks $hooks */
    $hooks = Pdk::get(PdkProductSettingsHooks::class);

    wpFactory(WC_Product::class)
        ->withId(7001)
        ->make();

    $_POST = ['pest-externalProductReference' => '<b>24" x REF%20A</b>', 'newtag' => []];

    try {
        $hooks->handleSaveProduct(7001);
    } finally {
        $_POST = [];
    }

    expect($productRepository->getProduct(7001)->settings->externalProductReference)->toBe('24" x REF%20A');
});
