<?php

namespace Cardlink_Checkout;

class Constants
{
    public const MODULE_NAME = 'cardlink_checkout';

    public const TABLE_NAME_INSTALLMENTS = 'cardlink_checkout_installments';
    public const TABLE_NAME_STORED_TOKENS = 'cardlink_checkout_stored_tokens';
    public const TABLE_NAME_TRANSACTIONS = 'cardlink_payment_transactions';

    public const ENABLE_IRIS_PAYMENTS = true;

    /*
     * Self-update check. The module periodically asks a published GitHub
     * repository for its latest *release* and shows a back-office notice when a
     * newer version exists. It sends no shop data (only a generic User-Agent)
     * and fails silently when offline.
     *
     * Tracks the published Cardlink PrestaShop gateway repository. To follow a
     * different repository, change OWNER/REPO and UPDATE_RELEASES_PAGE together;
     * the check reads GitHub Releases (with a tags fallback), so any public repo
     * that publishes releases/tags works.
     */
    public const UPDATE_GITHUB_OWNER = 'Cardlink-SA';
    public const UPDATE_GITHUB_REPO = 'cardlink-payment-gateway-prestashop';
    public const UPDATE_RELEASES_PAGE = 'https://github.com/Cardlink-SA/cardlink-payment-gateway-prestashop/releases';
    public const UPDATE_CHECK_INTERVAL = 43200; // seconds between remote checks (12h)
    public const CONFIG_UPDATE_CHECK_ENABLED = 'CARDLINK_CHECKOUT_UPDATE_CHECK_ENABLED';
    public const CONFIG_UPDATE_LAST_CHECK = 'CARDLINK_CHECKOUT_UPDATE_LAST_CHECK';
    public const CONFIG_UPDATE_LATEST_VERSION = 'CARDLINK_CHECKOUT_UPDATE_LATEST_VERSION';
    public const CONFIG_UPDATE_LATEST_URL = 'CARDLINK_CHECKOUT_UPDATE_LATEST_URL';

    public const CONFIG_TITLE = 'CARDLINK_CHECKOUT_CONFIG_TITLE';
    public const CONFIG_DESCRIPTION = 'CARDLINK_CHECKOUT_CONFIG_DESCRIPTION';
    public const CONFIG_ORDER_STATUS_CAPTURED = 'CARDLINK_CHECKOUT_ORDER_STATUS_CAPTURED';
    public const CONFIG_ORDER_STATUS_AUTHORIZED = 'CARDLINK_CHECKOUT_ORDER_STATUS_AUTHORIZED';
    public const CONFIG_ORDER_STATUS_UNVERIFIED = 'CARDLINK_CHECKOUT_ORDER_STATUS_UNVERIFIED';
    public const CONFIG_BUSINESS_PARTNER = 'CARDLINK_CHECKOUT_CONFIG_BUSINESS_PARTNER';
    public const CONFIG_MERCHANT_ID = 'CARDLINK_CHECKOUT_CONFIG_MERCHANT_ID';
    public const CONFIG_SHARED_SECRET = 'CARDLINK_CHECKOUT_CONFIG_SHARED_SECRET';
    public const CONFIG_TRANSACTION_ENVIRONMENT = 'CARDLINK_CHECKOUT_CONFIG_TRANSACTION_ENVIRONMENT';
    public const CONFIG_PAYMENT_ACTION = 'CARDLINK_CHECKOUT_CONFIG_PAYMENT_ACTION';
    public const CONFIG_ACCEPT_INSTALLMENTS = 'CARDLINK_CHECKOUT_CONFIG_ACCEPT_INSTALLMENTS';
    public const CONFIG_FIXED_MAX_INSTALLMENTS = 'CARDLINK_CHECKOUT_CONFIG_FIXED_MAX_INSTALLMENTS';
    public const CONFIG_ALLOW_TOKENIZATION = 'CARDLINK_CHECKOUT_CONFIG_ALLOW_TOKENIZATION';
    public const CONFIG_USE_IFRAME = 'CARDLINK_CHECKOUT_CONFIG_USE_IFRAME';
    public const CONFIG_FORCE_STORE_LANGUAGE = 'CARDLINK_CHECKOUT_CONFIG_FORCE_STORE_LANGUAGE';
    public const CONFIG_DISPLAY_LOGO = 'CARDLINK_CHECKOUT_CONFIG_DISPLAY_LOGO';
    public const CONFIG_CSS_URL = 'CARDLINK_CHECKOUT_CONFIG_CSS_URL';


    // Google Pay config keys
    public const ENABLE_GOOGLEPAY = false;
    public const ENABLE_APPLEPAY = false;
    public const CONFIG_GOOGLEPAY_ENABLE = 'CARDLINK_CHECKOUT_CONFIG_GOOGLEPAY_ENABLE';
    public const CONFIG_GOOGLEPAY_TITLE = 'CARDLINK_CHECKOUT_CONFIG_GOOGLEPAY_TITLE';
    public const CONFIG_GOOGLEPAY_DESCRIPTION = 'CARDLINK_CHECKOUT_CONFIG_GOOGLEPAY_DESCRIPTION';
    public const CONFIG_GOOGLEPAY_BUSINESS_PARTNER = 'CARDLINK_CHECKOUT_CONFIG_GOOGLEPAY_BUSINESS_PARTNER';
    public const CONFIG_GOOGLEPAY_MERCHANT_ID = 'CARDLINK_CHECKOUT_CONFIG_GOOGLEPAY_MERCHANT_ID';
    public const CONFIG_GOOGLEPAY_SHARED_SECRET = 'CARDLINK_CHECKOUT_CONFIG_GOOGLEPAY_SHARED_SECRET';
    public const CONFIG_GOOGLEPAY_TRANSACTION_ENVIRONMENT = 'CARDLINK_CHECKOUT_CONFIG_GOOGLEPAY_TRANSACTION_ENVIRONMENT';
    public const CONFIG_GOOGLEPAY_DISPLAY_LOGO = 'CARDLINK_CHECKOUT_CONFIG_GOOGLEPAY_DISPLAY_LOGO';
    public const CONFIG_GOOGLEPAY_MPI_PRIVATE_KEY = 'CARDLINK_CHECKOUT_CONFIG_GOOGLEPAY_MPI_PRIVATE_KEY';
    public const CONFIG_GOOGLEPAY_3DS_UI_MODE = 'CARDLINK_CHECKOUT_CONFIG_GOOGLEPAY_3DS_UI_MODE';

    // Apple Pay config keys
    public const CONFIG_APPLEPAY_ENABLE = 'CARDLINK_CHECKOUT_CONFIG_APPLEPAY_ENABLE';
    public const CONFIG_APPLEPAY_TITLE = 'CARDLINK_CHECKOUT_CONFIG_APPLEPAY_TITLE';
    public const CONFIG_APPLEPAY_DESCRIPTION = 'CARDLINK_CHECKOUT_CONFIG_APPLEPAY_DESCRIPTION';
    public const CONFIG_APPLEPAY_BUSINESS_PARTNER = 'CARDLINK_CHECKOUT_CONFIG_APPLEPAY_BUSINESS_PARTNER';
    public const CONFIG_APPLEPAY_MERCHANT_ID = 'CARDLINK_CHECKOUT_CONFIG_APPLEPAY_MERCHANT_ID';
    public const CONFIG_APPLEPAY_SHARED_SECRET = 'CARDLINK_CHECKOUT_CONFIG_APPLEPAY_SHARED_SECRET';
    public const CONFIG_APPLEPAY_TRANSACTION_ENVIRONMENT = 'CARDLINK_CHECKOUT_CONFIG_APPLEPAY_TRANSACTION_ENVIRONMENT';
    public const CONFIG_APPLEPAY_DISPLAY_LOGO = 'CARDLINK_CHECKOUT_CONFIG_APPLEPAY_DISPLAY_LOGO';
    public const CONFIG_APPLEPAY_MPI_PRIVATE_KEY = 'CARDLINK_CHECKOUT_CONFIG_APPLEPAY_MPI_PRIVATE_KEY';
    public const CONFIG_APPLEPAY_3DS_UI_MODE = 'CARDLINK_CHECKOUT_CONFIG_APPLEPAY_3DS_UI_MODE';

    public const THREE_DS_UI_MODE_REDIRECT = 'redirect';
    public const THREE_DS_UI_MODE_IFRAME_MODAL = 'iframe_modal';

    public const CONFIG_IRIS_ENABLE = 'CARDLINK_CHECKOUT_CONFIG_IRIS_ENABLE';
    public const CONFIG_IRIS_TITLE = 'CARDLINK_CHECKOUT_CONFIG_IRIS_TITLE';
    public const CONFIG_IRIS_DESCRIPTION = 'CARDLINK_CHECKOUT_CONFIG_IRIS_DESCRIPTION';
    public const CONFIG_IRIS_BUSINESS_PARTNER = 'CARDLINK_CHECKOUT_CONFIG__IRIS_BUSINESS_PARTNER';
    public const CONFIG_IRIS_MERCHANT_ID = 'CARDLINK_CHECKOUT_CONFIG__IRIS_MERCHANT_ID';
    public const CONFIG_IRIS_SHARED_SECRET = 'CARDLINK_CHECKOUT_CONFIG__IRIS_SHARED_SECRET';
    public const CONFIG_IRIS_TRANSACTION_ENVIRONMENT = 'CARDLINK_CHECKOUT_CONFIG__IRIS_TRANSACTION_ENVIRONMENT';
    public const CONFIG_IRIS_DISPLAY_LOGO = 'CARDLINK_CHECKOUT_CONFIG_IRIS_DISPLAY_LOGO';
    public const CONFIG_IRIS_CSS_URL = 'CARDLINK_CHECKOUT_CONFIG_IRIS_CSS_URL';


    public const BUSINESS_PARTNER_CARDLINK = 'cardlink';
    public const BUSINESS_PARTNER_NEXI = 'nexi';
    public const BUSINESS_PARTNER_WORLDLINE = 'worldline';

    public const TRANSACTION_ENVIRONMENT_PRODUCTION = 'production';
    public const TRANSACTION_ENVIRONMENT_SANDBOX = 'sandbox';

    public const PAYMENT_ACTION_SALE = 'sale';
    public const PAYMENT_ACTION_AUTHORIZE = 'authorize';

    public const ACCEPT_INSTALLMENTS_NO = 'no';
    public const ACCEPT_INSTALLMENTS_FIXED = 'fixed';
    public const ACCEPT_INSTALLMENTS_ORDER_AMOUNT = 'order_amount';

    /**
     * The transaction was successfully authorized.
     */
    public const TRANSACTION_STATUS_AUTHORIZED = 'AUTHORIZED';

    /**
     * The transaction was successfully captured (sale finalized).
     */
    public const TRANSACTION_STATUS_CAPTURED = 'CAPTURED';

    /**
     * Local status only: the gateway has not confirmed the payment yet.
     */
    public const TRANSACTION_STATUS_UNVERIFIED = 'UNVERIFIED';

    /**
     * The transaction was canceled by the customer.
     */
    public const TRANSACTION_STATUS_CANCELED = 'CANCELED';

    /**
     * The transaction was refused by the payment gateway.
     */
    public const TRANSACTION_STATUS_REFUSED = 'REFUSED';

    /**
     * The transaction has generated an error in the payment gateway.
     */
    public const TRANSACTION_STATUS_ERROR = 'ERROR';
}