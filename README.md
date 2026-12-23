# MyParcel for WooCommerce

[![Latest stable release](https://img.shields.io/github/v/release/myparcelnl/woocommerce?labelColor=white&label=Latest%20release)](https://github.com/myparcelnl/woocommerce/releases/latest)
[![WordPress Plugin Version](https://img.shields.io/wordpress/plugin/v/woocommerce-myparcel?logo=wordpress)](https://wordpress.org/plugins/woocommerce-myparcel/)

Welcome to the MyParcel for WooCommerce repository on GitHub. Here you can browse the source, look at open issues and keep track of development.

This WooCommerce extension allows you to export your orders to the MyParcel [Backoffice]. Single orders exports as well as batch exports are possible.

> :warning: A MyParcel API key is required for this plugin. You can [generate one] in your [Backoffice].

## Main features

- [Delivery options] integrated in your checkout
- Export your WooCommerce orders to MyParcel with a simple click, single orders or in batch
- Print shipping labels directly (PDF)
- Create multiple shipments for the same order
- Choose your package type (Parcel, digital stamp, mailbox package)
- Define default MyParcel shipping options (signature, only recipient, insurance, etc.)
- Modify the MyParcel shipping options per order before exporting
- Optional separate street name and house number in checkout for more precise address data
- View the status of the shipment in the order details page
- Add Track & Trace URL to the order confirmation email

## Requirements

| Plugin version | PHP        | WordPress     | WooCommerce     |
| -------------- | ---------- | ------------- | --------------- |
| 7.x            | 8.3 to 8.6 | 6.8 or higher | 5.0.0 or higher |
| 6.x            | 7.4 to 8.5 | 5.2 or higher | 5.0.0 or higher |

## Important notice about third-party checkouts

> :warning: Third-Party Checkouts Compatibility.

Our plugin may not be fully compatible with “third-party” checkout solutions provided by plugins, other than those native to WooCommerce itself. Features such as Delivery Options or other functionalities might not work as expected.

We recommend testing the plugin’s functionality in your specific setup before fully implementing it.

## Manual

[Plugin Manual]

## Filters and actions

To change the plugin with code, use the [filters and actions] in the manual. For example, the filter `mpwc_checkout_wc_address_fields` lets you correct the address that the plugin sends to MyParcel.

## Installation

You can download the .zip file of the [latest release], or install it on your website from the [WordPress plugin repository].

## Contributing

See [CONTRIBUTING.md](./CONTRIBUTING.md).

## Running PDK console commands

This plugin is built on the [MyParcel PDK](https://github.com/myparcelnl/pdk). With the PDK linked locally for development (`pdk-dev on`, see [Testing your changes in a plugin](https://github.com/myparcelnl/pdk#testing-your-changes-in-a-plugin) in the PDK README), you can run any PDK console command from the plugin root:

```sh
composer console <command>
```

Run `composer console list` to see all available commands, or `composer console help <command>` for a command's full usage.

[Backoffice]: https://backoffice.myparcel.nl/
[Delivery options]: https://github.com/myparcelnl/delivery-options
[filters and actions]: https://developer.myparcel.com/platforms/woocommerce.html#17-for-developers-filters-and-actions
[Plugin manual]: https://developer.myparcel.nl/nl/documentatie/10.woocommerce.html
[WordPress plugin repository]: https://wordpress.org/plugins/woocommerce-myparcel/
[generate one]: https://myparcelnl.github.io/woocommerce/#2_A
[latest release]: https://github.com/myparcelnl/woocommerce/releases/latest
