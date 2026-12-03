<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\Mollie;

use Mollie\Shopware\Component\ItemFilter\Subscriber\ContainerLineItemSubscriber;
use Mollie\Shopware\Component\ItemFilter\Subscriber\CustomizedProductsSubscriber;
use Mollie\Shopware\Component\ItemFilter\Subscriber\DreiscProductSetSubscriber;
use Mollie\Shopware\Component\ItemFilter\Subscriber\EasyCouponSubscriber;
use Mollie\Shopware\Component\ItemFilter\Subscriber\GiftConfiguratorSubscriber;
use Mollie\Shopware\Component\ItemFilter\Subscriber\MoorlProductAccessoriesSubscriber;
use Mollie\Shopware\Component\ItemFilter\Subscriber\NetiBundleSubscriber;
use Mollie\Shopware\Component\ItemFilter\Subscriber\RepertusProductSetSubscriber;
use Mollie\Shopware\Component\ItemFilter\Subscriber\SwagCommercialBundleSubscriber;
use Mollie\Shopware\Component\ItemFilter\Subscriber\SwkwebProductSetSubscriber;
use Mollie\Shopware\Component\ItemFilter\Subscriber\ZeobvBundleSubscriber;
use Mollie\Shopware\Component\Mollie\Event\FilterLineItemEvent;
use Mollie\Shopware\Component\Mollie\LineItemFilter;
use Mollie\Shopware\Unit\Builder\LineItemFilterBuilder;
use Mollie\Shopware\Unit\Fake\FakeLogger;
use Mollie\Shopware\Unit\Fake\OrderEntityBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem as CartLineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection as CartLineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[CoversClass(LineItemFilter::class)]
#[CoversClass(FilterLineItemEvent::class)]
#[CoversClass(ContainerLineItemSubscriber::class)]
#[CoversClass(CustomizedProductsSubscriber::class)]
#[CoversClass(DreiscProductSetSubscriber::class)]
#[CoversClass(EasyCouponSubscriber::class)]
#[CoversClass(GiftConfiguratorSubscriber::class)]
#[CoversClass(MoorlProductAccessoriesSubscriber::class)]
#[CoversClass(NetiBundleSubscriber::class)]
#[CoversClass(RepertusProductSetSubscriber::class)]
#[CoversClass(SwagCommercialBundleSubscriber::class)]
#[CoversClass(SwkwebProductSetSubscriber::class)]
#[CoversClass(ZeobvBundleSubscriber::class)]
class LineItemFilterTest extends TestCase
{
    private LineItemFilter $lineItemFilter;
    private OrderEntityBuilder $orderBuilder;

    protected function setUp(): void
    {
        $this->lineItemFilter = LineItemFilterBuilder::build();
        $this->orderBuilder = new OrderEntityBuilder();
    }

    // -------------------------------------------------------------------------
    // filterOrderItems
    // -------------------------------------------------------------------------

    /**
     * Regular products pass through unchanged.
     */
    public function testRegularProductIsKept(): void
    {
        $item = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 10.0);

        $result = $this->filterOrderItems(new OrderLineItemCollection([$item]));

        $this->assertCount(1, $result);
    }

    /**
     * The zeobv bundle product carries the bundle price, its bundle_product_item children must be removed.
     */
    public function testZeobvBundleChildrenAreSkipped(): void
    {
        $parent = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 50.0);

        $child1 = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'bundle_product_item', 25.0);
        $child1->setPayload(['zeobvCustomLineItemType' => 'bundle_product_item']);
        $child2 = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'bundle_product_item', 25.0);
        $child2->setPayload(['zeobvCustomLineItemType' => 'bundle_product_item']);

        $result = $this->filterOrderItems(new OrderLineItemCollection([$parent, $child1, $child2]));

        $this->assertCount(1, $result);
        $this->assertSame($parent->getId(), $result->first()->getId());
    }

    /**
     * A product tagged as NetI bundle parent must be removed.
     */
    public function testNetiBundleParentIsSkipped(): void
    {
        $parent = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 40.0);
        $parent->setPayload(['is-neti-bundle' => true]);

        $child = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 40.0);

        $result = $this->filterOrderItems(new OrderLineItemCollection([$parent, $child]));

        $this->assertCount(1, $result);
    }

    /**
     * Repertus set containers must be filtered.
     */
    public function testRepertusContainerIsSkipped(): void
    {
        $container = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'repertus_product_container', 0.0);
        $child = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 20.0);

        $result = $this->filterOrderItems(new OrderLineItemCollection([$container, $child]));

        $this->assertCount(1, $result);
        $this->assertSame($child->getId(), $result->first()->getId());
    }

    /**
     * DreíSec set containers must be filtered.
     */
    public function testDreiscContainerIsSkipped(): void
    {
        $container = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'dreisc-set', 0.0);

        $result = $this->filterOrderItems(new OrderLineItemCollection([$container]));

        $this->assertCount(0, $result);
    }

    /**
     * SKWeb set containers must be filtered.
     */
    public function testSkwebContainerIsSkipped(): void
    {
        $container = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'swkweb-product-set', 0.0);

        $result = $this->filterOrderItems(new OrderLineItemCollection([$container]));

        $this->assertCount(0, $result);
    }

    /**
     * SKWeb slots and options carry the price of their product children, only the products stay.
     */
    public function testSkwebSlotAndOptionAreSkipped(): void
    {
        $container = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'swkweb-product-set', 21.0);
        $slot = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'swkweb-product-set-slot', 1.0);
        $option = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'swkweb-product-set-option', 1.0);
        $optionProduct = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 1.0);
        $mainProduct = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 20.0);
        $slot->setParentId($container->getId());
        $option->setParentId($slot->getId());
        $optionProduct->setParentId($option->getId());
        $mainProduct->setParentId($container->getId());

        $result = $this->filterOrderItems(new OrderLineItemCollection([$container, $slot, $option, $optionProduct, $mainProduct]));

        $this->assertSame([$optionProduct->getId(), $mainProduct->getId()], array_keys(iterator_to_array($result)));
    }

    /**
     * The customized-products wrapper must be filtered; its product child stays.
     */
    public function testCustomizedProductsContainerIsSkipped(): void
    {
        $container = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'customized-products', 0.0);
        $productChild = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 15.0);

        $result = $this->filterOrderItems(new OrderLineItemCollection([$container, $productChild]));

        $this->assertCount(1, $result);
        $this->assertSame($productChild->getId(), $result->first()->getId());
    }

    /**
     * Customized-product options with price > 0 must be kept.
     */
    public function testCustomizedProductOptionWithPriceIsKept(): void
    {
        $option = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'customized-products-option', 5.0);

        $result = $this->filterOrderItems(new OrderLineItemCollection([$option]));

        $this->assertCount(1, $result);
    }

    /**
     * Customized-product options with price = 0 must be filtered.
     */
    public function testCustomizedProductOptionWithZeroPriceIsSkipped(): void
    {
        $option = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'customized-products-option', 0.0);

        $result = $this->filterOrderItems(new OrderLineItemCollection([$option]));

        $this->assertCount(0, $result);
    }

    /**
     * A gift-configurator parent (carrying the configuratorFieldId) must be removed,
     * just like a zeobv / NetI bundle parent.
     */
    public function testGiftConfiguratorParentIsSkipped(): void
    {
        $parent = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 30.0);
        $parent->setPayload(['configuratorFieldId' => 'field-123']);

        $product = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 20.0);

        $result = $this->filterOrderItems(new OrderLineItemCollection([$parent, $product]));

        $this->assertCount(1, $result);
        $this->assertSame($product->getId(), $result->first()->getId());
    }

    public function testEasyCouponExtraOptionChildrenAreSkipped(): void
    {
        $parent = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 497.95);
        $parent->setPayload(['netiNextEasyCoupon' => ['voucherValue' => 25.0]]);

        $voucherChild = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'easy-coupon-extra-option-voucher', 495.95);
        $serviceChild = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'easy-coupon-extra-option', 2.0);
        $postalChild = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'easy-coupon-extra-option-postal', 1.5);

        $result = $this->filterOrderItems(new OrderLineItemCollection([$parent, $voucherChild, $serviceChild, $postalChild]));

        $this->assertCount(1, $result);
        $this->assertSame($parent->getId(), $result->first()->getId());
    }

    public function testEasyCouponVoucherWithoutExtraOptionsIsKept(): void
    {
        $voucher = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 150.0);
        $voucher->setPayload(['netiNextEasyCoupon' => ['voucherValue' => 150.0]]);

        $result = $this->filterOrderItems(new OrderLineItemCollection([$voucher]));

        $this->assertCount(1, $result);
        $this->assertSame($voucher->getId(), $result->first()->getId());
    }

    public function testMoorlAccessoryContainerIsSkipped(): void
    {
        $container = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'moorl_pa_accessory', 38.99);
        $mainProduct = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 19.0);
        $accessory = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 19.99);
        $mainProduct->setParentId($container->getId());
        $accessory->setParentId($container->getId());

        $result = $this->filterOrderItems(new OrderLineItemCollection([$container, $mainProduct, $accessory]));

        $this->assertSame([$mainProduct->getId(), $accessory->getId()], array_keys(iterator_to_array($result)));
    }

    public function testSwagCommercialBundleDiscountIsSkipped(): void
    {
        $product = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 14.99);
        $bundleProduct = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 11.45);
        $bundleProduct->setPayload(['bundleId' => '01a15d4b500778999c02120678f63930', 'bundleLabel' => 'Skincare-Bundle']);
        $bundleDiscount = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::DISCOUNT_LINE_ITEM, -3.54);
        $bundleDiscount->setParentId($bundleProduct->getId());
        $bundleDiscount->setPayload([
            'bundleId' => '01a15d4b500778999c02120678f63930',
            'bundleDiscountId' => '01a15d4c44ce7cf2bd1c575568dc82fa',
            'bundleLineItemId' => '01a15d4b500778999c02120678f63930-019dfce58a897294918817954e886e78',
        ]);

        $result = $this->filterOrderItems(new OrderLineItemCollection([$product, $bundleProduct, $bundleDiscount]));

        $this->assertSame([$product->getId(), $bundleProduct->getId()], array_keys(iterator_to_array($result)));
    }

    /**
     * A core container (e.g. built by an app script) carries the sum of its children, only the children stay.
     */
    public function testCoreContainerIsSkipped(): void
    {
        $container = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::CONTAINER_LINE_ITEM, 0.02);
        $firstPart = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 0.01);
        $secondPart = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 0.01);
        $firstPart->setParentId($container->getId());
        $secondPart->setParentId($container->getId());

        $result = $this->filterOrderItems(new OrderLineItemCollection([$container, $firstPart, $secondPart]));

        $this->assertSame([$firstPart->getId(), $secondPart->getId()], array_keys(iterator_to_array($result)));
    }

    // -------------------------------------------------------------------------
    // filterCartItems
    // -------------------------------------------------------------------------

    public function testCartCoreContainerIsSkipped(): void
    {
        $container = new CartLineItem(Uuid::randomHex(), CartLineItem::CONTAINER_LINE_ITEM);
        $container->setPrice($this->makeCartPrice(0.02));
        $firstPart = new CartLineItem(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE);
        $firstPart->setPrice($this->makeCartPrice(0.01));
        $secondPart = new CartLineItem(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE);
        $secondPart->setPrice($this->makeCartPrice(0.01));
        $container->addChild($firstPart);
        $container->addChild($secondPart);

        $result = $this->filterCartItems(new CartLineItemCollection([$container, $firstPart, $secondPart]));

        $this->assertSame([$firstPart->getId(), $secondPart->getId()], array_keys(iterator_to_array($result)));
    }

    /**
     * Regular cart products pass through.
     */
    public function testCartRegularProductIsKept(): void
    {
        $item = new CartLineItem(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE);
        $item->setPrice($this->makeCartPrice(10.0));

        $result = $this->filterCartItems(new CartLineItemCollection([$item]));

        $this->assertCount(1, $result);
    }

    /**
     * zeobv bundle children in cart must be removed.
     */
    public function testCartZeobvBundleChildIsSkipped(): void
    {
        $parent = new CartLineItem(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE);

        $child = new CartLineItem(Uuid::randomHex(), 'bundle_product_item');
        $child->setPayload(['zeobvCustomLineItemType' => 'bundle_product_item']);

        $result = $this->filterCartItems(new CartLineItemCollection([$parent, $child]));

        $this->assertCount(1, $result);
        $this->assertSame($parent->getId(), $result->first()->getId());
    }

    /**
     * NetI bundle parent in cart must be removed.
     */
    public function testCartNetiBundleParentIsSkipped(): void
    {
        $parent = new CartLineItem(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE);
        $parent->setPayload(['is-neti-bundle' => true]);

        $result = $this->filterCartItems(new CartLineItemCollection([$parent]));

        $this->assertCount(0, $result);
    }

    /**
     * SKWeb slot and option in cart must be filtered, the product of the option stays.
     */
    public function testCartSkwebSlotAndOptionAreSkipped(): void
    {
        $slot = new CartLineItem(Uuid::randomHex(), 'swkweb-product-set-slot');
        $option = new CartLineItem(Uuid::randomHex(), 'swkweb-product-set-option');
        $product = new CartLineItem(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE);
        $option->addChild($product);

        $result = $this->filterCartItems(new CartLineItemCollection([$slot, $option, $product]));

        $this->assertCount(1, $result);
        $this->assertSame($product->getId(), $result->first()->getId());
    }

    public function testCartSkwebOptionWithoutProductIsKept(): void
    {
        $option = new CartLineItem(Uuid::randomHex(), 'swkweb-product-set-option');
        $option->setPrice($this->makeCartPrice(6.05));

        $result = $this->filterCartItems(new CartLineItemCollection([$option]));

        $this->assertCount(1, $result);
    }

    /**
     * Customized-products container in cart must be filtered.
     */
    public function testCartCustomizedProductsContainerIsSkipped(): void
    {
        $container = new CartLineItem(Uuid::randomHex(), 'customized-products');

        $result = $this->filterCartItems(new CartLineItemCollection([$container]));

        $this->assertCount(0, $result);
    }

    /**
     * Customized-product option with price > 0 is kept in cart.
     */
    public function testCartCustomizedProductOptionWithPriceIsKept(): void
    {
        $option = new CartLineItem(Uuid::randomHex(), 'customized-products-option');
        $option->setPrice($this->makeCartPrice(5.0));

        $result = $this->filterCartItems(new CartLineItemCollection([$option]));

        $this->assertCount(1, $result);
    }

    /**
     * Customized-product option with price = 0 is filtered from cart.
     */
    public function testCartCustomizedProductOptionWithZeroPriceIsSkipped(): void
    {
        $option = new CartLineItem(Uuid::randomHex(), 'customized-products-option');
        $option->setPrice($this->makeCartPrice(0.0));

        $result = $this->filterCartItems(new CartLineItemCollection([$option]));

        $this->assertCount(0, $result);
    }

    /**
     * A cart option that is not calculated yet has no price and must be filtered.
     */
    public function testCartCustomizedProductOptionWithoutPriceIsSkipped(): void
    {
        $option = new CartLineItem(Uuid::randomHex(), 'customized-products-option');

        $result = $this->filterCartItems(new CartLineItemCollection([$option]));

        $this->assertCount(0, $result);
    }

    /**
     * Gift-configurator parent (carrying the configuratorFieldId) in cart must be removed.
     */
    public function testCartGiftConfiguratorParentIsSkipped(): void
    {
        $parent = new CartLineItem(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE);
        $parent->setPayload(['configuratorFieldId' => 'field-123']);

        $product = new CartLineItem(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE);
        $product->setPrice($this->makeCartPrice(20.0));

        $result = $this->filterCartItems(new CartLineItemCollection([$parent, $product]));

        $this->assertCount(1, $result);
        $this->assertSame($product->getId(), $result->first()->getId());
    }

    public function testCartEasyCouponExtraOptionChildIsSkipped(): void
    {
        $parent = new CartLineItem(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE);
        $parent->setPayload(['netiNextEasyCoupon' => ['voucherValue' => 25.0]]);
        $parent->setPrice($this->makeCartPrice(497.95));

        $voucherChild = new CartLineItem(Uuid::randomHex(), 'easy-coupon-extra-option-voucher');
        $voucherChild->setPrice($this->makeCartPrice(495.95));

        $result = $this->filterCartItems(new CartLineItemCollection([$parent, $voucherChild]));

        $this->assertCount(1, $result);
        $this->assertSame($parent->getId(), $result->first()->getId());
    }

    /**
     * A listener of a foreign plugin that throws must not break the payload, the item is kept.
     */
    public function testItemIsKeptWhenAListenerFails(): void
    {
        $logger = new FakeLogger();
        $item = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), CartLineItem::PRODUCT_LINE_ITEM_TYPE, 10.0);
        $lineItemFilter = new LineItemFilter($this->failingDispatcher(), $logger);

        $isAllowed = $lineItemFilter->isItemAllowed($item);

        $this->assertTrue($isAllowed);
        $record = $logger->getRecords()[0];
        $this->assertSame('error', $record['level']);
        $this->assertSame($item->getId(), $record['context']['lineItemId']);
        $this->assertSame('the listener of a foreign plugin is broken', $record['context']['error']);
    }

    /**
     * A listener that throws after another one vetoed the item must not bring the item back.
     */
    public function testItemStaysFilteredWhenALaterListenerFails(): void
    {
        $eventDispatcher = $this->failingDispatcher();
        $eventDispatcher->addSubscriber(new DreiscProductSetSubscriber());
        $container = $this->orderBuilder->createOrderLineItemWithType(Uuid::randomHex(), 'dreisc-set', 0.0);
        $lineItemFilter = new LineItemFilter($eventDispatcher, new FakeLogger());

        $isAllowed = $lineItemFilter->isItemAllowed($container);

        $this->assertFalse($isAllowed);
    }

    /**
     * The delivery discount placeholder is decided without the listeners and survives a broken one.
     */
    public function testDeliveryDiscountPlaceholderIsSkippedWithoutTheListeners(): void
    {
        $placeholder = $this->orderBuilder->getDeliveryDiscountPromotionLineItem('Free shipping');
        $lineItemFilter = new LineItemFilter($this->failingDispatcher(), new FakeLogger());

        $isAllowed = $lineItemFilter->isItemAllowed($placeholder);

        $this->assertFalse($isAllowed);
    }

    private function failingDispatcher(): EventDispatcher
    {
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(FilterLineItemEvent::class, static function (): void {
            throw new \RuntimeException('the listener of a foreign plugin is broken');
        }, -100);

        return $eventDispatcher;
    }

    private function filterOrderItems(OrderLineItemCollection $items): OrderLineItemCollection
    {
        return $items->filter(fn (OrderLineItemEntity $item): bool => $this->lineItemFilter->isItemAllowed($item, $items));
    }

    private function filterCartItems(CartLineItemCollection $items): CartLineItemCollection
    {
        return $items->filter($this->lineItemFilter->isItemAllowed(...));
    }

    private function makeCartPrice(float $total): CalculatedPrice
    {
        return new CalculatedPrice($total, $total, new CalculatedTaxCollection(), new TaxRuleCollection(), 1);
    }
}
