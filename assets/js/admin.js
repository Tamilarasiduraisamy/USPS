jQuery(function ($) {

    $('#usps-test-btn').on('click', function () {
        var $btn = $(this);
        var $res = $('#usps-test-result');
        $btn.prop('disabled', true).text('Testing…');
        $res.text('');
        $.post(uspsWc.ajax, {
            action: 'usps_wc_test',
            nonce:  uspsWc.testNonce
        }, function (r) {
            var msg = r.data ? r.data.message : (r.success ? 'Connected!' : 'Failed.');
            $res.css('color', r.success ? '#008a00' : '#a00').text(msg);
        }).fail(function () {
            $res.css('color', '#a00').text('Server error.');
        }).always(function () {
            $btn.prop('disabled', false).text('Test Connection');
        });
    });

    $('#usps-clear-btn').on('click', function () {
        var $btn = $(this);
        $btn.prop('disabled', true);
        $.post(uspsWc.ajax, {
            action: 'usps_wc_clear_token',
            nonce:  uspsWc.clearNonce
        }, function (r) {
            alert(r.data ? r.data.message : 'Done.');
        }).always(function () {
            $btn.prop('disabled', false);
        });
    });

});
