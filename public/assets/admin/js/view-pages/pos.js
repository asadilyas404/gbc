

"use strict";

function posAddonModeInput(input) {
    const form = input.closest('form');
    if (!form) return null;
    let modeName;
    if (input.name.startsWith('variation_addon_quantity[')) {
        modeName = input.name.replace('variation_addon_quantity', 'variation_addon_mode');
    } else if (input.name.startsWith('addon-quantity')) {
        modeName = 'addon_mode[' + input.name.slice('addon-quantity'.length) + ']';
    } else {
        return null;
    }
    let mode = form.elements.namedItem(modeName);
    if (!mode) {
        mode = document.createElement('input');
        mode.type = 'hidden';
        mode.name = modeName;
        const food = form.querySelector('input[name="quantity"]');
        mode.value = Number(input.value) === Number(food ? food.value : 1) ? 'food' : 'manual';
        form.appendChild(mode);
    }
    return mode;
}

// Capture explicit changes before the modal's existing handlers recalculate totals.
document.addEventListener('click', function(event) {
    const button = event.target.closest('button');
    const controls = button ? button.closest('.addon-quantity-input') : null;
    const input = controls ? controls.querySelector('input[type="number"]') : null;
    const mode = input ? posAddonModeInput(input) : null;
    if (mode) mode.value = 'manual';
}, true);
document.addEventListener('input', function(event) {
    const mode = event.target.name ? posAddonModeInput(event.target) : null;
    if (mode) mode.value = 'manual';
}, true);

function syncPOSAddonQuantities() {
    const form = document.getElementById('add-to-cart-form');
    if (!form) return;
    const foodQuantity = form.querySelector('input[name="quantity"]');
    const quantity = Number(foodQuantity ? foodQuantity.value : 1);
    if (!Number.isInteger(quantity) || quantity < 1) return;
    const addonQuantityEnabled = form.getAttribute('data-addon-quantity-enabled') === '1';
    form.querySelectorAll('input[name^="addon-quantity"], input[name^="variation_addon_quantity"]').forEach(function(input) {
        // When proportional add-on controls are enabled, the quick-view
        // handler must scale each existing quantity from its old value. Do
        // not overwrite food-mode variation add-ons before that calculation.
        if (addonQuantityEnabled && input.name.startsWith('variation_addon_quantity')) {
            input.readOnly = false;
            return;
        }
        if (addonQuantityEnabled) {
            const currentQuantity = parseInt(input.value, 10) || quantity;
            if (currentQuantity < quantity) {
                input.value = quantity;
                const mode = posAddonModeInput(input);
                if (mode) mode.value = 'food';
            }
            input.readOnly = false;
            return;
        }
        const mode = posAddonModeInput(input);
        if (mode && mode.value === 'food') input.value = quantity;
        input.readOnly = false;
    });
}

$("#order_place").on('keydown', function(e) {
    if (e.keyCode === 13) {
        e.preventDefault();
    }
})
$("#insertPayableAmount").on('keydown', function(e) {
    if (e.keyCode === 13) {
        e.preventDefault();
    }
})



$(document).on('click', '.addon-quantity-input-toggle', function (event) {
    let cb = $(event.target);
    if(cb.is(":checked"))
    {
        cb.siblings('.addon-quantity-input').css({'visibility':'visible'});
    }
    else
    {
        cb.siblings('.addon-quantity-input').css({'visibility':'hidden'});
    }
});

function cartQuantityInitialize() {
    $('.btn-number').click(function (e) {
        e.preventDefault();

        let fieldName = $(this).attr('data-field');
        let type = $(this).attr('data-type');
        let input = $("input[name='" + fieldName + "']");
        let currentVal = parseInt(input.val());

        if (!isNaN(currentVal)) {
            if (type === 'minus') {

                if (currentVal > input.attr('min')) {
                    input.val(currentVal - 1).change();
                }
                if (parseInt(input.val()) === input.attr('min')) {
                    $(this).attr('disabled', true);
                }

            } else if (type === 'plus') {

                if (currentVal < input.attr('max')) {
                    input.val(currentVal + 1).change();
                }
                if (parseInt(input.val()) === input.attr('max')) {
                    $(this).attr('disabled', true);
                }

            }
        } else {
            input.val(0);
        }
    });

    $('.input-number').focusin(function () {
        $(this).data('oldValue', $(this).val());
    });

    $('.input-number').change(function () {

        let  minValue = parseInt($(this).attr('min'));
        let  maxValue = parseInt($(this).attr('max'));
        let  valueCurrent = parseInt($(this).val());

        let name = $(this).attr('name');
        if (valueCurrent >= minValue) {
            if($(this).attr('data-editing') && $(this).attr('data-editing') == "0"){
                $(".btn-number[data-type='minus'][data-field='" + name + "']").removeAttr('disabled')
            }
        } else {
            Swal.fire({
                icon: 'error',
                title: 'Cart',
                text: 'Sorry, the minimum value was reached'
            });
            $(this).val($(this).data('oldValue'));
        }
        if (valueCurrent <= maxValue) {
            $(".btn-number[data-type='plus'][data-field='" + name + "']").removeAttr('disabled')
        } else {
            Swal.fire({
                icon: 'error',
                title: 'Cart',
                text: 'Sorry, stock limit exceeded.'
            });
            $(this).val($(this).data('oldValue'));
        }
    });
    $(".input-number").keydown(function (e) {
        // Allow: backspace, delete, tab, escape, enter and .
        if ($.inArray(e.keyCode, [46, 8, 9, 27, 13, 190]) !== -1 ||
            // Allow: Ctrl+A
            (e.keyCode === 65 && e.ctrlKey === true) ||
            // Allow: home, end, left, right
            (e.keyCode >= 35 && e.keyCode <= 39)) {
            // let it happen, don't do anything
            return;
        }
        // Ensure that it is a number and stop the keypress
        if ((e.shiftKey || (e.keyCode < 48 || e.keyCode > 57)) && (e.keyCode < 96 || e.keyCode > 105)) {
            e.preventDefault();
        }
    });
}

function getUrlParameter(sParam) {
    let sPageURL = window.location.search.substring(1);
    let sURLVariables = sPageURL.split('&');
    for (let i = 0; i < sURLVariables.length; i++) {
        let sParameterName = sURLVariables[i].split('=');
        if (sParameterName[0] === sParam) {
            return sParameterName[1];
        }
    }
}

// $(document).on('click', '.decrease-button', function () {
//     let addonId = $(this).data('id');
//     let addon_quantity_input = $('input[name="addon-quantity' + addonId + '"]');
//     let currentValue = parseInt(addon_quantity_input.val(), 10);
//     if (currentValue > 1) {
//         addon_quantity_input.val(currentValue - 1);
//         // getVariantPrice();
//         calculateTotal();
//     }
// });

// $(document).on('click', '.increase-button', function (e) {
//     e.preventDefault();
//     let addonId = $(this).data('id');
//     console.log($(this));
//     let addon_quantity_input = $('input[name="addon-quantity' + addonId + '"]');
//     let currentValue = parseInt(addon_quantity_input.val(), 10);
//         addon_quantity_input.val(currentValue + 1);
//         // getVariantPrice();
//         calculateTotal();
// });
$('.js-select2-custom').each(function () {
    let select2 = $.HSCore.components.HSSelect2.init($(this));
});
$('#delivery_address').on('click', function() {
    initMap();
});




$('#payment_card').on('change', function() {
    $("#paid_section").hide();
});
$('#payment_cash').on('change', function() {
    $("#paid_section").show();
});



$(function() {
    $(document).on('click', 'input[type=number]', function() {
        this.select();
    });
});

function checkRestZone() {
    let zone = getUrlParameter('zone_id');
    let restaurant_id = getUrlParameter('restaurant_id');
    if(zone && restaurant_id){
        $('#category').prop("disabled", false);
        $('#datatableSearch').prop("disabled", false);
    }
}
function checkZone() {
    let zone = getUrlParameter('zone_id');
    if(zone){
        $('#restaurant_id').prop("disabled", false);
    }
}


$("#pos-div").on('keydown', function (e) {
    if (e.keyCode === 13 && !$(e.target).is("#search-form input")) {
        e.preventDefault();
    }
})
