<?php

namespace Ls\Omni\Helper;

use Exception;
use \Ls\Core\Model\LSR;
use \Ls\Omni\Client\Ecommerce\Entity;
use \Ls\Omni\Client\Ecommerce\Entity\OneList;
use \Ls\Omni\Client\Ecommerce\Entity\OneListCalculateResponse;
use \Ls\Omni\Client\Ecommerce\Entity\OneListItem;
use \Ls\Omni\Client\Ecommerce\Entity\OneListItemModify;
use \Ls\Omni\Client\Ecommerce\Entity\Order;
use \Ls\Omni\Client\Ecommerce\Operation;
use \Ls\Omni\Client\Ecommerce\Operation\OneListItemModify as OneListItemModifyOperation;
use \Ls\Omni\Client\ResponseInterface;
use \Ls\Omni\Exception\InvalidEnumException;
use Magento\Catalog\Model\Product\Type;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;

/**
 * Useful helper functions for basket
 *
 */
class BasketHelper extends AbstractHelperOmni
{
    /** @var null|string */
    public $store_id = null;

    /** @var string */
    public string $couponCode = '';

    /**
     * @var boolean
     */
    public $calculateBasket;

    /**
     * Initialize specific properties
     *
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();
        $this->calculateBasket = $this->lsr->getPlaceToCalculateBasket();
    }

    /**
     * Compared a OneList with a quote and returns an array which contains
     * the items present only in the quote and only in the OneList (basket)
     * @param OneList $oneList
     * @param Quote $quote
     * @return array
     */
    public function compare(OneList $oneList, Quote $quote)
    {
        /** @var Entity\OneListItem[] $onlyInOneList */
        /** @var Entity\OneListItem[] $onlyInQuote */
        $onlyInOneList = [];
        $onlyInQuote   = [];

        /** @var Item[] $quoteItems */
        $cache      = [];
        $quoteItems = $quote->getAllVisibleItems();

        /** @var Entity\OneListItem[] $oneListItems */
        $oneListItems = !($oneList->getItems()->getOneListItem() == null)
            ? $oneList->getItems()->getOneListItem()
            : [];

        foreach ($oneListItems as $oneListItem) {
            $found = false;

            foreach ($quoteItems as $quoteItem) {
                $isConfigurable = $quoteItem->getProductType()
                    == Configurable::TYPE_CODE;
                if (isset($cache[$quoteItem->getId()]) || $isConfigurable) {
                    continue;
                }
                // @codingStandardsIgnoreStart
                $productLsrId = $this->productFactory->create()
                    ->load($quoteItem->getProduct()->getId())
                    ->getData('lsr_id');
                // @codingStandardsIgnoreEnd
                $quote_has_item = $productLsrId == $oneListItem->getItem()->getId();
                $qi_qty         = $quoteItem->getData('qty');
                $item_qty       = (int)($oneListItem->getQuantity());
                $match          = $quote_has_item && ($qi_qty == $item_qty);

                if ($match) {
                    $cache[$quoteItem->getId()] = $found = true;
                    break;
                }
            }

            // if found is still false, the item is not present in the quote
            if (!$found) {
                $onlyInOneList[] = $oneListItem;
            }
        }

        foreach ($quoteItems as $quoteItem) {
            $isConfigurable = $quoteItem->getProductType()
                == Configurable::TYPE_CODE;

            // if the item is in the cache, it is present in the oneList and the quote
            if (isset($cache[$quoteItem->getId()]) || $isConfigurable) {
                continue;
            }
            $onlyInQuote[] = $quoteItem;
        }

        return [$onlyInQuote, $onlyInOneList];
    }

    /**
     * This function is overriding in hospitality module
     *
     * Populating items in the oneList from magneto quote
     * @param Quote $quote
     * @param OneList $oneList
     * @return OneList
     * @throws NoSuchEntityException
     */
    public function setOneListQuote(Quote $quote, OneList $oneList)
    {
        $quoteItems = $quote->getAllVisibleItems();

        // @codingStandardsIgnoreLine
        $items = new Entity\ArrayOfOneListItem();

        $itemsArray = [];

        foreach ($quoteItems as $quoteItem) {
            $children = [];
            $isBundle = 0;
            if ($quoteItem->getProductType() == Type::TYPE_BUNDLE) {
                $children = $quoteItem->getChildren();
                $isBundle = 1;
            } else {
                $children[] = $quoteItem;
            }

            foreach ($children as $child) {
                if ($child->getProduct()->isInStock()) {
                    list($itemId, $variantId, $uom, $barCode) =
                        $this->itemHelper->getItemAttributesGivenQuoteItem($child);
                    $match              = false;
                    $giftCardIdentifier = $this->lsr->getGiftCardIdentifiers();

                    if (in_array($itemId, explode(',', $giftCardIdentifier))) {
                        foreach ($itemsArray as $itemArray) {
                            if ($itemArray->getId() == $child->getItemId()) {
                                $itemArray->setQuantity($itemArray->getQuantity() + $quoteItem->getData('qty'));
                                $match = true;
                                break;
                            }
                        }
                    } else {
                        foreach ($itemsArray as $itemArray) {
                            if (is_numeric($itemArray->getId()) ?
                                $itemArray->getId() == $child->getItemId() :
                                ($itemArray->getItemId() == $itemId &&
                                    $itemArray->getVariantId() == $variantId &&
                                    $itemArray->getUnitOfMeasureId() == $uom &&
                                    $itemArray->getBarcodeId() == $barCode)
                            ) {
                                $itemArray->setQuantity($itemArray->getQuantity() + $quoteItem->getData('qty'));
                                $match = true;
                                break;
                            }
                        }
                    }

                    if (!$match) {
                        if (in_array($itemId, explode(',', $giftCardIdentifier))) {
                            $price  = $quoteItem->getPrice();
                        } else {
                            $price = $quoteItem->getProduct()->getPrice();
                        }
                        
                        $price  = $this->itemHelper->convertToCurrentStoreCurrency($price);
                        $qty    = $isBundle ? $child->getData('qty') * $quoteItem->getData('qty') :
                            $quoteItem->getData('qty');
                        $amount = $this->itemHelper->convertToCurrentStoreCurrency($quoteItem->getPrice() * $qty);
                        // @codingStandardsIgnoreLine
                        $list_item = (new Entity\OneListItem())
                            ->setQuantity($qty)
                            ->setItemId($itemId)
                            ->setId($child->getItemId())
                            ->setBarcodeId($barCode)
                            ->setVariantId($variantId)
                            ->setUnitOfMeasureId($uom)
                            ->setAmount($amount)
                            ->setPrice($price)
                            ->setImmutable(true);

                        $itemsArray[] = $list_item;
                    }
                }
            }
        }
        $items->setOneListItem($itemsArray);

        $oneList->setItems($items)
            ->setPublishedOffers($this->_offers());

        $this->setOneListInCustomerSession($oneList);

        return $oneList;
    }

    /**
     * Get Order Lines and Discount Lines
     *
     * @param Quote $quote
     * @return array
     * @throws InvalidEnumException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getOrderLinesQuote(Quote $quote)
    {
        // @codingStandardsIgnoreLine
        $orderLinesArray = new Entity\ArrayOfOrderLine();
        $basketResponse  = $quote->getBasketResponse();
        $discountsArray  = [];
        $itemsArray      = [];
        if (!empty($basketResponse)) {
            // phpcs:ignore Magento2.Security.InsecureFunction.FoundWithAlternative
            $basketData     = unserialize($basketResponse);
            $discountsArray = $basketData->getOrderDiscountLines();
            $itemsArray     = $basketData->getOrderLines();
        }

        $quoteItems = $quote->getAllVisibleItems();

        if (empty($itemsArray)) {
            $lineNumber = 10000;
            foreach ($quoteItems as $quoteItem) {
                list($itemId, $variantId, $uom) = $this->itemHelper->getComparisonValues(
                    $quoteItem->getSku()
                );
                $priceIncTax  = $discountPercentage = $discount = null;
                $regularPrice = $quoteItem->getOriginalPrice();
                $finalPrice   = $quoteItem->getPriceInclTax();

                if ($finalPrice < $regularPrice) {
                    $priceIncTax        = $regularPrice;
                    $discount           = ($regularPrice - $finalPrice) * $quoteItem->getData('qty');
                    $discountPercentage = (($regularPrice - $finalPrice) / $regularPrice) * 100;
                }

                if ($quoteItem->getDiscountAmount() > 0) {
                    if (!$discount && !$discountPercentage) {
                        $discount           = $quoteItem->getDiscountAmount();
                        $discountPercentage = $quoteItem->getDiscountPercent();

                        if ($discountPercentage == 0) {
                            $rowTotalInclTax    = $quoteItem->getRowTotalInclTax();
                            $discountPercentage = ($discount / $rowTotalInclTax) * 100;
                        }
                    } else {
                        $rowTotalInclTax    = $quoteItem->getRowTotalInclTax() + $discount;
                        $discount           += $quoteItem->getDiscountAmount();
                        $discountPercentage = ($discount / $rowTotalInclTax) * 100;
                    }
                }

                // @codingStandardsIgnoreLine
                $orderLine = (new Entity\OrderLine())
                    ->setValidateTax(1)
                    ->setLineNumber($lineNumber)
                    ->setQuantity($quoteItem->getData('qty'))
                    ->setItemId($itemId)
                    ->setId('')
                    ->setVariantId($variantId)
                    ->setUomId($uom)
                    ->setLineType(Entity\Enum\LineType::ITEM)
                    ->setAmount($quoteItem->getRowTotalInclTax() - $quoteItem->getDiscountAmount())
                    ->setNetAmount($quoteItem->getRowTotal())
                    ->setPrice($priceIncTax ?? $quoteItem->getPriceInclTax())
                    ->setNetPrice($quoteItem->getPrice())
                    ->setTaxAmount($quoteItem->getTaxAmount())
                    ->setDiscountAmount($discount)
                    ->setDiscountPercent($discountPercentage);

                $itemsArray[] = $orderLine;
                if ($discountPercentage && $discount) {
                    $orderDiscountLine = (new Entity\OrderDiscountLine())
                        ->setDiscountAmount($discount)
                        ->setDiscountPercent($discountPercentage)
                        ->setDiscountType(Entity\Enum\DiscountType::LINE)
                        ->setLineNumber($lineNumber);
                    $discountsArray[]  = $orderDiscountLine;
                }

                $lineNumber += 10000;
            }
            $orderLinesArray->setOrderLine($itemsArray);
        }

        return [
            'orderLinesArray'         => ($basketResponse) ? $itemsArray : $orderLinesArray,
            'orderDiscountLinesArray' => $discountsArray
        ];
    }

    /**
     * @return Entity\ArrayOfOneListPublishedOffer
     */
    public function _offers()
    {
        // @codingStandardsIgnoreLine
        return new Entity\ArrayOfOneListPublishedOffer();
    }

    /**
     * Generating commerce services wishlist from magento wishlist
     *
     * @param OneList $oneList
     * @param array $wishlistItems
     * @return OneList
     * @throws NoSuchEntityException
     */
    public function addProductToExistingWishlist(OneList $oneList, $wishlistItems)
    {
        // @codingStandardsIgnoreLine
        $items = new Entity\ArrayOfOneListItem();
        $itemsArray = [];

        foreach ($wishlistItems as $item) {
            $lineNo = $item->getWishlistItemId();
            if ($item->getOptionByCode('simple_product')) {
                $product = $item->getOptionByCode('simple_product')->getProduct();
            } else {
                $product = $item->getProduct();
            }
            list($itemId, $variantId, $uom, $barCode) = $this->itemHelper->getComparisonValues(
                $product->getSku()
            );
            $qty = $item->getData('qty');
            // @codingStandardsIgnoreLine
            $list_item = (new Entity\OneListItem())
                ->setQuantity($qty)
                ->setItemId($itemId)
                ->setId($lineNo)
                ->setBarcodeId($barCode)
                ->setVariantId($variantId)
                ->setUnitOfMeasureId($uom)
                ->setLineNumber($lineNo);

            $itemsArray[] = $list_item;
        }
        $items->setOneListItem($itemsArray);
        $oneList->setItems($items);

        return $oneList;
    }

    /**
     * Handle adding a single product to the wishlist
     *
     * @param DataObject $buyRequest
     * @param int $productId
     * @param float $qty
     * @param OneList $oneList
     * @param array $oneListItems
     * @param array $wishlistItems
     * @return OneList
     * @throws NoSuchEntityException
     */
    public function handleSingleProductAdd($buyRequest, $productId, $qty, $oneList, $oneListItems, $wishlistItems)
    {
        try {
            $product = $this->productRepository->getById($productId);
        } catch (NoSuchEntityException $e) {
            return $oneList;
        }

        if (!empty($buyRequest->getSuperAttribute())) {
            $cartCandidates = $product->getTypeInstance()->processConfiguration($buyRequest, clone $product);

            foreach ($cartCandidates as $candidate) {
                if ($candidate->getParentProductId()) {
                    $product = $candidate;
                    break;
                }
            }
        }

        $selectedWishListItem = null;
        foreach ($wishlistItems as $wishlistItem) {
            $sku = $wishlistItem->getProduct()->getSku();
            $wishListProduct = $this->productRepository->get($sku);

            if ($wishListProduct->getId() == $product->getId()) {
                $selectedWishListItem = $wishlistItem;
                break;
            }
        }

        // The product was not added to the Magento wishlist (e.g. the add failed validation),
        // so there is nothing to sync to Central.
        if (!$selectedWishListItem) {
            return $oneList;
        }

        $lineNo = $selectedWishListItem->getWishlistItemId();

        [$itemId, $variantId, $uom, $barCode] = $this->getComparisonValuesForProduct($product);
        $found    = $this->findInOneListItems($oneListItems, $lineNo);
        $listItem = $this->buildOneListItem($itemId, $variantId, $uom, $barCode, $qty);

        if ($found) {
            $listItem->setLineNumber($found->getLineNumber());
        } else {
            if ($lineNo) {
                $listItem->setLineNumber($lineNo);
            }
        }

        return $this->executeOneListItemModify($listItem, $oneList, false) ?? $oneList;
    }

    /**
     * Handle updating quantities for multiple wishlist items
     *
     * @param array $qty
     * @param array $wishlistItems
     * @param OneList $oneList
     * @param array $oneListItems
     * @return mixed
     * @throws NoSuchEntityException
     */
    public function handleQtyUpdate($qty, $wishlistItems, $oneList, $oneListItems)
    {
        foreach ($qty as $key => $value) {
            $product = $lineNo = null;
            foreach ($wishlistItems as $wishListItem) {
                if ($wishListItem->getId() == $key) {
                    $lineNo = $wishListItem->getWishlistItemId();
                    $product = $wishListItem->getProduct();
                    break;
                }
            }

            if (!$product) {
                continue;
            }

            [$itemId, $variantId, $uom, $barCode] = $this->getComparisonValuesForProduct($product);
            $found    = $this->findInOneListItems($oneListItems, $lineNo);
            $listItem = $this->buildOneListItem($itemId, $variantId, $uom, $barCode, $value);

            if ($found) {
                $listItem->setLineNumber($found->getLineNumber());
            } else {
                if ($lineNo) {
                    $listItem->setLineNumber($lineNo);
                }
            }

            $oneList = $this->executeOneListItemModify($listItem, $oneList, false) ?? $oneList;
        }

        return $oneList;
    }

    /**
     * Handle removal of items no longer in the wishlist
     *
     * @param array $wishlistItems
     * @param OneList $oneList
     * @param array $oneListItems
     * @return mixed
     * @throws NoSuchEntityException
     */
    public function handleRemovedItems($wishlistItems, $oneList, $oneListItems)
    {
        foreach ($oneListItems as $oneListItem) {
            $currentItemId = $oneListItem->getItemId();
            $currentVariantId = $oneListItem->getVariantId();
            $found = false;

            foreach ($wishlistItems as $finalWishlistItem) {
                $product = $finalWishlistItem->getProduct();
                [$finalItemId, $finalVariantId] = $this->getComparisonValuesForProduct($product);

                if ($currentItemId == $finalItemId && $currentVariantId == $finalVariantId) {
                    $found = true;
                    break;
                }
            }

            if (!$found) {
                $oneList = $this->executeOneListItemModify($oneListItem, $oneList, true) ?? $oneList;
            }
        }

        return $oneList;
    }

    /**
     * Execute OneListItemModify operation and update session
     *
     * @param OneListItem $listItem
     * @param OneList $oneList
     * @param bool $remove
     * @return OneList|null
     */
    public function executeOneListItemModify($listItem, $oneList, bool $remove)
    {
        // @codingStandardsIgnoreLine
        $operation = new OneListItemModifyOperation();
        // @codingStandardsIgnoreLine
        $request = (new OneListItemModify())
            ->setItem($listItem)
            ->setOneListId($oneList->getId())
            ->setRemove($remove)
            ->setCalculate(false)
            ->setCardId($this->getCardId());

        $oneList = $operation->execute($request);

        if ($oneList && $oneList->getOneListItemModifyResult()) {
            $oneList = $oneList->getOneListItemModifyResult();
            $this->basketHelper->setWishListInCustomerSession($oneList);
            return $oneList;
        }

        return null;
    }

    /**
     * Build a OneListItem object
     *
     * @param string $itemId
     * @param string|null $variantId
     * @param string|null $uom
     * @param string|null $barCode
     * @param float $qty
     * @return OneListItem
     */
    public function buildOneListItem($itemId, $variantId, $uom, $barCode, $qty)
    {
        // @codingStandardsIgnoreLine
        return (new OneListItem())
            ->setQuantity($qty)
            ->setItemId($itemId)
            ->setId('')
            ->setBarcodeId($barCode)
            ->setVariantId($variantId)
            ->setUnitOfMeasureId($uom);
    }

    /**
     * Get card ID from customer session
     *
     * @return string
     */
    public function getCardId()
    {
        return $this->customerSession->getData(LSR::SESSION_CUSTOMER_CARDID) ?? '';
    }

    /**
     * Get comparison values from product SKU
     *
     * @param mixed $product
     * @return array
     * @throws NoSuchEntityException
     */
    public function getComparisonValuesForProduct($product)
    {
        return $this->itemHelper->getComparisonValues($product->getSku());
    }

    /**
     * Find a matching OneListItem in the list of items
     *
     * @param array $oneListItems
     * @param string $itemId
     * @param string $lineNo
     * @return OneListItem|false
     */
    public function findInOneListItems($oneListItems, $lineNo)
    {
        foreach ($oneListItems as $oneListItem) {
            if ($oneListItem->getLineNumber() == $lineNo
            ) {
                return $oneListItem;
            }
        }

        return false;
    }

    /**
     * Delete the wishlist in Central
     *
     * @param OneList $oneList
     * @return bool|null
     */
    public function delete(OneList $oneList)
    {
        // @codingStandardsIgnoreLine
        $entity = new Entity\OneListDeleteById();

        $entity->setOneListId($oneList->getId());
        // @codingStandardsIgnoreLine
        $request = new Operation\OneListDeleteById();

        /** @var  Entity\OneListDeleteByIdResponse $response */
        $response = $request->execute($entity);

        return $response ? $response->getOneListDeleteByIdResult() : false;
    }

    /**
     * Updating wishlist at omni side when there is any change in magento wishlist
     *
     * @param OneList $oneList
     * @return bool|OneList
     * @throws NoSuchEntityException
     */
    public function updateWishlistAtOmni(OneList $oneList)
    {
        return $this->saveWishlistToOmni($oneList);
    }

    /**
     * Save the wishlist to omni and set the response in session
     *
     * @param OneList $list
     * @return false|OneList|null
     * @throws NoSuchEntityException
     */
    public function saveWishlistToOmni(OneList $list)
    {
        // @codingStandardsIgnoreLine
        $operation = new Operation\OneListSave();

        $list->setStoreId($this->getDefaultWebStore());

        // @codingStandardsIgnoreLine
        $request = (new Entity\OneListSave())
            ->setOneList($list)
            ->setCalculate(false);

        /** @var Entity\OneListSaveResponse $response */
        $response = $operation->execute($request);
        if ($response) {
            $this->setWishListInCustomerSession($response->getOneListSaveResult());
            return $response->getOneListSaveResult();
        }
        return false;
    }

    /**
     * @return string|null
     * @throws NoSuchEntityException
     */
    public function getDefaultWebStore()
    {
        if ($this->store_id == null) {
            $this->store_id = $this->lsr->getActiveWebStore();
        }

        return $this->store_id;
    }

    /**
     * @param OneList $oneList
     * @return bool|Entity\OrderAvailabilityResponse|Entity\OrderCheckAvailabilityResponse|ResponseInterface
     * @throws NoSuchEntityException
     */
    public function availability(OneList $oneList)
    {
        $oneListItems = $oneList->getItems();
        $response     = false;

        if (!($oneListItems->getOneListItem() == null)) {
            $array = [];

            $count = 1;

            foreach ($oneListItems->getOneListItem() as $listItem) {
                $variant = $listItem->getVariant();
                $uom     = !($listItem->getUom() == null) ? $listItem->getUom()[0]->getId() : null;
                // @codingStandardsIgnoreLine
                $line    = (new Entity\OrderLineAvailability())
                    ->setItemId($listItem->getItem()->getId())
                    ->setLineType(Entity\Enum\LineType::ITEM)
                    ->setUomId($uom)
                    ->setLineNumber($count++)
                    ->setQuantity($listItem->getQuantity())
                    ->setVariantId(($variant == null) ? null : $variant->getId());
                $array[] = $line;
                unset($line);
            }
            // @codingStandardsIgnoreStart
            $lines = new Entity\ArrayOfOrderLineAvailability();
            $lines->setOrderLineAvailability($array);

            $cardId = $this->customerSession->getData(LSR::SESSION_CUSTOMER_CARDID);

            $request = (new Entity\OrderAvailabilityRequest())
                ->setStoreId($this->getDefaultWebStore())
                ->setCardId($cardId)
                ->setSourceType(Entity\Enum\SourceType::STANDARD)
                ->setItemNumberType(Entity\Enum\ItemNumberType::ITEM_NO)
                ->setOrderLineAvailabilityRequests($lines);
            $entity  = new Entity\OrderCheckAvailability();
            $entity->setRequest($request);
            $operation = new Operation\OrderCheckAvailability();
            // @codingStandardsIgnoreEnd
            $response = $operation->execute($entity);
        }

        return $response ? $response->getOrderCheckAvailabilityResult() : $response;
    }

    /**
     * @return string
     * @throws Exception
     */
    public function getCouponCode()
    {
        $quoteCoupon = $this->cart->getQuote()->getCouponCode();

        if (!($quoteCoupon == null)) {
            $this->couponCode = $quoteCoupon;
        }

        return $this->couponCode;
    }

    /**
     * Send coupon code to basket calculation
     * @param $couponCode
     * @return Entity\OneListCalculateResponse|Phrase|string|null
     * @throws InvalidEnumException
     * @throws NoSuchEntityException
     * @throws LocalizedException
     * @throws Exception
     */
    public function setCouponCode($couponCode)
    {
        $couponCode = trim($couponCode);
        if ($couponCode == "") {
            $this->couponCode = '';
            $this->setCouponQuote("");
            $this->update(
                $this->get()
            );
            $this->itemHelper->setDiscountedPricesForItems(
                $this->checkoutSession->getQuote(),
                $this->getBasketSessionValue()
            );

            return null;
        }
        $this->couponCode = $couponCode;
        $status           = $this->update(
            $this->get()
        );

        $checkCouponAmount = $this->dataHelper->orderBalanceCheck(
            $this->checkoutSession->getQuote()->getLsGiftCardNo(),
            $this->checkoutSession->getQuote()->getLsGiftCardAmountUsed(),
            $this->checkoutSession->getQuote()->getLsPointsSpent(),
            $status,
            false
        );

        if (!is_object($status) || $checkCouponAmount) {
            $this->couponCode = '';
            $this->update(
                $this->get()
            );
            $this->setCouponQuote($this->couponCode);
            $status = __("Coupon Code is not valid");
            if ($checkCouponAmount) {
                $status = $checkCouponAmount;
            }
            return $status;
        } elseif (!empty($status->getOrderDiscountLines()->getOrderDiscountLine())) {
            if (is_array($status->getOrderDiscountLines()->getOrderDiscountLine())) {
                foreach ($status->getOrderDiscountLines()->getOrderDiscountLine() as $orderDiscountLine) {
                    if ($orderDiscountLine->getDiscountType() == 'Coupon' || $orderDiscountLine->getCouponCode()
                        == $couponCode || $orderDiscountLine->getCouponBarcodeNo() == $couponCode) {
                        $status = "success";
                        $this->itemHelper->setDiscountedPricesForItems(
                            $this->checkoutSession->getQuote(),
                            $this->getBasketSessionValue()
                        );
                        $this->setCouponQuote($this->couponCode);
                    }
                }
            } else {
                if ($status->getOrderDiscountLines()->getOrderDiscountLine()->getDiscountType() == 'Coupon' ||
                    $status->getOrderDiscountLines()->getOrderDiscountLine()->getCouponCode() == $couponCode ||
                    $status->getOrderDiscountLines()->getOrderDiscountLine()->getCouponBarcodeNo() == $couponCode) {
                    $status = "success";
                    $this->itemHelper->setDiscountedPricesForItems(
                        $this->checkoutSession->getQuote(),
                        $this->getBasketSessionValue()
                    );
                    $this->setCouponQuote($this->couponCode);
                }
            }
            if (is_object($status)) {
                $status = __("Coupon Code is not valid for these item(s)");
            }

            return $status;
        } else {
            $this->setCouponQuote("");
            return __("Coupon Code is not valid for these item(s)");
        }
    }

    /**
     * @param $couponCode
     * @throws Exception
     */
    public function setCouponQuote($couponCode)
    {
        try {
            $cartQuote = $this->cart->getQuote();
            if (!empty($cartQuote->getId())) {
                $cartQuote->getShippingAddress()->setCollectShippingRates(true);
                $cartQuote->setCouponCode($couponCode);
                $cartQuote->collectTotals();
            }
            $this->quoteResourceModel->save($cartQuote);
        } catch (Exception $e) {
            $this->_logger->critical($e->getMessage());
        }
    }

    /**
     * @param OneList $oneList
     * @return Entity\OneListCalculateResponse|Order
     * @throws InvalidEnumException
     * @throws NoSuchEntityException
     */
    public function update(OneList $oneList)
    {
        return $this->calculate($oneList);
    }

    /**
     * @param OneList $list
     * @return bool|OneList
     * @throws NoSuchEntityException
     */
    public function saveToOmni(OneList $list)
    {
        // @codingStandardsIgnoreLine
        $operation = new Operation\OneListSave();
        $list->setStoreId($this->getDefaultWebStore());

        if (version_compare($this->lsr->getOmniVersion(), '4.19', '>')) {
            $list->setSalesType(LSR::SALE_TYPE_POS);
        }
        try {
            // @codingStandardsIgnoreLine
            $request = (new Entity\OneListSave())
                ->setOneList($list)
                ->setCalculate(true);
            /** @var Entity\OneListSaveResponse $response */
            $response = $operation->execute($request);
            if ($response) {
                $this->setOneListInCustomerSession($response->getOneListSaveResult());
                return $response->getOneListSaveResult();
            }
        } catch (Exception $e) {
            $this->_logger->critical($e->getMessage());
        }

        return false;
    }

    /**
     * This function is overriding in hospitality module
     * @param OneList $oneList
     * @return Entity\OneListCalculateResponse|Entity\Order
     * @throws InvalidEnumException|NoSuchEntityException
     * @throws Exception
     */
    public function calculate(OneList $oneList)
    {
        if (!$this->lsr->isLSR(
            $this->lsr->getCurrentStoreId(),
            false,
            $this->lsr->getBasketIntegrationOnFrontend()
        )) {
            return null;
        }

        if (empty($this->getCouponCode()) && $this->calculateBasket == 1
            && empty($this->getOneListCalculationFromCheckoutSession())) {
            return null;
        }

        $cardId = $oneList->getCardId();

        /** @var Entity\ArrayOfOneListItem $oneListItems */
        $oneListItems = $oneList->getItems();

        /** @var Entity\OneListCalculateResponse $response */
        $response = null;

        try {
            if (!($oneListItems->getOneListItem() == null)) {
                /** @var Entity\OneListItem || Entity\OneListItem[] $listItems */
                $listItems = $oneListItems->getOneListItem();

                if (!is_array($listItems)) {
                    /** Entity\ArrayOfOneListItem $items */
                    // @codingStandardsIgnoreLine
                    $items = new Entity\ArrayOfOneListItem();
                    $items->setOneListItem($listItems);
                    $listItems = $items;
                }
                // @codingStandardsIgnoreStart
                $oneListRequest = (new OneList())
                    ->setCardId($cardId)
                    ->setListType(Entity\Enum\ListType::BASKET)
                    ->setItems($listItems)
                    ->setStoreId($oneList->getStoreId());

                if (version_compare($this->lsr->getOmniVersion(), '4.19', '>')) {
                    $oneListRequest
                        ->setIsHospitality(false)
                        ->setSalesType(LSR::SALE_TYPE_POS);
                }

                if (version_compare($this->lsr->getOmniVersion(), '4.24', '>')) {
                    $oneListRequest->setShipToCountryCode($oneList->getShipToCountryCode() ?? null);
                }

                if ($this->lsr->shipToParamsInBasketCalculationIsEnabled()) {
                    $oneListRequest->setShipToCounty($oneList->getShipToCounty() ?? null);
                    $oneListRequest->setShipToPostCode($oneList->getShipToPostCode() ?? null);
                }

                if (version_compare($this->lsr->getOmniVersion(), '2023.08.1', '>=')) {
                    $oneListRequest->setCurrencyFactor($this->loyaltyHelper->getPointRate(null, null, true));
                    $oneListRequest->setCurrency($this->lsr->getStoreCurrencyCode());
                }

                /** @var Entity\OneListCalculate $entity */
                if ($this->getCouponCode() != "" and $this->getCouponCode() != null) {
                    $offer  = new Entity\OneListPublishedOffer();
                    $offers = new Entity\ArrayOfOneListPublishedOffer();
                    $offers->setOneListPublishedOffer($offer);
                    $offer->setId($this->getCouponCode());
                    $offer->setType("Coupon");
                    $oneListRequest->setPublishedOffers($offers);
                } else {
                    $oneListRequest->setPublishedOffers($this->_offers());
                }

                $entity = new Entity\OneListCalculate();
                $entity->setOneList($oneListRequest);
                $request = new Operation\OneListCalculate();
                // @codingStandardsIgnoreEnd

                /** @var  Entity\OneListCalculateResponse $response */
                $response = $request->execute($entity);
            }
        } catch (Exception $e) {
            $this->_logger->critical($e->getMessage());
        }
        if (($response === null)) {
            // @codingStandardsIgnoreLine
            $oneListCalResponse = new Entity\OneListCalculateResponse();
            $this->setOneListCalculationInCheckoutSession($response);
            return $oneListCalResponse->getResult();
        }
        if ($response && property_exists($response, "OneListCalculateResult")) {
            // @codingStandardsIgnoreLine
            $this->setOneListCalculationInCheckoutSession($response->getResult());
            return $response->getResult();
        }
        if (is_object($response)) {
            $this->setOneListCalculationInCheckoutSession($response->getResult());
            return $response->getResult();
        } else {
            return $response;
        }
    }

    /**
     * Create a new oneList for syncing from admin/cron
     *
     * @param $customerEmail
     * @param $websiteId
     * @param $isGuest
     * @return bool|OneList
     * @throws InvalidEnumException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getOneListAdmin($customerEmail, $websiteId, $isGuest)
    {
        $cardId = '';

        if (!$isGuest) {
            $customer = $this->customerFactory->create()->setWebsiteId($websiteId)->loadByEmail($customerEmail);

            if (!empty($customer->getData('lsr_cardid'))) {
                $cardId = $customer->getData('lsr_cardid');
            }
        }
        $webStore       = $this->lsr->getWebsiteConfig(LSR::SC_SERVICE_STORE, $websiteId);
        $this->store_id = $webStore;
        // @codingStandardsIgnoreStart
        /** @var OneList $list */
        $list = (new OneList())
            ->setCardId($cardId)
            ->setDescription('OneList Magento')
            ->setListType(Entity\Enum\ListType::BASKET)
            ->setItems(new Entity\ArrayOfOneListItem())
            ->setPublishedOffers($this->_offers())
            ->setStoreId($webStore);

        return $list;
        // @codingStandardsIgnoreEnd
    }

    /**
     * @param null $id
     * @return array|bool|OneList|OneList[]|mixed|null
     * @throws InvalidEnumException
     * @throws NoSuchEntityException
     */
    public function get($id = null)
    {
        /** @var OneList $list */
        $list = null;

        //check if onelist is created and stored in session. if it is, than return it.
        if ($this->getOneListFromCustomerSession()) {
            if ($id) {
                if ($id == $this->getOneListFromCustomerSession()->getId()) {
                    return $this->getOneListFromCustomerSession();
                }
            } else {
                return $this->getOneListFromCustomerSession();
            }
        }

        /** @var Entity\MemberContact $loginContact */
        // For logged in users check if onelist is already stored in registry.
        if ($loginContact = $this->registry->registry(LSR::REGISTRY_LOYALTY_LOGINRESULT)) {
            try {
                if ($loginContact->getOneLists()->getOneList() instanceof OneList) {
                    $this->setOneListInCustomerSession($loginContact->getOneLists()->getOneList());
                    return $loginContact->getOneLists()->getOneList();
                } else {
                    if ($loginContact->getOneLists() instanceof Entity\ArrayOfOneList) {
                        foreach ($loginContact->getOneLists()->getOneList() as $oneList) {
                            if ($oneList->getListType() == Entity\Enum\ListType::BASKET
                                && $oneList->getStoreId() == $this->getDefaultWebStore()
                            ) {
                                $this->setOneListInCustomerSession($oneList);

                                return $oneList;
                            }
                        }
                    }
                }
            } catch (Exception $e) {
                $this->_logger->critical($e);
            }
        }
        if ($id) {
            try {
                $entity = new Entity\OneListGetById();
                $entity->setId($id);
                $entity->setIncludeLines(true);
                $request  = new Operation\OneListGetById();
                $response = $request->execute($entity);
                return $response->getOneListGetByIdResult();
            } catch (Exception $e) {
                $this->_logger->critical($e);
            }
        }

        /** If no list found from customer session or registered user then get from omni */
        if ($list == null) {
            return $this->fetchFromOmni();
        }
        return null;
    }

    /**
     * Get oneList from omni by id. This function is used for fetching the onelist for guest users and also for logged in users if the onelist is not stored in session or registry
     *
     * @param string $oneListId
     * @return OneList
     */
    public function getOneListById($oneListId)
    {
        if ($oneListId) {
            try {
                $entity = new Entity\OneListGetById();
                $entity->setId($oneListId);
                $entity->setIncludeLines(true);
                $request  = new Operation\OneListGetById();
                $response = $request->execute($entity);
            } catch (Exception $e) {
                $this->_logger->critical($e);
            }
        }

        return $response?->getOneListGetByIdResult();
    }
    /**
     * @return array|bool|OneList|OneList[]|mixed
     * @throws InvalidEnumException|NoSuchEntityException
     */
    public function fetchFromOmni()
    {
        // if guest, then empty card id
        $cardId = (!($this->customerSession->getData(LSR::SESSION_CUSTOMER_CARDID) == null)
            ? $this->customerSession->getData(LSR::SESSION_CUSTOMER_CARDID) : '');

        $store_id = $this->getDefaultWebStore();

        /**
         * only those users who either does not have onelist created or
         * is guest user will come up here so for them lets create a new one.
         * for those lets create new list with no items and the existing offers and coupons
         */

        // @codingStandardsIgnoreStart
        $list = (new OneList())
            ->setCardId($cardId)
            ->setDescription('OneList Magento')
            ->setListType(Entity\Enum\ListType::BASKET)
            ->setItems(new Entity\ArrayOfOneListItem())
            ->setPublishedOffers($this->_offers())
            ->setStoreId($store_id);
        // @codingStandardsIgnoreEnd

        if ($this->lsr->isEnabled() && version_compare($this->lsr->getOmniVersion(), '4.19', '>')) {
            $list->setSalesType(LSR::SALE_TYPE_POS);
        }

        return $list;
    }

    /**
     * Fetch wishlist for current customer. If not exist then create new one with list type wish and return
     *
     * @return OneList|mixed|null
     * @throws InvalidEnumException
     * @throws NoSuchEntityException
     */
    public function fetchCurrentCustomerWishlist()
    {
        //check if onelist is created and stored in session. if it is, than return it.
        if ($this->getWishListFromCustomerSession()) {
            return $this->getWishListFromCustomerSession();
        }
        $cardId = (!($this->customerSession->getData(LSR::SESSION_CUSTOMER_CARDID) == null)
            ? $this->customerSession->getData(LSR::SESSION_CUSTOMER_CARDID) : '');

        $store_id = $this->getDefaultWebStore();
        return (new OneList())
            ->setCardId($cardId)
            ->setName('Wish List:' . $cardId)
            ->setListType(Entity\Enum\ListType::WISH)
            ->setItems(new Entity\ArrayOfOneListItem())
            ->setStoreId($store_id);
    }

    /**
     * Whether cart item price/subtotal should be displayed including tax, per the
     * "Display Cart Subtotal" tax configuration
     *
     * @return bool
     */
    public function isCartItemPriceInclTax(): bool
    {
        return (bool) $this->taxConfig->displayCartSubtotalInclTax();
    }

    /**
     * Whether cart item price/subtotal should be displayed excluding tax, per the
     * "Display Cart Subtotal" tax configuration
     *
     * @return bool
     */
    public function isCartItemPriceExclTax(): bool
    {
        return (bool) $this->taxConfig->displayCartSubtotalExclTax();
    }

    /**
     * Whether cart item price/subtotal should be displayed both including and excluding tax, per
     * the "Display Cart Subtotal" tax configuration
     *
     * @return bool
     */
    public function isCartItemPriceBothTax(): bool
    {
        return (bool) $this->taxConfig->displayCartSubtotalBoth();
    }

    /**
     * This function is overriding in hospitality module
     *
     * Get Correct Item Row Total for mini-cart after comparison
     *
     * @param $item
     * @param bool|null $inclTax Force tax-inclusive (true) or tax-exclusive (false) amounts;
     *                           null (default) follows the "Display Cart Subtotal" tax config.
     * @return string
     * @throws InvalidEnumException
     * @throws NoSuchEntityException
     */
    public function getItemRowTotal($item, $inclTax = null)
    {
        if ($inclTax === null) {
            $inclTax = $this->isCartItemPriceInclTax() || $this->isCartItemPriceBothTax();
        }

        if ($item->getProductType() == Type::TYPE_BUNDLE) {
            $rowTotal = $this->getRowTotalBundleProduct($item);
        } else {
            $baseUnitOfMeasure = $item->getProduct()->getData('uom');
            list($itemId, $variantId, $uom) = $this->itemHelper->getComparisonValues(
                $item->getSku()
            );
            $rowTotal   = $inclTax ? $item->getRowTotalInclTax() : $item->getRowTotal();
            $basketData = $this->getOneListCalculation();
            $orderLines = $basketData ? $basketData->getOrderLines()->getOrderLine() : [];

            foreach ($orderLines as $line) {
                if ($this->itemHelper->isValid($item, $line, $itemId, $variantId, $uom, $baseUnitOfMeasure)) {
                    $lineAmount = $inclTax ? $line->getAmount() : $line->getNetAmount();
                    $rowTotal = $line->getQuantity() == $item->getQty() ? $lineAmount
                        : ($lineAmount / $line->getQuantity()) * $item->getQty();
                    break;
                }
            }
        }

        return $rowTotal;
    }

    /**
     * This function is overriding in hospitality module
     *
     * Get Correct Item Row Total for mini-cart after comparison
     *
     * @param $item
     * @param bool|null $inclTax Force tax-inclusive (true) or tax-exclusive (false) amounts;
     *                           null (default) follows the "Display Cart Subtotal" tax config.
     * @return string
     * @throws InvalidEnumException
     * @throws NoSuchEntityException
     */
    public function getPrice($item, $inclTax = null)
    {
        if ($inclTax === null) {
            $inclTax = $this->isCartItemPriceInclTax() || $this->isCartItemPriceBothTax();
        }

        if ($item->getProductType() == Type::TYPE_BUNDLE) {
            $price = $inclTax ? $item->getRowTotalInclTax() : $item->getRowTotal();
        } else {
            $baseUnitOfMeasure = $item->getProduct()->getData('uom');
            list($itemId, $variantId, $uom) = $this->itemHelper->getComparisonValues(
                $item->getSku()
            );
            $price      = $inclTax ? $item->getPriceInclTax() : $item->getPrice();
            $basketData = $this->getOneListCalculation();

            if ($basketData instanceof Entity\OrderHosp) {
                $orderLines = $basketData ? $basketData->getOrderLines()->getOrderHospLine() : [];
            } else {
                $orderLines = $basketData ? $basketData->getOrderLines()->getOrderLine() : [];
            }


            foreach ($orderLines as $line) {
                if ($this->itemHelper->isValid($item, $line, $itemId, $variantId, $uom, $baseUnitOfMeasure)) {
                    $price = $inclTax ? $line->getPrice() : $line->getNetPrice();
                    break;
                }
            }
        }

        $price = $price * $item->getQty();
        $price = $this->basketHelper->getPriceAddingCustomOptions($item, $price);

        return $price;
    }

    /**
     * This function is overriding in hospitality module
     *
     * Get item row discount
     *
     * @param $item
     * @param array $lines
     * @return float|int
     * @throws InvalidEnumException
     * @throws NoSuchEntityException
     */
    public function getItemRowDiscount($item, $lines = [])
    {
        $rowDiscount = $bundleProduct = 0;

        if (empty($lines)) {
            $basketData = $this->getOneListCalculation();
            $orderLines = $basketData ? $basketData->getOrderLines()->getOrderLine() : [];
        } else {
            $orderLines = $lines;
        }
        if ($item->getProductType() == Type::TYPE_BUNDLE) {
            $children      = !empty($lines) ? $item->getChildrenItems() : $item->getChildren();
            $bundleProduct = 1;
        } else {
            $children[] = $item;
        }

        foreach ($children as $child) {
            foreach ($orderLines as $index => $line) {
                if (is_numeric($line->getId()) ?
                    ($child->getItemId() == $line->getId() && $line->getDiscountAmount() > 0) :
                    ($this->itemHelper->isSameItem($child, $line) && $line->getDiscountAmount() > 0)
                ) {
                    $qty         = !empty($lines) ? $item->getQtyOrdered() : $item->getQty();
                    $rowDiscount += $line->getQuantity() == $qty ? $line->getDiscountAmount()
                        : ($line->getDiscountAmount() / $line->getQuantity()) * $qty;
                    unset($orderLines[$index]);

                    if (!$bundleProduct) {
                        break 2;
                    } else {
                        break;
                    }
                }
            }
        }

        return $rowDiscount;
    }

    /**
     * Calculate row total of bundle adding all individual simple items
     *
     * @param $item
     * @return float
     */
    public function getRowTotalBundleProduct($item)
    {
        $rowTotal = 0.00;

        foreach ($item->getChildren() as $child) {
            $rowTotal += $child->getRowTotal();
        }

        return $rowTotal;
    }

    /**
     * @return mixed
     * @throws InvalidEnumException|NoSuchEntityException
     */
    public function getOneListCalculation()
    {
        // @codingStandardsIgnoreStart
        $oneListCalc = $this->getOneListCalculationFromCheckoutSession();

        if ($oneListCalc == null && $this->lsr->isLSR($this->lsr->getCurrentStoreId())) {
            $this->calculate($this->get());
            // calculate updates the session, so we fetch again
            return $this->getOneListCalculationFromCheckoutSession();
            // @codingStandardsIgnoreEnd
        }

        return $oneListCalc;
    }

    /**
     * Calculate oneList to sync order from admin/cron
     *
     * @param $order
     * @return Order
     * @throws InvalidEnumException
     * @throws LocalizedException
     */
    public function calculateOneListFromOrder($order)
    {
        $couponCode = $order->getCouponCode();
        $quote      = $this->cartRepository->get($order->getQuoteId());
        $oneList    = $this->getOneListAdmin(
            $order->getCustomerEmail(),
            $order->getStore()->getWebsiteId(),
            $order->getCustomerIsGuest()
        );
        $oneList    = $this->setOneListQuote($quote, $oneList);
        if ($couponCode == null) {
            $couponCode = '';
        }
        $this->setCouponCodeInAdmin($couponCode);

        return $this->update($oneList);
    }

    /**
     * This function is overriding in hospitality module
     *
     * Formulate Central order request given Magento order
     *
     * @param $order
     * @return Order
     * @throws InvalidEnumException
     * @throws LocalizedException
     */
    public function formulateCentralOrderRequestFromMagentoOrder($order)
    {
        // @codingStandardsIgnoreLine
        $orderEntity   = new Entity\Order();
        $quote         = $this->cartRepository->get($order->getQuoteId());
        $websiteId     = $order->getStore()->getWebsiteId();
        $customerEmail = $order->getCustomerEmail();
        $webStore      = $this->lsr->getWebsiteConfig(
            LSR::SC_SERVICE_STORE,
            $websiteId
        );
        $orderEntity->setStoreId($webStore);

        if (!$order->getCustomerIsGuest()) {
            $customer = $this->customerFactory->create()->setWebsiteId($websiteId)->loadByEmail($customerEmail);

            if (empty($customer->getData('lsr_cardid'))) {
                $this->contactHelper->syncCustomerAndAddress($customer);
                $customer = $this->contactHelper->loadCustomerByEmailAndWebsiteId($customerEmail, $websiteId);
            }

            $orderEntity->setCardId($customer->getData('lsr_cardid'));
        }

        $basketResponse  = $quote->getBasketResponse();
        if (!empty($basketResponse)) {
            // phpcs:ignore Magento2.Security.InsecureFunction.FoundWithAlternative
            $basketData = unserialize($basketResponse);
            $orderEntity
                ->setCustomerId($basketData->getCustomerId())
                ->setPointsRewarded($basketData->getPointsRewarded())
                ->setPointBalance($basketData->getPointBalance())
                ->setPointsUsedInOrder($basketData->getPointsUsedInOrder())
                ->setPointAmount($basketData->getPointAmount())
                ->setPointCashAmountNeeded($basketData->getPointCashAmountNeeded())
                ->setTotalAmount($basketData->getTotalAmount())
                ->setTotalDiscount($basketData->getTotalDiscount())
                ->setTotalNetAmount($basketData->getTotalNetAmount())
                ->setOrderType($basketData->getOrderType());
        }

        $orderDetails            = $this->getOrderLinesQuote($quote);
        $orderLinesArray         = $orderDetails['orderLinesArray'];
        $orderDiscountLinesArray = $orderDetails['orderDiscountLinesArray'];
        $orderEntity->setOrderLines($orderLinesArray);
        $orderEntity->setOrderDiscountLines($orderDiscountLinesArray);
        return $orderEntity;
    }

    /**
     * Builds an Entity\Order directly from the Magento order's own items, bypassing the remote
     * OneListCalculate call. Used only when LSR::LS_ADMIN_ORDER_CUSTOM_PRICE_ACTIVE is enabled for
     * the order's store, and only for genuine admin order-create (never order-edit — see caller).
     *
     * @param \Magento\Sales\Model\Order $order
     * @return Entity\Order
     * @throws NoSuchEntityException
     */
    public function buildOrderFromMagentoOrderItems($order): Entity\Order
    {
        $oneListAdmin = $this->getOneListAdmin(
            $order->getCustomerEmail(),
            $order->getStore()->getWebsiteId(),
            $order->getCustomerIsGuest()
        );

        // @codingStandardsIgnoreLine
        $orderEntity = new Entity\Order();
        $orderEntity
            ->setStoreId($oneListAdmin->getStoreId())
            ->setCardId($oneListAdmin->getCardId())
            ->setOrderLines($this->buildOrderLinesFromOrderItems($order));

        return $orderEntity;
    }

    /**
     * Builds order lines directly from the Magento order's own visible items. Mirrors
     * getOrderLinesQuote()'s no-cached-basket-response branch field-for-field, sourced from order
     * items instead of quote items. Does NOT add a shipping/service line — that is
     * OrderHelper::updateShippingAmount()'s responsibility regardless of price source.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return Entity\ArrayOfOrderLine
     */
    private function buildOrderLinesFromOrderItems($order): Entity\ArrayOfOrderLine
    {
        // @codingStandardsIgnoreLine
        $orderLinesArray = new Entity\ArrayOfOrderLine();
        $itemsArray = [];
        $lineNumber = 10000;

        foreach ($order->getAllVisibleItems() as $orderItem) {
            list($itemId, $variantId, $uom) = $this->itemHelper->getComparisonValues(
                $orderItem->getSku()
            );
            $priceIncTax  = $discountPercentage = $discount = null;
            $regularPrice = $orderItem->getOriginalPrice();
            $finalPrice   = $orderItem->getPriceInclTax();

            if ($finalPrice < $regularPrice) {
                $priceIncTax        = $regularPrice;
                $discount           = ($regularPrice - $finalPrice) * $orderItem->getQtyOrdered();
                $discountPercentage = (($regularPrice - $finalPrice) / $regularPrice) * 100;
            }

            if ($orderItem->getDiscountAmount() > 0) {
                if (!$discount && !$discountPercentage) {
                    $discount           = $orderItem->getDiscountAmount();
                    $discountPercentage = $orderItem->getDiscountPercent();

                    if ($discountPercentage == 0) {
                        $rowTotalInclTax    = $orderItem->getRowTotalInclTax();
                        $discountPercentage = ($discount / $rowTotalInclTax) * 100;
                    }
                } else {
                    $rowTotalInclTax    = $orderItem->getRowTotalInclTax() + $discount;
                    $discount           += $orderItem->getDiscountAmount();
                    $discountPercentage = ($discount / $rowTotalInclTax) * 100;
                }
            }

            // @codingStandardsIgnoreLine
            $orderLine = (new Entity\OrderLine())
                ->setValidateTax(1)
                ->setLineNumber($lineNumber)
                ->setQuantity($orderItem->getQtyOrdered())
                ->setItemId($itemId)
                ->setId('')
                ->setVariantId($variantId)
                ->setUomId($uom)
                ->setLineType(Entity\Enum\LineType::ITEM)
                ->setAmount($orderItem->getRowTotalInclTax() - $orderItem->getDiscountAmount())
                ->setNetAmount($orderItem->getRowTotal())
                ->setPrice($priceIncTax ?? $orderItem->getPriceInclTax())
                ->setNetPrice($orderItem->getPrice())
                ->setTaxAmount($orderItem->getTaxAmount())
                ->setDiscountAmount($discount)
                ->setDiscountPercent($discountPercentage);

            $itemsArray[] = $orderLine;
            $lineNumber += 10000;
        }

        $orderLinesArray->setOrderLine($itemsArray);

        return $orderLinesArray;
    }

    /**
     * Sending request to Central for basket calculation
     *
     * @param $cartId
     * @return OneListCalculateResponse|Order|null
     * @throws AlreadyExistsException
     * @throws InvalidEnumException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function syncBasketWithCentral($cartId)
    {
        $quote      = $this->quoteRepository->getActive($cartId);
        $basketData = null;
        $oneList    = $this->get();
        // add items from the quote to the oneList and return the updated onelist
        $oneList = $this->setOneListQuote($quote, $oneList);

        if ($this->lsr->isLSR($this->lsr->getCurrentStoreId()) && $oneList && $this->getCalculateBasket()) {
            $this->setCalculateBasket(false);
            $basketData = $this->updateBasketAndSaveTotals($oneList, $quote);
            $this->setCalculateBasket(true);
        }

        return $basketData;
    }

    /**
     * Updating basket from Central and storing response
     *
     * @param $oneList
     * @param $quote
     * @return OneListCalculateResponse|Order|null
     * @throws AlreadyExistsException
     * @throws InvalidEnumException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function updateBasketAndSaveTotals($oneList, $quote)
    {
        if (version_compare($this->lsr->getOmniVersion(), '4.24', '>')) {
            $shippingAddress = $quote->getShippingAddress();
            $country         = $shippingAddress->getCountryId();
            $oneList->setShipToCountryCode($country);
            $storeId = $this->getDefaultWebStore();
            $oneList->setStoreId($storeId);
            $carrierCode    = $shippingAddress->getShippingMethod();
            $isClickCollect = $carrierCode == 'clickandcollect_clickandcollect';

            if ($isClickCollect) {
                if (!empty($pickupStore = $quote->getPickupStore())) {
                    $oneList
                        ->setShipToPostCode(null)
                        ->setShipToCounty(null)
                        ->setShipToCountryCode(null)
                        ->setStoreId($pickupStore);
                }
            }
            if ($this->lsr->shipToParamsInBasketCalculationIsEnabled()) {
                $carrierCode    = $shippingAddress->getShippingMethod();
                $isClickCollect = $carrierCode == 'clickandcollect_clickandcollect';

                if (!$isClickCollect) {
                    $oneList
                        ->setShipToPostCode($shippingAddress->getPostcode())
                        ->setShipToCounty($shippingAddress->getRegionCode());
                }
            }
        }

        $basketData = $this->update($oneList);
        $quote      = $this->getCurrentQuote();
        if (is_object($basketData)) {
            $this->itemHelper->setDiscountedPricesForItems($quote, $basketData);
            $cartQuote = $this->checkoutSession->getQuote();

            if ($cartQuote->getLsGiftCardAmountUsed() > 0 ||
                $cartQuote->getLsPointsSpent() > 0) {
                $this->validateLoyaltyPointsAgainstOrderTotal($cartQuote, $basketData);
            }
        }

        if (empty($basketData) && $this->getCalculateBasket() == 1 && $this->lsr->isEnabled($quote->getStoreId())) {
            $quoteItemList = $quote->getAllVisibleItems();
            foreach ($quoteItemList as $quoteItem) {
                $quoteItem->setOriginalCustomPrice($quoteItem->getPrice());
                $quoteItem->setPriceInclTax($quoteItem->getPrice());
                $quoteItem->setBasePriceInclTax($quoteItem->getPrice());
                $quoteItem->setBasePrice($quoteItem->getPrice());
                $quoteItem->setRowTotal($quoteItem->getRowTotal());
                $quoteItem->setRowTotalInclTax($quoteItem->getRowTotal());
                $quoteItem->getProduct()->setIsSuperMode(true);
                try {
                    // @codingStandardsIgnoreLine
                    $this->itemResourceModel->save($quoteItem);
                } catch (LocalizedException $e) {
                    $this->_logger->critical(
                        "Error saving Quote Item:-" . $quoteItem->getSku() . " - " . $e->getMessage()
                    );
                }

            }
        }

        return $basketData;
    }

    /**
     * Check if loyalty points valid, if not remove loyalty points and show error msg
     *
     * @param $cartQuote
     * @param $basketData
     * @return void
     * @throws NoSuchEntityException
     * @throws AlreadyExistsException
     */
    public function validateLoyaltyPointsAgainstOrderTotal($cartQuote, $basketData)
    {
        $this->dataHelper->orderBalanceCheck(
            $cartQuote->getLsGiftCardNo(),
            $cartQuote->getLsGiftCardAmountUsed(),
            $cartQuote->getLsPointsSpent(),
            $basketData
        );
        $loyaltyPoints      = $cartQuote->getLsPointsSpent();
        $orderBalance       = $this->dataHelper->getOrderBalance(
            $cartQuote->getLsGiftCardAmountUsed(),
            0,
            $this->getBasketSessionValue()
        );
        $isPointsLimitValid = $this->loyaltyHelper->isPointsLimitValid($orderBalance, $loyaltyPoints);

        if (!$isPointsLimitValid) {
            $cartQuote->setLsPointsSpent(0);
            $this->quoteRepository->save($cartQuote);
            $this->itemHelper->setGrandTotalGivenQuote($cartQuote, $basketData, 1);
        }
    }

    /**
     * Get Pickup time slot
     *
     * @param String $pickupDate
     * @param String $pickupTimeslot
     * @return string
     */
    public function getPickupTimeSlot($pickupDate, $pickupTimeslot)
    {
        $pickupDateTimeslot = '';

        if (!empty($pickupDate) && !empty($pickupTimeslot)) {
            $pickupDateFormat   = $this->lsr->getStoreConfig(LSR::PICKUP_DATE_FORMAT);
            $pickupTimeFormat   = $this->lsr->getStoreConfig(LSR::PICKUP_TIME_FORMAT);
            $pickupDateTimeslot = $pickupDate . ' ' . $pickupTimeslot;
            $pickupDateTimeslot = $this->dateTime->date(
                $pickupDateFormat . ' ' . $pickupTimeFormat,
                strtotime($pickupDateTimeslot)
            );
        } elseif (!empty($pickupDate)) {
            $pickupDateFormat   = $this->lsr->getStoreConfig(LSR::PICKUP_DATE_FORMAT);
            $pickupDateTimeslot = $this->dateTime->date(
                $pickupDateFormat,
                strtotime($pickupDate)
            );
        }

        return $pickupDateTimeslot;
    }

    /**
     * Get price include custom options price
     *
     * @param $item
     * @param $price
     * @return float|int|mixed
     */
    public function getPriceAddingCustomOptions($item, $price)
    {
        $optionIds = $item->getOptionByCode('option_ids');
        if ($optionIds) {
            foreach (explode(',', $optionIds->getValue()) as $optionId) {
                $option = $item->getProduct()->getOptionById($optionId);
                if ($option) {
                    $itemOption = $item->getOptionByCode('option_' . $option->getId());
                    if ($itemOption) {
                        $optionValue = $itemOption->getValue();
                        $values      = explode(',', $optionValue); // Handle multiple selected values

                        foreach ($values as $valueId) {
                            $value = $option->getValueById($valueId);
                            if ($value) {
                                $price += $value->getPrice() * $item->getQty();
                            }
                        }
                    }
                }
            }
        }

        return $price;
    }

    /**
     * Get Basket Session Data
     * @return mixed
     * @throws NoSuchEntityException
     */
    public function getBasketSessionValue()
    {
        return $this->getOneListCalculationFromCheckoutSession();
    }

    /**
     * @param $oneList
     */
    public function setOneListInCustomerSession($oneList)
    {
        $this->customerSession->setData(LSR::SESSION_CART_ONELIST, $oneList);
    }

    /**
     * @return mixed|null
     */
    public function getOneListFromCustomerSession()
    {
        return $this->customerSession->getData(LSR::SESSION_CART_ONELIST);
    }

    /**
     * @param $wishList
     */
    public function setWishListInCustomerSession($wishList)
    {
        $this->customerSession->setData(LSR::SESSION_CART_WISHLIST, $wishList);
    }

    /**
     * @return mixed|null
     */
    public function getWishListFromCustomerSession()
    {
        return $this->customerSession->getData(LSR::SESSION_CART_WISHLIST);
    }

    /**
     * Get current active quote
     *
     * @return \Magento\Quote\Api\Data\CartInterface
     * @throws NoSuchEntityException
     */
    public function getCurrentQuote()
    {
        $quoteId = $this->checkoutSession->getQuoteId();

        if (!$quoteId) {
            return null;
        }
        $quote = $this->quoteRepository->get($quoteId);

        return $quote;
    }

    /**
     * Set basket calculation into current quote
     *
     * @param $calculation
     * @return void
     * @throws NoSuchEntityException
     */
    public function setOneListCalculationInCheckoutSession($calculation)
    {
        $quote = $this->getCurrentQuote();
        if ($quote) {
            // phpcs:ignore Magento2.Security.InsecureFunction.FoundWithAlternative
            $quote->setBasketResponse($calculation ? serialize($calculation) : null);
            $this->quoteResourceModel->save($quote);
        }
    }

    /**
     * Get unique session key per store
     *
     * @return string
     * @throws NoSuchEntityException
     */
    public function getOneListCalculationKey()
    {
        $storeId = $this->lsr->getCurrentStoreId();
        return LSR::SESSION_CHECKOUT_ONE_LIST_CALCULATION . '_' . $storeId;
    }

    /**
     * Get basket calculation from current quote
     *
     * @return mixed
     * @throws NoSuchEntityException
     */
    public function getOneListCalculationFromCheckoutSession()
    {
        $quote = $this->getCurrentQuote();

        if (!$quote) {
            return null;
        }

        $basketData = $quote->getBasketResponse();
        // phpcs:ignore Magento2.Security.InsecureFunction.FoundWithAlternative
        return ($basketData) ? unserialize($basketData) : $basketData;
    }

    /**
     * @param $memberPoints
     */
    public function setMemberPointsInCheckoutSession($memberPoints)
    {
        $this->checkoutSession->setData(LSR::SESSION_CHECKOUT_MEMBERPOINTS, $memberPoints);
    }

    /**
     * @return mixed|null
     */
    public function getMemberPointsFromCheckoutSession()
    {
        return $this->checkoutSession->getData(LSR::SESSION_CHECKOUT_MEMBERPOINTS);
    }

    /**
     * @param $documentId
     */
    public function setLastDocumentIdInCheckoutSession($documentId)
    {
        $this->checkoutSession->setData(LSR::SESSION_CHECKOUT_LAST_DOCUMENT_ID, $documentId);
    }

    /**
     * @return mixed|null
     */
    public function getLastDocumentIdFromCheckoutSession()
    {
        return $this->checkoutSession->getData(LSR::SESSION_CHECKOUT_LAST_DOCUMENT_ID);
    }

    /**
     * Set correct_store_id in checkout session being used in case of admin
     *
     * @param $storeId
     */
    public function setCorrectStoreIdInCheckoutSession($storeId)
    {
        $this->checkoutSession->setData(LSR::SESSION_CHECKOUT_CORRECT_STORE_ID, $storeId);
    }

    /**
     * Get correct_store_id from checkout session being used in case of admin
     *
     * @return mixed|null
     */
    public function getCorrectStoreIdFromCheckoutSession()
    {
        return $this->checkoutSession->getData(LSR::SESSION_CHECKOUT_CORRECT_STORE_ID);
    }

    /**
     * Set store_pickup_hours in checkout session being used
     *
     * @param $hours
     */
    public function setStorePickUpHoursInCheckoutSession($hours)
    {
        $this->checkoutSession->setData(LSR::SESSION_CHECKOUT_STORE_PICKUP_HOURS, $hours);
    }

    /**
     * Get store_pickup_hours from checkout session being used
     *
     * @return mixed|null
     */
    public function getStorePickUpHoursFromCheckoutSession()
    {
        return $this->checkoutSession->getData(LSR::SESSION_CHECKOUT_STORE_PICKUP_HOURS);
    }

    /**
     * Set delivery_hours in checkout session being used
     *
     * @param $hours
     */
    public function setDeliveryHoursInCheckoutSession($hours)
    {
        $this->checkoutSession->setData(LSR::SESSION_CHECKOUT_DELIVERY_HOURS, $hours);
    }

    /**
     * Get delivery_hours from checkout session being used in case of admin
     *
     * @return mixed|null
     */
    public function getDeliveryHoursFromCheckoutSession()
    {
        return $this->checkoutSession->getData(LSR::SESSION_CHECKOUT_DELIVERY_HOURS);
    }

    /**
     * clear store_pickup_hours from checkout session being used
     */
    public function unSetStorePickupHours()
    {
        $this->checkoutSession->unsetData(LSR::SESSION_CHECKOUT_STORE_PICKUP_HOURS);
    }

    /**
     * clear delivery_hours from checkout session being used
     */
    public function unSetDeliveryHours()
    {
        $this->checkoutSession->unsetData(LSR::SESSION_CHECKOUT_DELIVERY_HOURS);
    }

    /**
     * clear correct_store_id from checkout session being used in case of admin
     */
    public function unSetCorrectStoreId()
    {
        $this->checkoutSession->unsetData(LSR::SESSION_CHECKOUT_CORRECT_STORE_ID);
    }

    /**
     * clear one list calculation from checkout session
     */
    public function unSetOneListCalculation()
    {
        $this->checkoutSession->unsetData($this->getOneListCalculationKey());
    }

    /**
     * clear onelist from customer session
     */
    public function unSetOneList()
    {
        $this->customerSession->unsetData(LSR::SESSION_CART_ONELIST);
    }

    /**
     * clear member points from checkout session
     */
    public function unSetMemberPoints()
    {
        $this->checkoutSession->unsetData(LSR::SESSION_CHECKOUT_MEMBERPOINTS);
    }

    /**
     * clear last document id from checkout session
     */
    public function unSetLastDocumentId()
    {
        $this->checkoutSession->unsetData(LSR::SESSION_CHECKOUT_LAST_DOCUMENT_ID);
    }

    /**
     * clear quote_id from checkout session
     */
    public function unSetQuoteId()
    {
        $this->checkoutSession->setQuoteId(null);
    }

    /**
     * clear required data from customer and checkout sessions
     */
    public function unSetRequiredDataFromCustomerAndCheckoutSessions()
    {
        $this->unSetMemberPoints();
        $this->unSetOneList();
        $this->unSetOneListCalculation();
        $this->unSetCorrectStoreId();
        $this->unSetQuoteId();
        $this->unSetDeliveryHours();
        $this->unSetStorePickupHours();
    }

    /**
     * @param $couponCode
     */
    public function setCouponCodeInAdmin($couponCode)
    {
        $this->couponCode = $couponCode;
    }

    /**
     * Setting value in calculateBasket
     *
     * @param $value
     */
    public function setCalculateBasket($value)
    {
        $this->calculateBasket = $value;
    }

    /**
     * Getting value of calculateBasket
     *
     * @return bool|mixed
     */
    public function getCalculateBasket()
    {
        return $this->calculateBasket;
    }

    /**
     * Search criteria builder function can be used in another class
     *
     * @return SearchCriteriaBuilder
     */
    public function getSearchCriteriaBuilder()
    {
        return $this->searchCriteriaBuilder;
    }

    /**
     * Get Repository
     *
     * @return CartRepositoryInterface
     */
    public function getQuoteRepository()
    {
        return $this->quoteRepository;
    }

    /**
     * Get lsr model
     *
     * @return LSR
     */
    public function getLsrModel()
    {
        return $this->lsr;
    }

    /**
     * Get cart repository
     *
     * @return CartRepositoryInterface
     */
    public function getCartRepositoryObject()
    {
        return $this->cartRepository;
    }
}
