<?php

namespace Vindi\Payment\Model\Vindi;

use Magento\Sales\Model\Order;
use Vindi\Payment\Api\ProductManagementInterface;
use Vindi\Payment\Api\ProductInterface;
use Magento\Catalog\Api\Data\ProductInterface as MagentoProductInterface;
use Magento\Framework\App\ObjectManager;
use Vindi\Payment\Helper\Data;

/**
 * Class ProductManagement
 * @package Vindi\Payment\Model\Vindi
 */
class ProductManagement implements ProductManagementInterface
{
    /**
     * @var ProductInterface
     */
    private $productRepository;

    private $helperData;

    private $subscriptionMapping = false;

    /**
     * ProductManagement constructor.
     * @param ProductInterface $productRepository
     * @param Data|null $helperData
     */
    public function __construct(
        ProductInterface $productRepository,
        ?Data $helperData = null
    ) {
        $this->productRepository = $productRepository;
        $this->helperData = $helperData;
    }

    /**
     * @inheritDoc
     */
    public function findOrCreateProductsToSubscription(Order $order)
    {
        $list = [];
        $discounts = [];

        $subscriptionMapping = $this->subscriptionMapping;
        $this->subscriptionMapping = true;
        try {
            $items = $this->findOrCreateProductsFromOrder($order);
        } finally {
            $this->subscriptionMapping = $subscriptionMapping;
        }
        foreach ($items as $item) {
            if ($item['amount'] < 0) {
                array_push($discounts, [
                    'discount_type' => 'amount',
                    'amount' => $item['amount'] * -1
                ]);

                continue;
            }

            $productItem = [
                'product_id' => $item['product_id'],
                'quantity' => 1,
                'pricing_schema' => [
                    'price' => $item['amount']
                ]
            ];
            if (isset($item['cycles'])) {
                $productItem['cycles'] = $item['cycles'];
            }
            array_push($list, $productItem);
        }

        if (!empty($discounts)) {
            foreach ($discounts as $discount) {
                $list[0]['discounts'][] = $discount;
            }
        }

        return $list;
    }

    /**
     * @inheritDoc
     */
    public function findOrCreateProductsFromOrder(Order $order)
    {
        $list = [];
        foreach ($order->getItems() as $item) {
            $productType = $item->getProduct()->getTypeId();
            $vindiProductId = $this->productRepository
                ->findOrCreateProduct($item->getSku(), $item->getName(), $productType);

            $oneOff = false;
            if ($this->subscriptionMapping) {
                $planItem = $item->getParentItem() ?: $item;
                $options = $planItem->getProductOptions();
                if ($this->helperData === null) {
                    $this->helperData = ObjectManager::getInstance()->get(Data::class);
                }
                $oneOff = empty($options['info_buyRequest']['selected_plan_id'])
                    && !$this->helperData->isVindiPlan($planItem->getProductId());
            }

            for ($i = 0; $i < $item->getQtyOrdered(); $i++) {
                $itemPrice = $this->getItemPrice($item, $productType);

                if (! $itemPrice)
                    continue;

                $productItem = [
                    'product_id' => $vindiProductId,
                    'amount' => $itemPrice
                ];
                if ($oneOff) {
                    $productItem['cycles'] = 1;
                }
                array_push($list, $productItem);
            }
        }

        $list = $this->buildTax($list, $order);
        $list = $this->buildDiscount($list, $order);
        $list = $this->buildShipping($list, $order);

        return $list;
    }

    private function getItemPrice($item, $productType)
    {
        if ('bundle' == $productType)
            return 0;

        return $item->getPrice();
    }

    /**
     * @param array $list
     * @param Order $order
     * @return array
     */
    private function buildTax(array $list, Order $order)
    {
        if ($order->getTaxAmount() > 0) {
            $productId = $this->productRepository->findOrCreateProduct('taxa', 'Taxa');
            array_push($list, [
                'product_id' => $productId,
                'amount' => $order->getTaxAmount()
            ]);
        }

        return $list;
    }

    /**
     * @param array $list
     * @param Order $order
     * @return array
     */
    private function buildDiscount(array $list, Order $order)
    {
        if ($order->getDiscountAmount() < 0) {
            $productId = $this->productRepository->findOrCreateProduct('cupom', 'Cupom de Desconto');
            array_push($list, [
                'product_id' => $productId,
                'amount' => $order->getDiscountAmount()
            ]);
        }

        return $list;
    }

    /**
     * @param array $list
     * @param Order $order
     * @return array
     */
    private function buildShipping(array $list, Order $order)
    {
        if ($order->getShippingAmount() > 0) {
            $productId = $this->productRepository->findOrCreateProduct('frete', 'frete');
            array_push($list, [
                'product_id' => $productId,
                'amount' => $order->getShippingAmount()
            ]);
        }

        return $list;
    }

    /**
     * Find or create a product directly in Vindi Payments by providing the Magento product
     *
     * @param MagentoProductInterface $product
     * @return int Vindi Product ID
     */
    public function findOrCreate(MagentoProductInterface $product)
    {
        $sku = $product->getSku();
        $name = $product->getName();
        $type = $product->getTypeId();

        return $this->productRepository->findOrCreateProduct($sku, $name, $type);
    }
}
