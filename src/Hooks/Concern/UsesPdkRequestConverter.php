<?php

declare(strict_types=1);

namespace MyParcelNL\WooCommerce\Hooks\Concern;

use Symfony\Component\HttpFoundation\Request;
use WP_REST_Request;

trait UsesPdkRequestConverter
{
    /**
     * Convert a WP_REST_Request to a Symfony Request.
     *
     * @param  \WP_REST_Request $wpRestRequest
     *
     * @return \Symfony\Component\HttpFoundation\Request
     */
    protected function convertRequest(WP_REST_Request $wpRestRequest): Request
    {
        $request = Request::create(
            uri: $wpRestRequest->get_route(),
            method: $wpRestRequest->get_method(),
            cookies: $_COOKIE,
            files: $wpRestRequest->get_file_params(),
            server: $_SERVER,
            content: $wpRestRequest->get_body()
        );

        $request->query->replace($wpRestRequest->get_query_params());
        $request->setMethod($wpRestRequest->get_method());
        $request->headers->replace($wpRestRequest->get_headers());

        return $request;
    }
}

