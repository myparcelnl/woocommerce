<?php

/** @noinspection StaticClosureCanBeUsedInspection */

declare(strict_types=1);

namespace MyParcelNL\WooCommerce\Hooks\Concern;

use MyParcelNL\Pdk\App\Api\Backend\PdkBackendActions;
use MyParcelNL\WooCommerce\Tests\Uses\UsesMockWcPdkInstance;
use Symfony\Component\HttpFoundation\Request;
use WP_REST_Request;
use function MyParcelNL\Pdk\Tests\usesShared;

usesShared(new UsesMockWcPdkInstance());

it('puts url parameters in the query string and keeps the json body', function (string $method) {
    $wpRequest = new WP_REST_Request($method, '/myparcelcom/backend/v1/pdk');
    $wpRequest->set_query_params(['action' => PdkBackendActions::DELETE_SHIPMENTS, 'orderIds' => ['1', '2']]);
    $wpRequest->set_body('{"data":{"foo":"bar"}}');

    $converter = new class {
        use UsesPdkRequestConverter;

        public function convert(WP_REST_Request $request): Request
        {
            return $this->convertRequest($request);
        }
    };

    $request = $converter->convert($wpRequest);

    expect($request->getMethod())
        ->toBe($method)
        ->and($request->query->all())
        ->toBe(['action' => PdkBackendActions::DELETE_SHIPMENTS, 'orderIds' => ['1', '2']])
        ->and($request->request->all())
        ->toBe([])
        ->and($request->getContent())
        ->toBe('{"data":{"foo":"bar"}}');
})->with(['GET', 'POST']);
