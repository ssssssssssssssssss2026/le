// vorkpay-intercept.js — Intercept Supabase Edge Function calls
// Redirects "waymb-create" to local create-transaction.php (VorkPay)
(function(){
    var LOCAL_CREATE = '/create-transaction.php';
    var _nativeFetch = fetch.bind(globalThis);

    function interceptedFetch(url, opts) {
        var urlStr = typeof url === 'string' ? url : (url && url.url ? url.url : '');

        // Intercept waymb-create calls (Supabase Edge Function → local PHP)
        if (urlStr.indexOf('waymb-create') !== -1) {
            console.log('[VorkPay Intercept] Intercepting waymb-create');

            var rawBody = '';
            if (opts && opts.body) {
                rawBody = typeof opts.body === 'string' ? opts.body : JSON.stringify(opts.body);
            }

            var body = {};
            try { body = JSON.parse(rawBody || '{}'); } catch(e) { body = {}; }

            console.log('[VorkPay Intercept] Original body:', JSON.stringify(body));

            // React sends: { amount (EUR), method, orderId, payer: {name, email, document, phone} }
            var paymentMethod = body.method || body.paymentMethod || body.payment_method || 'mbway';
            var amount = body.amount || (body.amountInCents ? body.amountInCents / 100 : 9.90);

            var phpBody = {
                method: paymentMethod,
                amount: amount,
                amountInCents: Math.round(amount * 100),
                stage: 'front',
                payer: {
                    name: (body.payer && body.payer.name) || 'Cliente',
                    phone: (body.payer && body.payer.phone) || '',
                    email: (body.payer && body.payer.email) || '',
                    document: (body.payer && body.payer.document) || ''
                }
            };

            console.log('[VorkPay Intercept] PHP body:', JSON.stringify(phpBody));

            return _nativeFetch(LOCAL_CREATE, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(phpBody)
            }).then(function(res) {
                console.log('[VorkPay Intercept] PHP response status:', res.status);
                return res.text().then(function(text) {
                    console.log('[VorkPay Intercept] PHP raw response:', text);

                    var phpData = {};
                    try { phpData = JSON.parse(text); } catch(e) {
                        console.error('[VorkPay Intercept] Failed to parse PHP response');
                        phpData = { error: 'Invalid response from server' };
                    }

                    // Build response matching what React app expects
                    var reactData = {
                        transactionID: phpData.transactionId || phpData.id || null,
                        transactionId: phpData.transactionId || phpData.id || null,
                        id: phpData.id || phpData.transactionId || null,
                        transaction_id: phpData.transactionId || phpData.id || null,
                        referenceData: null,
                        qr_code: phpData.qr_code || null,
                        method: phpData.method || paymentMethod,
                        amount: phpData.amount || amount,
                        orderId: phpData.orderId || null,
                        statusCode: 200
                    };

                    // Use referenceData directly from PHP (no string parsing needed)
                    if (phpData.referenceData) {
                        reactData.referenceData = phpData.referenceData;
                    }

                    console.log('[VorkPay Intercept] Returning to React:', JSON.stringify(reactData));

                    var responseBody = JSON.stringify(reactData);
                    return new Response(responseBody, {
                        status: 200,
                        statusText: 'OK',
                        headers: {
                            'Content-Type': 'application/json'
                        }
                    });
                });
            }).catch(function(err) {
                console.error('[VorkPay Intercept] Fetch error:', err);
                var errBody = JSON.stringify({ error: err.message || 'Network error' });
                return new Response(errBody, {
                    status: 500,
                    statusText: 'Error',
                    headers: { 'Content-Type': 'application/json' }
                });
            });
        }

        // All other requests pass through normally
        return _nativeFetch.apply(globalThis, arguments);
    }

    // Patch ALL possible fetch references
    window.fetch = interceptedFetch;
    globalThis.fetch = interceptedFetch;
    if (typeof self !== 'undefined') self.fetch = interceptedFetch;

    console.log('[VorkPay Intercept] Payment gateway proxy active');
})();
