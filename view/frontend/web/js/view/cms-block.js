define([
    'jquery',
    'underscore',
    'mage/storage',
    'mage/template',
    'Magento_Ui/js/modal/alert',
    'Magento_Ui/js/modal/modal',
    'Magento_Checkout/js/model/quote',
    'Magento_Customer/js/customer-data',
    'Magento_Checkout/js/model/sidebar',
    'Magento_Checkout/js/model/step-navigator',
    'Magento_Checkout/js/model/error-processor',
    'Magento_Checkout/js/model/shipping-service',
    'Magento_Checkout/js/model/resource-url-manager',
    'Magento_Checkout/js/model/shipping-rate-registry',
    'mage/cookies'
    ], function (
        $,
        _,
        storage,
        template,
        alert,
        modal,
        quote,
        customerData,
        sidebarModel,
        stepNavigator,
        errorProcessor,
        shippingService,
        resourceUrlManager,
        rateRegistry
    ) {
        'use strict'
        var baseUrl;
        var econtModalHelper;
        econtModalHelper = {
            shipping_data: {},
            shipping_price_cod: null,
            main: function (config, element) {
                var url = config.AjaxUrl;
                baseUrl = url;

                quote.shippingMethod.subscribe(function (val) {
                    econtModalHelper.toggleCalculateshippingButton(val);
                })
                quote.paymentMethod.subscribe(function (method) {
                    econtModalHelper.blah(method);
                })
                           
            },
            toggleCalculateshippingButton: function (object) {
                setTimeout(function () {
                    if (object.carrier_code != 'econtdelivery') {
                        $('#block-custom').hide()
                    } else if (object.carrier_code === 'econtdelivery') {
                        $('#block-custom').show()
                    }
                }, 800)
            },
            loadModal : function () {
                if (quote.shippingMethod().carrier_code != 'econtdelivery') {
                    return;
                }
                var data;
                var footer;
                const cdata = customerData.get('checkout-data')();

                const address = quote.shippingAddress();
                
                if ( !this.checkCustomerData(address) ) {
                    this.showAlert($.mage.__('Моля попълнете всички задължителни полета!'));
                    return
                }

                data = {
                    'type': "popup",
                    'title': $.mage.__('Доставка с Еконт'),
                    'responsive': true,
                    'showLoader': true,
                    opened: this.prepareIframe(baseUrl, cdata)
                }
                
                this.getFormModal(data).openModal();
                footer = $('.modal-footer')
                footer.css('display', 'none');
            },
            /**
             * The shop sets the shipping price itself (the setting "Shipping Price for the Customer"). The carrier
             * already has that price and the customer chooses the office in the office picker of the page
             * (shipping/office-picker), so the Econt form is not used.
             */
            hasShopShippingPrice: function () {
                return !!(window.checkoutConfig && window.checkoutConfig.econt_shop_shipping_price);
            },
            /**
             * The Magento modal with the Econt form. It is created and reached as the widget itself, not through
             * $(...).modal(): a theme that loads Bootstrap replaces that jQuery plugin with the Bootstrap one,
             * which only dims the page and leaves the form where it is in the markup.
             */
            getFormModal: function (options) {
                var element = $('#econt-iframe-modal');
                var instance = element.data('mage-modal') || element.data('mageModal');

                if (!instance) {
                    instance = modal(options || {}, element);
                }

                return instance;
            },
            toggleFormModal: function () {
                this.getFormModal().toggleModal();
            },
            prepareIframe: function ( url, cdata ) {
                var iframe;
                var orderParams = {};
                var items = quote.getItems();

                const address = quote.shippingAddress();

                // What the customer pays for the items: with tax, after the cart discount (negative in the totals).
                // With catalog prices that include tax subtotal_with_discount is without the tax.
                const totals = quote.getTotals()() || checkoutConfig.totalsData;
                orderParams.order_total = totals.subtotal_incl_tax
                    ? Math.round((totals.subtotal_incl_tax + (totals.discount_amount || 0)) * 100) / 100
                    : totals.subtotal_with_discount;
                orderParams.order_currency = checkoutConfig.totalsData.quote_currency_code;
                orderParams.customer_name = address?.firstname + ' ' + address?.lastname;
                orderParams.customer_company = address?.company;
                orderParams.customer_address = '';
                orderParams.order_weight = 0;
                orderParams.customer_city_name = address?.city;
                orderParams.customer_post_code = address?.postcode;
                orderParams.customer_phone = address?.telephone;
                orderParams.ignore_history = 1;
                // The Econt form in the language of the shop: Bulgarian, or English for any other language.
                // Without it the form takes the language from its own cookie or from the browser.
                orderParams.lang = /^bg/i.test(document.documentElement.lang || '') ? 'bg' : 'en';
                orderParams.customer_email = cdata.validatedEmailValue;

                _.forEach(address?.street, function (str, index) {
                    if ( index > 0 && str.length > 0 && index <= (_.size(address.street) - 1) ) {
                        orderParams.customer_address += ', ';
                    }
                    orderParams.customer_address += str;
                })
    
                _.forEach(items, (item) => {
                    orderParams.order_weight += Number(item.weight)
                })
                
                $.ajax({
                    url: url + 'rest/V1/econt/delivery/get-iframe-data',
                    type: "GET",
                    dataType: 'json'
                }).done(function (data) {
                    $('#place_iframe_here').empty();
                    orderParams.id_shop = data.econt_shop_id
                    iframe = '<iframe src="' + data.econt_customer_info_url + jQuery.param(orderParams) + '" scrolling="yes" id="delivery_with_econt_iframe"></iframe>'
                    // append the generated iframe in the div
                    $('#place_iframe_here').append(iframe);
                });
            },
            storeSessionPriceData: function ( data ) {
                storage.post(
                    baseUrl + 'rest/V1/econt/delivery/set-payment-data',
                    JSON.stringify({
                        econt_id: data.id,
                        shipping_price: data.shipping_price,
                        shipping_price_cod: data.shipping_price_cod,
                        form_key: $.mage.cookies.get('form_key')
                    }),
                    false
                ).done(function (result) {
   
                }).fail(function (response) {
                    console.log("Session store error: " + response);
                })
            },
            updateShippingAddress: function ( data ) {
                var full_name = [];
                var company = '';
                var updateBilling;

                updateBilling = quote.billingAddress() === null ? false : true;

                if ( data['face'] != null ) {
                    full_name = data['face'].split(' ');
                    company = data['name'];
                } else {
                    full_name = data['name'].split(' ');
                }
    
                if ( quote.shippingAddress().firstname != full_name[0] ) {
                    quote.shippingAddress().firstname = full_name[0];
                    if (updateBilling) {
                        quote.billingAddress().firstname = full_name[0];
                    }
                }
    
                if ( quote.shippingAddress().lastname != full_name[1] ) {
                    quote.shippingAddress().lastname = full_name[1];
                    if (updateBilling) {
                        quote.billingAddress().lastname = full_name[1];
                    }
                }
    
                if ( quote.shippingAddress().company != company ) {
                    quote.shippingAddress().company = company;
                    if (updateBilling) {
                        quote.billingAddress().company = company;
                    }
                }
    
                quote.shippingAddress().street[0] = data['address'] != '' ? data['address'] : data['office_name'];
                if (updateBilling) {
                    quote.billingAddress().street[0] = data['address'] != '' ? data['address'] : data['office_name'];
                }
    
                if ( quote.shippingAddress().telephone != data['phone'] ) {
                    quote.shippingAddress().telephone = data['phone'];
                    if (updateBilling) {
                        quote.billingAddress().telephone = data['phone'];
                    }
                }
                
                if ( quote.shippingAddress().postcode != data['post_code'] ) {
                    quote.shippingAddress().postcode = data['post_code'];
                    if (updateBilling) {
                        quote.billingAddress().postcode = data['post_code'];
                    }
                }
    
                if ( quote.shippingAddress().city != data['city_name'] ) {
                    quote.shippingAddress().city = data['city_name'];
                    if (updateBilling) {
                        quote.billingAddress().city = data['city_name'];
                    }
                }
    
                if ( quote.guestEmail != data['email'] ) {
                    quote.guestEmail = data['email'];
                }
            },
            updateShippingPrice: function ( data ) {
                var address = quote.shippingAddress();
                var _that = this;
                shippingService.isLoading(true);
                storage.post(
                    resourceUrlManager.getUrlForEstimationShippingMethodsForNewAddress(quote),
                    JSON.stringify({
                        address: address
                    }),
                    false
                ).done(function (result) {
                    var r;
                    r = _.each(result, function (res) {
                        if (res.carrier_code === 'econtdelivery') {
                            res.amount = data['shipping_price_cod'];
                            res.base_amount = data['shipping_price_cod'];
                            res.price_excl_tax = data['shipping_price_cod'];
                            res.price_incl_tax = data['shipping_price_cod'];
                        }
    
                        return res;
                    })
                    
                    rateRegistry.set(address.getKey(), r);
                    shippingService.setShippingRates(r);
                    _that.updateQuoteShippingTotals(data['shipping_price_cod']);
                }).fail(function (response) {
                    shippingService.setShippingRates([]);
                    errorProcessor.process(response);
                }).always(function () {
                    shippingService.isLoading(false);
                });
            },
            blah: function (data) {
                var totals = quote.getTotals()();
                if (Object.keys(this.shipping_data).length === 0 || this.hasShopShippingPrice()) {
                    return;
                }
                if ( quote.shippingMethod() && quote.shippingMethod().carrier_code != "econtdelivery" ) {
                    return;
                }

                if ( this.shipping_price_cod === null ) {
                    setTimeout(function () {
                        stepNavigator.navigateTo('shipping', 'opc-shipping_method');
                        sidebarModel.hide();
                    }, 1000)
                }

                if ( data.method === 'cashondelivery' ) {
                    if ( totals.base_shipping_incl_tax < this.shipping_data.shipping_price_cod ) {
                        this.updateQuoteShippingTotals(this.shipping_price_cod, true);
                    }
                } else {
                    if ( totals.base_shipping_incl_tax > this.shipping_data.shipping_price  ) {
                        this.updateQuoteShippingTotals(this.shipping_price_cod, false, true);
                    }
                }
            },
            updateQuoteShippingTotals: function ( data, add_cod = false, sub_cod = false ) {
                var t = quote.getTotals()();
                var shipping_fields = [
                    'base_shipping_amount',
                    'base_shipping_incl_tax',
                    'shipping_amount',
                    'shipping_incl_tax',
                ];
                var subtotal_fields = [
                    'subtotal_with_discount'
                ];
    
                _.each(shipping_fields, function ( field ) {
                    if ( add_cod ) {
                        t[field] += data;
                    } else if ( sub_cod ) {
                        t[field] -= data;
                    } else {
                        t[field] = data;
                    }
                });
    
                _.each(subtotal_fields, function ( field ) {
                    if ( add_cod ) {
                        t[field] += data;
                    } else if ( sub_cod ) {
                        t[field] -= data;
                    } else {
                        t[field] = t.subtotal + data;
                    }
                });
                
                _.each(t.total_segments, function ( segment ) {
                    if ( segment.code === 'shipping' ) {
                        if ( add_cod ) {
                            segment.value += data;
                        } else if ( sub_cod ) {
                            segment.value -= data;
                        } else {
                            segment.value = data;
                        }
    
                        if ( segment.title.indexOf('(Deliver With Econt - Econt Shipping)')  === -1 ) {
                            segment.title += ' (Deliver With Econt - Econt Shipping)'
                        }
                    } else if ( segment.code === 'grand_total' ) {
                        if ( add_cod ) {
                            segment.value += data;
                        } else if ( sub_cod ) {
                            segment.value -= data;
                        } else {
                            segment.value = t.grand_total + data;
                        }
                    }
                    
                    return segment;
                });

                quote.setTotals(t);
            },
            showAlert: function (content, data = null, proceed = false, modal = null) {
                var _that = this;
                alert({
                    title: $.mage.__('Доставка с Еконт'),
                    content: content,
                    actions: {
                        always: function () {
                            if ( proceed && data ) {
                                if ( !_that.hasShopShippingPrice() ) {
                                    _that.updateShippingPrice(data);
                                }
                                $('#place_iframe_here').empty();
                                _that.storeSessionPriceData(data);
                            } else {
                                if (modal) {
                                    _that.toggleFormModal();
                                }
                            }
                        }
                    }
                });
            },
            hasValidProps: function (obj, props) {
                return props.every(key => 
                    Object.prototype.hasOwnProperty.call(obj, key) && obj[key] !== null && obj[key] !== undefined && obj[key] !== ''
                );
            },
            checkCustomerData: function (shippingAddress) {
                // A checkout that leaves the address to the Econt form hides the street, city or postcode fields
                // of its own shipping form. The customer cannot fill a hidden field, so it is not asked for:
                // the Econt form returns the address.
                var form = $('#shipping-new-address-form');
                var inputNames = { street: 'street[0]' };
                var required = ['firstname', 'lastname', 'street', 'city', 'postcode'].filter(function (key) {
                    var input = form.find('[name="' + (inputNames[key] || key) + '"]');

                    return !input.length || input.is(':visible');
                });

                return this.hasValidProps(shippingAddress, required);
            }
        }

        // Always there: with another shipping method chosen when the page loads (a returning cart), the customer
        // can still switch to Econt, and the button and the form need the helper
        window.econtModalHelper = econtModalHelper;

        return econtModalHelper.main
    });