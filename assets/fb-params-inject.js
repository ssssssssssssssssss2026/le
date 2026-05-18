// fb-params-inject.js — Monkey-patches fetch to include fbc/fbp in tracking.php calls
(function(){
    var _checkInterval = setInterval(function(){
        if (typeof window._utmify_patched !== 'undefined') { clearInterval(_checkInterval); return; }
        
        window._utmify_patched = true;
        clearInterval(_checkInterval);
        
        var originalFetch = window.fetch;
        window.fetch = function(url, opts) {
            if (typeof url === 'string' && url.indexOf('tracking.php') !== -1 && opts && opts.body) {
                try {
                    var data = JSON.parse(opts.body);
                    if (typeof getFbcValue === 'function') data.fbc = getFbcValue();
                    if (typeof getFbpValue === 'function') data.fbp = getFbpValue();
                    data.event_source_url = window.location.href;
                    opts.body = JSON.stringify(data);
                } catch(e) {}
            }
            return originalFetch.apply(this, arguments);
        };
    }, 100);
})();
