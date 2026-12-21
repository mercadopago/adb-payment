<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\MPApi;

/**
 * Expires a Checkout Pro or Checkout Credits preference in Mercado Pago, so that it can no longer be paid.
 *
 * The only implementation of PUT /checkout/preferences/{id}/expire; the caller chooses the credential and the limits:
 * - the expiration crons, after the cancellation is committed: the credential of the environment the
 *   preference was created in (PaymentStatusVerifier::getQueryHeaders()) and PaymentStatusLookup::DEFAULT_LIMITS;
 * - PaymentExpiration (the order_cancel_after observer outside the cron, and the CLI command): the store's
 *   current credential and the checkout timeout of Config::getClientConfigs() (45 s), as in the 2.3 module.
 * The request is the one the SDK client sent: same body, same content-type and user agent. The HTTP client
 * is built by PaymentStatusLookup. Same class name and role as in the Magento 2.3 module.
 *
 * It uses the /expire action, which expired the preferences created through Asgard (the ones of the module) and
 * the common ones in the tests with a seller credential. The PUT of expires and expiration_date_to on
 * /checkout/preferences/{id} answers HTTP 401 not_allow_list for the preferences created through Asgard
 * (PSW-5156), so it is not used.
 */
class PreferenceExpiration
{
    /**
     * Preference update.
     */
    public const PREFERENCES_PATH = '/checkout/preferences/';

    /**
     * Action that expires the preference, after its id.
     */
    public const EXPIRE_ACTION = '/expire';

    /**
     * Content type the SDK CurlRequester adds to every request.
     */
    public const CONTENT_TYPE_HEADER = 'content-type: application/json';

    /**
     * User agent the SDK CurlRequester sends (CURLOPT_USERAGENT).
     */
    public const USER_AGENT_HEADER = 'User-Agent: platform:v1-whitelabel,type:mp_sdk';

    /**
     * @var PaymentStatusLookup
     */
    protected $lookup;

    /**
     * @param PaymentStatusLookup $lookup
     */
    public function __construct(PaymentStatusLookup $lookup)
    {
        $this->lookup = $lookup;
    }

    /**
     * Expire the preference now (PUT without body on its /expire action).
     *
     * @param string     $preferenceId
     * @param string[]   $headers      Headers in the "Name: value" format, with the credential chosen by the caller.
     * @param array|null $limits       See PaymentStatusLookup::put(); null uses PaymentStatusLookup::DEFAULT_LIMITS.
     *
     * @throws \RuntimeException When the request fails or Mercado Pago does not accept it (HTTP other than 2xx).
     *
     * @return void
     */
    public function expire(string $preferenceId, array $headers, ?array $limits = null): void
    {
        $headers[] = self::CONTENT_TYPE_HEADER;
        $headers[] = self::USER_AGENT_HEADER;

        $this->lookup->put(
            self::PREFERENCES_PATH . rawurlencode($preferenceId) . self::EXPIRE_ACTION,
            '',
            $headers,
            $limits
        );
    }
}
