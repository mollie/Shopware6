@core @subscription
Feature: Subscription
  In order to use subscription payment methods
  As a customer

  Background:
    Given iam logged in as user "cypress@mollie.com"

  Scenario: subscription can be bought, paused, resumed and cancelled
    Given payment method "eps" exists and active
    And i select "DE" as billing country
    And i select "EUR" as currency
    And product "MOL_SUB_1" with quantity "1" is in cart
    When i start checkout with payment method "eps"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And the subscription status is "active"
    Then i "pause" the subscription
    And the subscription status is "paused"
    Then i "resume" the subscription
    And the subscription status is "resumed"
    Then i "cancel" the subscription
    And the subscription status is "canceled"

  Scenario: pause, resume and cancel keep timesRemaining so the count stays correct across state changes
    Given payment method "eps" exists and active
    And i select "DE" as billing country
    And i select "EUR" as currency
    And product "MOL_SUB_5" with quantity "1" is in cart
    When i start checkout with payment method "eps"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And the subscription status is "active"
    And the mollie subscription reports "9" times remaining
    Then i "pause" the subscription
    And the subscription status is "paused"
    And the mollie subscription reports "9" times remaining
    Then i "resume" the subscription
    And the subscription status is "resumed"
    And the mollie subscription reports "9" times remaining
    Then i "cancel" the subscription
    And the subscription status is "canceled"
    And the mollie subscription reports "9" times remaining

  Scenario: mixed cart with one-off product, daily and weekly subscription and a 5 euro voucher creates a Mollie subscription per subscription product
    Given payment method "eps" exists and active
    And i select "DE" as billing country
    And i select "EUR" as currency
    And i select "mollie_fixture_shipment" as shipping method
    And product "MOL_REGULAR" with quantity "1" is in cart
    And product "MOL_SUB_1" with quantity "1" is in cart
    And product "MOL_SUB_2" with quantity "1" is in cart
    And i apply promotion code "mollie_5"
    When i start checkout with payment method "eps"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And all subscriptions of the order have a mollie id

  Scenario: subscription with one product can be renewed via the webhook
    Given payment method "eps" exists and active
    And payment method "belfius" exists and active
    And i select "DE" as billing country
    And i select "EUR" as currency
    And i select "mollie_fixture_shipment" as shipping method
    And product "MOL_SUB_1" with quantity "1" is in cart
    When i start checkout with payment method "eps"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And i remember the subscription for renewal
    Given product "MOL_REGULAR" with quantity "1" is in cart
    When i start checkout with payment method "belfius"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And i remember the mollie payment id
    When i trigger the subscription renewal webhook
    Then the subscription has been renewed
    And order payment status is "paid"

  Scenario: a subscription can be renewed when the payment method is restricted to carts with subscription products
    Given payment method "eps" exists and active
    And payment method "belfius" exists and active
    And payment method "eps" has availability rule "Cart has subscription products"
    And i select "DE" as billing country
    And i select "EUR" as currency
    And i select "mollie_fixture_shipment" as shipping method
    And product "MOL_SUB_1" with quantity "1" is in cart
    When i start checkout with payment method "eps"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And i remember the subscription for renewal
    Given product "MOL_REGULAR" with quantity "1" is in cart
    When i start checkout with payment method "belfius"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And i remember the mollie payment id
    When i trigger the subscription renewal webhook
    Then the subscription has been renewed
    And order payment status is "paid"

  Scenario: mixed cart renewal creates a renewal order containing only the products of the renewed subscription group
    Given payment method "eps" exists and active
    And payment method "belfius" exists and active
    And i select "DE" as billing country
    And i select "EUR" as currency
    And i select "mollie_fixture_shipment" as shipping method
    And product "MOL_REGULAR" with quantity "1" is in cart
    And product "MOL_SUB_1" with quantity "1" is in cart
    And product "MOL_SUB_2" with quantity "1" is in cart
    And i apply promotion code "mollie_5"
    When i start checkout with payment method "eps"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And i remember the subscription with interval "1 day" for renewal
    Given product "MOL_REGULAR" with quantity "1" is in cart
    When i start checkout with payment method "belfius"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And i remember the mollie payment id
    When i trigger the subscription renewal webhook
    Then the subscription has been renewed
    And order payment status is "paid"
    And order total is "23.99"

  Scenario: subscription renewal uses the address that was changed on the subscription, not the original order address
    Given payment method "eps" exists and active
    And payment method "belfius" exists and active
    And i select "DE" as billing country
    And i select "EUR" as currency
    And i select "mollie_fixture_shipment" as shipping method
    And product "MOL_SUB_1" with quantity "1" is in cart
    When i start checkout with payment method "eps"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And i remember the subscription for renewal
    And the order shipping country is "DE"
    When i change the subscription shipping address to country "NL"
    Given product "MOL_REGULAR" with quantity "1" is in cart
    When i start checkout with payment method "belfius"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And i remember the mollie payment id
    When i trigger the subscription renewal webhook
    Then the subscription has been renewed
    And order payment status is "paid"
    And the order shipping country is "NL"

  Scenario: price drift in keep mode leaves running subscriptions untouched
    Given payment method "eps" exists and active
    And i select "DE" as billing country
    And i select "EUR" as currency
    And i select "mollie_fixture_shipment" as shipping method
    And i change the price of product "MOL_SUB_1" to "19"
    And the subscriptions price update mode is "keep"
    And product "MOL_SUB_1" with quantity "1" is in cart
    When i start checkout with payment method "eps"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And the subscription status is "active"
    When i change the price of product "MOL_SUB_1" to "24"
    And the subscription price drift detector runs
    Then the subscription price update state is "none"
    And the subscription amount is "23.99"

  Scenario: price drift in auto mode notifies the customer and skips migration when the customer cancels in the notice window
    Given payment method "eps" exists and active
    And i select "DE" as billing country
    And i select "EUR" as currency
    And i select "mollie_fixture_shipment" as shipping method
    And i change the price of product "MOL_SUB_1" to "19"
    And the subscriptions price update mode is "auto"
    And the subscriptions price update notice days is "7"
    And product "MOL_SUB_1" with quantity "1" is in cart
    When i start checkout with payment method "eps"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And the subscription status is "active"
    When i change the price of product "MOL_SUB_1" to "24"
    Then the subscription price update state is "dirty"
    When the subscription price drift detector runs
    Then the subscription price update state is "notified"
    And the subscription next notified price is "28.99"
    And the subscription history contains "price_notified"
    Then i "cancel" the subscription
    And the subscription status is "canceled"
    When the subscription price migration handler runs
    Then the subscription amount is "23.99"

  Scenario: price drift in auto mode migrates the subscription once the notice window has elapsed
    Given payment method "eps" exists and active
    And i select "DE" as billing country
    And i select "EUR" as currency
    And i select "mollie_fixture_shipment" as shipping method
    And i change the price of product "MOL_SUB_1" to "19"
    And the subscriptions price update mode is "auto"
    And the subscriptions price update notice days is "0"
    And product "MOL_SUB_1" with quantity "1" is in cart
    When i start checkout with payment method "eps"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And the subscription status is "active"
    When i change the price of product "MOL_SUB_1" to "24"
    Then the subscription price update state is "dirty"
    When the subscription price drift detector runs
    Then the subscription price update state is "notified"
    And the subscription next notified price is "28.99"
    When the subscription price migration handler runs
    Then the subscription price update state is "none"
    And the subscription amount is "28.99"
    And the subscription history contains "price_migrated"

  Scenario: a subscription product that also allows one-time purchase can be bought once as a subscription and once as a one-off in the same cart
    Given payment method "eps" exists and active
    And i select "DE" as billing country
    And i select "EUR" as currency
    And i select "mollie_fixture_shipment" as shipping method
    And product "MOL_SUB_7" with quantity "1" is in cart
    And product "MOL_SUB_7" with quantity "1" is in cart as subscription
    When i start checkout with payment method "eps"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And the order has "1" subscriptions
    And the subscription status is "active"
    And the subscription amount is "23.99"

  Scenario Outline: a closeout subscription product keeps the ordered quantity although the order used up the stock
    Given payment method "eps" exists and active
    And i select "DE" as billing country
    And i select "EUR" as currency
    And i select "mollie_fixture_shipment" as shipping method
    And product "MOL_SUB_8" has stock "<stock>"
    And product "MOL_SUB_8" with quantity "2" is in cart
    When i start checkout with payment method "eps"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And order total is "42.99"
    And the subscription status is "active"
    And the subscription amount is "42.99"

    Examples:
      | stock |
      | 2     |
      | 3     |

  Scenario Outline: a renewal refunds the closeout products that are out of stock
    Given plugin configuration "subscriptionsRenewalStockMode" is set to "refund"
    And payment method "eps" exists and active
    And payment method "belfius" exists and active
    And i select "DE" as billing country
    And i select "EUR" as currency
    And i select "mollie_fixture_shipment" as shipping method
    And product "MOL_SUB_8" has stock "5"
    And product "MOL_SUB_8" with quantity "2" is in cart
    When i start checkout with payment method "eps"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And i remember the subscription for renewal
    Given product "MOL_SUB_8" has stock "<stock>"
    And product "MOL_REGULAR" with quantity "1" is in cart
    When i start checkout with payment method "belfius"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And i remember the mollie payment id
    When i trigger the subscription renewal webhook
    Then the subscription has been renewed
    And order total is "<orderTotal>"
    And the renewal payment was refunded with "<refunded>"

    Examples:
      | stock | orderTotal | refunded |
      | 2     | 42.99      | 0        |
      | 1     | 23.99      | 19.00    |
      | 0     | 42.99      | 34.89    |

  Scenario: a subscription product that allows one-time purchase, bought as a one-off via PayPal, is a normal order without any subscription
    Given payment method "paypal" exists and active
    And i select "DE" as billing country
    And i select "EUR" as currency
    And i select "mollie_fixture_shipment" as shipping method
    And product "MOL_SUB_7" with quantity "1" is in cart
    When i start checkout with payment method "paypal"
    And select payment status "paid"
    Then i see success page
    And order payment status is "paid"
    And the order has "0" subscriptions

