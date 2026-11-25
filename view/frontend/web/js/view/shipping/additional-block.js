define([
    'uiComponent',
    'jquery',
    'ko',
    'Magento_Checkout/js/model/quote',
    'Oxl_Delivery/js/view/shipping/office-picker',
    'Magento_Checkout/js/model/payment/additional-validators',
    'Oxl_Delivery/js/view/cms-block',
    'mage/translate'
], function (Component, $, ko, quote, officePicker, additionalValidators) {
    'use strict';

    function isEcontChosen() {
        var method = quote.shippingMethod();

        return !!method && method.carrier_code === 'econtdelivery';
    }

    // A computed and not a subscription: Econt may already be the chosen method when the page loads (a returning
    // cart), and nothing changes then
    ko.computed(function () {
        if (officePicker.enabled && isEcontChosen()) {
            officePicker.load();
        }
    });

    // Before the order is placed: without an office the server refuses it, with the address errors of Magento
    additionalValidators.registerValidator({
        validate: function () {
            var picker;

            if (!officePicker.enabled || !isEcontChosen() || officePicker.office()) {
                return true;
            }

            officePicker.error($.mage.__('Please choose an Econt office or Econtomat.'));
            picker = document.querySelector('.econt-office-picker');
            if (picker) {
                picker.scrollIntoView({ block: 'center' });
            }

            return false;
        }
    });

    window.addEventListener('message', function (message) {
        // Only messages from the Econt form in the checkout modal (its window and the origin of its URL)
        var frame = document.getElementById('delivery_with_econt_iframe');
        if (!frame || message.source !== frame.contentWindow || message.origin !== new URL(frame.src, window.location.href).origin) {
            return;
        }

        var data = message.data
        var modal = $('#econt-iframe-modal')
        var proceed = false;
        var content;

        econtModalHelper.shipping_price_cod = Math.round((data['shipping_price_cod'] - data['shipping_price']) * 100) / 100;
        econtModalHelper.shipping_data = data

        if ( data.shipment_error ) {
            content = data.shipment_error
        } else {
            econtModalHelper.updateShippingAddress(data);
            proceed = true
            content = $.mage.__('Delivery cost') + ': '
                + data['shipping_price'] + ' ' + data['shipping_price_currency_sign']
                + " ( + " + econtModalHelper.shipping_price_cod + ' ' + data['shipping_price_currency_sign']
                + ' ' + $.mage.__('cash on delivery') + ').'
        }

        econtModalHelper.toggleFormModal()

        econtModalHelper.showAlert(content, data, proceed, modal)
    });

    return Component.extend({
        defaults: {
            template: 'Oxl_Delivery/shipping/additional-block'
        },
        // Not left to the helper alone: it shows the block only when the method changes
        econtChosen: ko.pureComputed(isEcontChosen),
        // With the price of the shop: the office picker instead of the button for the Econt form
        officePicker: officePicker,
        openForm: function () {
            econtModalHelper.loadModal();
        }
    });
});
