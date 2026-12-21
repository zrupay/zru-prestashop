# Zru for PrestaShop

Official PrestaShop payment module for the [Zru](https://www.zrupay.com) API. It lets your shop accept payments through the multiple payment gateways connected to your Zru account, with a single integration.

## Requirements

- PrestaShop 1.7.6 to 9.x (tested on PrestaShop 9.1 / PHP 8.4)
- PHP 7.1 or later, with the `curl` and `json` extensions
- A [Zru account](https://www.zrupay.com) with an environment (public key + secret key)
- A publicly reachable shop URL, so Zru can deliver payment notifications

## Installation

### From the back office (recommended)

1. Download the module zip.
2. In your shop's back office go to **Modules > Module Manager > Upload a module** and select the zip.
3. Once installed, click **Configure**.

### Manual

1. Extract the zip and upload the `zru` folder to the `modules/` directory of your shop (FTP/SFTP).
2. In the back office go to **Modules > Module Manager**, search for "Zru" and click **Install**.

## Configuration

In **Modules > Module Manager > Zru > Configure**:

| Field | Description |
|---|---|
| Key | Public key of your Zru environment |
| Secret Key | Secret key of your Zru environment. It is write-only: once saved it is never shown again, and leaving the field blank keeps the stored one |
| Title | Name of the payment option shown on the checkout page |
| Description | Text shown with the payment option on the checkout page |
| Image | URL of an image shown with the payment option (optional) |
| IFrame | Show the Zru payment page embedded in the shop instead of redirecting |

You can find the credentials of your environment in your Zru panel, under the environment settings.

The payment option only appears on the checkout when the module is fully configured **and** the customer's currency, country and group are allowed for it. You can manage those restrictions in **Payment > Preferences**.

## How it works

1. On the payment step the customer selects the Zru payment option.
2. The module creates a transaction in Zru with the full cart detail (every product with its quantity and price, gift wrapping, shipping and discounts) and redirects the customer to the Zru payment page (or shows it in an iframe).
3. When the payment is completed, Zru notifies the shop server-to-server. The module verifies the notification signature and creates the order as **Payment accepted**. Repeated or simultaneous notifications create a single order.
4. The Zru sale ID (the one needed to refund the payment) is stored as the transaction ID of the order payment. The Zru transaction ID is kept in the order messages.

Notification problems (invalid signature, amount mismatch, a second payment for an order that already exists) are written to **Advanced Parameters > Logs** with the `Zru:` prefix.

## Adding your own values to `extra`

The module sends the customer and address data in the `extra` field of the Zru transaction. Other modules can add their own values, without modifying this module, through the `actionZruExtraValues` hook:

```php
public function install()
{
    return parent::install() && $this->registerHook('actionZruExtraValues');
}

public function hookActionZruExtraValues($params)
{
    // $params['type']     'transaction'
    // $params['cart']     Cart being paid
    // $params['customer'] Customer of the cart
    // $params['extra']    values already set by the Zru module (read-only)
    return array(
        'my_key' => 'my value',
        'test' => array('label' => 'test', 'value' => 'test'),
    );
}
```

The returned keys are merged into `extra`. A value can be anything that can be encoded as JSON, nested arrays included. Keys already set by the Zru module cannot be overridden, and only `extra` can be changed.

## Changelog

### 1.1.0

- New `actionZruExtraValues` hook to add values to the `extra` field of the transaction.
- `extra` now includes first name, last name, phone, billing and shipping address, customer id and module version; each product sends its reference.
- The secret key is write-only in the configuration form, and keys are trimmed when saved.
- Notifications: validated by signature only, without requests to the Zru API; database lock per cart against duplicated orders, error logging and a warning when a cart is paid twice.
- The Zru sale ID is stored in the order payment.
- Timeouts in the calls to the Zru API.

## Support

- Documentation: [docs.zrupay.com](https://docs.zrupay.com)
- Email: [hola@zrupay.com](mailto:hola@zrupay.com)

## License

Open Software License (OSL 3.0). See the license header in each source file.
