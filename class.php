<?php

namespace Itb;

use Bitrix\Currency\CurrencyManager;
use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\ActionFilter\Authentication;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Loader;
use Bitrix\Sale;
use CBitrixComponent;
use Bitrix\Catalog\Product\Basket;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Iblock\Elements;

Loader::includeModule('sale');
Loader::includeModule('iblock');

class BasketUpdate extends CBitrixComponent implements Controllerable
{
    private $basket;
    private $currency;
    protected $data = [];
    protected $errors = [];
    protected $message = '';
    protected $authorization = false;

    /**
     * @param $error
     */
    protected function addError($error)
    {
        if ($error instanceof \Error) {
            $this->errors[] = [
                'code' => $error->getCode(),
                'message' => $error->getMessage(),
            ];
        } else {
            $this->errors[] = [
                'code' => '',
                'message' => $error
            ];
        }
    }


    protected function addErrors(array $errors)
    {
        foreach ($errors as $error) {
            $this->addError($error);
        }
    }

    protected function setData($data)
    {
        $this->data = array_replace_recursive($this->data, $data);
    }

    protected function setMessage($message)
    {
        $this->message = $message;
    }

    protected function showResult()
    {
        return [
            'success' => empty($this->errors),
            'errors'  => $this->errors,
            'data'    => $this->data,
            'message' => $this->message ?: $this->errors[0]['message'],
            'authorization' => $this->authorization
        ];

    }


    public function configureActions()
    {
        return [
            'basketAdd' => [
                '-prefilters' => [
                    Authentication::class,
                    Csrf::class
                ]
            ],
            'basketAddAll' => [
                '-prefilters' => [
                    Authentication::class,
                    Csrf::class
                ]
            ],
            'refreshBasketAjax' => [
                '-prefilters' => [
                    Authentication::class,
                    Csrf::class
                ]
            ],
            'addDelay' => [
                '-prefilters' => [
                    Authentication::class,
                    Csrf::class
                ]
            ],
            'deleteDelay' => [
                '-prefilters' => [
                    Authentication::class,
                    Csrf::class
                ]
            ],
            'getDelayedItems' => [
                '-prefilters' => [
                    Authentication::class,
                    Csrf::class
                ]
            ]


        ];
    }


    /**
     * @param $arParams
     * @return array
     */
    public function onPrepareComponentParams($arParams)
    {

        return $arParams;
    }


    public function executeComponent()
    {
        //$this->initBasket();
        //$this->IncludeComponentTemplate();
    }


    protected function initBasket(){

        $this->basket = Sale\Basket::loadItemsForFUser(\CSaleBasket::GetBasketUserID(), SITE_ID);
        $this->currency = \YLAOPT::$SITEINFO['S_CONVERT_CURRENCY_TO'];
        $this->arResult['BASKET'] = $this->basket;
    }


    public function refreshBasketAjaxAction(){

        $this->initBasket();

        return [
            'items'  => $this->arResult['ITEMS'],
            'price'  => $this->arResult['BASKET']->getPrice()
        ];
    }

    protected function getBasket(){

        if(!$this->basket){
            $this->basket = Sale\Basket::loadItemsForFUser(\CSaleBasket::GetBasketUserID(), SITE_ID);
        }

        return $this->basket;

    }

    protected function getItemByParams($paramsRequest){

        $result = [];
        $item = false;

        $arItemParams = array();

        if(isset($paramsRequest["PROPS"]) && !empty($paramsRequest["PROPS"])){
            $arItemParamsBefore = unserialize(base64_decode(strtr($paramsRequest["PROPS"], "-_,", "+/=")));
            foreach($arItemParamsBefore as $arProp){
                $arItemParams[] = $arProp;
            }
        }


        if(isset($paramsRequest["SELECT_PROPS"]) && !empty($paramsRequest["SELECT_PROPS"])){
            $select_props = explode("||", $paramsRequest["SELECT_PROPS"]);
            foreach($select_props as $arSelProp) {
                $arItemParams[] = unserialize(base64_decode(strtr($arSelProp, "-_,", "+/=")));
            }
        }

        if($paramsRequest['BASKET_ITEM_ID']) {

            $item = $this->basket->getItemById($paramsRequest['BASKET_ITEM_ID']);

        }else{

            $iterator = \CIBlockElement::GetList(
                array(),
                array('ID' => $paramsRequest['ID']),
                false,
                false,
                array(
                    "ID",
                    "IBLOCK_ID",
                    "XML_ID",
                    "NAME",
                    "DETAIL_PAGE_URL",
                )
            );

            if (!($elementFields = $iterator->GetNext()))
            {
                $this->addError(new Main\Error('Товар не найден'));
                return false;
            }

            $iBlockXmlID = (string)\CIBlock::GetArrayByID($elementFields['IBLOCK_ID'], 'XML_ID');

            $arItemParams[] = array(
                'NAME' => 'Catalog XML_ID',
                'CODE' => 'CATALOG.XML_ID',
                'VALUE' => $iBlockXmlID
            );

            $arItemParams[] = array(
                'NAME' => 'Product XML_ID',
                'CODE' => 'PRODUCT.XML_ID',
                'VALUE' => $elementFields['~XML_ID']
            );

            $items = $this->basket->getExistsItems('catalog', $paramsRequest['ID'] ,$arItemParams);


            if ($items) {

                $item = current($items);

            }
            else {

                $item =  $this->basket->createItem('catalog', $paramsRequest['ID']);

                $item->setFields(array(
                    'NAME' => $elementFields['NAME'],
                    'CURRENCY' => \YLAOPT::$SITEINFO['S_CONVERT_CURRENCY_TO'],
                    'LID' => Context::getCurrent()->getSite(),
                    'PRODUCT_PROVIDER_CLASS' => 'CCatalogProductProvider',
                ));

                $collection = $item->getPropertyCollection();

                if($arItemParams){
                    $collection->redefine($arItemParams);
                }

            }

        }

        return $item;

    }

    public function checkQuantity($product_id, $quantityNeed): int
    {

        $quantity = \Inoxi\Portal\Catalog\Catalog::getQuantity($product_id);

        $basket_quantity = \Inoxi\Portal\Catalog\Catalog::getBasketQuantity($product_id);

        //Убираем учет количества с лишних складов
        $prod_rec = \Bitrix\Catalog\ProductTable::getList([
            'select' => ['ID', 'QUANTITY_RESERVED'],
            'filter' => [
                '=ID' => $product_id,
            ]
        ]);
        if($prod_info = $prod_rec->fetch()) {
            $QUANTITY_RESERVED = 0;
            $QUANTITY_RESERVED = $prod_info['QUANTITY_RESERVED'];
        }
        $am_rec = \Bitrix\Catalog\StoreProductTable::getList([
            'filter' => [
                'PRODUCT_ID' => $product_id,
                'STORE_ID' => WAREHOUSES_IDS //Массив в init.php
            ]
        ]);
        $allAmounts = 0;
        $allAmountsMinus = 0;
        while($amounts = $am_rec->fetch()) {
            if($amounts['STORE_ID'] == 8 or $amounts['STORE_ID'] == 18){
                if($amounts['AMOUNT'] < 0){
                    $allAmountsMinus += $amounts['AMOUNT'];
                }
            }else{
                $allAmounts += $amounts['AMOUNT'];
            }

        }

        if($allAmountsMinus < 0){
            $allAmounts = $allAmounts + $allAmountsMinus;
        }
        if($allAmounts > 0){
            $CATALOG_QUANTITY_ALL = NULL;
            if($QUANTITY_RESERVED > 0){
                $CATALOG_QUANTITY_ALL = $quantity + $QUANTITY_RESERVED;
            }else{
                $CATALOG_QUANTITY_ALL = $quantity;
            }
            if($allAmounts <= $CATALOG_QUANTITY_ALL){
                $quantity = $CATALOG_QUANTITY_ALL;
            }

        }

        $delta = $quantity - ($basket_quantity + $quantityNeed);

        if($delta > 0){
            $allowed = $basket_quantity + $quantityNeed;
        }else{
            $allowed = $basket_quantity + $quantityNeed + $delta;
        }


        //if (($basket_quantity + $quantityNeed) > $quantity) {
        //    throw new \Exception('Недостаточно товара');
        //}

        return $allowed;

    }


    public function getDelayedItemsAction(){
        $basket = $this->getBasket();
        $items = [];
        foreach ($basket as $item) {
            if($item->isDelay()){
                $items[] = $item->getProductId();
            }
        }

        $this->setData(

            [
                'count' => count($items),
                'items' => $items
            ]

        );

        return $this->showResult();

    }

    public function basketAddAction()
    {

        $this->getBasket();
        $this->currency = \YLAOPT::$SITEINFO['S_CONVERT_CURRENCY_TO'];
        $paramsRequest = $this->request->getPostList()->toArray();

        $quantity = floatval($paramsRequest["quantity"]);

        try {

            if(!CurrentUser::get()->getId()){
                $this->authorization = true;
                throw new \Exception('Нужно авторизоваться');
            }

            $allowed = $this->checkQuantity($paramsRequest['ID'], $quantity);

            if ($allowed < $quantity) {
                throw new \Exception('Недостаточно товара');
            }

            $item = $this->getItemByParams($paramsRequest);

        } catch (\Throwable $e) {
            $this->addError($e->getMessage());
            return $this->showResult();
        }


        //if(!$item->isDelay()){
        //    $quantity = $quantity > 1 ? $quantity : $item->getQuantity() + $quantity;
        //}

        $quantity = $item->getQuantity() + $quantity;
        $item->setField('QUANTITY', $quantity);
        $this->setData(['quantity' => $quantity]);
        $item->setField('DELAY', 'N');

        return $this->basketSave();
    }

    public function basketAddAllAction()
    {

        $this->getBasket();
        $this->currency = \YLAOPT::$SITEINFO['S_CONVERT_CURRENCY_TO'];
        $paramsRequest = $this->request->getPostList()->toArray();
        $quantity = floatval($paramsRequest["quantity"]);

        $offers = Elements\ElementOffersTable::getList([
            'select' => ['ID'],
            'filter' => ['CML2_LINK.VALUE' => $paramsRequest['ID']]
        ])->fetchAll();

        try {

            if(!CurrentUser::get()->getId()){
                $this->authorization = true;
                throw new \Exception('Нужно авторизоваться');
            }

            $cnt = 0;

            foreach($offers as $offer){
                $paramsOffer = $paramsRequest;
                $paramsOffer['ID'] = $offer['ID'];
                $offerQuantity = $quantity;
                $allowed = $this->checkQuantity($paramsOffer['ID'], $offerQuantity);

                //var_dump( $allowed);



                if($allowed > 0){

                    if($allowed < $offerQuantity){
                        $offerQuantity = $allowed;
                    }

                    ++$cnt;

                }else{
                    $offerQuantity = 0;
                }

                if($offerQuantity){

                    $item = $this->getItemByParams($paramsOffer);
                    $offerQuantity = $item->getQuantity() + $offerQuantity;
                    $item->setField('QUANTITY', $offerQuantity);
                    $this->setData(['quantity' => $offerQuantity]);
                    $item->setField('DELAY', 'N');

                }

            }

            if ($cnt == 0) {
                throw new \Exception('Недостаточно товара');
            }


        } catch (\Throwable $e) {
            $this->addError($e->getMessage());
            return $this->showResult();
        }


        //if(!$item->isDelay()){
        //    $quantity = $quantity > 1 ? $quantity : $item->getQuantity() + $quantity;
        //}



        return $this->basketSave();
    }



    public function addDelayAction(){

        $this->getBasket();
        $this->currency = \YLAOPT::$SITEINFO['S_CONVERT_CURRENCY_TO'];
        $paramsRequest = $this->request->getPostList()->toArray();

        $item = $this->getItemByParams($paramsRequest);
        $item->setField('QUANTITY', 1);
        $item->setField('DELAY', 'Y');
        $this->setMessage('Товар добавлен в избранное');

        return $this->delaySave();
    }

    public function deleteDelayAction(){

        $this->getBasket();
        $this->currency = \YLAOPT::$SITEINFO['S_CONVERT_CURRENCY_TO'];
        $paramsRequest = $this->request->getPostList()->toArray();

        $item = $this->getItemByParams($paramsRequest);

        if($item){
            $item->delete();
            $this->setMessage('Товар удален из избранного');
        }

        return $this->delaySave();
    }

    protected function basketSave()
    {
        $result = $this->basket->save();

        if ($result->isSuccess()) {
            $this->setData(['count' => $this->basket->count()]);
            $this->setMessage('Товар добавлен');
        } else {
            $this->addError('Возникла ошибка при добавлении товара');
            //var_dump($result->getErrorMessages());
            //$this->addError($result->getErrorMessages());
        }
        return $this->showResult();
    }

    protected function delaySave()
    {
        $result = $this->basket->save();

        if ($result->isSuccess()) {
            $this->setData(['count' => $this->basket->count()]);
        } else {
            $this->addError('Возникла ошибка при изменение избранного');
        }
        return $this->showResult();
    }

}