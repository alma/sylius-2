# Alma payment plugin for Sylius 2

> **PHP 8.1 and earlier versions are no longer supported by the PHP project and are not recommended by Alma. These versions may contain unpatched security vulnerabilities.**

This plugin adds a new payment method to Sylius 2, which allows you to offer installments payments to your customers using [Alma](https://almapay.com).

## Requirements

- PHP `^8.2`
- Sylius `^2.0`
- An Alma merchant account — sign up at [almapay.com](https://almapay.com), then retrieve your API keys from the [Alma dashboard](https://dashboard.getalma.eu)

## Installation

```bash
composer require alma/sylius-2-payment
```

Register the plugin in `config/bundles.php`:

```php
return [
    // ...
    Alma\Sylius\AlmaSyliusPlugin::class => ['all' => true],
];
```

Import the plugin routes by creating `config/routes/alma_sylius.yaml`:

```yaml
alma_sylius:
    resource: '@AlmaSyliusPlugin/config/routes/payment.yaml'
```

Create the plugin tables, then clear the cache:

```bash
php bin/console doctrine:migrations:migrate
php bin/console cache:clear
```

## Upgrading

```bash
composer update alma/sylius-2-payment
php bin/console doctrine:migrations:migrate
php bin/console cache:clear
```

Run the migrations before your shop takes orders: until then, the Alma payment step fails.

## Configuration

1. In the Sylius admin, go to **Payment methods** and create a new method using the **Alma** gateway.
2. Enter your Alma API keys (Live and Test) and select the mode to use.
3. Enable the fee plans you want to offer (e.g. pay in 3 or 4 installments).
4. Enable the payment method on the channels where you want Alma available.

## Features

- **Eligibility at checkout** — Alma is offered only when the cart is eligible, with the available installment plans for the customer to choose from.
- **Payment** — on Alma's payment page, in a modal over your shop (In-Page), or behind a single unified payment button.
- **Widgets** — the eligible plans on the product and cart pages.
- **Category exclusion** — no Alma for products of the categories you exclude.
- **Configuration per channel** — Alma account and settings per channel; in Test mode, Alma is shown to admins only.
- **Refunds** — full refunds from the Sylius admin, partial and multiple refunds with `sylius/refund-plugin`.

## Support

- Documentation: [docs.almapay.com](https://docs.almapay.com)
- Contact: [support@getalma.eu](mailto:support@getalma.eu)

## License

This plugin is released under the [MIT License](LICENSE).
