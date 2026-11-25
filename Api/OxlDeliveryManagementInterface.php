<?php

namespace Oxl\Delivery\Api;

interface OxlDeliveryManagementInterface
{
    /**
     * Get test Api data.
     *
     * @api
     *
     * @return \Oxl\Delivery\Api\Data\OxlDeliveryInterface
     */
    public function getIframeData();

    /**
     * Set payment data.
     *
     * @api
     *
     * @param string $econt_id
     * @param float $shipping_price
     * @param float $shipping_price_cod
     * @param string $form_key
     *
     * @return int status
     */
    public function setPaymentData($econt_id, $shipping_price, $shipping_price_cod, $form_key = null);

    /**
     * Keeps the Econt office that the customer chose in the office picker of the checkout.
     *
     * @api
     *
     * @param string $office_code
     * @param string $form_key
     *
     * @return int status
     */
    public function setOffice($office_code, $form_key = null);
}
