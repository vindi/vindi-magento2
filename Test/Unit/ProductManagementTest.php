<?php

namespace Vindi\Payment\Test\Unit;

use Magento\Catalog\Model\Product;
use Magento\Framework\App\ObjectManager;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Vindi\Payment\Api\ProductInterface;
use Vindi\Payment\Helper\Data;
use Vindi\Payment\Model\Vindi\ProductManagement;

class ProductManagementTest extends TestCase
{
    public function testMixedCartLimitsOnlyOneOffMerchandise()
    {
        $management = $this->createManagement();
        $items = $management->findOrCreateProductsToSubscription($this->createOrder());

        $this->assertSame([
            ['product_id' => 101, 'quantity' => 1, 'pricing_schema' => ['price' => 50.0]],
            ['product_id' => 202, 'quantity' => 1, 'pricing_schema' => ['price' => 20.0], 'cycles' => 1]
        ], $items);
    }

    public function testSelectedPlanOnSimpleProductRemainsRecurring()
    {
        $items = $this->createManagement()->findOrCreateProductsToSubscription($this->createOrder(true));

        $this->assertArrayNotHasKey('cycles', $items[0]);
        $this->assertSame(1, $items[1]['cycles'] ?? null);
    }

    public function testAttributeSetBundleChildRemainsRecurring()
    {
        $items = $this->createManagement()->findOrCreateProductsToSubscription($this->createOrder(false, true));

        $this->assertSame([
            ['product_id' => 101, 'quantity' => 1, 'pricing_schema' => ['price' => 50.0]],
            ['product_id' => 202, 'quantity' => 1, 'pricing_schema' => ['price' => 20.0], 'cycles' => 1]
        ], $items);
    }

    public function testBundleChildUsesSelectedPlanFromParent()
    {
        $items = $this->createManagement()->findOrCreateProductsToSubscription($this->createOrder(true, true));

        $this->assertArrayNotHasKey('cycles', $items[0]);
        $this->assertSame(1, $items[1]['cycles'] ?? null);
    }

    public function testStandaloneBillPayloadIsUnchanged()
    {
        $management = $this->createManagement();
        $management->findOrCreateProductsToSubscription($this->createOrder());
        $items = $management->findOrCreateProductsFromOrder($this->createOrder());

        $this->assertSame([
            ['product_id' => 101, 'amount' => 50.0],
            ['product_id' => 202, 'amount' => 20.0]
        ], $items);
    }

    public function testSubscriptionUsesOverriddenPublicMapper()
    {
        $repository = $this->createStub(ProductInterface::class);
        $helper = $this->createStub(Data::class);
        $management = new class ($repository, $helper) extends ProductManagement {
            public function findOrCreateProductsFromOrder(Order $order)
            {
                return [['product_id' => 999, 'amount' => 7.0]];
            }
        };
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()
            ->onlyMethods(['getItems'])->getMock();
        $order->expects($this->never())->method('getItems');

        $this->assertSame([
            ['product_id' => 999, 'quantity' => 1, 'pricing_schema' => ['price' => 7.0]]
        ], $management->findOrCreateProductsToSubscription($order));
    }

    public function testLegacyParentConstructorResolvesHelperWhenNeeded()
    {
        $repository = $this->createStub(ProductInterface::class);
        $repository->method('findOrCreateProduct')->willReturnMap([
            ['subscription', 'subscription', 'simple', 101],
            ['subscription', 'subscription', 'bundle', 100],
            ['child', 'child', 'simple', 101],
            ['one-off', 'one-off', 'simple', 202]
        ]);
        $helper = $this->createStub(Data::class);
        $helper->method('isVindiPlan')->willReturnCallback(function ($id) {
            return $id === 1;
        });
        $objectManager = $this->getMockBuilder(ObjectManager::class)
            ->disableOriginalConstructor()->onlyMethods(['get'])->getMock();
        $objectManager->expects($this->once())->method('get')->with(Data::class)->willReturn($helper);
        $instance = new ReflectionProperty(ObjectManager::class, '_instance');
        $previousInstance = $instance->getValue();
        ObjectManager::setInstance($objectManager);
        try {
            $management = new class ($repository) extends ProductManagement {
                public function __construct(ProductInterface $repository)
                {
                    parent::__construct($repository);
                }
            };
            $items = $management->findOrCreateProductsToSubscription($this->createOrder());
            $this->assertSame(1, $items[1]['cycles'] ?? null);
            $this->assertArrayNotHasKey('cycles', $items[0]);
        } finally {
            $instance->setValue(null, $previousInstance);
        }
    }

    private function createManagement()
    {
        $repository = $this->createStub(ProductInterface::class);
        $repository->method('findOrCreateProduct')->willReturnMap([
            ['subscription', 'subscription', 'simple', 101],
            ['subscription', 'subscription', 'bundle', 100],
            ['child', 'child', 'simple', 101],
            ['one-off', 'one-off', 'simple', 202]
        ]);
        $helper = $this->createStub(Data::class);
        $helper->method('isVindiPlan')->willReturnCallback(function ($id) {
            return $id === 1;
        });

        return new ProductManagement($repository, $helper);
    }

    private function createOrder($selectedPlan = false, $bundle = false)
    {
        $items = [];
        $products = [['subscription', 50.0, 'simple', 1], ['one-off', 20.0, 'simple', 2]];
        if ($bundle) {
            $products = [
                ['subscription', 50.0, 'bundle', 1],
                ['child', 50.0, 'simple', 5],
                ['one-off', 20.0, 'simple', 2]
            ];
        }
        foreach ($products as $index => $data) {
            $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()
                ->onlyMethods(['getTypeId'])->getMock();
            $product->expects($this->once())->method('getTypeId')->willReturn($data[2]);
            $item = $this->getMockBuilder(Item::class)->disableOriginalConstructor()
                ->onlyMethods(['getProduct'])->getMock();
            $item->expects($this->once())->method('getProduct')->willReturn($product);
            $item->setData([
                'product_id' => $selectedPlan ? 10 + $data[3] : $data[3],
                'sku' => $data[0], 'name' => $data[0], 'price' => $data[1], 'qty_ordered' => 1,
                'product_options' => $selectedPlan && $index === 0
                    ? ['info_buyRequest' => ['selected_plan_id' => 7]] : []
            ]);
            if ($bundle && $index === 1) {
                $item->setParentItem($items[0]);
            }
            $items[] = $item;
        }
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()
            ->onlyMethods(['getItems'])->getMock();
        $order->expects($this->once())->method('getItems')->willReturn($items);
        $order->setData(['tax_amount' => 0, 'discount_amount' => 0, 'shipping_amount' => 0]);

        return $order;
    }
}
