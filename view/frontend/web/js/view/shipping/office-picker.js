define([
    'jquery',
    'ko',
    'mage/storage',
    'Magento_Checkout/js/model/quote',
    'Magento_Ui/js/modal/modal',
    'mage/translate'
], function ($, ko, storage, quote, modal) {
    'use strict';

    // The office picker of the checkout: the customer chooses the city and the Econt office (or Econtomat) in the
    // page of the shop, or on the map of the Econt office locator. Used when the shop sets the shipping price itself
    // (window.checkoutConfig.econt_office_picker), instead of the Econt form: the price is known, so only the office
    // is asked for. The server keeps the chosen office and refuses an order without one (Observer\CheckOffice).

    var config = (window.checkoutConfig && window.checkoutConfig.econt_office_picker) || {};

    var offices = ko.observableArray([]);
    var loading = false;
    var loaded = ko.observable(false);
    var error = ko.observable('');
    var cityId = ko.observable();
    var officeCode = ko.observable();
    var locator = null;

    function compare(a, b) {
        return a.localeCompare(b, 'bg');
    }

    var cities = ko.pureComputed(function () {
        var byId = {};
        var names = {};
        var list = [];

        offices().forEach(function (office) {
            if (!byId[office.city_id]) {
                byId[office.city_id] = { id: office.city_id, name: office.city, postCode: office.post_code };
                list.push(byId[office.city_id]);
                names[office.city] = (names[office.city] || 0) + 1;
            }
        });

        // Two places with the same name are told apart by the post code
        list.forEach(function (city) {
            city.label = names[city.name] > 1 ? city.name + ' [' + city.postCode + ']' : city.name;
        });

        return list.sort(function (a, b) {
            return compare(a.label, b.label);
        });
    });

    var cityOffices = ko.pureComputed(function () {
        var id = cityId();

        return offices().filter(function (office) {
            return office.city_id === id;
        }).sort(function (a, b) {
            return compare(a.name, b.name);
        });
    });

    var office = ko.pureComputed(function () {
        var code = officeCode();

        return offices().find(function (item) {
            return item.code === code;
        }) || null;
    });

    function isEcontChosen() {
        var method = quote.shippingMethod();

        return !!method && method.carrier_code === 'econtdelivery';
    }

    /**
     * The office as the address of the order. A checkout with the office picker hides its own street, city and
     * postcode fields, and the address must still have them. The server sets the same from its own list.
     */
    function fillAddress(address, chosen) {
        if (!address) {
            return;
        }

        address.street = [chosen.code + ' - ' + chosen.name + ', ' + chosen.address];
        address.city = chosen.city;
        address.postcode = chosen.post_code;
    }

    function fillAddresses() {
        var chosen = office();

        if (chosen && isEcontChosen()) {
            fillAddress(quote.shippingAddress(), chosen);
            fillAddress(quote.billingAddress(), chosen);
        }
    }

    function select(code) {
        var chosen = offices().find(function (item) {
            return item.code === String(code);
        });

        if (!chosen) {
            return false;
        }

        cityId(chosen.city_id);
        officeCode(chosen.code);

        return true;
    }

    cityId.subscribe(function (id) {
        var list = cityOffices();
        var current = office();

        if (!current || current.city_id !== id) {
            officeCode(list.length === 1 ? list[0].code : undefined);
        }
    });

    officeCode.subscribe(function (code) {
        error('');
        fillAddresses();

        if (config.set_office_url) {
            storage.post(config.set_office_url, JSON.stringify({ office_code: code || '' }), false);
        }
    });

    // The checkout replaces the address when the customer changes a field of its form
    quote.shippingAddress.subscribe(fillAddresses);
    quote.billingAddress.subscribe(fillAddresses);
    quote.shippingMethod.subscribe(fillAddresses);

    function load() {
        if (loading || !config.offices_url) {
            return;
        }

        loading = true;
        $.ajax({ url: config.offices_url, type: 'GET', dataType: 'json' }).done(function (data) {
            offices((data && data.offices) || []);
            loaded(true);

            if (!offices().length) {
                error($.mage.__('The Econt offices cannot be loaded at the moment. Please try again later.'));
            } else if (config.office && !officeCode()) {
                select(config.office);
            }
        }).fail(function () {
            loading = false;
            error($.mage.__('The Econt offices cannot be loaded at the moment. Please try again later.'));
        });
    }

    function closeLocator() {
        if (locator) {
            locator.closeModal();
        }
    }

    function openLocator() {
        var city = cities().find(function (item) {
            return item.id === cityId();
        });
        var params = {
            shopUrl: window.location.origin,
            lang: /^bg/i.test(document.documentElement.lang || '') ? 'bg' : 'en'
        };
        var element;

        if (!config.locator_url) {
            return;
        }

        if (city) {
            params.city = city.name;
        }

        element = $('<div class="econt-office-locator"></div>').append(
            $('<iframe allow="geolocation"></iframe>').attr({
                title: $.mage.__('Office Locator'),
                src: config.locator_url + '/?' + $.param(params)
            })
        );

        // The widget itself and not $(...).modal(): a theme that loads Bootstrap replaces that jQuery plugin
        locator = modal({
            type: 'popup',
            title: $.mage.__('Office Locator'),
            responsive: true,
            buttons: [],
            modalClass: 'econt-office-locator-modal',
            closed: function () {
                element.remove();
                locator = null;
            }
        }, element);
        locator.openModal();
    }

    window.addEventListener('message', function (message) {
        var chosen = message.data && message.data.office;

        if (!locator || !config.locator_url || message.origin !== config.locator_url || !chosen) {
            return;
        }

        if (!select(chosen.code)) {
            error($.mage.__('We cannot deliver to this office. Please choose another one.'));
        }

        closeLocator();
    });

    return {
        enabled: !!config.offices_url,
        loaded: loaded,
        error: error,
        cities: cities,
        cityOffices: cityOffices,
        cityId: cityId,
        officeCode: officeCode,
        office: office,
        cityCaption: $.mage.__('Choose a town or village'),
        officeCaption: $.mage.__('Choose an office or Econtomat'),
        officeLabel: function (item) {
            return item.name + ', ' + item.address;
        },
        load: load,
        openLocator: openLocator
    };
});
