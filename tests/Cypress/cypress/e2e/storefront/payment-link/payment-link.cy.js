import Devices from "Services/utils/Devices";
import Session from "Services/utils/Session";
import Shopware from "Services/shopware/Shopware";
import AdminAPIClient from "Services/shopware/AdminAPIClient";
// ------------------------------------------------------
import CheckoutAction from "Actions/storefront/checkout/CheckoutAction";
import LoginAction from "Actions/storefront/account/LoginAction";
import PaymentAction from "Actions/storefront/checkout/PaymentAction";
import DummyBasketScenario from "Scenarios/DummyBasketScenario";
// ------------------------------------------------------
import ShopConfigurationAction from "Actions/admin/ShopConfigurationAction";
import AdminLoginAction from "Actions/admin/AdminLoginAction";
import AdminCreateOrderAction from "Actions/admin/AdminCreateOrderAction";
import AdminOrdersAction from "Actions/admin/AdminOrdersAction";
import AdminSubscriptionsAction from "Actions/admin/AdminSubscriptionsAction";
// ------------------------------------------------------
import ShopConfiguration from "../../../support/models/ShopConfiguration";
import PluginConfiguration from "../../../support/models/PluginConfiguration";
import CreditCardScreen from "../../../support/actions/mollie/screens/CreditCartScreen";
import MollieCheckoutScreen from "../../../support/actions/mollie/screens/MollieCheckoutScreen";
import LoginRepository from "Repositories/storefront/account/LoginRepository";
import OrdersListRepository from "Repositories/admin/orders/OrdersListRepository";
import SubscriptionsListRepository from "Repositories/admin/subscriptions/SubscriptionsListRepository";
import SubscriptionDetailsRepository from "Repositories/admin/subscriptions/SubscriptionDetailsRepository";
// ------------------------------------------------------
import MollieSandbox from "cypress-mollie/src/actions/MollieSandbox";
import PaymentStatusScreen from "../../../support/actions/mollie/screens/PaymentStatusScreen";
import PaymentListScreen from "cypress-mollie/src/actions/screens/PaymentListScreen";


const devices = new Devices();
const session = new Session();
const shopware = new Shopware();

const configAction = new ShopConfigurationAction();
const adminLogin = new AdminLoginAction();
const createOrder = new AdminCreateOrderAction();
const adminOrders = new AdminOrdersAction();
const adminSubscriptions = new AdminSubscriptionsAction();
const repoOrdersList = new OrdersListRepository();
const adminApi = new AdminAPIClient();

const checkout = new CheckoutAction();
const customerLogin = new LoginAction();
const paymentAction = new PaymentAction();
const scenarioDummyBasket = new DummyBasketScenario(1);

const repoLogin = new LoginRepository();
const repoSubscriptionsList = new SubscriptionsListRepository();
const repoSubscriptionDetails = new SubscriptionDetailsRepository();

const mollieSandbox = new MollieSandbox();
const molliePayment = new PaymentStatusScreen();
const molliePaymentMethods = new PaymentListScreen();
const mollieCreditCard = new CreditCardScreen();
const mollieCheckout = new MollieCheckoutScreen();

const device = devices.getFirstDevice();


function beforeEach(device) {
    cy.wrap(null).then(() => {
        session.resetBrowserSession();
        devices.setDevice(device);
    });
}

/**
 * Configures the plugin for a payment link test. The method-selection flag decides whether the
 * customer may pick a different payment method on the Mollie page or is bound to the order's method.
 * configureEnvironment also assigns every payment method to every sales channel, so credit card is
 * offered on the Mollie payment link page.
 */
function configurePaymentLink(allowMethodSelection) {
    const shopConfig = new ShopConfiguration();
    const pluginConfig = new PluginConfiguration();

    pluginConfig.setMollieFailureMode(false);
    pluginConfig.setPaymentLinkMethodSelection(allowMethodSelection);

    // When the customer may choose the method, the link sends allowedMethods with every method
    // available for the order. Mollie rejects any that is not active in the profile, so enable the
    // availability rules to strip those before they end up in allowedMethods.
    pluginConfig.setUseMolliePaymentMethodLimits(allowMethodSelection);

    configAction.configureEnvironment(shopConfig, pluginConfig);
}

/**
 * Opens the pay URL a merchant would put into the confirmation mail. The controller answers with a
 * 302 to the payment link page on the Mollie domain; cy.visit() cannot target a cross-origin
 * redirect directly, so we keep the shop session alive and trigger it as an in-app navigation.
 * Mollie can show intermediate steps on that page, so we always continue to the method list.
 */
function openPaymentLink(orderId) {
    visitPayUrl(orderId);

    cy.url({timeout: 30000}).should('include', 'mollie.com');

    mollieCheckout.continueToCheckout();
}

// select by value: iDEAL is labelled "iDEAL | Wero" on the Mollie page
function selectWero() {
    cy.get('button[value="wero"]', {timeout: 30000}).click();
}

function visitPayUrl(orderId) {
    shopware.prepareDomainChange();

    cy.window().then((win) => {
        win.location.href = '/mollie/pay/' + orderId;
    });
}


context("Payment Link", () => {

    context(devices.getDescription(device), () => {

        it('pay an existing order via a payment link', () => {

            beforeEach(device);

            // method selection off: the customer pays with the order's payment method
            configurePaymentLink(false);

            adminLogin.login();

            // create an order for the customer the same way an admin would
            createOrder.createOrder('cypress@mollie.com', 'MOL_REGULAR', 'Wero', 'Mollie Test Shipment').then((orderId) => {

                // the finish page is only shown to the logged-in order customer
                customerLogin.doLogin('cypress@mollie.com', 'cypress123');

                openPaymentLink(orderId);

                selectWero();

                mollieSandbox.initSandboxCookie();
                molliePayment.selectPaid();

                // back in the shop on the success page
                cy.url({timeout: 30000}).should('include', '/checkout/finish');
                cy.contains('Thank you for your order');

                // finalize ran through: the order is paid. We are still logged into the admin from
                // creating the order, so we can go straight to the order list.
                adminOrders.assertLatestPaymentStatus('Paid');
            });
        });

        it('pay an existing order via a payment link and log in after returning to the shop', () => {

            beforeEach(device);

            configurePaymentLink(false);

            adminLogin.login();

            createOrder.createOrder('cypress@mollie.com', 'MOL_REGULAR', 'Wero', 'Mollie Test Shipment').then((orderId) => {

                openPaymentLink(orderId);

                selectWero();

                mollieSandbox.initSandboxCookie();
                molliePayment.selectPaid();

                // not logged in: Shopware shows its login page, which forwards to the finish page
                cy.url({timeout: 30000}).should('include', '/account/login');

                repoLogin.getEmail().clear().type('cypress@mollie.com');
                repoLogin.getPassword().clear().type('cypress123');
                repoLogin.getSubmitButton().click();

                cy.url({timeout: 30000}).should('include', '/checkout/finish');
                cy.contains('Thank you for your order');

                adminOrders.assertLatestPaymentStatus('Paid');
            });
        });

        it('pay a failed checkout via the payment link', () => {

            beforeEach(device);

            configurePaymentLink(false);

            scenarioDummyBasket.execute();
            paymentAction.switchPaymentMethod('Wero');

            shopware.prepareDomainChange();
            checkout.placeOrderOnConfirm();

            mollieSandbox.initSandboxCookie();
            molliePayment.selectFailed();

            cy.url({timeout: 30000}).should('include', '/account/order/edit/');

            cy.url().then((url) => {
                const orderId = url.split('/account/order/edit/')[1].split(/[?#]/)[0];

                openPaymentLink(orderId);

                selectWero();
                molliePayment.selectPaid();

                cy.url({timeout: 30000}).should('include', '/checkout/finish');
                cy.contains('Thank you for your order');

                adminLogin.login();
                adminOrders.assertLatestPaymentStatus('Paid');
            });
        });

        it('redirect the payment link to the checkout of a payment that is still open', () => {

            beforeEach(device);

            configurePaymentLink(false);

            scenarioDummyBasket.execute();
            paymentAction.switchPaymentMethod('PayPal');

            shopware.prepareDomainChange();
            checkout.placeOrderOnConfirm();

            cy.url({timeout: 30000}).should('include', 'mollie.com');

            cy.url().then((mollieCheckoutUrl) => {
                cy.wrap(null).then(() => {
                    return adminApi.post('/search/order', {
                        limit: 1,
                        sort: [{field: 'createdAt', order: 'DESC'}],
                    });
                }).then((order) => {
                    cy.visit('/');

                    visitPayUrl(order.id);

                    cy.url({timeout: 30000}).should('eq', mollieCheckoutUrl);

                    cy.wrap(null).then(() => {
                        return adminApi.post('/search/order-transaction', {
                            limit: 1,
                            filter: [{type: 'equals', field: 'orderId', value: order.id}],
                        });
                    }).then((transaction) => {
                        expect(transaction.attributes.customFields.mollie_payments.paymentLinkId).to.be.undefined;
                    });
                });
            });
        });

        it('pay a payment link with a different method (credit card) chosen on Mollie', () => {

            beforeEach(device);

            // method selection on: the customer may switch the payment method on the Mollie page
            configurePaymentLink(true);

            adminLogin.login();

            // the order starts on PayPal, but the customer will switch to credit card on Mollie
            createOrder.createOrder('cypress@mollie.com', 'MOL_REGULAR', 'PayPal', 'Mollie Test Shipment').then((orderId) => {

                customerLogin.doLogin('cypress@mollie.com', 'cypress123');

                openPaymentLink(orderId);

                // pick credit card instead of the order's PayPal and pay with a valid test card.
                // Select by the method value, not the label, which is translated on the Mollie page.
                cy.get('button[value="creditcard"]', {timeout: 30000}).click();

                mollieSandbox.initSandboxCookie();
                mollieCreditCard.enterValidCard();
                mollieCreditCard.submitForm();
                molliePayment.selectPaid();

                // back in the shop on the success page
                cy.url({timeout: 30000}).should('include', '/checkout/finish');
                cy.contains('Thank you for your order');

                // finalize ran through for the method chosen on Mollie: the order is paid. We are
                // still logged into the admin from creating the order. The card details rendering in
                // the Mollie tab is already covered by the credit card spec.
                adminOrders.assertLatestPaymentStatus('Paid');
            });
        });

        it('pay a digital-product order with Klarna via a payment link and auto-capture it', () => {

            beforeEach(device);

            // Klarna is the order's method, so no method switch is needed on Mollie.
            configurePaymentLink(false);

            adminLogin.login();

            // a digital (downloadable) product paid with Klarna
            createOrder.createOrder('cypress@mollie.com', 'MOL_DIGITAL', 'Klarna', 'Mollie Test Shipment').then((orderId) => {

                customerLogin.doLogin('cypress@mollie.com', 'cypress123');

                openPaymentLink(orderId);

                // choose Klarna on the payment link page and settle it on the Mollie sandbox. Klarna
                // normally only authorizes and needs a shipment to be captured, but a digital product
                // cannot be shipped, so it is auto-captured - Klarna therefore only offers "paid" for
                // a digital order in the sandbox.
                cy.contains('Klarna').click();

                mollieSandbox.initSandboxCookie();
                molliePayment.selectPaid();

                // back in the shop on the success page
                cy.url({timeout: 30000}).should('include', '/checkout/finish');
                cy.contains('Thank you for your order');

                // the digital Klarna order was captured, so it reaches "Paid" without manual shipping
                adminOrders.assertLatestPaymentStatus('Paid');
            });
        });

        it('buying a normal and a subscription product only bills the subscription product plus shipping', () => {

            beforeEach(device);

            configurePaymentLink(false);

            adminLogin.login();

            // one order with a normal product and a subscription product (MOL_SUB_1: 19.00, daily).
            // EPS is used because it can create the mandate a subscription needs (PayPal cannot).
            createOrder.createOrder('cypress@mollie.com', ['MOL_REGULAR', 'MOL_SUB_1'], 'eps', 'Mollie Test Shipment').then((orderId) => {

                customerLogin.doLogin('cypress@mollie.com', 'cypress123');

                // openPaymentLink already submitted the mandate confirmation a subscription order
                // can show on Mollie before the payment method selection
                openPaymentLink(orderId);

                molliePaymentMethods.selectEPS();

                mollieSandbox.initSandboxCookie();
                molliePayment.selectPaid();

                cy.url({timeout: 30000}).should('include', '/checkout/finish');
                cy.contains('Thank you for your order');

                adminOrders.assertLatestPaymentStatus('Paid');

                // other suites (e.g. Behat) leave subscriptions in the shop, so the subscription is
                // picked by the number of this order instead of the first row of the list
                repoOrdersList.getLatestOrderNumber().invoke('text').then((orderNumber) => {

                    // a subscription was created and confirmed (active) by the paid webhook
                    adminSubscriptions.openSubscriptions();
                    adminSubscriptions.openSubscriptionOfOrder(orderNumber.trim());
                });
                repoSubscriptionDetails.getStatusField().should('have.value', 'Active');

                // it must only bill the subscription product (19.00) plus shipping (4.99), not the
                // normal product (29.90) - i.e. 23.99, not 53.89.
                repoSubscriptionDetails.getAmountField().should('have.value', '23.99');
            });
        });

    });

});
