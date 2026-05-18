// utm-persist.js — Preserve UTMs + Facebook Click/Browser IDs across pages
(function(){
    var params = new URLSearchParams(window.location.search);
    
    // ── UTM Parameters ──
    var utmKeys = ['utm_source','utm_medium','utm_campaign','utm_content','utm_term','src','sck'];
    var stored = {};
    try { stored = JSON.parse(sessionStorage.getItem('_utms') || '{}'); } catch(e){}
    utmKeys.forEach(function(k){
        var v = params.get(k);
        if (v) stored[k] = v;
    });
    try { sessionStorage.setItem('_utms', JSON.stringify(stored)); } catch(e){}
    window.getUtmValue = function(k) {
        return params.get(k) || stored[k] || null;
    };

    // ── Facebook fbclid → _fbc cookie ──
    var fbclid = params.get('fbclid');
    if (fbclid) {
        var fbc = 'fb.1.' + Date.now() + '.' + fbclid;
        document.cookie = '_fbc=' + fbc + '; path=/; max-age=' + (90*86400) + '; SameSite=Lax';
    }

    // ── _fbp cookie (set by Meta Pixel automatically) ──
    if (!getCookie('_fbp')) {
        var rand = Math.floor(1000000000 + Math.random() * 9000000000);
        var fbp = 'fb.1.' + Date.now() + '.' + rand;
        document.cookie = '_fbp=' + fbp + '; path=/; max-age=' + (90*86400) + '; SameSite=Lax';
    }

    // ── Helper: read cookie ──
    function getCookie(name) {
        var match = document.cookie.match(new RegExp('(^| )' + name + '=([^;]+)'));
        return match ? match[2] : null;
    }

    // ── Global accessor for tracking scripts ──
    window.getFbcValue = function() { return getCookie('_fbc') || null; };
    window.getFbpValue = function() { return getCookie('_fbp') || null; };
})();
