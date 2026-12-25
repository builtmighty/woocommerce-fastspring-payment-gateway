/* globals jQuery, woocommerce_fastspring_params, fastspring, wc_checkout_params */
var checkoutForm = jQuery('form.checkout'),
  isCheckoutProcessing = false;


function setLoadingDone () {
  checkoutForm.removeClass('processing').unblock()
  isCheckoutProcessing = false;
}

function setLoadingOn () {
  checkoutForm.addClass('processing').block({
    message: null,
    overlayCSS: {
      background: '#fff',
      opacity: 0.6
    }
  })
}

// Debug function
function dataCallbackFunction (data) { // eslint-disable-line no-unused-vars
  console.log('dataCallbackFunction:', data)
}

// Debug function
function errorCallback (code, string) { // eslint-disable-line no-unused-vars
  console.log('errorCallback: ', code, string)
}

// Get AJAX Url
function getAjaxURL (endpoint) {
  return woocommerce_fastspring_params.ajax_url.toString().replace('%%endpoint%%', 'wc_fastspring_' + endpoint)
}

// Before FS request handler
function fastspringBeforeRequestHandler () { // eslint-disable-line no-unused-vars
  setLoadingDone()
}

// FastSpring order reference of a payment made on this page. Once set, the page doesn't start another payment.
let fastspringPaidReference = '';

// The customer has paid, but the receipt can't be shown: say so instead of showing an error
function showPaidNotice () {
  const reference = jQuery('<i>').text(fastspringPaidReference).html();
  // There's no form once WooCommerce has emptied the cart
  const place = [checkoutForm, jQuery('main'), jQuery('body')].find(el => el.length);
  setLoadingDone()
  jQuery('.woocommerce-NoticeGroup-checkout, .woocommerce-error, .woocommerce-message').remove()
  // The z-index keeps it readable if the theme covers the page while the receipt is requested
  place.prepend('<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout" style="position:relative;z-index:2"><div class="woocommerce-info" role="status">' + woocommerce_fastspring_params.i18n_paid.replace('{reference}', () => reference) + '</div></div>')
  jQuery('html, body').animate({
    scrollTop: (place.offset().top - 100)
  }, 1000)
}

// FS Popup close handler - redirect to receipt page if valid
function fastspringPopupCloseHandler(data) { // eslint-disable-line no-unused-vars
  clearTimeout(fastspringPopupTimeout); // Clear the timeout

  // data.reference is the FS order reference - only returned on payment instead of just closing modal
  if (!data || !data.reference) return;

  fastspringPaidReference = data.reference;
  setLoadingOn()

  jQuery.ajax({
    type: 'POST',
    url: woocommerce_params.ajax_url,
    data: {
      nonce: woocommerce_fastspring_params.nonce.create_actual_order,
      form_data: checkoutForm.serialize(),
      action: 'wc_fs_create_actual_order',
      fastspring_order_id: data.reference
    },
    dataType: 'json',
    success: function (response) {
      if (!response || !response.data || response.data.result !== 'success') {
        console.error('Checkout Error:', response);
        showPaidNotice()
        return
      }
      requestPaymentCompletionUrl(data, function (err, res) {
        // The order is converted, so go to its receipt even if this request failed
        const receiptUrl = (!err && res && res.redirect_url) || response.data.redirect_url;
        if (!receiptUrl) {
          console.error('Checkout Error:', err, res);
          showPaidNotice()
          return
        }
        const url = new URL(receiptUrl, window.location.origin);
        url.searchParams.set('fs_force_reload', '1');
        window.location.replace(url.toString());
      });
    },
    error: function (jqXHR, textStatus, errorThrown) {
      console.error('Checkout Error:', textStatus, errorThrown);
      showPaidNotice()
    }
  })
}

// AJAX call to get odrer payment page for receipt and potentially mark order as complete usign FS API
function requestPaymentCompletionUrl (data, cb) { // eslint-disable-line no-unused-vars
  data.security = woocommerce_fastspring_params.nonce.receipt
  jQuery.ajax({
    type: 'POST',
    dataType: 'json',
    data: JSON.stringify(data),
    url: getAjaxURL('get_receipt'),
    success: function (response) {
      cb(null, response)
    },
    error: function (xhr, err, e) {
      cb(xhr.responseText || err || 'error')
    }
  })
}

// Define timeout duration (e.g., 24 hours)
const FASTSPRING_POPUP_TIMEOUT = woocommerce_fastspring_params.popup_timeout || 60 * 1000 * 60 * 24; // 24 hours in milliseconds
let fastspringPopupTimeout;

// Function to handle popup timeout
function handleFastSpringPopupTimeout() {
  console.warn('FastSpring popup session has timed out.');
  alert('Your session has timed out. The page will be refreshed.');
  // Reload the page
  window.location.reload();
}

// Launch FS (popup or redirect)
function launchFastSpring (session) {
  console.log(session)
  fastspring.builder.secure(session.payload, session.key)
  fastspring.builder.checkout();

  // Clear any existing timeout and set a new one
  clearTimeout(fastspringPopupTimeout);
  fastspringPopupTimeout = setTimeout(handleFastSpringPopupTimeout, FASTSPRING_POPUP_TIMEOUT);
}
function unserialize(serializedData) {
  let urlParams = new URLSearchParams(serializedData); // get interface / iterator
  let unserializedData = {}; // prepare result object
  for (let [key, value] of urlParams) { // get pair > extract it to key/value
      unserializedData[key] = value;
  }

  return unserializedData;
}

// Create order and return payload for FS
function setTempOrder() {
  jQuery.ajax({
    type: 'POST',
    // url: wc_checkout_params.checkout_url, // Ensure this endpoint doesn't create an order
    url: woocommerce_params.ajax_url,
    data: {
      nonce: woocommerce_fastspring_params.nonce.receipt,
      form_data: checkoutForm.serialize(),
      action: 'wc_fs_create_temp_order',
    },
    dataType: 'json',
    success: function(response) {
      try {
        if (response.data.result === 'success') {
          if (response.data.temp_order_data.temp_order_nonce) {
            woocommerce_fastspring_params.nonce.create_actual_order = response.data.temp_order_data.temp_order_nonce;
          }
          if (response.data.temp_order_data.receipt_nonce) {
            woocommerce_fastspring_params.nonce.receipt = response.data.temp_order_data.receipt_nonce;
          }
          launchFastSpring(response.data.session);
        } else if (response.data.result === 'already_paid') {
          window.location.replace(response.data.redirect_url);
        } else if (response.data.result === 'failure') {
          throw new Error('Result failure');
        } else if (response.data.result === 'error') {
          submitError(response.data.messages);
        } else {
          throw new Error('Invalid response');
        }
      } catch (err) {
        // Reload page
        if (response.reload === true) {
          window.location.reload();
          return;
        }
        // Trigger update in case we need a fresh nonce
        if (response.refresh === true) {
          jQuery(document.body).trigger('update_checkout');
        }
        // Add new errors
        if (response.messages) {
          submitError(response.messages);
        } else {
          submitError('<div class="woocommerce-error">' + wc_checkout_params.i18n_checkout_error + '</div>');
        }
      }
    },
    error: function(jqXHR, textStatus, errorThrown) {
      submitError('<div class="woocommerce-error">' + errorThrown + '</div>');
    }
  });
}
// Checkout form handler - create order and launch FS
function doSubmit () {
  if (isCheckoutProcessing) return; // Prevent double submission
  if (fastspringPaidReference) { // Already paid on this page
    showPaidNotice()
    return
  }
  isCheckoutProcessing = true;
  setLoadingOn()
  setTempOrder();
}
// Error handler
function submitError (errorMessage) {
  setLoadingDone()
  jQuery('.woocommerce-NoticeGroup-checkout, .woocommerce-error, .woocommerce-message').remove()

  // Check if messages is an array
  if (Array.isArray(errorMessage)) {
    var errorList = '<ul class="woocommerce-error wc-fs-error-list">';
    errorMessage.forEach(function(message) {
        errorList += '<li>' + message + '</li>';
    });
    errorList += '</ul>';
    // Display the concatenated error messages as a single WooCommerce notice
    checkoutForm.prepend(errorList);
  } else {
    // Display a single error message
    checkoutForm.prepend('<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout">' + errorMessage + '</div>')
  }

  checkoutForm.removeClass('processing')
  checkoutForm.find('.input-text, select, input:checkbox').trigger('validate').blur()
  jQuery('html, body').animate({
    scrollTop: (jQuery('form.checkout').offset().top - 100)
  }, 1000)
  jQuery(document.body).trigger('checkout_error')
}
// Check if FS is selected
function isFastSpringSelected () {
  return jQuery('.woocommerce-checkout input[name="payment_method"]:checked').attr('id') === 'payment_method_fastspring'
}
checkoutForm.on('click keypress', '#place_order', function(e){
  if (isFastSpringSelected()) {
    if (e.type === 'keypress' && e.key !== 'Enter') {
      return;
    }
    e.stopImmediatePropagation();
    e.preventDefault();
    
    doSubmit();
    return false;
  }
})

// Attach submit event if FS is selected
checkoutForm.on('checkout_place_order', function () {
  window.location = res.redirect_url;
});