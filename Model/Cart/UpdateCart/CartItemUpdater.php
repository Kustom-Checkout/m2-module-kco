<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kco\Model\Cart\UpdateCart;

use Klarna\AdminSettings\Model\Configurations\Kco\Checkout as CheckoutConfiguration;
use Klarna\Logger\Api\LoggerInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;

/**
 * Applies the quantity changes and removals of a Kustom cart update to the quote (KUSTOM-114)
 *
 * The stock, min/max sale qty, qty increment and decimal rules are the ones of Magento: setting the quantity fires
 * the CatalogInventory validation which marks the item or the quote with an error. In that case nothing is saved.
 * The quote object is then dirty: the caller must answer with an error and must not use it any further.
 */
class CartItemUpdater
{
    /**
     * Text of the answer for every failure which must not show its details to Kustom
     */
    public const GENERIC_ERROR_TEXT = 'The cart could not be updated.';

    /**
     * @var CartRepositoryInterface
     */
    private CartRepositoryInterface $cartRepository;
    /**
     * @var CheckoutConfiguration
     */
    private CheckoutConfiguration $checkoutConfiguration;
    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;
    /**
     * @var ProductRepositoryInterface
     */
    private ProductRepositoryInterface $productRepository;

    /**
     * @param CartRepositoryInterface $cartRepository
     * @param CheckoutConfiguration $checkoutConfiguration
     * @param LoggerInterface $logger
     * @param ProductRepositoryInterface $productRepository
     * @codeCoverageIgnore
     */
    public function __construct(
        CartRepositoryInterface $cartRepository,
        CheckoutConfiguration $checkoutConfiguration,
        LoggerInterface $logger,
        ProductRepositoryInterface $productRepository
    ) {
        $this->cartRepository = $cartRepository;
        $this->checkoutConfiguration = $checkoutConfiguration;
        $this->logger = $logger;
        $this->productRepository = $productRepository;
    }

    /**
     * Applying the changes, recollecting the totals and saving the quote
     *
     * @param CartInterface $quote
     * @param ItemChange[] $changes
     * @return void
     * @throws UpdateRefusedException
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function apply(CartInterface $quote, array $changes): void
    {
        $this->assertAllowed($quote);

        $targets = $this->resolveTargets($quote, $changes);
        $additions = $this->resolveAdditions($quote, $changes);
        $this->assertCartStaysFilled($quote, $targets, $additions);

        foreach ($targets as $target) {
            if ($target['qty'] === 0) {
                $quote->removeItem((int) $target['item']->getItemId());
                continue;
            }
            try {
                $target['item']->setQty($target['qty']);
            } catch (LocalizedException $e) {
                throw new UpdateRefusedException(__($e->getMessage()), $e);
            }
        }

        foreach ($additions as $addition) {
            try {
                $result = $quote->addProduct($addition['product'], $addition['qty']);
            } catch (LocalizedException $e) {
                // e.g. the stock check of MSI ("not enough items for sale"): Magento's message goes to the answer
                throw new UpdateRefusedException(__($e->getMessage()), $e);
            }
            if (is_string($result)) {
                throw new UpdateRefusedException(__($result));
            }
        }

        $this->recollect($quote);
        $this->assertNoErrors($quote);

        $this->cartRepository->save($quote);
        $this->logger->info('UpdateCart: applied ' . (count($targets) + count($additions)) . ' change(s)');
    }

    /**
     * Refusing when the quote can not be changed at all (inactive quote, full checkout off), also without any change
     *
     * @param CartInterface $quote
     * @return void
     * @throws UpdateRefusedException
     */
    public function assertAllowed(CartInterface $quote): void
    {
        /** @var Quote $quote */
        if (!$quote->getIsActive()) {
            throw new UpdateRefusedException(__('The cart is not active anymore.'));
        }

        if (!$this->checkoutConfiguration->isUseFullCheckout($quote->getStore())) {
            throw new UpdateRefusedException(__('The cart can not be changed in this checkout.'));
        }
    }

    /**
     * Matching the changes of existing items with the visible quote items before anything is touched
     *
     * @param Quote $quote
     * @param ItemChange[] $changes
     * @return array<int, array{item: Item, qty: int}> indexed by the quote item id
     * @throws UpdateRefusedException
     */
    private function resolveTargets(Quote $quote, array $changes): array
    {
        $visibleItems = [];
        foreach ($quote->getAllVisibleItems() as $item) {
            $visibleItems[(int) $item->getItemId()] = $item;
        }

        $targets = [];
        foreach ($changes as $change) {
            if ($change->isAddition()) {
                continue;
            }
            $itemId = (int) $change->getQuoteItemId();
            if (!isset($visibleItems[$itemId])) {
                throw new UpdateRefusedException(__('The cart line was not found.'));
            }
            $targets[$itemId] = ['item' => $visibleItems[$itemId], 'qty' => $change->getTargetQty()];
        }

        return $targets;
    }

    /**
     * Loading and validating the products to add before anything is touched
     *
     * @param Quote $quote
     * @param ItemChange[] $changes
     * @return array<int, array{product: Product, qty: int}>
     * @throws UpdateRefusedException
     */
    private function resolveAdditions(Quote $quote, array $changes): array
    {
        $additions = [];
        foreach ($changes as $change) {
            if (!$change->isAddition()) {
                continue;
            }
            $additions[] = [
                'product' => $this->loadAddableProduct($quote, $change->getReference()),
                'qty' => $change->getTargetQty()
            ];
        }

        return $additions;
    }

    /**
     * Loading the product by its exact SKU for the store of the quote, refusing everything which can not be added
     *
     * @param Quote $quote
     * @param string $sku
     * @return Product
     * @throws UpdateRefusedException
     */
    private function loadAddableProduct(Quote $quote, string $sku): Product
    {
        $storeId = (int) $quote->getStoreId();
        try {
            /** @var Product $product */
            $product = $this->productRepository->get($sku, false, $storeId, true);
        } catch (NoSuchEntityException $e) {
            throw new UpdateRefusedException(__('The product of the cart line was not found.'));
        }

        $websiteId = (int) $quote->getStore()->getWebsiteId();
        if (!in_array($product->getTypeId(), ['simple', 'virtual'], true)
            || (int) $product->getStatus() !== Status::STATUS_ENABLED
            || !$product->isVisibleInSiteVisibility()
            || !in_array($websiteId, array_map('intval', $product->getWebsiteIds()), true)
            || !$product->isSalable()
        ) {
            throw new UpdateRefusedException(__('The product of the cart line is not available.'));
        }

        if ($product->getTypeInstance()->hasRequiredOptions($product)) {
            throw new UpdateRefusedException(__('The product of the cart line needs options and can not be added.'));
        }

        // Undo re-adds by SKU only, so the custom options of the removed line would be lost
        if ((bool) $product->getHasOptions()) {
            throw new UpdateRefusedException(
                __('The product of the cart line has options which can not be restored, so it can not be added again.')
            );
        }

        return $product;
    }

    /**
     * An order without lines is not valid for Kustom, so removing the last visible item is refused
     *
     * @param Quote $quote
     * @param array $targets array<int, array{item: Item, qty: int}> indexed by the quote item id
     * @param array $additions products which are added, so the cart is never empty afterwards
     * @return void
     * @throws UpdateRefusedException
     */
    private function assertCartStaysFilled(Quote $quote, array $targets, array $additions): void
    {
        if ($targets === [] || $additions !== []) {
            return;
        }

        foreach ($quote->getAllVisibleItems() as $item) {
            $itemId = (int) $item->getItemId();
            if (!isset($targets[$itemId]) || $targets[$itemId]['qty'] > 0) {
                return;
            }
        }

        throw new UpdateRefusedException(__('The last item of the cart can not be removed.'));
    }

    /**
     * Collecting the totals and the shipping rates
     *
     * The shipping method on the quote is the one Kustom selected (the full checkout always uses KSS). It is kept:
     * Kustom runs the shipping method update callback itself after the cart update.
     *
     * @param Quote $quote
     * @return void
     */
    private function recollect(Quote $quote): void
    {
        if (!$quote->isVirtual()) {
            $quote->getShippingAddress()->setCollectShippingRates(true);
        }
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
    }

    /**
     * Refusing with the message of Magento when an item or the quote has an error (stock, qty rules, ...)
     *
     * @param Quote $quote
     * @return void
     * @throws UpdateRefusedException
     */
    private function assertNoErrors(Quote $quote): void
    {
        foreach ($quote->getAllItems() as $item) {
            if ($item->isDeleted() || !$item->getHasError()) {
                continue;
            }
            $message = (string) $item->getMessage();
            throw new UpdateRefusedException(__($message !== '' ? $message : 'The requested qty is not available.'));
        }

        if ($quote->getHasError()) {
            foreach ($quote->getErrors() as $error) {
                throw new UpdateRefusedException(__((string) $error->getText()));
            }
            // phpcs:ignore Magento2.Translation.ConstantUsage.VariableTranslation
            throw new UpdateRefusedException(new Phrase(self::GENERIC_ERROR_TEXT));
        }
    }
}
