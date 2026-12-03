<?php

declare(strict_types=1);

namespace MyParcelNL\WooCommerce\Tests\Mock;

/**
 * @see \WC_Countries
 */
class MockWcCountries
{
    /**
     * Joins the non-empty address parts with the separator, without the escaping and per-country format of WooCommerce.
     *
     * @param  array  $args
     * @param  string $separator
     *
     * @return string
     * @see \WC_Countries::get_formatted_address()
     */
    public function get_formatted_address(array $args = [], string $separator = '<br/>'): string
    {
        $postcodeCity = trim(($args['postcode'] ?? '') . ' ' . ($args['city'] ?? ''));

        return implode(
            $separator,
            array_filter([$args['company'] ?? '', $args['address_1'] ?? '', $postcodeCity, $args['country'] ?? ''])
        );
    }
}
