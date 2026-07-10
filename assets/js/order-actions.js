jQuery(function ($) {

    // ── Auto-create via USPS API ──────────────────────────────────────────────
    $(document).on('click', '#usps-create-shipment-btn', function () {
        var btn     = $(this);
        var result  = $('#usps-shipment-result');
        var orderId = btn.data('order');
        var nonce   = btn.data('nonce');

        btn.prop('disabled', true).text('Creating…');
        result.text('').css('color', '#444');

        $.post(uspsWcOrder.ajax, {
            action:   'usps_wc_create_shipment',
            order_id: orderId,
            nonce:    nonce,
        }, function (resp) {
            if (resp.success) {
                result.css('color', 'green').text('✔ Shipment created! Tracking: ' + resp.data.tracking_number);
                setTimeout(function () { location.reload(); }, 1500);
            } else {
                result.css('color', '#a00').text('✘ ' + (resp.data ? resp.data.message : 'Error creating shipment.'));
                btn.prop('disabled', false).text('📬 Create USPS Shipment');
            }
        }).fail(function () {
            result.css('color', '#a00').text('✘ Request failed. Please try again.');
            btn.prop('disabled', false).text('📬 Create USPS Shipment');
        });
    });

    // ── Save manual tracking number ───────────────────────────────────────────
    $(document).on('click', '#usps-save-manual-btn', function () {
        var btn             = $(this);
        var result          = $('#usps-manual-result');
        var orderId         = btn.data('order');
        var nonce           = btn.data('nonce');
        var trackingNumber  = $('#usps-manual-tracking-input').val().trim();
        var serviceCode     = $('#usps-manual-service-select').val();

        if (!trackingNumber) {
            result.css('color', '#a00').text('✘ Please enter a tracking number.');
            return;
        }

        btn.prop('disabled', true).text('Saving…');
        result.text('').css('color', '#444');

        $.post(uspsWcOrder.ajax, {
            action:          'usps_wc_save_manual_tracking',
            order_id:        orderId,
            tracking_number: trackingNumber,
            service_code:    serviceCode,
            nonce:           nonce,
        }, function (resp) {
            if (resp.success) {
                result.css('color', 'green').text('✔ Tracking number saved: ' + resp.data.tracking_number);
                setTimeout(function () { location.reload(); }, 1200);
            } else {
                result.css('color', '#a00').text('✘ ' + (resp.data ? resp.data.message : 'Error saving tracking number.'));
                btn.prop('disabled', false).text('💾 Save Tracking Number');
            }
        }).fail(function () {
            result.css('color', '#a00').text('✘ Request failed. Please try again.');
            btn.prop('disabled', false).text('💾 Save Tracking Number');
        });
    });

    // ── Delete / reset tracking ───────────────────────────────────────────────
    $(document).on('click', '#usps-delete-shipment-btn', function () {
        if (!confirm('Remove this USPS tracking number from the order?')) return;

        var btn     = $(this);
        var orderId = btn.data('order');
        var nonce   = btn.data('nonce');

        btn.prop('disabled', true).text('Removing…');

        $.post(uspsWcOrder.ajax, {
            action:   'usps_wc_delete_shipment',
            order_id: orderId,
            nonce:    nonce,
        }, function (resp) {
            if (resp.success) {
                location.reload();
            } else {
                alert('Error: ' + (resp.data ? resp.data.message : 'Could not remove tracking.'));
                btn.prop('disabled', false).text('🗑 Remove Tracking');
            }
        });
    });

    // ── Download label ────────────────────────────────────────────────────────
    $(document).on('click', '#usps-download-label-btn', function () {
        var btn     = $(this);
        var orderId = btn.data('order');
        var nonce   = btn.data('nonce');

        btn.prop('disabled', true).text('…');

        $.post(uspsWcOrder.ajax, {
            action:   'usps_wc_download_label',
            order_id: orderId,
            nonce:    nonce,
        }, function (resp) {
            btn.prop('disabled', false).text('⬇ Label');
            if (resp.success) {
                var a = document.createElement('a');
                a.href     = resp.data.data_url;
                a.download = resp.data.filename;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
            } else {
                alert('Error: ' + (resp.data ? resp.data.message : 'Could not download label.'));
            }
        }).fail(function () {
            btn.prop('disabled', false).text('⬇ Label');
            alert('Request failed. Please try again.');
        });
    });
});
